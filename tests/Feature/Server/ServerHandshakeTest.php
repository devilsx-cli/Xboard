<?php

namespace Tests\Feature\Server;

use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\User;
use App\Support\Setting;
use App\Utils\Helper;
use App\WebSocket\NodeWorker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Request as UpgradeRequest;

class ServerHandshakeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('app.key', 'base64:' . base64_encode(str_repeat('a', 32)));
        admin_setting([
            'server_token' => 'server-token',
            'server_ws_enable' => 0,
        ]);
    }

    public function test_v2_handshake_accepts_token_only_without_node(): void
    {
        $response = $this->postJson('/api/v2/server/handshake', [
            'token' => 'server-token',
        ]);

        $response->assertOk()->assertJsonStructure(['websocket' => ['enabled']]);
    }

    public function test_v2_handshake_rejects_invalid_token(): void
    {
        $response = $this->postJson('/api/v2/server/handshake', [
            'token' => 'wrong-token',
        ]);

        $response->assertStatus(422);
    }

    public function test_clashmeta_and_verge_subscriptions_match_numeric_and_string_node_groups(): void
    {
        $user = User::create([
            'email' => 'subscription-group@example.test',
            'password' => bcrypt('fixture'),
            'uuid' => 'a4ea610a-6cf7-4170-bb90-5912cce09df5',
            'token' => str_repeat('c', 32),
            'group_id' => 1,
            'transfer_enable' => 10000,
            'expired_at' => time() + 3600,
        ]);
        foreach ([
            'Numeric Group' => [1, Server::TYPE_VLESS, ['network' => 'tcp', 'tls' => 0]],
            'Legacy String Group' => ['1', Server::TYPE_VLESS, ['network' => 'tcp', 'tls' => 0]],
            'AnyTLS Group' => [1, Server::TYPE_ANYTLS, ['tls' => ['server_name' => 'example.test']]],
            'Other Group' => [2, Server::TYPE_VLESS, ['network' => 'tcp', 'tls' => 0]],
        ] as $name => [$groupId, $type, $settings]) {
            Server::create([
                'name' => $name,
                'type' => $type,
                'host' => 'example.test',
                'port' => 443,
                'server_port' => 443,
                'rate' => 1,
                'group_ids' => [$groupId],
                'show' => true,
                'enabled' => true,
                'protocol_settings' => $settings,
            ]);
        }

        $url = '/api/v1/client/subscribe?token=' . $user->token;
        foreach ([
            [$url . '&flag=clashmeta', 'mihomo/1.19.34'],
            [$url, 'clash-verge/v2.5.2'],
            ['/s/' . $user->token, 'clash-verge/v2.5.2'],
            ['/s/' . $user->token, 'mihomo/1.19.34'],
        ] as [$path, $userAgent]) {
            $response = $this->get($path, ['User-Agent' => $userAgent])->assertOk();

            $proxies = array_column(Yaml::parse($response->getContent())['proxies'], 'type', 'name');
            $this->assertSame('vless', $proxies['Numeric Group'] ?? null);
            $this->assertSame('vless', $proxies['Legacy String Group'] ?? null);
            $this->assertSame('anytls', $proxies['AnyTLS Group'] ?? null);
            $this->assertArrayNotHasKey('Other Group', $proxies);
        }
    }

    public function test_v2_report_works_without_node_type(): void
    {
        Bus::fake();

        $server = $this->makeServer();

        $response = $this->postJson('/api/v2/server/report', [
            'token' => 'server-token',
            'node_id' => $server->id,
        ]);

        $response->assertOk()->assertJson(['data' => true]);
    }

    public function test_v2_report_ignores_node_type_field(): void
    {
        Bus::fake();

        $server = $this->makeServer();

        // legacy node clients may still send node_type; V2 must accept it as no-op.
        $response = $this->postJson('/api/v2/server/report', [
            'token' => 'server-token',
            'node_id' => $server->id,
            'node_type' => 'this-would-be-rejected-by-v1',
        ]);

        $response->assertOk()->assertJson(['data' => true]);
    }

    public function test_v2_report_rejects_unknown_node(): void
    {
        $response = $this->postJson('/api/v2/server/report', [
            'token' => 'server-token',
            'node_id' => 999999,
        ]);

        $response->assertStatus(400);
        $response->assertJson(['message' => 'Server does not exist']);
    }

    public function test_v2_machine_handshake_with_machine_id_and_no_node(): void
    {
        $machine = ServerMachine::create([
            'name' => 'test-machine',
            'token' => 'machine-token',
            'is_active' => true,
        ]);

        $response = $this->postJson('/api/v2/server/handshake', [
            'machine_id' => $machine->id,
            'token' => 'machine-token',
        ]);

        $response->assertOk();
    }

    public function test_v2_machine_report_requires_node_id(): void
    {
        $machine = ServerMachine::create([
            'name' => 'test-machine',
            'token' => 'machine-token',
            'is_active' => true,
        ]);

        $response = $this->postJson('/api/v2/server/report', [
            'machine_id' => $machine->id,
            'token' => 'machine-token',
        ]);

        $response->assertStatus(422);
    }

    public function test_worker_reloads_the_server_token_before_each_upgrade(): void
    {
        $worker = new NodeWorker('127.0.0.1', 8076);
        $oldToken = 'server-token';
        $this->assertSame($oldToken, admin_setting('server_token'));
        (new Setting())->set('server_token', 'rotated-token');

        foreach ([$oldToken => '401 Unauthorized', 'rotated-token' => '404 Not Found'] as $token => $status) {
            $connection = $this->createMock(TcpConnection::class);
            $connection->expects($this->once())->method('close')->with(
                "HTTP/1.1 {$status}\r\nConnection: close\r\nContent-Length: 0\r\n\r\n",
                true,
            );

            $worker->onWebSocketConnect($connection, new UpgradeRequest(
                "GET /ws?node_id=999999&token={$token} HTTP/1.1\r\nHost: localhost\r\n\r\n"
            ));
        }
    }

    public function test_v2_report_retry_updates_counters_and_statistics_only_once(): void
    {
        config()->set('queue.default', 'sync');
        $server = $this->makeServer();
        $server->update(['rate' => 1.5]);
        $user = User::create([
            'email' => 'traffic@example.test',
            'password' => 'unused',
            'uuid' => Helper::guid(true),
            'token' => Helper::guid(),
        ]);
        $payload = [
            'token' => 'server-token',
            'node_id' => $server->id,
            'report_id' => 'cc6d80da-597b-47cc-b2e5-d512bd602afa',
            'traffic' => [$user->id => [100, 200]],
        ];

        $this->postJson('/api/v2/server/report', $payload)->assertOk();
        $this->postJson('/api/v2/server/report', $payload)->assertOk();
        $this->assertDatabaseCount('v2_traffic_report', 1);
        $this->assertDatabaseHas('v2_user', ['id' => $user->id, 'u' => 150, 'd' => 300]);
        $this->assertDatabaseHas('v2_stat_user', ['user_id' => $user->id, 'u' => 150, 'd' => 300]);
        $this->assertDatabaseHas('v2_server', ['id' => $server->id, 'u' => 100, 'd' => 200]);
        $this->assertDatabaseHas('v2_stat_server', ['server_id' => $server->id, 'u' => 100, 'd' => 200]);

        $payload['report_id'] = '82b7f50b-3a6a-40c9-84d5-7f2e12f44cb7';
        $this->postJson('/api/v2/server/report', $payload)->assertOk();
        $this->assertDatabaseCount('v2_traffic_report', 2);
        $this->assertDatabaseHas('v2_user', ['id' => $user->id, 'u' => 300, 'd' => 600]);
    }

    public function test_pruning_removes_only_old_confirmed_batches(): void
    {
        $server = $this->makeServer();
        $confirmed = 'cc6d80da-597b-47cc-b2e5-d512bd602afa';
        $pending = '82b7f50b-3a6a-40c9-84d5-7f2e12f44cb7';
        $table = \Illuminate\Support\Facades\DB::table('v2_traffic_report');
        $table->insert([
            ['node_id' => $server->id, 'report_id' => $confirmed, 'confirmed_at' => null],
            ['node_id' => $server->id, 'report_id' => $pending, 'confirmed_at' => null],
        ]);

        $this->postJson('/api/v2/server/report', [
            'token' => 'server-token', 'node_id' => $server->id, 'confirmed_report_id' => strtoupper($confirmed),
        ])->assertOk();
        $this->assertNotNull(\Illuminate\Support\Facades\DB::table('v2_traffic_report')->where('report_id', $confirmed)->value('confirmed_at'));
        $this->artisan('traffic:prune-reports')->assertExitCode(0);
        $this->assertDatabaseCount('v2_traffic_report', 2);

        $this->travel(31)->days();
        $this->artisan('traffic:prune-reports')->assertExitCode(0);
        $this->assertDatabaseMissing('v2_traffic_report', ['report_id' => $confirmed]);
        $this->assertDatabaseHas('v2_traffic_report', ['report_id' => $pending, 'confirmed_at' => null]);
    }

    private function makeServer(): Server
    {
        return Server::create([
            'name' => 'test-node',
            'type' => Server::TYPE_VMESS,
            'host' => '127.0.0.1',
            'port' => 443,
            'server_port' => 443,
            'rate' => '1',
            'group_id' => [1],
            'enabled' => true,
        ]);
    }
}
