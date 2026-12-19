<?php

namespace Tests\Feature;

use App\Jobs\StatUserJob;
use App\Models\Plan;
use App\Models\Server;
use App\Models\User;
use App\Services\ServerService;
use App\Utils\Helper;
use App\WebSocket\NodeEventHandlers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;
use Workerman\Connection\TcpConnection;

class AdminMonitoringTest extends TestCase
{
    use RefreshDatabase;

    private function account(string $name, array $attributes = []): User
    {
        return User::create($attributes + [
            'email' => "$name@example.test", 'password' => 'fixture',
            'uuid' => Helper::guid(true), 'token' => Helper::guid(),
        ]);
    }

    private function url(string $path): string
    {
        return '/api/v2/' . admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key')))) . $path;
    }

    public function test_today_traffic_rank_groups_rates_without_mixing_accounts_or_days(): void
    {
        Sanctum::actingAs($this->account('admin', ['is_admin' => true]));
        $first = $this->account('first');
        $second = $this->account('second');
        $today = strtotime('today');
        (new StatUserJob(['rate' => 1], [$second->id => [500, 700]], 'vless', 'd', $today - 1))->handle();
        (new StatUserJob(['rate' => 1], [$first->id => [3, 7], $second->id => [12, 8]], 'vless', 'd', $today))->handle();
        (new StatUserJob(['rate' => 2], [$first->id => [5, 5]], 'anytls', 'd', $today))->handle();
        (new StatUserJob(['rate' => 1], [$first->id => [1, 2]], 'vless', 'd', $today))->handle();

        $url = $this->url('/stat/getTrafficRank') . '?' . http_build_query([
            'type' => 'user', 'start_time' => $today, 'end_time' => $today + 86400,
        ]);
        $response = $this->getJson($url)->assertOk()->assertJsonCount(2, 'data');
        $this->assertSame($first->email, $response->json('data.0.name'));
        $this->assertSame(33, (int) $response->json('data.0.value'));
        $this->assertSame($second->email, $response->json('data.1.name'));
        $this->assertSame(20, (int) $response->json('data.1.value'));
        $this->assertSame(1200, (int) $response->json('data.1.previousValue'));
    }

    public function test_plan_count_uses_actual_quota_only_for_non_expiring_users(): void
    {
        Sanctum::actingAs($this->account('admin', ['is_admin' => true]));
        $plan = Plan::create(['name' => 'Mixed', 'transfer_enable' => 1, 'prices' => [Plan::PERIOD_ONETIME => 10]]);
        $future = time() + 3600;
        $cases = [
            [9899, null, 10000, 1], [9900, null, 10000, 0], [10000, null, 10000, 0],
            [10200, null, 10000, 0], [0, null, 0, 0], [10000, $future, 10000, 1],
            [1, time() - 10, 10000, 0], [9900, null, 20000, 1],
        ];
        $count = 0;
        foreach ($cases as $i => [$used, $expiry, $quota, $valid]) {
            $this->account("buyer$i", ['plan_id' => $plan->id, 'expired_at' => $expiry,
                'transfer_enable' => $quota, 'u' => intdiv($used, 2), 'd' => $used - intdiv($used, 2)]);
            $count += $valid;
            $this->getJson($this->url('/plan/fetch'))->assertOk()
                ->assertJsonPath('data.0.users_count', $i + 1)
                ->assertJsonPath('data.0.active_users_count', $count);
        }
        User::where('email', 'buyer1@example.test')->update(['u' => 0, 'd' => 0]);
        $this->getJson($this->url('/plan/fetch'))->assertJsonPath('data.0.active_users_count', $count + 1);
    }

    public function test_dashboard_matches_all_plan_counts_as_usage_and_expiry_change(): void
    {
        $this->freezeTime();
        Sanctum::actingAs($this->account('admin', ['is_admin' => true]));
        $once = Plan::create(['name' => 'Once', 'transfer_enable' => 1, 'prices' => [Plan::PERIOD_ONETIME => 10]]);
        $monthly = Plan::create(['name' => 'Retired', 'sell' => false, 'transfer_enable' => 1,
            'prices' => [Plan::PERIOD_MONTHLY => 10]]);
        $quota = ['expired_at' => null, 'transfer_enable' => 10000, 'u' => 4900, 'd' => 5000];
        $buyer = $this->account('once', ['plan_id' => $once->id] + $quota);
        $this->account('below', ['plan_id' => $once->id, 'd' => 4999] + $quota);
        $this->account('monthly', ['plan_id' => $monthly->id, 'expired_at' => now()->timestamp + 60] + $quota);
        $this->account('expired', ['plan_id' => $monthly->id, 'expired_at' => now()->timestamp] + $quota);
        $this->account('unassigned', ['plan_id' => null, 'u' => 0] + $quota);
        $this->account('missing', ['plan_id' => $monthly->id + 1000, 'u' => 0] + $quota);

        $check = function (int $expected) {
            $plans = $this->getJson($this->url('/plan/fetch'))->assertOk()->json('data');
            $this->assertSame($expected, array_sum(array_column($plans, 'active_users_count')));
            $this->getJson($this->url('/stat/getStats'))->assertOk()
                ->assertJsonPath('data.activeUsers', $expected)
                ->assertJsonPath('data.totalUsers', 7);
        };
        $check(2);
        $buyer->update(['u' => 0, 'd' => 0]);
        $check(3);
        $this->travel(60)->seconds();
        $check(2);
    }

