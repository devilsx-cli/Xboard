<?php

namespace App\WebSocket;

use App\Models\Server;
use App\Models\ServerMachine;
use App\Services\DeviceStateService;
use App\Services\NodeRegistry;
use App\Services\ServerService;
use App\Support\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Workerman\Connection\TcpConnection;
use Workerman\Timer;
use Workerman\Worker;

class NodeWorker
{
    private const AUTH_TIMEOUT = 10;
    private const PING_INTERVAL = 55;

    public const HEARTBEAT_CACHE_KEY = 'ws_server:heartbeat';
    private const HEARTBEAT_INTERVAL = 10;
    private const HEARTBEAT_TTL = 30;

    private Worker $worker;
    private int $authorizationFailures = 0;

    private array $handlers = [
        'pong' => [NodeEventHandlers::class, 'handlePong'],
        'node.status' => [NodeEventHandlers::class, 'handleNodeStatus'],
        'report.devices' => [NodeEventHandlers::class, 'handleDeviceReport'],
        'request.devices' => [NodeEventHandlers::class, 'handleDeviceRequest'],
    ];

    public function __construct(string $host, int $port)
    {
        $this->worker = new Worker("websocket://{$host}:{$port}");
        $this->worker->count = 1;
        $this->worker->name = 'xboard-ws-server';
    }

    public function run(): void
    {
        $this->setupLogging();
        $this->setupCallbacks();
        Worker::runAll();
    }

    private function setupLogging(): void
    {
        $logPath = storage_path('logs');
        if (!is_dir($logPath)) {
            mkdir($logPath, 0777, true);
        }
        Worker::$logFile = $logPath . '/xboard-ws-server.log';
        Worker::$pidFile = $logPath . '/xboard-ws-server.pid';
    }

    private function setupCallbacks(): void
    {
        $this->worker->onWorkerStart = [$this, 'onWorkerStart'];
        $this->worker->onConnect = [$this, 'onConnect'];
        $this->worker->onWebSocketConnect = [$this, 'onWebSocketConnect'];
        $this->worker->onMessage = [$this, 'onMessage'];
        $this->worker->onClose = [$this, 'onClose'];
    }

    public function onWorkerStart(Worker $worker): void
    {
        Log::info("[WS] Worker started, pid={$worker->id}");
        $this->subscribeRedis();
        $this->setupTimers();
    }

    private function setupTimers(): void
    {
        Cache::put(self::HEARTBEAT_CACHE_KEY, time(), self::HEARTBEAT_TTL);
        Timer::add(self::HEARTBEAT_INTERVAL, function () {
            Cache::put(self::HEARTBEAT_CACHE_KEY, time(), self::HEARTBEAT_TTL);
        });

        Timer::add(self::PING_INTERVAL, function () {
            $seen = [];

            foreach (NodeRegistry::getConnectedNodeIds() as $nodeId) {
                $conn = NodeRegistry::get($nodeId);
                if ($conn) {
                    $oid = spl_object_id($conn);
                    if (!isset($seen[$oid])) {
                        $seen[$oid] = true;
                        $conn->send(json_encode(['event' => 'ping']));
                    }
                }
            }

            foreach (NodeRegistry::getConnectedMachineIds() as $machineId) {
                $conn = NodeRegistry::getMachine($machineId);
                if ($conn) {
                    $oid = spl_object_id($conn);
                    if (!isset($seen[$oid])) {
                        $seen[$oid] = true;
                        $conn->send(json_encode(['event' => 'ping']));
                    }
                }
            }
        });

        Timer::add(self::HEARTBEAT_INTERVAL, [$this, 'recheckAuthorization']);
        Timer::add(10, [$this, 'pushPendingDevices']);
    }

    public function pushPendingDevices(): void
    {
        $key = 'device:push_pending_nodes';
        try {
            $pending = Redis::spop($key, 100);
        } catch (\Throwable $e) {
            Log::warning('[WS] Cannot read pending device pushes', ['error' => $e::class]);
            return;
        }

        foreach ($pending ?: [] as $id) {
            $nodeId = (int) $id;
            if (!NodeRegistry::get($nodeId)) {
                continue;
            }
            NodeEventHandlers::pushDeviceStateToNode($nodeId, app(DeviceStateService::class));
        }
    }

