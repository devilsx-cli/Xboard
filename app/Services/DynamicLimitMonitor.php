<?php

namespace App\Services;

use App\Models\Server;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

final class DynamicLimitMonitor
{
    private static function key(int $nodeId): string
    {
        return "node:dynamic-limits:$nodeId";
    }

    public static function forget(int $nodeId): void
    {
        Cache::forget(self::key($nodeId));
    }

    // Keep identities out of public metrics. An empty snapshot is authoritative,
    // whereas a missing one (old agent, failed kernel or timeout) is unknown.
    public static function record(Server $node, array $metrics): void
    {
        if (empty($node->dynamic_limit['enabled'])) {
            return;
        }
        // A size-limited REST retry must not erase a fresh WebSocket snapshot.
        if (($metrics['dynamic_limits_omitted'] ?? false) === true && ($metrics['kernel_status'] ?? false) === true) {
            return;
        }
        if (($metrics['kernel_status'] ?? false) !== true || !is_array($metrics['dynamic_limits'] ?? null)) {
            self::forget($node->id);
            return;
        }

        $now = now()->timestamp;
        $hits = [];
        foreach ($metrics['dynamic_limits'] as $id => $hit) {
            $speed = $hit['speed_mbps'] ?? null;
            $trigger = $hit['trigger_mbps'] ?? null;
            $seconds = $hit['remaining_seconds'] ?? null;
            if (!is_int($id) || $id <= 0 || !is_int($speed) || $speed <= 0
                || !is_numeric($trigger) || !is_finite((float) $trigger) || $trigger <= 0
                || !is_int($seconds) || $seconds <= 0 || $seconds > 31 * 86400) {
                self::forget($node->id);
                return;
            }
            $hits[$id] = [$speed, (float) $trigger, $now + $seconds];
        }

        // Allow two missed REST reports, including nodes without WebSocket.
        $ttl = max(90, 2 * (int) admin_setting('server_push_interval', 60) + 10);
        Cache::put(self::key($node->id), ['at' => $now, 'hits' => $hits], $ttl);
    }

    public static function listing(int $page, int $nodeId, string $search): array
    {
        $now = now()->timestamp;
        // Standalone nodes can have a null machine enable flag and still report.
        $nodes = Server::where(fn ($q) => $q->where('enabled', true)->orWhereNull('enabled'))
            ->whereNotNull('dynamic_limit')->orderBy('id')
            ->get(['id', 'name', 'dynamic_limit'])
            ->filter(fn ($node) => !empty($node->dynamic_limit['enabled']))
            ->map(fn ($node) => ['id' => $node->id, 'name' => $node->name])->values();
        $selected = $nodes->filter(fn ($node) => !$nodeId || $node['id'] === $nodeId);
        $keys = $selected->map(fn ($node) => self::key($node['id']))->values()->all();
        $snapshots = $keys ? Cache::many($keys) : [];
        $missing = [];
        $ids = [];
        foreach ($selected as $node) {
            $snapshot = $snapshots[self::key($node['id'])] ?? null;
            if ($snapshot === null) {
                $missing[] = $node['id'];
                continue;
            }
            foreach ($snapshot['hits'] as $id => $hit) {
                if ($hit[2] > $now) {
                    $ids[$id] = true;
                }
            }
        }

        // Fetch only visible accounts. Deleted users never contribute to the count.
        $query = User::whereIntegerInRaw('id', array_keys($ids));
        if ($search !== '') {
            if (ctype_digit($search)) {
                $query->where('id', $search);
            } else {
                $query->where('email', 'like', '%' . $search . '%');
            }
        }
        $total = $ids ? $query->count() : 0;
        $last = max(1, (int) ceil($total / 20));
        $page = min($page, $last);
        $users = [];
        if ($total) {
            foreach ($query->orderBy('id')->forPage($page, 20)->get(['id', 'email']) as $user) {
                $limits = [];
                foreach ($selected as $node) {
                    $snapshot = $snapshots[self::key($node['id'])] ?? null;
                    $hit = $snapshot['hits'][$user->id] ?? null;
                    if ($hit && $hit[2] > $now) {
                        $limits[] = [
                            'node_id' => $node['id'], 'node_name' => $node['name'],
                            'speed_mbps' => $hit[0], 'trigger_mbps' => $hit[1],
                            'expires_at' => $hit[2], 'reported_at' => $snapshot['at'],
                        ];
                    }
                }
                $users[] = ['id' => $user->id, 'email' => $user->email, 'limits' => $limits];
            }
        }

        return [
            'nodes' => $nodes, 'missing' => $missing, 'users' => $users,
            'total' => $total, 'page' => $page, 'last_page' => $last, 'server_time' => $now,
        ];
    }
}
