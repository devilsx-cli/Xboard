<?php

namespace Tests\Feature;

use App\Jobs\NodeUserSyncJob;
use App\Jobs\SyncBannedUsersJob;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\User;
use App\Services\Auth\MailLinkService;
use App\Services\AuthService;
use App\Services\NodeRegistry;
use App\WebSocket\NodeWorker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Request as UpgradeRequest;

class PanelIntegrityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        admin_setting(['server_token' => 'fixture']);
        Queue::fake([NodeUserSyncJob::class, SyncBannedUsersJob::class]);
    }

    private function person(bool $admin = false): User
    {
        return User::forceCreate([
            'email' => Str::random(9) . '@example.test', 'password' => bcrypt('old-password'),
            'uuid' => (string) Str::uuid(), 'token' => Str::random(32), 'group_id' => 1,
            'transfer_enable' => 9000, 'expired_at' => time() + 3600, 'is_admin' => $admin,
        ]);
    }

    private function node(?int $machine = null): Server
    {
        return Server::forceCreate([
            'name' => 'local', 'type' => Server::TYPE_VMESS, 'host' => '127.0.0.1',
            'port' => 443, 'server_port' => 443, 'rate' => 1, 'group_ids' => [1],
            'enabled' => true, 'machine_id' => $machine,
        ]);
    }

    private function admin(string $path): string
    {
        $entry = admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key'))));
        return '/api/v2/' . $entry . $path;
    }

    private function headers(string $token): array
    {
        Auth::forgetGuards();
        return ['Authorization' => $token];
    }

    private function quick(string $token, string $version = 'v1'): string
    {
        $url = $this->postJson("/api/$version/passport/auth/getQuickLoginUrl", [],
            $this->headers($token))->assertOk()->json('data');
        parse_str(explode('?', parse_url($url, PHP_URL_FRAGMENT), 2)[1], $query);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $query['verify']);
        return "/api/$version/passport/auth/token2Login?verify=" . $query['verify'];
    }

    public function test_both_api_versions_reject_expired_tokens_but_keep_valid_one_time_login(): void
    {
        $user = $this->person(true);
        $expired = $user->createToken('expired', ['*'], now()->subDay());
        $token = 'Bearer ' . explode('|', $expired->plainTextToken)[1];
        $valid = (new AuthService($user))->generateAuthData()['auth_data'];
        foreach (['v1', 'v2'] as $version) {
            $path = "/api/$version/passport/auth/getQuickLoginUrl";
            $this->postJson($path, [], $this->headers($token))->assertUnauthorized();
            $this->postJson($path, ['auth_data' => $token])->assertUnauthorized();
            $url = $this->quick($valid, $version);
            $new = $this->getJson($url)->assertOk()->json('data.auth_data');
            $this->getJson('/api/v1/user/info', $this->headers($new))->assertOk()->assertJsonPath('data.email', $user->email);
            $this->getJson($url)->assertStatus(400);
        }
        config(['sanctum.expiration' => 1]);
        $this->travel(2)->minutes();
        $this->postJson('/api/v1/passport/auth/getQuickLoginUrl', [], $this->headers($valid))->assertUnauthorized();
    }

    public function test_session_revocation_and_expiry_invalidate_outstanding_quick_links(): void
    {
        $user = $this->person();
        $auth = new AuthService($user);
        $url = $this->quick($auth->generateAuthData()['auth_data']);
        $auth->removeAllSessions();
        $this->getJson($url)->assertStatus(400);
        $session = $user->createToken('short', ['*'], now()->addSeconds(5));
        $url = $this->quick($session->plainTextToken);
        $this->travel(10)->seconds();
        $this->getJson($url)->assertStatus(400);
    }

    public function test_admin_password_reset_revokes_existing_sessions_and_mail_links(): void
    {
        $user = $this->person();
        $old = (new AuthService($user))->generateAuthData()['auth_data'];
        $code = MailLinkService::issueLink($user, 300);
        $admin = (new AuthService($this->person(true)))->generateAuthData()['auth_data'];
        $this->postJson($this->admin('/user/update'), ['id' => $user->id, 'password' => 'changed-fixture'],
            $this->headers($admin))->assertOk();
        $this->assertTrue(password_verify('changed-fixture', $user->fresh()->password));
        $this->assertSame(0, $user->tokens()->count());
        $this->assertContains($this->getJson('/api/v1/user/info', $this->headers($old))->status(), [401, 403]);
        $this->getJson('/api/v1/passport/auth/token2Login?verify=' . $code)->assertStatus(400);
    }

    public function test_group_snapshot_survives_second_save_and_rollback_dispatches_nothing(): void
    {
        $user = $this->person();
        Queue::fake([NodeUserSyncJob::class]);
        DB::beginTransaction();
        $user->update(['group_id' => 9]);
        DB::rollBack();
        Queue::assertNotPushed(NodeUserSyncJob::class);
        $user->refresh();
        DB::transaction(function () use ($user) {
            $user->update(['group_id' => 2]);
            $user->update(['remarks' => 'second save']);
            Queue::assertNotPushed(NodeUserSyncJob::class);
        });
        Queue::assertPushed(NodeUserSyncJob::class, fn ($job) =>
            (new \ReflectionProperty($job, 'oldGroupId'))->getValue($job) === 1);
    }

    public function test_batch_ban_queues_removals_and_revokes_only_selected_sessions(): void
    {
        $user = $this->person();
        (new AuthService($user))->generateAuthData();
        $owner = $this->person(true);
        $admin = (new AuthService($owner))->generateAuthData()['auth_data'];
        $this->postJson($this->admin('/user/ban'), ['scope' => 'selected', 'user_ids' => [$user->id]],
            $this->headers($admin))->assertOk();
        $this->assertTrue((bool) $user->fresh()->banned);
        $this->assertSame(0, $user->tokens()->count());
        $this->assertSame(1, $owner->tokens()->count());
        Queue::assertPushed(SyncBannedUsersJob::class, 1);
    }

    public function test_reject_entire_bad_report_then_accept_corrected_retry_once(): void
    {
        $a = $this->person();
        $b = $this->person();
        $node = $this->node();
        $base = ['token' => 'fixture', 'node_id' => $node->id, 'report_id' => (string) Str::uuid()];
        $send = fn ($row) => $this->postJson('/api/v2/server/report', $base + [
            'traffic' => [$a->id => [100, 200], $b->id => $row],
        ]);
        foreach ([[-50, 1], ['invalid', 1], [1.25, 1], ['1e4', 1], [true, 1], [(string) PHP_INT_MAX . '0', 1], [1]] as $row) {
            $send($row)->assertStatus(422);
        }
        $this->assertDatabaseCount('v2_traffic_report', 0);
        $this->assertSame(0, (int) $a->fresh()->u);
        $send(['050', '100'])->assertOk();
        $send(['050', '100'])->assertOk();
        $this->assertSame(100, (int) $a->fresh()->u);
        $this->assertSame(100, (int) $b->fresh()->d);
        $this->assertDatabaseCount('v2_traffic_report', 1);
    }

    public function test_legacy_tidalab_reports_use_same_validation_and_preserve_response(): void
    {
        foreach (['Trojan', 'Shadowsocks'] as $protocol) {
            $node = $this->node();
            $node->update(['type' => strtolower($protocol)]);
            $user = $this->person();
            $url = "/api/v1/server/{$protocol}Tidalab/submit?token=fixture&node_id={$node->id}";
            $row = ['user_id' => (string) $user->id, 'u' => '100', 'd' => 50];
            $this->postJson($url, [['u' => -1] + $row])->assertStatus(422);
            $this->postJson($url, [$row, $row])->assertStatus(422);
            $this->postJson($url, [$row])->assertOk()->assertExactJson(['ret' => 1, 'msg' => 'ok']);
            $this->assertSame(100, (int) $user->fresh()->u);
        }
    }

    public function test_self_password_change_keeps_only_current_session_and_invalidates_prior_links(): void
    {
        $user = $this->person();
        $auth = new AuthService($user);
        $other = $auth->generateAuthData()['auth_data'];
        $active = $auth->generateAuthData()['auth_data'];
        $url = $this->quick($active);
        $this->postJson('/api/v1/user/changePassword', [
            'old_password' => 'old-password', 'new_password' => 'changed-fixture',
        ], $this->headers($active))->assertOk();
        $this->getJson('/api/v1/user/info', $this->headers($active))->assertOk();
        $this->assertContains($this->getJson('/api/v1/user/info', $this->headers($other))->status(), [401, 403]);
        $this->getJson($url)->assertStatus(400);
        $this->artisan('reset:password', ['email' => $user->email, 'password' => 'cli-password'])->assertExitCode(0);
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_machine_token_case_and_missing_report_node_are_rejected(): void
    {
        $machine = ServerMachine::create(['name' => 'case', 'token' => 'MixedCase', 'is_active' => true]);
        $payload = ['machine_id' => $machine->id, 'token' => 'mixedcase'];
        $this->postJson('/api/v2/server/handshake', $payload)->assertStatus(401);
        $this->postJson('/api/v2/server/machine/nodes', $payload)->assertForbidden();
        $payload['token'] = 'MixedCase';
        $this->postJson('/api/v2/server/handshake', $payload)->assertOk();
        $this->postJson('/api/v2/server/report', $payload + ['node_id' => 0])->assertStatus(422);
    }

    public function test_shared_nodes_keep_access_during_group_change_and_batch_ban_rechecks_current_state(): void
    {
        $user = $this->person();
        $old = $this->node();
        $shared = $this->node();
        $shared->update(['group_ids' => ['1', '2']]);
        foreach ([$old, $shared] as $node) {
            Cache::put("node_ws_alive:{$node->id}", true, 60);
        }
        $user->update(['group_id' => 2]);
        $redis = \Illuminate\Support\Facades\Redis::getFacadeRoot();
        $events = [];
        try {
            \Illuminate\Support\Facades\Redis::shouldReceive('publish')->andReturnUsing(
                function ($channel, $message) use (&$events) {
                    $data = json_decode($message, true);
                    $events[] = [$data['node_id'], $data['data']['action']];
                    return 1;
                }
            );
            (new NodeUserSyncJob($user->id, 'updated', 1))->handle();
            $this->assertSame([[$old->id, 'remove'], [$shared->id, 'add']], $events);
            $events = [];
            $job = new SyncBannedUsersJob([$user->id]);
            $user->update(['banned' => 1]);
            $job->handle();
            $user->update(['banned' => 0]);
            $job->handle();
            $this->assertSame([[$shared->id, 'remove']], $events);

            // Group-only legacy users must have identical access in REST full sync and WS deltas.
            foreach ([
                ['expired_at' => null, 'u' => 0, 'banned' => 0],
                ['expired_at' => time() - 10],
                ['expired_at' => null, 'u' => 9000],
                ['u' => 0, 'banned' => 1],
            ] as $change) {
                $user->update($change);
                $allowed = \App\Services\ServerService::getAvailableUsers($shared)->pluck('id')->contains($user->id);
                $events = [];
                (new NodeUserSyncJob($user->id, 'updated'))->handle();
                $this->assertSame([[$shared->id, $allowed ? 'add' : 'remove']], $events);
            }
        } finally {
            \Illuminate\Support\Facades\Redis::swap($redis);
        }
    }

    public function test_machine_rotation_disable_and_reassignment_detach_old_socket(): void
    {
        $worker = new NodeWorker('127.0.0.1', 8076);
        foreach (['rotate', 'disable', 'move'] as $action) {
            $machine = ServerMachine::create(['name' => $action, 'token' => Str::random(32), 'is_active' => true]);
            $node = $this->node($machine->id);
            $old = $this->createMock(TcpConnection::class);
            $old->expects($this->once())->method('destroy');
            $worker->onWebSocketConnect($old, new UpgradeRequest(
                "GET /ws?machine_id={$machine->id}&token={$machine->token} HTTP/1.1\r\nHost: localhost\r\n\r\n"
            ));
            try {
                $worker->recheckAuthorization();
                $this->assertSame($old, NodeRegistry::get($node->id));
                match ($action) {
                    'rotate' => $machine->update(['token' => Str::random(32)]),
                    'disable' => $machine->update(['is_active' => false]),
                    'move' => $node->update(['machine_id' => null]),
                };
                $worker->recheckAuthorization();
                $this->assertNull(NodeRegistry::getMachine($machine->id));
                $this->assertFalse(NodeRegistry::send($node->id, 'sync.user.delta', ['users' => []]));
                $worker->onMessage($old, '{"event":"pong"}');
                $this->assertFalse(Cache::has("node_ws_alive:{$node->id}"));
            } finally {
                $worker->onClose($old);
            }
        }
    }

    public function test_standalone_socket_uses_canonical_id_and_expires_on_global_rotation(): void
    {
        $node = $this->node();
        $node->forceFill(['code' => 'fixture-node'])->save();
        $worker = new NodeWorker('127.0.0.1', 8076);
        $conn = $this->createMock(TcpConnection::class);
        $conn->expects($this->once())->method('destroy');
        $worker->onWebSocketConnect($conn, new UpgradeRequest(
            "GET /ws?node_id=fixture-node&token=fixture HTTP/1.1\r\nHost: localhost\r\n\r\n"
        ));
        try {
            $worker->recheckAuthorization();
            $this->assertSame($conn, NodeRegistry::get($node->id));
            admin_setting(['server_token' => 'rotated']);
            $worker->recheckAuthorization();
            $this->assertNull(NodeRegistry::get($node->id));
        } finally {
            $worker->onClose($conn);
        }
    }
}