    public function onConnect(TcpConnection $conn): void
    {
        $conn->authTimer = Timer::add(self::AUTH_TIMEOUT, function () use ($conn) {
            if (empty($conn->nodeId) && empty($conn->machineNodeIds)) {
                $this->rejectHandshake($conn, '408 Request Timeout');
            }
        }, [], false);
    }

    public function onWebSocketConnect(TcpConnection $conn, $httpMessage): void
    {
        $queryString = '';
        if (is_string($httpMessage)) {
            $queryString = parse_url($httpMessage, PHP_URL_QUERY) ?? '';
        } elseif ($httpMessage instanceof \Workerman\Protocols\Http\Request) {
            $queryString = $httpMessage->queryString();
        }

        parse_str($queryString, $params);

        if (isset($conn->authTimer)) {
            Timer::del($conn->authTimer);
        }

        // Workerman does not reset Laravel's request-scoped settings between handshakes.
        app()->forgetInstance(Setting::class);

        // 判断认证模式
        if (!empty($params['machine_id'])) {
            $this->authenticateMachine($conn, $params);
        } else {
            $this->authenticateNode($conn, $params);
        }
    }

    /**
     * 旧模式：单节点认证
     */
    private function authenticateNode(TcpConnection $conn, array $params): void
    {
        $token = $params['token'] ?? '';
        $identifier = $params['node_id'] ?? null;

        $serverToken = admin_setting('server_token', '');
        if (!is_string($token) || $token === '' || $serverToken === '' || !hash_equals($serverToken, $token)) {
            $this->rejectHandshake($conn, '401 Unauthorized');
            return;
        }

        $node = is_string($identifier) && $identifier !== '' ? ServerService::getServer($identifier) : null;
        if (!$node) {
            $this->rejectHandshake($conn, '404 Not Found');
            return;
        }

        $nodeId = (int) $node->id;
        $conn->authDigest = hash('sha256', $token);
        $conn->nodeId = $nodeId;
        NodeRegistry::add($nodeId, $conn);
        Cache::put("node_ws_alive:{$nodeId}", true, 86400);

        $this->clearDevices($nodeId);

        Log::debug("[WS] Node#{$nodeId} connected", [
            'remote' => $conn->getRemoteIp(),
            'total' => NodeRegistry::count(),
        ]);

        $conn->send(json_encode([
            'event' => 'auth.success',
            'data' => ['node_id' => $nodeId],
        ]));

        NodeEventHandlers::pushFullSync($conn, $node);
    }

