<?php

namespace Tests\Feature\Server;

use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\User;
use App\Services\DeviceStateService;
use App\Services\NodeRegistry;
use App\Services\ServerService;
use App\Utils\Helper;
use App\WebSocket\NodeWorker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Redis\RedisManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;
use Workerman\Connection\TcpConnection;

class NodeWorkerReliabilityTest extends TestCase
{
    use RefreshDatabase;

    private NodeWorker $worker;
    private string $prefix;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prefix = 'ws_test_' . bin2hex(random_bytes(8)) . ':';
        config([
            'database.redis.options.prefix' => $this->prefix,
            'database.redis.default.persistent' => false,
            'cache.default' => 'array',
        ]);
        Redis::swap(new RedisManager(app(), config('database.redis.client'), config('database.redis')));
        $this->worker = new NodeWorker('127.0.0.1', 8076);
    }

    protected function tearDown(): void
    {
        foreach (NodeRegistry::getConnectedNodeIds() as $id) {
            NodeRegistry::remove($id);
        }
        foreach (NodeRegistry::getConnectedMachineIds() as $id) {
            NodeRegistry::removeMachine($id);
        }
        foreach (Redis::keys('*') as $key) {
            if (str_starts_with($key, $this->prefix)) {
                Redis::del(substr($key, strlen($this->prefix)));
            }
        }
        parent::tearDown();
    }

    private function node(): Server
    {
        return Server::create([
            'name' => 'test', 'type' => Server::TYPE_VMESS, 'host' => 'example.test',
            'port' => 443, 'server_port' => 443, 'rate' => 1, 'group_ids' => [1], 'enabled' => true,
        ]);
    }

    private function user(): User
    {
        return User::create([
            'email' => 'worker@example.test', 'password' => 'unused',
            'uuid' => Helper::guid(true), 'token' => Helper::guid(),
            'group_id' => 1, 'transfer_enable' => 10000, 'expired_at' => time() + 3600,
            'u' => 0, 'd' => 0, 'banned' => false,
        ]);
    }

    public function test_only_the_current_owner_can_clear_and_reconcile_on_close(): void
    {
        $user = $this->user();
        $old = $this->createMock(TcpConnection::class);
        $new = $this->createMock(TcpConnection::class);
        $old->nodeId = $new->nodeId = 4;
        $old->expects($this->once())->method('close')->willReturnCallback(fn () => $this->worker->onClose($old));
        NodeRegistry::add(4, $old);
        $service = app(DeviceStateService::class);
        $service->setDevices($user->id, 4, ['192.0.2.1']);
        $service->setDevices($user->id, 5, ['192.0.2.2']);
        Cache::put('node_ws_alive:4', true);
        $writes = 0;
        DB::listen(function ($query) use (&$writes) {
            if (str_starts_with(strtolower($query->sql), 'update') && str_contains($query->sql, 'online_count')) {
                $writes++;
            }
        });

        NodeRegistry::add(4, $new);
        $this->worker->onMessage($old, '{"event":"report.devices","data":[]}');
        $this->worker->onClose($old);
        $this->assertSame($new, NodeRegistry::get(4));
        $this->assertTrue(Cache::has('node_ws_alive:4'));
        $this->assertSame(2, $service->getDeviceCount($user->id));
        $this->assertSame(0, $writes);

        $this->worker->onClose($new);
        $this->worker->onClose($new);
        $this->worker->onMessage($old, '{"event":"pong"}');
        $this->assertFalse(Cache::has('node_ws_alive:4'));
        $this->assertSame(2, $writes);
        $this->assertSame(1, (int) $user->fresh()->online_count);
        $this->assertSame([$user->id => ['192.0.2.2']], $service->getUsersDevices([$user->id]));
    }

    public function test_disconnect_rechecks_the_count_when_another_node_reports_between_read_and_write(): void
    {
        $user = $this->user();
        $service = new class extends DeviceStateService {
            public bool $interleave = false;

            public function getDeviceCount(int $userId): int
            {
                $count = parent::getDeviceCount($userId);
                if ($this->interleave) {
                    $this->interleave = false;
                    ServerService::processAlive(5, [$userId => ['192.0.2.2']]);
                }
                return $count;
            }
        };
        app()->instance(DeviceStateService::class, $service);
        $service->setDevices($user->id, 4, ['192.0.2.1']);
        $conn = $this->createMock(TcpConnection::class);
        $conn->nodeId = 4;
        NodeRegistry::add(4, $conn);
        $service->interleave = true;
        $this->worker->onClose($conn);
        $this->assertFalse($service->interleave);
        $this->assertSame([$user->id => ['192.0.2.2']], $service->getUsersDevices([$user->id]));
        $this->assertSame(1, (int) $user->fresh()->online_count);
    }

    public function test_machine_takeover_preserves_siblings_and_ignores_stale_heartbeats(): void
    {
        $machine = ServerMachine::create(['name' => 'test', 'token' => 'machine-token', 'is_active' => true]);
        $a = $this->node();
        $b = $this->node();
        Server::whereIn('id', [$a->id, $b->id])->update(['machine_id' => $machine->id]);
        $url = "/ws?machine_id={$machine->id}&token=machine-token";
        $old = $this->createMock(TcpConnection::class);
        $new = $this->createMock(TcpConnection::class);
        $old->expects($this->once())->method('close');
        $new->expects($this->never())->method('close');
        $this->worker->onWebSocketConnect($old, $url);
        $this->worker->onWebSocketConnect($new, $url);
        $this->worker->onClose($old);
        $this->assertSame($new, NodeRegistry::getMachine($machine->id));
        $this->assertTrue(Cache::has("node_ws_alive:{$a->id}"));

        $single = $this->createMock(TcpConnection::class);
        $single->nodeId = $a->id;
        NodeRegistry::add($a->id, $single);
        NodeRegistry::refreshMachineNodes($machine->id, [$a->id, $b->id]);
        $this->assertSame($single, NodeRegistry::get($a->id));
        Cache::forget("node_ws_alive:{$a->id}");
        Cache::forget("node_ws_alive:{$b->id}");
        $this->worker->onMessage($old, '{"event":"pong"}');
        $this->assertFalse(Cache::has("node_ws_alive:{$b->id}"));
        $this->worker->onMessage($new, '{"event":"pong"}');
        $this->assertFalse(Cache::has("node_ws_alive:{$a->id}"));
        $this->assertTrue(Cache::has("node_ws_alive:{$b->id}"));
        $this->worker->onClose($new);
        $this->assertSame($single, NodeRegistry::get($a->id));
        $this->assertNull(NodeRegistry::get($b->id));
        $this->assertNull(NodeRegistry::getMachine($machine->id));
    }

    public function test_empty_machine_can_disconnect(): void
    {
        $conn = $this->createMock(TcpConnection::class);
        $conn->machineId = 10;
        $conn->machineNodeIds = [];
        NodeRegistry::addMachine(10, $conn);
        $this->worker->onClose($conn);
        $this->assertNull(NodeRegistry::getMachine(10));
    }

    public function test_batch_boundaries_prefix_duplicates_expiration_and_node_filtering(): void
    {
        $service = app(DeviceStateService::class);
        $this->assertSame([], $service->getUsersDevices([]));
        $now = time();
        $expected = [];
        $node = [];
        foreach (range(1, 257) as $id) {
            if ($id % 5 === 0) {
                continue;
            }
            $ip = "2001:db8::{$id}";
            Redis::hmset("user_devices:{$id}", [
                "1:{$ip}" => $now, "11:{$ip}" => $now, '11:192.0.2.5' => $now - 301,
            ]);
            $expected[$id] = [$ip];
            $node[$id] = ['192.0.2.5', $ip];
        }
        $this->assertSame($expected, $service->getUsersDevices([...range(1, 257), 1, 300]));
        $actual = $service->getNodeDevices(11);
        ksort($actual);
        foreach ($actual as &$ips) {
            sort($ips);
        }
        unset($ips);
        $this->assertSame($node, $actual);
        $this->assertSame([257 => $expected[257]], $service->getUsersDevices([257]));
    }

    public function test_failed_reads_and_sends_retry_fresh_snapshots_without_blocking_other_nodes(): void
    {
        $user = $this->user();
        $node = $this->node();
        $this->assertSame([$user->id], ServerService::getAvailableUsers($node->fresh())->pluck('id')->all());
        $other = $this->node();
        $other->update(['group_ids' => [2]]);
        $conn = $this->createMock(TcpConnection::class);
        $conn->nodeId = $node->id;
        $otherConn = $this->createMock(TcpConnection::class);
        NodeRegistry::add($node->id, $conn);
        NodeRegistry::add($other->id, $otherConn);
        $pending = 'device:push_pending_nodes';
        $sent = [];
        $conn->method('send')->willReturnCallback(function ($payload) use (&$sent) {
            $sent[] = json_decode($payload, true);
            return count($sent) === 1 ? false : null;
        });
        $otherConn->expects($this->once())->method('send')->willReturn(true);
        Redis::set("user_devices:{$user->id}", 'wrong type');
        $this->worker->onMessage($conn, '{"event":"request.devices"}');
        $this->assertSame([], $sent);
        $this->assertTrue((bool) Redis::sismember($pending, $node->id));
        Redis::del("user_devices:{$user->id}");
        app(DeviceStateService::class)->setDevices($user->id, $node->id, ['192.0.2.1']);
        Redis::sadd($pending, $other->id);
        $this->worker->pushPendingDevices();
        $this->assertSame([$user->id => ['192.0.2.1']], $sent[0]['data']['users']);
        $this->assertTrue((bool) Redis::sismember($pending, $node->id));
        $user->update(['banned' => 1]);
        $this->worker->pushPendingDevices();
        $this->assertSame([], $sent[1]['data']['users']);
        $this->assertSame(0, (int) Redis::scard($pending));
    }

    public function test_pipeline_error_after_a_complete_batch_never_returns_a_partial_snapshot(): void
    {
        $service = app(DeviceStateService::class);
        Redis::hset('user_devices:1', '4:192.0.2.1', time());
        Redis::set('user_devices:130', 'wrong type');
        try {
            $service->getUsersDevices(range(1, 130));
            $this->fail('A failed hash read must abort the snapshot');
        } catch (\RuntimeException $e) {
            $this->assertSame('Invalid Redis device hash', $e->getMessage());
        }
        Redis::del('user_devices:130');
        $this->assertSame([1 => ['192.0.2.1']], $service->getUsersDevices(range(1, 130)));
    }

    public function test_incomplete_pipeline_discards_connection_before_the_next_read(): void
    {
        $service = app(DeviceStateService::class);
        Redis::hset('user_devices:2', '4:192.0.2.2', time());
        $manager = Redis::getFacadeRoot();
        $broken = $this->createMock(PhpRedisConnection::class);
        $broken->method('client')->willReturn(new \Redis());
        $broken->method('pipeline')->willReturn(false);
        $broken->expects($this->once())->method('disconnect');
        $proxy = $this->createMock(RedisManager::class);
        $proxy->method('connection')->willReturn($broken);
        $proxy->expects($this->once())->method('purge');
        Redis::swap($proxy);
        try {
            $service->getUsersDevices([1, 2]);
            $this->fail('An incomplete pipeline must fail before any snapshot is sent');
        } catch (\RuntimeException $e) {
            $this->assertSame('Incomplete Redis device read', $e->getMessage());
        } finally {
            Redis::swap($manager);
        }
        $this->assertSame([2 => ['192.0.2.2']], $service->getUsersDevices([1, 2]));
    }
}
