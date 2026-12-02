<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClientApiContractTest extends TestCase
{
    use RefreshDatabase;

    public function test_published_client_routes_still_accept_the_same_http_methods(): void
    {
        $routes = [];
        foreach (app('router')->getRoutes() as $route) {
            $uri = $route->uri();
            $routes[$uri] = array_merge($routes[$uri] ?? [], $route->methods());
        }
        foreach (file(__DIR__ . '/../Fixtures/client-routes.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $entry) {
            [$methods, $uri] = explode(' ', $entry, 2);
            $this->assertArrayHasKey($uri, $routes);
            $this->assertSame([], array_diff(explode('|', $methods), $routes[$uri]), $entry);
        }
    }

    public function test_existing_client_can_log_in_read_its_subscription_and_manage_an_order(): void
    {
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        $user = User::create([
            'email' => 'client@example.com', 'password' => bcrypt('fixture-password'),
            'token' => str_repeat('c', 32), 'uuid' => '66f65fce-b965-41a4-9558-c244cd045c71',
            'transfer_enable' => 10000, 'expired_at' => time() + 3600,
        ]);
        $plan = Plan::create(['name' => 'Fixture', 'transfer_enable' => 1, 'prices' => [Plan::PERIOD_MONTHLY => 10]]);
        $order = Order::create([
            'user_id' => $user->id, 'plan_id' => $plan->id, 'trade_no' => 'fixture-contract',
            'period' => Plan::PERIOD_MONTHLY, 'type' => Order::TYPE_NEW_PURCHASE,
            'total_amount' => 1000, 'status' => Order::STATUS_PENDING,
        ]);

        $this->getJson('/api/v1/user/info')->assertForbidden();
        $login = $this->postJson('/api/v1/passport/auth/login', [
            'email' => $user->email, 'password' => 'fixture-password',
        ])->assertOk()->assertJsonStructure(['status', 'message', 'error', 'data' => ['token', 'is_admin', 'auth_data']]);
        $this->assertSame($user->token, $login->json('data.token'));
        $this->assertStringStartsWith('Bearer ', $login->json('data.auth_data'));
        $this->withHeader('Authorization', $login->json('data.auth_data'));
        $this->getJson('/api/v1/user/info')->assertOk()->assertJsonPath('data.email', $user->email);
        $this->getJson('/api/v1/user/getSubscribe')->assertOk()->assertJsonPath('data.token', $user->token)
            ->assertJsonStructure(['data' => ['subscribe_url', 'u', 'd', 'transfer_enable', 'expired_at']]);
        $this->getJson('/api/v1/user/order/check?trade_no=' . $order->trade_no)->assertOk()->assertJsonPath('data', 0);
        $this->postJson('/api/v1/user/order/cancel', ['trade_no' => $order->trade_no])->assertOk()->assertJsonPath('data', true);
        $this->getJson('/api/v1/user/order/check?trade_no=' . $order->trade_no)->assertOk()->assertJsonPath('data', 2);
        foreach (['fetch' => 'data.0', 'detail?trade_no=' . $order->trade_no => 'data'] as $endpoint => $path) {
            $response = $this->getJson('/api/v1/user/order/' . $endpoint)->assertOk()
                ->assertJsonPath("$path.trade_no", $order->trade_no)->assertJsonPath("$path.status", 2)
                ->assertJsonPath("$path.total_amount", 1000);
            foreach (['cancelled_at', 'cancel_source', 'cancel_plan_id', 'cancel_expired_at'] as $internalField) {
                $response->assertJsonMissingPath("$path.$internalField");
            }
        }
    }
}
