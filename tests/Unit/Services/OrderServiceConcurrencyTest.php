<?php

namespace Tests\Unit\Services;

use App\Console\Commands\CheckCommission;
use App\Exceptions\ApiException;
use App\Models\GiftCardCode;
use App\Models\GiftCardTemplate;
use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use App\Services\GiftCardService;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Plugin\Epay\Plugin as EpayPlugin;
use Tests\TestCase;

class OrderServiceConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_cancel_only_refunds_once_when_called_with_stale_order_models(): void
    {
        $user = $this->makeUser(['balance' => 0]);
        $plan = $this->makePlan();
        $order = $this->makeOrder($user, $plan, [
            'status' => Order::STATUS_PENDING,
            'balance_amount' => 100,
            'total_amount' => 1000,
        ]);

        $firstStaleOrder = Order::findOrFail($order->id);
        $secondStaleOrder = Order::findOrFail($order->id);

        $this->assertTrue((new OrderService($firstStaleOrder))->cancel());
        $this->assertFalse((new OrderService($secondStaleOrder))->cancel());
        $this->assertSame(100, User::findOrFail($user->id)->balance);
    }

    public function test_open_only_applies_subscription_once_when_called_with_stale_order_models(): void
    {
        $user = $this->makeUser([
            'balance' => 0,
            'expired_at' => 0,
            'transfer_enable' => 0,
            'u' => 1073741824,
            'd' => 0,
        ]);
        $plan = $this->makePlan();
        $order = $this->makeOrder($user, $plan, [
            'status' => Order::STATUS_PROCESSING,
            'balance_amount' => 1100,
            'total_amount' => 0,
        ]);

        $before = time();
        $firstStaleOrder = Order::findOrFail($order->id);
        $secondStaleOrder = Order::findOrFail($order->id);

        (new OrderService($firstStaleOrder))->open();
        (new OrderService($secondStaleOrder))->open();

        $user->refresh();
        $this->assertSame(1, $user->reset_count);
        $this->assertSame(Order::STATUS_COMPLETED, Order::findOrFail($order->id)->status);
        $this->assertLessThan($before + (45 * 86400), $user->expired_at);
    }

    public function test_gift_card_redeem_only_grants_rewards_once_for_stale_code_models(): void
    {
        $user = $this->makeUser(['balance' => 0]);
        $template = GiftCardTemplate::create([
            'name' => 'race-test',
            'description' => 'race-test',
            'type' => GiftCardTemplate::TYPE_GENERAL,
            'status' => 1,
            'rewards' => ['balance' => 100],
            'admin_id' => 1,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
        GiftCardCode::create([
            'template_id' => $template->id,
            'code' => 'RACEUNITTEST',
            'status' => GiftCardCode::STATUS_UNUSED,
            'usage_count' => 0,
            'max_usage' => 1,
            'created_at' => time(),
            'updated_at' => time(),
        ]);

        $firstService = (new GiftCardService('RACEUNITTEST'))->setUser(User::findOrFail($user->id));
        $secondService = (new GiftCardService('RACEUNITTEST'))->setUser(User::findOrFail($user->id));

        $firstService->validate();
        $secondService->validate();
        $firstService->redeem();

        try {
            $secondService->redeem();
            $this->fail('The second stale gift card redeem should fail.');
        } catch (ApiException $exception) {
            $this->assertNotSame('', $exception->getMessage());
        }

        $user->refresh();
        $code = GiftCardCode::where('code', 'RACEUNITTEST')->firstOrFail();
        $this->assertSame(100, $user->balance);
        $this->assertSame(1, $code->usage_count);
        $this->assertSame(1, $code->usages()->count());
    }

    public function test_checkout_rejects_negative_order_amount(): void
    {
        $user = $this->makeUser(['balance' => 0]);
        Sanctum::actingAs($user);

        $order = $this->makeOrder($user, $this->makePlan(), [
            'status' => Order::STATUS_PENDING,
            'total_amount' => -1,
        ]);

        $response = $this->postJson('/api/v1/user/order/checkout', [
            'trade_no' => $order->trade_no,
        ]);

        $response->assertStatus(400);
        $this->assertSame(Order::STATUS_PENDING, Order::findOrFail($order->id)->status);
        $this->assertNull(User::findOrFail($user->id)->plan_id);
    }

    public function test_commission_settlement_skips_an_order_settled_after_listing(): void
    {
        $buyer = $this->makeUser();
        $inviter = $this->makeUser([
            'email' => 'inviter@example.com',
            'uuid' => '00000000-0000-0000-0000-000000000002',
            'token' => '0123456789abcdef0123456789abcdee',
        ]);
        $order = $this->makeOrder($buyer, $this->makePlan(), [
            'status' => Order::STATUS_COMPLETED,
            'commission_status' => 1,
            'commission_balance' => 120,
            'invite_user_id' => $inviter->id,
        ]);
        $settled = false;
        DB::listen(function ($query) use ($order, $inviter, &$settled) {
            $sql = str_replace(['"', '`'], '', $query->sql);
            if (!$settled && str_starts_with($sql, 'select ')
                && str_contains($sql, 'from v2_order where commission_status =')) {
                $settled = true;
                Order::whereKey($order->id)->update(['commission_status' => 2]);
                User::whereKey($inviter->id)->increment('commission_balance', 120);
            }
        });

        (new CheckCommission())->autoPayCommission();

        $this->assertTrue($settled);
        $this->assertSame(120, $inviter->fresh()->commission_balance);
        $this->assertDatabaseMissing('v2_commission_log', ['trade_no' => $order->trade_no]);
    }

    public function test_paid_checks_the_current_payment_channel_and_amount_including_the_fee(): void
    {
        $user = $this->makeUser();
        $order = $this->makeOrder($user, $this->makePlan(), [
            'payment_id' => 1,
            'total_amount' => 1100,
            'handling_amount' => 30,
        ]);
        Order::whereKey($order->id)->update(['payment_id' => 2]);

        $this->assertFalse((new OrderService($order))->paid('test-payment', 1, 1130));
        $this->assertFalse((new OrderService($order))->paid('test-payment', 2, 1100));
        $this->assertSame(Order::STATUS_PENDING, $order->fresh()->status);
        $this->assertNull($user->fresh()->plan_id);

        $this->assertTrue((new OrderService($order))->paid('test-payment', 2, 1130));
        $this->assertSame(Order::STATUS_COMPLETED, $order->fresh()->status);
        $this->assertSame($order->plan_id, $user->fresh()->plan_id);
        $this->assertTrue((new OrderService($order))->paid('test-payment', 2, 1130));
        $this->assertSame(1, $user->fresh()->reset_count);
    }

    public function test_epay_accepts_empty_optional_fields_and_uses_exact_cents(): void
    {
        $plugin = new EpayPlugin('epay');
        $secret = 'fixture-signing-secret';
        $plugin->setConfig(['pid' => 'test-merchant', 'key' => $secret]);
        $payload = [
            'out_trade_no' => 'test-order',
            'trade_no' => 'test-payment',
            'trade_status' => 'TRADE_SUCCESS',
            'pid' => 'test-merchant',
            'param' => null,
        ];

        foreach (['11.30' => 1130, '11.3000' => 1130, '11.301' => null, '' => null] as $money => $expected) {
            $params = $payload + ['money' => $money];
            ksort($params);
            $params['sign'] = md5(urldecode(http_build_query($params)) . $secret);
            $result = $plugin->notify($params);

            if ($expected === null) {
                $this->assertFalse($result);
            } else {
                $this->assertSame($expected, $result['paid_amount']);
            }
        }
    }

    private function makeUser(array $overrides = []): User
    {
        return User::create(array_merge([
            'email' => 'race-test@example.com',
            'password' => 'password',
            'uuid' => '00000000-0000-0000-0000-000000000001',
            'token' => '0123456789abcdef0123456789abcdef',
            'balance' => 0,
            'commission_balance' => 0,
            'transfer_enable' => 0,
            'u' => 0,
            'd' => 0,
            'banned' => 0,
            'is_admin' => 0,
            'is_staff' => 0,
            'expired_at' => 0,
            'remind_expire' => 1,
            'remind_traffic' => 1,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));
    }

    private function makePlan(array $overrides = []): Plan
    {
        return Plan::create(array_merge([
            'group_id' => null,
            'transfer_enable' => 1111,
            'name' => 'Race Test Plan',
            'speed_limit' => null,
            'show' => 1,
            'sort' => 0,
            'renew' => 1,
            'prices' => [
                Plan::PERIOD_MONTHLY => 11,
            ],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
            'capacity_limit' => null,
            'sell' => 1,
            'device_limit' => null,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));
    }

    private function makeOrder(User $user, Plan $plan, array $overrides = []): Order
    {
        return Order::create(array_merge([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'type' => Order::TYPE_NEW_PURCHASE,
            'period' => Plan::PERIOD_MONTHLY,
            'trade_no' => uniqid('race_', true),
            'total_amount' => 0,
            'balance_amount' => 0,
            'status' => Order::STATUS_PENDING,
            'commission_status' => 0,
            'commission_balance' => 0,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));
    }
}
