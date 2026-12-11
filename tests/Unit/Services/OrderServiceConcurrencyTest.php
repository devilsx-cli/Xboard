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
use App\Services\GatewayReceiptService;
use App\Jobs\OrderHandleJob;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Plugin\Epay\Plugin as EpayPlugin;
use Tests\TestCase;

class OrderServiceConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_mgate_success_only_channel_through_real_callback_route(): void
    {
        $plugins = app(\App\Services\Plugin\PluginManager::class);
        if (!\App\Models\Plugin::where('code', 'mgate')->exists()) {
            $plugins->install('mgate');
        }
        $plugins->enable('mgate');
        $channel = \App\Models\Payment::create([
            'name' => 'Fixture', 'payment' => 'MGate', 'enable' => 1,
            'uuid' => \App\Utils\Helper::guid(),
            'config' => ['mgate_app_id' => 'merchant', 'mgate_app_secret' => 'fixture-secret'],
        ]);
        config(['services.mgate.success_only_payment_id' => (string) $channel->id]);
        $url = '/api/v1/guest/payment/notify/MGate/' . $channel->uuid;
        $sign = static function (array $params): array {
            ksort($params);
            return $params + ['sign' => md5(http_build_query($params) . 'fixture-secret')];
        };
        $plan = $this->makePlan();
        $buyer = $this->makeUser(['plan_id' => $plan->id, 'expired_at' => time() + 86400]);
        $create = fn () => $this->makeOrder($buyer, $plan, [
            'type' => Order::TYPE_RENEWAL, 'payment_id' => $channel->id, 'total_amount' => 1698,
        ]);
        $order = $create();
        $expiry = $buyer->expired_at;
        $payload = ['out_trade_no' => $order->trade_no, 'trade_no' => 'one'];
        $this->post($url, $payload + ['sign' => 'bad'])->assertStatus(422);
        $this->post($url, $sign($payload + ['app_id' => 'wrong']))->assertStatus(422);
        $this->post($url, $sign($payload + ['status' => 'pending']))->assertOk();
        $this->assertDatabaseCount('v2_payment_receipt', 0);
        $this->assertSame(Order::STATUS_PENDING, $order->fresh()->status);

        $this->post($url, $sign($payload))->assertOk()->assertContent('success');
        $this->assertSame(Order::STATUS_COMPLETED, $order->fresh()->status);
        $after = $buyer->fresh()->expired_at;
        $this->assertGreaterThan($expiry, $after);
        $this->post($url, $sign($payload))->assertOk()->assertContent('success');
        $this->assertEquals($after, $buyer->fresh()->expired_at);
        $this->assertDatabaseCount('v2_payment_receipt', 1);
        $this->assertDatabaseHas('v2_payment_receipt', ['order_id' => $order->id, 'amount' => null]);

        foreach ([
            'amount-ok' => [['total_amount' => '1698', 'source_currency' => 'CNY'], 'applied'],
            'amount-off' => [['total_amount' => '1697'], 'review'],
            'bad-currency' => [['source_currency' => 'USD'], 'review'],
            'unknown-state' => [['status' => 'ambiguous'], 'review'],
            'refund' => [['refund_status' => 'success'], 'review'],
            'other-amount' => [['amount' => '1'], 'review'],
            'cancelled' => [[], 'review'],
        ] as $code => [$extra, $state]) {
            $next = $create();
            if ($code === 'cancelled') {
                $this->assertTrue((new OrderService($next))->cancel());
            }
            $event = $sign(['trade_no' => $code, 'out_trade_no' => $next->trade_no] + $extra);
            $this->post($url, $event)->assertOk()->assertContent('success');
            $this->assertDatabaseHas('v2_payment_receipt', ['order_id' => $next->id, 'state' => $state]);
            $expected = $state === 'applied' ? Order::STATUS_COMPLETED : Order::STATUS_PENDING;
            $this->assertSame($code === 'cancelled' ? Order::STATUS_CANCELLED : $expected, $next->fresh()->status);
        }

        $plugin = new \Plugin\Mgate\Plugin('Mgate');
        $plugin->setConfig(['id' => $channel->id + 1, 'mgate_app_secret' => 'fixture-secret']);
        $this->assertArrayHasKey('review_reason', $plugin->notify($sign($payload)));
    }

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

    public function test_signed_epay_callback_restores_a_cancelled_order_through_the_guest_route(): void
    {
        $plugins = app(\App\Services\Plugin\PluginManager::class);
        if (!\App\Models\Plugin::where('code', 'epay')->exists()) {
            $plugins->install('epay');
        }
        $plugins->enable('epay');
        $channel = \App\Models\Payment::create(['name' => 'Test EPay', 'payment' => 'EPay', 'enable' => 1,
            'uuid' => \App\Utils\Helper::guid(), 'config' => ['pid' => 'test', 'key' => 'fixture-key']]);
        $buyer = $this->makeUser();
        $order = $this->makeOrder($buyer, $this->makePlan(), ['payment_id' => $channel->id, 'total_amount' => 900]);
        $this->assertTrue((new OrderService($order))->cancel());
        $data = ['out_trade_no' => $order->trade_no, 'trade_no' => 'epay-local-123', 'money' => '9.00',
            'trade_status' => 'TRADE_SUCCESS', 'pid' => 'test'];
        ksort($data);
        $data['sign'] = md5(urldecode(http_build_query($data)) . 'fixture-key');
        $url = '/api/v1/guest/payment/notify/EPay/' . $channel->uuid;
        $this->post($url, $data)->assertOk()->assertContent('success');
        $this->post($url, $data)->assertOk()->assertContent('success');
        $this->assertSame(Order::STATUS_COMPLETED, $order->fresh()->status);
        $this->assertSame(1, $buyer->fresh()->reset_count);
        $this->assertDatabaseCount('v2_payment_receipt', 1);
    }

    public function test_cancelled_payment_reclaims_only_the_returned_balance_and_opens_once(): void
    {
        $buyer = $this->makeUser();
        $order = $this->makeOrder($buyer, $this->makePlan(), [
            'payment_id' => 2, 'total_amount' => 900, 'handling_amount' => 10, 'balance_amount' => 200,
        ]);
        $this->assertTrue((new OrderService($order))->cancel());
        $this->assertSame(200, $buyer->fresh()->balance);
        $payments = new GatewayReceiptService();
        $this->assertSame($order->id, $payments->receive($order->trade_no, 'late', 2, 910)?->id);
        $this->assertNull($payments->receive($order->trade_no, 'late', 2, 910));
        (new OrderHandleJob($order->trade_no))->handle();
        (new OrderHandleJob($order->trade_no))->handle();
        $this->assertNull($payments->receive($order->trade_no, 'late', 2, 910));
        $this->assertSame(0, $buyer->fresh()->balance);
        $this->assertSame(1, $buyer->fresh()->reset_count);
        $this->assertSame(Order::STATUS_COMPLETED, $order->fresh()->status);
        $this->assertDatabaseCount('v2_payment_receipt', 1);
        $this->assertNull($payments->receive($order->trade_no, 'second-payment', 2, 910));
        $this->assertDatabaseHas('v2_payment_receipt', ['callback_no' => 'second-payment', 'state' => 'review']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('conflictingLatePayments')]
    public function test_late_payment_conflicts_remain_available_for_reconciliation(string $conflict): void
    {
        $buyer = $this->makeUser();
        $plan = $this->makePlan();
        $order = $this->makeOrder($buyer, $plan, ['payment_id' => 2, 'total_amount' => 900, 'balance_amount' => 200]);
        (new OrderService($order))->cancel($conflict === 'admin' ? 'admin' : 'timeout');
        match ($conflict) {
            'spent balance' => $buyer->update(['balance' => 150]),
            'changed entitlement' => $buyer->update(['expired_at' => time() + 86400]),
            'new order' => $this->makeOrder($buyer, $plan),
            'coupon' => $order->update(['coupon_id' => 123]),
            default => null,
        };
        $amount = match ($conflict) {'unknown amount' => null, 'wrong amount' => 901, default => 900};
        $channel = $conflict === 'wrong channel' ? 3 : 2;
        $payments = new GatewayReceiptService();
        $this->assertNull($payments->receive($order->trade_no, 'external-receipt', $channel, $amount));
        $this->assertNull($payments->receive($order->trade_no, 'external-receipt', $channel, $amount));
        $this->assertSame(Order::STATUS_CANCELLED, $order->fresh()->status);
        $this->assertSame($conflict === 'spent balance' ? 150 : 200, $buyer->fresh()->balance);
        $this->assertDatabaseCount('v2_payment_receipt', 1);
        $this->assertDatabaseHas('v2_payment_receipt', ['state' => 'review', 'order_id' => $order->id]);
    }

    public static function conflictingLatePayments(): array
    {
        return array_map(fn ($case) => [$case], ['spent balance', 'changed entitlement', 'new order',
            'coupon', 'admin', 'unknown amount', 'wrong amount', 'wrong channel']);
    }

    public function test_signed_invoice_mismatch_and_unconfirmed_settlement_are_held(): void
    {
        $buyer = $this->makeUser();
        $order = $this->makeOrder($buyer, $this->makePlan(), ['payment_id' => 2, 'total_amount' => 450]);
        $service = new GatewayReceiptService();
        $this->assertNull($service->receive($order->trade_no, 'mismatch', 2, null, null, 400));
        $this->assertNull($service->receive($order->trade_no, 'review', 2, null, '待核实', 450));
        $this->assertDatabaseHas('v2_payment_receipt', ['callback_no' => 'mismatch', 'state' => 'review']);
        $this->assertDatabaseHas('v2_payment_receipt', ['callback_no' => 'review', 'state' => 'review']);
        $this->assertSame(Order::STATUS_PENDING, $order->fresh()->status);
    }

    public function test_legacy_gateway_pending_payments_and_manual_review_resolution(): void
    {
        $buyer = $this->makeUser();
        $order = $this->makeOrder($buyer, $this->makePlan(), ['payment_id' => 2, 'total_amount' => 450]);
        $service = new GatewayReceiptService();
        $this->assertSame($order->id, $service->receive($order->trade_no, 'legacy', 2, null)?->id);
        $this->assertNull($service->receive($order->trade_no, 'extra', 2, 450));
        $base = '/api/v2/' . admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key'))));
        Sanctum::actingAs($buyer);
        $this->getJson($base . '/order/receipts')->assertForbidden();
        $admin = $this->makeUser(['email' => 'ops@example.test', 'is_admin' => 1]);
        Sanctum::actingAs($admin);
        $record = $this->getJson($base . '/order/receipts')->assertOk()->assertJsonPath('total', 1)->json('data.0');
        $note = ['id' => $record['id'], 'resolution' => '退款单 QA-123'];
        $this->postJson($base . '/order/resolveReceipt', $note)->assertOk();
        $this->postJson($base . '/order/resolveReceipt', $note)->assertStatus(409);
        $this->getJson($base . '/order/receipts?state=resolved')->assertJsonPath('data.0.resolved_by', $admin->id);
    }

    public function test_commission_caps_apply_to_the_purchaser_and_all_settlement_tiers(): void
    {
        admin_setting(['commission_order_cap' => '2.00', 'commission_buyer_cap' => '3.00',
            'commission_distribution_enable' => 1, 'commission_distribution_l1' => 60,
            'commission_distribution_l2' => 40, 'commission_distribution_l3' => 0, 'withdraw_close_enable' => 0]);
        $buyer = $this->makeUser();
        $upper = $this->makeUser(['email' => 'upper@example.test']);
        $inviter = $this->makeUser(['email' => 'inviter@example.test', 'invite_user_id' => $upper->id]);
        $plan = $this->makePlan();
        $amounts = [201, 200, 200, 50];
        $orders = array_map(fn ($amount) => $this->makeOrder($buyer, $plan, ['invite_user_id' => $inviter->id,
            'status' => Order::STATUS_COMPLETED, 'commission_status' => 1, 'commission_balance' => $amount]), $amounts);
        (new CheckCommission())->autoPayCommission();
        (new CheckCommission())->autoPayCommission();
        $this->assertSame([3, 2, 2, 3], array_map(fn ($o) => $o->fresh()->commission_status, $orders));
        $this->assertSame(220, $inviter->fresh()->commission_balance);
        $this->assertSame(80, $upper->fresh()->commission_balance);
        $this->assertSame(300, (int) DB::table('v2_commission_log')->where('user_id', $buyer->id)->sum('get_amount'));
    }

    public function test_three_day_confirmation_clips_a_twenty_yuan_commission_to_five(): void
    {
        admin_setting(['commission_auto_check_enable' => 1, 'commission_order_cap' => 0,
            'commission_buyer_cap' => 100, 'commission_distribution_enable' => 0, 'withdraw_close_enable' => 0]);
        $inviter = $this->makeUser(['email' => 'inviter@example.test']);
        $buyer = $this->makeUser(['invite_user_id' => $inviter->id]);
        $plan = $this->makePlan();
        $completed = ['status' => Order::STATUS_COMPLETED, 'invite_user_id' => $inviter->id];
        $this->makeOrder($buyer, $plan, $completed + ['commission_status' => 1, 'commission_balance' => 9500]);
        $order = $this->makeOrder($buyer, $plan, $completed + ['commission_status' => 0, 'commission_balance' => 2000,
            'updated_at' => now()->subDays(2)->timestamp]);
        $this->artisan('check:commission')->assertSuccessful();
        $this->assertSame(0, $order->fresh()->commission_status);
        Sanctum::actingAs($inviter);
        $this->getJson('/api/v1/user/invite/fetch')->assertOk()->assertJsonPath('data.stat.2', 2000)
            ->assertJsonPath('data.stat.1', 9500);

        DB::table('v2_order')->where('id', $order->id)->update(['updated_at' => now()->subDays(3)->subMinute()->timestamp]);
        $this->artisan('check:commission')->assertSuccessful();
        $this->artisan('check:commission')->assertSuccessful();
        $order->refresh();
        $this->assertSame(2000, $order->commission_balance);
        $this->assertSame(500, $order->actual_commission_balance);
        $this->assertSame(10000, $inviter->fresh()->commission_balance);
        $this->getJson('/api/v1/user/invite/details')->assertOk()
            ->assertJsonFragment(['trade_no' => $order->trade_no, 'get_amount' => 500]);
        $this->getJson('/api/v1/user/invite/fetch')->assertOk()->assertJsonPath('data.stat.2', 0)
            ->assertJsonPath('data.stat.1', 10000);
    }

    public function test_receipts_for_orders_from_before_the_migration(): void
    {
        $buyer = $this->makeUser(['balance' => 300]);
        $plan = $this->makePlan();
        $cancelled = $this->makeOrder($buyer, $plan, [
            'status' => Order::STATUS_CANCELLED, 'payment_id' => 2, 'total_amount' => 900,
        ]);
        $completed = $this->makeOrder($buyer, $plan, [
            'status' => Order::STATUS_COMPLETED, 'payment_id' => 2, 'total_amount' => 900,
            'callback_no' => 'pre-upgrade-paid',
        ]);
        $service = new GatewayReceiptService();
        $this->assertNull($service->receive($cancelled->trade_no, 'late-after-upgrade', 2, 900));
        $this->assertDatabaseHas('v2_payment_receipt', ['order_id' => $cancelled->id, 'state' => 'review']);
        $this->assertSame(Order::STATUS_CANCELLED, $cancelled->fresh()->status);
        $this->assertNull($service->receive($completed->trade_no, 'pre-upgrade-paid', 2, 900));
        $this->assertDatabaseHas('v2_payment_receipt', ['order_id' => $completed->id, 'state' => 'applied']);
        $this->assertSame(300, $buyer->fresh()->balance);
        $this->assertNull($buyer->fresh()->plan_id);
    }

    public function test_separate_buyers_have_independent_caps_and_zero_removes_the_cap(): void
    {
        admin_setting(['commission_order_cap' => 0, 'commission_buyer_cap' => 1,
            'commission_distribution_enable' => 0, 'withdraw_close_enable' => 0]);
        $inviter = $this->makeUser(['email' => 'inviter@example.test']);
        $plan = $this->makePlan();
        $commission = ['invite_user_id' => $inviter->id, 'status' => Order::STATUS_COMPLETED,
            'commission_status' => 1, 'commission_balance' => 150];
        foreach (['b', 'c', 'd'] as $email) {
            $buyer = $this->makeUser(['email' => $email . '@example.test']);
            $this->makeOrder($buyer, $plan, $commission);
        }
        (new CheckCommission())->autoPayCommission();
        $this->assertSame(300, $inviter->fresh()->commission_balance);
        admin_setting(['commission_buyer_cap' => 0]);
        $this->makeOrder($buyer, $plan, $commission);
        (new CheckCommission())->autoPayCommission();
        $this->assertSame(450, $inviter->fresh()->commission_balance);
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
