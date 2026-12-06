<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Redis;
use RuntimeException;

class DeviceStateService
{
    private const PREFIX = 'user_devices:';
    private const TTL = 300;                     // device state ttl
    private const READ_BATCH_SIZE = 128;

    /** Limit queued replies and retain the original key for each result. */
    private function readHashes(iterable $keys): \Generator
    {
        $batch = [];
        foreach ($keys as $key) {
            $batch[] = $key;
            if (count($batch) === self::READ_BATCH_SIZE) {
                yield from $this->readBatch($batch);
                $batch = [];
            }
        }
        if ($batch) {
            yield from $this->readBatch($batch);
        }
    }

    /** Keep responses in request order. A failed read must never become an empty snapshot. */
    private function readBatch(array $keys): \Generator
    {
        $connection = Redis::connection();
        if (count($keys) > 1 && $connection instanceof PhpRedisConnection && $connection->client() instanceof \Redis) {
            try {
                $rows = $connection->pipeline(static function ($pipe) use ($keys) {
                    foreach ($keys as $key) {
                        $pipe->hGetAll($key);
                    }
                });
                // PhpRedis may return false instead of throwing on a broken socket.
                // Reusing it can associate leftover replies with the next user's key.
                if (!is_array($rows) || count($rows) !== count($keys)) {
                    throw new RuntimeException('Incomplete Redis device read');
                }
            } catch (\Throwable $e) {
                Redis::purge();
                $connection->disconnect();
                throw $e;
            }
        } else {
            $rows = array_map(static fn ($key) => $connection->hgetall($key), $keys);
        }
        foreach ($keys as $index => $key) {
            if (!is_array($rows[$index] ?? null)) {
                throw new RuntimeException('Invalid Redis device hash');
            }
            yield $key => $rows[$index];
        }
    }

    private function existingKeys(): \Generator
    {
        $prefixLength = strlen((string) config('database.redis.options.prefix', ''));
        $keys = Redis::keys(self::PREFIX . '*');
        if (!is_array($keys)) {
            throw new RuntimeException('Cannot list Redis device keys');
        }
        foreach ($keys as $key) {
            yield substr($key, $prefixLength);
        }
    }

    private function userKeys(array $userIds): \Generator
    {
        foreach ($userIds as $id) {
            yield self::PREFIX . $id;
        }
    }

    /**
     * 批量设置设备
     * 用于 HTTP /alive 和 WebSocket report.devices
     */
    public function setDevices(int $userId, int $nodeId, array $ips): void
    {
        $key = self::PREFIX . $userId;
        $timestamp = time();

        $this->removeNodeDevices($nodeId, $userId);

        // Normalize: strip port suffix and deduplicate
        $ips = array_values(array_unique(array_map([self::class, 'normalizeIP'], $ips)));

        if (!empty($ips)) {
            $fields = [];
            foreach ($ips as $ip) {
                $fields["{$nodeId}:{$ip}"] = $timestamp;
            }
            Redis::hMset($key, $fields);
            Redis::expire($key, self::TTL);
        }

        $this->notifyUpdate($userId);
    }

    /**
     * 获取某节点的所有设备数据
     * 返回: {userId: [ip1, ip2, ...], ...}
     */
    public function getNodeDevices(int $nodeId): array
    {
        $prefix = "{$nodeId}:";
        $result = [];
        foreach ($this->readHashes($this->existingKeys()) as $actualKey => $data) {
            $uid = (int) substr($actualKey, strlen(self::PREFIX));
            foreach ($data as $field => $timestamp) {
                if (str_starts_with($field, $prefix)) {
                    $ip = substr($field, strlen($prefix));
                    $result[$uid][] = $ip;
                }
            }
        }

        return $result;
    }

    /**
     * 删除某节点某用户的设备
     */
    public function removeNodeDevices(int $nodeId, int $userId): void
    {
        $key = self::PREFIX . $userId;
        $prefix = "{$nodeId}:";

        foreach (Redis::hkeys($key) as $field) {
            if (str_starts_with($field, $prefix)) {
                Redis::hdel($key, $field);
            }
        }
    }

    /**
     * 清除节点所有设备数据（用于节点断开连接）
     */
    public function clearAllNodeDevices(int $nodeId): array
    {
        $oldDevices = $this->getNodeDevices($nodeId);
        foreach ($oldDevices as $userId => $ips) {
            $this->removeNodeDevices($nodeId, $userId);
            $this->notifyUpdate($userId);
        }

        return array_keys($oldDevices);
    }

    /**
     * get user device count (deduplicated by IP, filter expired data)
     */
    public function getDeviceCount(int $userId): int
    {
        $data = Redis::hgetall(self::PREFIX . $userId);
        $now = time();
        $ips = [];

        foreach ($data as $field => $timestamp) {
            if ($now - $timestamp <= self::TTL) {
                $ips[] = substr($field, strpos($field, ':') + 1);
            }
        }

        return count(array_unique($ips));
    }

    /**
     * get user device count (for alivelist interface)
     */
    public function getAliveList(Collection $users): array
    {
        if ($users->isEmpty()) {
            return [];
        }

        $result = [];
        foreach ($users as $user) {
            $count = $this->getDeviceCount($user->id);
            if ($count > 0) {
                $result[$user->id] = $count;
            }
        }

        return $result;
    }

    /**
     * get devices of multiple users (for sync.devices, filter expired data)
     */
    public function getUsersDevices(array $userIds): array
    {
        $result = [];
        $now = time();
        foreach ($this->readHashes($this->userKeys($userIds)) as $key => $data) {
            if (!empty($data)) {
                $userId = substr($key, strlen(self::PREFIX));
                $ips = [];
                foreach ($data as $field => $timestamp) {
                    if ($now - $timestamp <= self::TTL) {
                        $ips[] = substr($field, strpos($field, ':') + 1);
                    }
                }
                if (!empty($ips)) {
                    $result[$userId] = array_values(array_unique($ips));
                }
            }
        }

        return $result;
    }

    /**
     * Strip port from IP address: "1.2.3.4:12345" → "1.2.3.4", "[::1]:443" → "::1"
     */
    private static function normalizeIP(string $ip): string
    {
        // [IPv6]:port
        if (preg_match('/^\[(.+)\]:\d+$/', $ip, $m)) {
            return $m[1];
        }
        // IPv4:port
        if (preg_match('/^(\d+\.\d+\.\d+\.\d+):\d+$/', $ip, $m)) {
            return $m[1];
        }
        return $ip;
    }

    public function notifyUpdate(int $userId): void
    {
        User::query()
            ->whereKey($userId)
            ->update([
                'online_count' => $this->getDeviceCount($userId),
                'last_online_at' => now(),
            ]);
    }
}