    /**
     * 新模式：机器认证，自动注册该机器下所有已启用节点
     */
    private function authenticateMachine(TcpConnection $conn, array $params): void
    {
        $machineId = filter_var($params['machine_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $token = $params['token'] ?? '';
        if (!$machineId || !is_string($token) || $token === '') {
            $this->rejectHandshake($conn, '401 Unauthorized');
            return;
        }

        $machine = ServerMachine::authenticated($machineId, $token);
        if (!$machine || !$machine->is_active) {
            $this->rejectHandshake($conn, '401 Unauthorized');
            return;
        }

        $nodes = ServerService::getMachineNodes($machine);

        $machine->forceFill(['last_seen_at' => now()->timestamp])->saveQuietly();
        // Transfer all shared nodes before closing the previous machine socket.
        $conn->authDigest = hash('sha256', $token);
        $conn->machineId = $machineId;
        $nodeIds = $nodes->pluck('id')->all();
        $conn->machineNodeIds = $nodeIds;
        foreach ($nodes as $node) {
            NodeRegistry::add($node->id, $conn);
        }
        NodeRegistry::addMachine($machineId, $conn);

        foreach ($nodes as $node) {
            Cache::put("node_ws_alive:{$node->id}", true, 86400);
            $this->clearDevices($node->id);
        }

        Log::debug("[WS] Machine#{$machineId} connected, nodes: " . implode(',', $nodeIds), [
            'remote' => $conn->getRemoteIp(),
            'total' => NodeRegistry::count(),
            'machines' => NodeRegistry::machineCount(),
        ]);

        $conn->send(json_encode([
            'event' => 'auth.success',
            'data' => [
                'machine_id' => $machineId,
                'node_ids' => $nodeIds,
            ],
        ]));

        // 为每个节点推送完整同步
        foreach ($nodes as $node) {
            NodeEventHandlers::pushFullSync($conn, $node);
        }
    }

    private function matchesToken(TcpConnection $conn, ?string $token): bool
    {
        return $token !== null && $token !== ''
            && hash_equals($conn->authDigest ?? '', hash('sha256', $token));
    }

    private function revoke(TcpConnection $conn): void
    {
        // Detach immediately, even when Workerman still has buffered writes.
        $this->onClose($conn);
        $conn->destroy();
    }

    public function recheckAuthorization(): void
    {
        $machines = NodeRegistry::getConnectedMachineIds();
        $single = [];
        foreach (NodeRegistry::getConnectedNodeIds() as $id) {
            $conn = NodeRegistry::get($id);
            if ($conn && empty($conn->machineId)) {
                $single[$id] = $conn;
            }
        }
        if (!$machines && !$single) {
            return;
        }

        // Batch once per heartbeat. This also covers missed Redis invalidations.
        try {
            $tokens = ServerMachine::whereIn('id', $machines)->where('is_active', true)->pluck('token', 'id');
            $members = Server::whereIn('machine_id', $machines)->where('enabled', true)
                ->get(['id', 'machine_id'])->groupBy('machine_id');
            $global = $single ? \App\Models\Setting::where('name', 'server_token')->first()?->value : null;
            $existing = Server::whereIn('id', array_keys($single))->pluck('id')->flip();
            $this->authorizationFailures = 0;
        } catch (\Throwable $e) {
            Log::warning('[WS] Authorization refresh failed', ['error' => $e::class]);
            if (++$this->authorizationFailures < 3) {
                return;
            }
            $tokens = $members = $existing = collect();
            $global = null;
        }

        foreach ($machines as $id) {
            $conn = NodeRegistry::getMachine($id);
            if (!$conn) {
                continue;
            }
            $ids = $members->get($id, collect())->pluck('id')->all();
            if (!$this->matchesToken($conn, $tokens->get($id))
                || array_diff($conn->machineNodeIds, $ids) || array_diff($ids, $conn->machineNodeIds)) {
                $this->revoke($conn);
            }
        }
        foreach ($single as $id => $conn) {
            if (!$existing->has($id) || !$this->matchesToken($conn, $global)) {
                $this->revoke($conn);
            }
        }
    }

    private function rejectHandshake(TcpConnection $conn, string $status): void
    {
        // A WebSocket frame cannot be sent before Workerman switches protocols.
        $conn->close("HTTP/1.1 {$status}\r\nConnection: close\r\nContent-Length: 0\r\n\r\n", true);
    }

    public function onMessage(TcpConnection $conn, $data): void
    {
        $msg = json_decode($data, true);
        if (!is_array($msg)) {
            return;
        }

        $event = $msg['event'] ?? '';
        if (!is_string($event) || !is_array($msg['data'] ?? [])) {
            return;
        }

        // 机器连接：从消息中读取 node_id 来分派到具体节点
        if (!empty($conn->machineId)) {
            if (NodeRegistry::getMachine($conn->machineId) !== $conn) {
                return;
            }
            if ($event === 'pong') {
                foreach ($conn->machineNodeIds as $nid) {
                    if (NodeRegistry::get($nid) === $conn) {
                        Cache::put("node_ws_alive:{$nid}", true, 86400);
                    }
                }
                return;
            }

            $nodeId = (int) ($msg['data']['node_id'] ?? 0);
        } else {
            $nodeId = $conn->nodeId ?? 0;
        }

        if ($nodeId <= 0 || NodeRegistry::get($nodeId) !== $conn || !isset($this->handlers[$event])) {
            return;
        }
        try {
            ($this->handlers[$event])($conn, $nodeId, $msg['data'] ?? []);
        } catch (\Throwable $e) {
            // A failed report must not terminate the shared WS worker.
            Log::warning("[WS] {$event} failed for node#{$nodeId}", ['error' => $e::class]);
        }
    }

    private function clearDevices(int $nodeId, bool $reconcile = false): ?int
    {
        try {
            $service = app(DeviceStateService::class);
            $affected = $service->clearAllNodeDevices($nodeId);
            if ($reconcile) {
                // A REST report can commit between the first Redis read and SQL write.
                // Preserve the original post-disconnect reconciliation for that race.
                foreach ($affected as $userId) {
                    $service->notifyUpdate($userId);
                }
            }
            return count($affected);
        } catch (\Throwable $e) {
            Log::warning("[WS] Device cleanup failed for node#{$nodeId}", ['error' => $e::class]);
            return null;
        }
    }

    private function releaseNode(int $nodeId, TcpConnection $conn): ?int
    {
        if (NodeRegistry::get($nodeId) !== $conn) {
            return 0;
        }
        NodeRegistry::remove($nodeId, $conn);
        try {
            Cache::forget("node_ws_alive:{$nodeId}");
        } catch (\Throwable $e) {
            Log::warning("[WS] Cannot clear online flag for node#{$nodeId}", ['error' => $e::class]);
        }
        return $this->clearDevices($nodeId, reconcile: true);
    }

    public function onClose(TcpConnection $conn): void
    {
        // 机器模式：清理所有关联节点
        if (!empty($conn->machineId)) {
            $machineId = $conn->machineId;
            NodeRegistry::removeMachine((int) $machineId, $conn);
            foreach ($conn->machineNodeIds as $nodeId) {
                $this->releaseNode($nodeId, $conn);
            }

            Log::debug("[WS] Machine#{$machineId} disconnected", [
                'nodes' => $conn->machineNodeIds,
                'total' => NodeRegistry::count(),
                'machines' => NodeRegistry::machineCount(),
            ]);
            return;
        }

        // 旧模式：单节点
        if (!empty($conn->nodeId)) {
            $nodeId = $conn->nodeId;
            $affected = $this->releaseNode($nodeId, $conn);

            Log::debug("[WS] Node#{$nodeId} disconnected", [
                'total' => NodeRegistry::count(),
                'affected_users' => $affected,
            ]);
        }
    }

    private function subscribeRedis(): void
    {
        $host = config('database.redis.default.host', '127.0.0.1');
        $port = config('database.redis.default.port', 6379);

        if (str_starts_with($host, '/')) {
            $redisUri = "unix://{$host}";
        } else {
            $redisUri = "redis://{$host}:{$port}";
        }

        $redis = new \Workerman\Redis\Client($redisUri);

        $password = config('database.redis.default.password');
        if ($password) {
            $redis->auth($password);
        }

        $prefix = config('database.redis.options.prefix', '');
        $channel = $prefix . 'node:push';

        $redis->subscribe([$channel], function ($chan, $message) {
            $payload = json_decode($message, true);
            if (!is_array($payload)) {
                return;
            }

            $event = $payload['event'] ?? '';
            $data = $payload['data'] ?? [];

            if ($event === 'internal.recheck.auth') {
                $this->recheckAuthorization();
                return;
            }

            // Machine-level events (e.g., sync.nodes)
            $machineId = $payload['machine_id'] ?? null;
            if ($machineId && $event) {
                // Update server-side registry when node membership changes
                if ($event === 'sync.nodes') {
                    // Redis notifications can arrive late. Never grant access from a stale node list.
                    $machine = NodeRegistry::getMachine((int) $machineId);
                    if (!$machine) {
                        return;
                    }
                    try {
                        $owner = ServerMachine::find($machineId);
                        if (!$owner?->is_active || !$this->matchesToken($machine, $owner->token)) {
                            $this->revoke($machine);
                            return;
                        }
                        $data['nodes'] = ServerService::getMachineNodes($owner)
                            ->map(fn ($node) => $node->only(['id', 'type', 'name']))->values()->all();
                    } catch (\Throwable $e) {
                        Log::warning('[WS] Cannot verify machine membership', ['error' => $e::class]);
                        $this->revoke($machine);
                        return;
                    }
                    $nodeIds = array_map('intval', array_column($data['nodes'], 'id'));
                    foreach (array_diff($machine->machineNodeIds, $nodeIds) as $removedId) {
                        $this->releaseNode($removedId, $machine);
                    }
                    NodeRegistry::refreshMachineNodes((int) $machineId, $nodeIds);
                }

                $sent = NodeRegistry::sendMachine((int) $machineId, $event, $data);
                if ($sent) {
                    Log::debug("[WS] Pushed {$event} to machine#{$machineId}");
                }
                return;
            }

            // Per-node events
            $nodeId = $payload['node_id'] ?? null;
            if (!$nodeId || !$event) {
                return;
            }

            $sent = NodeRegistry::send((int) $nodeId, $event, $data);
            if ($sent) {
                Log::debug("[WS] Pushed {$event} to node#{$nodeId}");
            }
        });

        Log::info("[WS] Subscribed to Redis channel: {$channel}");
    }
}