    public function test_monitor_is_private_paged_and_expires_without_changing_client_data(): void
    {
        $url = $this->url('/user/dynamicLimits');
        $buyer = $this->account('buyer');
        Sanctum::actingAs($buyer);
        $this->getJson($url)->assertForbidden();
        Sanctum::actingAs($this->account('admin', ['is_admin' => true]));
        $nodes = [];
        foreach (['香港 · A', '日本 · B'] as $name) {
            $nodes[] = Server::create(['name' => $name, 'enabled' => true, 'type' => 'vless',
                'host' => 'fixture.test', 'port' => 443, 'server_port' => 443, 'rate' => 1,
                'group_ids' => [], 'protocol_settings' => [], 'dynamic_limit' => ['enabled' => true]]);
        }
        [$a, $b] = $nodes;
        // A standalone node can report normally with the nullable enable flag unset.
        Server::whereKey($a->id)->update(['enabled' => null]);
        $hit = ['speed_mbps' => 30, 'trigger_mbps' => 125.5, 'remaining_seconds' => 60];
        $hits = [$buyer->id => $hit, 9999999 => $hit];
        for ($i = 0; $i < 20; $i++) {
            $hits[$this->account("other$i")->id] = $hit;
        }
        $report = static fn ($node, $data) => ServerService::updateMetrics($node,
            ['kernel_status' => true, 'dynamic_limits' => $data]);
        admin_setting(['server_token' => 'monitor-fixture']);
        $this->postJson('/api/v2/server/report', [
            'node_id' => $a->id, 'token' => 'monitor-fixture',
            'metrics' => ['kernel_status' => true, 'dynamic_limits' => $hits],
        ])->assertOk();
        ServerService::updateMetrics($b, ['speed_limiter' => ['limited_users' => 25]]);
        $this->getJson($url)->assertOk()->assertJsonPath('total', 21)->assertJsonCount(20, 'users')
            ->assertJsonPath('missing', [$b->id])->assertJsonPath('last_page', 2);
        $this->getJson("$url?page=2")->assertJsonCount(1, 'users');
        NodeEventHandlers::handleNodeStatus($this->createMock(TcpConnection::class), $b->id, [
            'kernel_status' => true, 'dynamic_limits' => [$buyer->id => $hit],
        ]);
        ServerService::updateMetrics($b, ['kernel_status' => true, 'dynamic_limits_omitted' => true]);
        $this->getJson("$url?search=buyer")->assertJsonPath('total', 1)->assertJsonCount(2, 'users.0.limits')
            ->assertJsonPath('users.0.limits.0.node_name', $a->name)->assertJsonPath('missing', [])
            ->assertDontSee($buyer->uuid)->assertDontSee($buyer->token);
        $this->getJson("$url?node_id=$b->id&search=$buyer->id&page=2")->assertJsonPath('page', 1)
            ->assertJsonCount(1, 'users.0.limits')->assertJsonPath('users.0.limits.0.trigger_mbps', 125.5);
        $report($a, []);
        $this->getJson($url)->assertJsonPath('total', 1);
        $this->travel(61)->seconds();
        $this->getJson($url)->assertJsonPath('total', 0)->assertJsonPath('missing', []);
        $this->travel(1)->day();
        $this->getJson($url)->assertJsonCount(2, 'missing');
        $report($a, [$buyer->id => $hit]);
        $a->update(['dynamic_limit' => ['enabled' => false]]);
        $this->getJson($url)->assertJsonCount(1, 'nodes')->assertJsonPath('total', 0);
        $report($b, [$buyer->id => $hit]);
        ServerService::updateMetrics($b, ['kernel_status' => false, 'dynamic_limits' => [$buyer->id => $hit]]);
        $this->getJson($url)->assertJsonPath('missing', [$b->id])->assertJsonPath('total', 0);
    }
}
