<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Plan;
use App\Models\TrafficResetLog;
use App\Models\User;
use App\Services\OrderService;
use App\Services\SubscriptionPeriods;
use App\Services\TrafficResetService;
use App\Utils\Helper;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class SubscriptionCycleTest extends TestCase
{
    use RefreshDatabase;

    private const ADVANCE = '/api/v1/user/traffic/advance-cycle';
    private const SAVE = '/api/v1/user/order/save';
    private const GB = 1073741824;
    private Plan $plan;
    private User $buyer;
    private string $adminBase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->adminBase = '/api/v2/' . admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key'))));
        config(['app.timezone' => 'Asia/Shanghai', 'app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        $this->travelTo(Carbon::parse('2032-01-23 11:15', 'Asia/Shanghai'));
        $this->plan = Plan::create([
            'name' => 'Monthly', 'transfer_enable' => 100, 'capacity_limit' => null, 'sell' => true,
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
            'prices' => [Plan::PERIOD_MONTHLY => 15, Plan::PERIOD_QUARTERLY => 30], 'show' => true, 'renew' => true,
        ]);
        $this->buyer = User::create([
            'email' => 'cycle@example.test', 'password' => 'unused', 'uuid' => Helper::guid(true), 'token' => Helper::guid(),
            'plan_id' => $this->plan->id, 'transfer_enable' => 100 * self::GB, 'd' => 100 * self::GB,
            'expired_at' => $this->at('2032-04-20'), 'next_reset_at' => $this->at('2032-02-20'),
        ]);
        Sanctum::actingAs($this->buyer);
    }

    private function at(string $day): int
    {
        return Carbon::parse("$day 11:15", 'Asia/Shanghai')->timestamp;
    }

    private function paid(string $date = '2032-01-20', string $period = Plan::PERIOD_QUARTERLY, int $price = 3000, int $type = Order::TYPE_NEW_PURCHASE): Order
    {
        return Order::create([
            'user_id' => $this->buyer->id, 'plan_id' => $this->plan->id, 'period' => $period,
            'trade_no' => Helper::guid(), 'total_amount' => $price, 'status' => Order::STATUS_COMPLETED,
            'paid_at' => $this->at($date), 'type' => $type,
        ]);
    }

    private function preview(bool $renew = false): array
    {
        $query = $renew ? '?period=month_price&plan_id=' . $this->plan->id : '';
        return $this->getJson(self::ADVANCE . '/preview' . $query)->assertOk()->json('data');
    }

    private function save(array $options = []): Order
    {
        $response = $this->postJson(self::SAVE, $options + ['period' => 'month_price', 'plan_id' => $this->plan->id]);
        $this->assertSame(200, $response->status(), (string) $response->json('message'));
        $trade = $response->json('data');
        $this->assertIsString($trade);
        return Order::where('trade_no', $trade)->firstOrFail();
    }

    private function pay(Order $order): void
    {
        $service = new OrderService($order);
        $this->assertTrue($service->paid('fixture'));
        $this->assertSame(Order::STATUS_COMPLETED, $order->fresh()->status);
        $this->assertTrue($service->paid('fixture'));
        $service->open();
    }

    public function test_standalone_themes_can_distinguish_disabled_reset_and_choice_without_an_offer(): void
    {
        $this->buyer->update(['d' => 0]);
        foreach ([0, 1, 2] as $mode) {
            admin_setting([
                'renew_order_event_id' => $mode,
                'advance_cycle_enable' => $mode === 1,
                'advance_cycle_percent' => $mode === 2 ? 49 : 85,
            ]);
            $expected = [
                'eligible' => false,
                'renew_order_event_id' => $mode,
                'advance_cycle_enable' => $mode === 1,
                'advance_cycle_percent' => $mode === 2 ? 100 : 85,
            ];
            foreach (['', '?plan_id=' . $this->plan->id . '&period=month_price', '?plan_id=999999&period=monthly'] as $query) {
                $response = $this->getJson(self::ADVANCE . '/preview' . $query)->assertOk();
                $this->assertSame($expected, $response->json('data'));
                $response->assertHeader('Cache-Control', 'no-store, private');
            }
        }
        $this->assertSame(0, Order::count());
        $this->assertSame(0, TrafficResetLog::count());
    }

    public function test_pending_renewal_effect_follows_saved_terms_and_only_appears_for_recurring_renewals(): void
    {
        $this->paid();
        admin_setting(['renew_order_event_id' => 2]);
        $order = $this->save();
        $detail = '/api/v1/user/order/detail?trade_no=' . $order->trade_no;
        $list = '/api/v1/user/order/fetch?status=0';

        // The order was submitted as an extension before the admin changed the default.
        admin_setting(['renew_order_event_id' => 1]);
        $this->getJson($detail)->assertOk()->assertJsonPath('data.renewal_effect', 'extend')
            ->assertJsonMissingPath('data.cycle_terms');
        $this->getJson($list)->assertOk()->assertJsonPath('data.0.renewal_effect', 'extend')
            ->assertJsonMissingPath('data.0.cycle_terms');
        $order->cycle_terms = null;
        $order->period = 'month_price';
        $order->save();
        $this->getJson($detail)->assertOk()->assertJsonPath('data.renewal_effect', 'reset');
        admin_setting(['renew_order_event_id' => 0]);
        $this->getJson($detail)->assertOk()->assertJsonPath('data.renewal_effect', 'extend');

        foreach ([
            [Order::TYPE_RENEWAL, Plan::PERIOD_ONETIME],
            [Order::TYPE_RENEWAL, Plan::PERIOD_RESET_TRAFFIC],
            [Order::TYPE_RESET_TRAFFIC, Plan::PERIOD_RESET_TRAFFIC],
            [Order::TYPE_NEW_PURCHASE, Plan::PERIOD_MONTHLY],
            [Order::TYPE_UPGRADE, Plan::PERIOD_MONTHLY],
        ] as [$type, $period]) {
            $order->update(compact('type', 'period'));
            $this->getJson($detail)->assertOk()->assertJsonMissingPath('data.renewal_effect');
        }
        $order->update(['type' => Order::TYPE_RENEWAL, 'period' => Plan::PERIOD_MONTHLY, 'status' => Order::STATUS_CANCELLED]);
        $this->getJson($detail)->assertOk()->assertJsonMissingPath('data.renewal_effect');
    }

    public function test_disabled_by_default_and_existing_reset_option_still_works(): void
    {
        $this->paid();
        $this->assertFalse($this->preview()['eligible']);
        admin_setting(['renew_order_event_id' => 1]);
        $order = $this->save();
        $this->assertNull($order->cycle_terms);
        $this->pay($order);
        $this->assertSame($this->at('2032-05-20'), $this->buyer->refresh()->expired_at);
        $this->assertEquals(0, $this->buyer->d);
        $this->assertSame(1, TrafficResetLog::count());
    }

    public function test_advance_consumes_only_the_current_period_and_is_idempotent(): void
    {
        $source = $this->paid();
        admin_setting(['advance_cycle_enable' => true, 'renew_order_event_id' => 2]);
        $renew = $this->preview(true);
        $this->assertFalse($renew['eligible']);
        $this->assertSame('future_reset', $renew['reason']);
        $this->assertTrue($renew['can_advance']);
        $offer = $this->preview();
        $this->assertSame($this->at('2032-03-23'), $offer['new_expired_at']);
        $this->assertSame($this->at('2032-02-23'), $offer['new_next_reset_at']);
        $this->assertSame(0, TrafficResetLog::count());
        $this->assertSame(100 * self::GB, $this->buyer->refresh()->d);
        $payload = ['confirmation' => $offer['confirmation']];
        $this->postJson(self::ADVANCE, $payload)->assertOk()->assertJsonPath('data.expired_at', $offer['new_expired_at']);
        $this->assertEquals(0, $this->buyer->refresh()->d);
        $this->assertSame($offer['new_next_reset_at'], $this->buyer->next_reset_at);
        $this->assertSame('advance', TrafficResetLog::first()->metadata['action']);
        $this->assertSame(1, Order::count());
        $this->assertSame(3000, $source->fresh()->total_amount);
        $this->getJson('/api/v1/user/getSubscribe')->assertOk()->assertJsonMissingPath('data.cycle_schedule');
        $this->assertSame(2000, $this->credit());
        $this->buyer->update(['d' => 100 * self::GB]);
        $this->postJson(self::ADVANCE, $payload)->assertStatus(400);
        $this->assertSame(1, TrafficResetLog::count());
        $this->postJson(self::ADVANCE, ['confirmation' => $this->preview()['confirmation']])->assertOk();
        $this->assertSame(1000, $this->credit());
        $this->assertFalse($this->preview()['eligible']);
    }

    private function credit(): int
    {
        $order = new Order(['plan_id' => 9000, 'period' => Plan::PERIOD_MONTHLY, 'total_amount' => 10000]);
        (new OrderService($order))->setOrderType($this->buyer->refresh());
        return $order->surplus_amount;
    }

    public function test_future_discounted_orders_keep_their_own_cost_after_advance_and_renewal(): void
    {
        $this->paid('2032-01-20', Plan::PERIOD_MONTHLY, 2000);
        $source = $this->paid('2032-01-21', Plan::PERIOD_MONTHLY, 400, Order::TYPE_RENEWAL);
        $this->paid('2032-01-22', Plan::PERIOD_MONTHLY, 500, Order::TYPE_RENEWAL);
        admin_setting(['advance_cycle_enable' => 1, 'change_order_event_id' => 1, 'renew_order_event_id' => 2]);
        $this->postJson(self::ADVANCE, ['confirmation' => $this->preview()['confirmation']])->assertOk();
        $this->assertSame(900, $this->credit());
        $this->buyer->update(['d' => 50 * self::GB]);
        $this->assertSame(700, $this->credit());
        $this->pay($this->save());
        $this->assertSame(2200, $this->credit());
        $this->assertSame($source->id, SubscriptionPeriods::active($this->buyer)[0]['id']);
    }

    public function test_final_month_restart_needs_confirmation_and_only_takes_effect_once_paid(): void
    {
        admin_setting(['renew_order_event_id' => 2]);
        $this->buyer->update(['expired_at' => $this->at('2032-02-20')]);
        $this->paid('2032-01-20', Plan::PERIOD_MONTHLY);
        $offer = $this->preview(true);
        $this->assertSame(2, $offer['renew_order_event_id']);
        $this->assertSame($this->at('2032-03-20'), $offer['normal_expired_at']);
        $this->assertSame($this->at('2032-02-23'), $offer['new_expired_at']);
        $this->postJson(self::SAVE, [
            'renewal_mode' => 'restart', 'cycle_confirmation' => 'forged', 'period' => 'month_price', 'plan_id' => $this->plan->id,
        ])->assertStatus(400);
        $order = $this->save(['renewal_mode' => 'restart', 'cycle_confirmation' => $offer['confirmation']]);
        $this->assertSame(Order::TYPE_RENEWAL, $order->type);
        $this->assertSame($this->at('2032-02-20'), $this->buyer->refresh()->expired_at);
        $detail = '/api/v1/user/order/detail?trade_no=' . $order->trade_no;
        admin_setting(['renew_order_event_id' => 1]);
        $this->getJson($detail)->assertOk()->assertJsonPath('data.renewal_effect', 'restart')
            ->assertJsonMissingPath('data.cycle_terms')->assertJsonMissingPath('data.cycle_confirmation');
        $this->pay($order);
        $this->getJson($detail)->assertOk()->assertJsonMissingPath('data.renewal_effect')
            ->assertJsonMissingPath('data.cycle_terms');
        $this->assertSame($this->at('2032-02-23'), $this->buyer->refresh()->expired_at);
        $this->assertSame(0, $this->buyer->d);
        $this->assertSame(1, TrafficResetLog::count());
        $this->assertSame(1500, $this->credit());
    }

    public function test_unadapted_clients_extend_without_reset_and_block_advance_while_pending(): void
    {
        admin_setting(['renew_order_event_id' => 2, 'advance_cycle_enable' => true]);
        $this->paid();
        $token = $this->preview()['confirmation'];
        $order = $this->save();
        $this->postJson(self::ADVANCE, ['confirmation' => $token])->assertStatus(400);
        $this->pay($order);
        $this->assertSame($this->at('2032-05-20'), $this->buyer->refresh()->expired_at);
        $this->assertSame(100 * self::GB, $this->buyer->d);
        $this->assertSame(0, TrafficResetLog::count());
    }

    public function test_month_end_keeps_original_day_after_a_short_february(): void
    {
        admin_setting(['advance_cycle_enable' => 1, 'renew_order_event_id' => 2]);
        $this->travelTo(Carbon::parse('2031-12-31 11:15', 'Asia/Shanghai'));
        $this->buyer->update(['expired_at' => $this->at('2032-03-20'), 'next_reset_at' => $this->at('2032-01-20')]);
        $this->paid('2031-12-20');
        $this->postJson(self::ADVANCE, ['confirmation' => $this->preview()['confirmation']])->assertOk();
        $this->assertSame($this->at('2032-02-29'), $this->buyer->refresh()->expired_at);
        $this->assertSame($this->at('2032-01-31'), $this->buyer->next_reset_at);
        $this->pay($this->save());
        $this->assertSame($this->at('2032-03-31'), $this->buyer->refresh()->expired_at);
        $this->assertSame($this->at('2032-01-31'), $this->buyer->next_reset_at);
    }

    public function test_changed_quota_and_stale_confirmations_cannot_consume_another_cycle(): void
    {
        admin_setting(['advance_cycle_enable' => true]);
        $this->paid();
        $token = $this->preview()['confirmation'];
        $this->travel(6)->minutes();
        $this->postJson(self::ADVANCE, ['confirmation' => $token])->assertStatus(400);
        $this->buyer->update(['d' => 99 * self::GB]);
        $this->assertFalse($this->preview()['eligible']);
        admin_setting(['advance_cycle_percent' => 99]);
        $token = $this->preview()['confirmation'];
        $this->buyer->update(['next_reset_at' => now()->timestamp - 1]);
        $this->postJson(self::ADVANCE, ['confirmation' => $token])->assertStatus(400);
        $this->assertSame(0, TrafficResetLog::count());
    }

    public function test_only_paid_monthly_windows_can_be_advanced(): void
    {
        admin_setting(['advance_cycle_enable' => true]);
        $this->assertFalse($this->preview()['eligible']);
        $this->paid();
        foreach ([Plan::RESET_TRAFFIC_FIRST_DAY_MONTH, Plan::RESET_TRAFFIC_YEARLY, Plan::RESET_TRAFFIC_NEVER] as $method) {
            $this->plan->update(['reset_traffic_method' => $method]);
            $this->assertFalse($this->preview()['eligible']);
        }
        $this->plan->update(['reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY]);
        $this->buyer->update(['expired_at' => null]);
        $this->assertFalse($this->preview()['eligible']);
    }

    public function test_admin_can_save_both_options_independently_with_validated_limits(): void
    {
        $this->buyer->update(['is_admin' => true]);
        $base = $this->adminBase;
        $this->postJson($base . '/config/save', ['advance_cycle_percent' => 49])->assertStatus(422);
        $this->postJson($base . '/config/save', ['advance_cycle_percent' => 101])->assertStatus(422);
        $this->postJson($base . '/config/save', ['renew_order_event_id' => 3])->assertStatus(422);
        $this->postJson($base . '/config/save', [
            'renew_order_event_id' => '2', 'advance_cycle_enable' => true, 'advance_cycle_percent' => 98,
        ])->assertOk();
        $this->postJson($base . '/config/save', ['advance_cycle_enable' => false])->assertOk();
        $this->getJson($base . '/config/fetch?key=subscribe')->assertOk()
            ->assertJsonPath('data.subscribe.advance_cycle_enable', false)
            ->assertJsonPath('data.subscribe.advance_cycle_percent', 98)
            ->assertJsonPath('data.subscribe.renew_order_event_id', 2);
    }

    public function test_confirmation_is_bound_to_the_buyer_and_requested_period(): void
    {
        admin_setting(['advance_cycle_enable' => true, 'renew_order_event_id' => 2]);
        $this->paid();
        $token = $this->preview()['confirmation'];
        $other = $this->buyer->replicate()->fill([
            'email' => 'other@example.test', 'uuid' => Helper::guid(true), 'token' => Helper::guid(),
        ]);
        $other->save();
        $this->buyer = $other;
        Sanctum::actingAs($other);
        $this->paid();
        $this->assertTrue($this->preview()['eligible']);
        $this->postJson(self::ADVANCE, ['confirmation' => $token])->assertStatus(400);
        $other->update(['expired_at' => $this->at('2032-02-20')]);
        $this->postJson(self::SAVE, [
            'renewal_mode' => 'restart', 'cycle_confirmation' => $this->preview(true)['confirmation'],
            'period' => 'quarter_price', 'plan_id' => $this->plan->id,
        ])->assertStatus(400);
        $this->assertSame(0, TrafficResetLog::count());
    }

    public function test_cancel_does_not_reset_and_newly_granted_usage_prevents_loss_of_days(): void
    {
        admin_setting(['renew_order_event_id' => 2]);
        $this->buyer->update(['expired_at' => $this->at('2032-02-20')]);
        $options = ['renewal_mode' => 'restart', 'cycle_confirmation' => $this->preview(true)['confirmation']];
        $this->assertTrue((new OrderService($this->save($options)))->cancel());
        $this->assertSame(100 * self::GB, $this->buyer->refresh()->d);
        $order = $this->save($options);
        $this->buyer->update(['d' => self::GB, 'reset_count' => 1]);
        $this->pay($order);
        $this->assertSame($this->at('2032-03-20'), $this->buyer->refresh()->expired_at);
        $this->assertSame(self::GB, $this->buyer->d);
        $this->assertSame(0, TrafficResetLog::count());
    }

    public function test_payment_after_expiry_restarts_without_paying_twice_or_carrying_used_traffic(): void
    {
        admin_setting(['renew_order_event_id' => 2]);
        $this->buyer->update(['expired_at' => $this->at('2032-02-20')]);
        $order = $this->save();
        $this->travelTo(Carbon::parse('2032-02-21 11:15', 'Asia/Shanghai'));
        $this->pay($order);
        $this->assertSame($this->at('2032-03-21'), $this->buyer->refresh()->expired_at);
        $this->assertSame(0, $this->buyer->d);
        $this->assertSame(1, TrafficResetLog::count());
    }

    public function test_stale_scheduler_cannot_reset_the_new_cycle_or_consume_fresh_usage(): void
    {
        $this->paid();
        admin_setting(['advance_cycle_enable' => true]);
        $stale = $this->buyer->fresh();
        $stale->next_reset_at = time() - 1;
        $this->postJson(self::ADVANCE, ['confirmation' => $this->preview()['confirmation']])->assertOk();
        $this->buyer->refresh()->update(['d' => self::GB]);
        $this->assertFalse(app(TrafficResetService::class)->checkAndReset($stale));
        $this->assertSame(self::GB, $this->buyer->fresh()->d);
        $this->assertSame(1, TrafficResetLog::count());
    }

    public function test_expired_same_plan_is_a_new_purchase_and_never_offers_to_forfeit_time(): void
    {
        admin_setting(['renew_order_event_id' => 2]);
        $this->buyer->update(['expired_at' => time() - 1]);
        $this->assertFalse($this->preview(true)['eligible']);
        $order = $this->save();
        $this->assertSame(Order::TYPE_NEW_PURCHASE, $order->type);
        $this->assertNull($order->cycle_terms);
    }

    public function test_each_one_time_purchase_replaces_the_quota_exactly_once_in_all_renewal_modes(): void
    {
        $this->plan->update(['prices' => [Plan::PERIOD_ONETIME => 10]]);
        $this->buyer->update(['plan_id' => null, 'expired_at' => 0, 'd' => 0]);
        admin_setting(['new_order_event_id' => 1, 'advance_cycle_enable' => 1]);
        foreach ([0, 1, 2] as $mode) {
            admin_setting(['renew_order_event_id' => $mode]);
            foreach ([100, 100, 35] as $used) {
                $previous = TrafficResetLog::count();
                $this->buyer->refresh()->update(['d' => $used * self::GB]);
                $order = $this->save(['period' => 'onetime_price']);
                $this->assertSame($previous ? Order::TYPE_RENEWAL : Order::TYPE_NEW_PURCHASE, $order->type);
                $this->pay($order);
                $this->buyer->refresh();
                $this->assertSame(100 * self::GB, $this->buyer->getRemainingTraffic());
                $this->assertNull($this->buyer->expired_at);
                $this->assertNull($this->buyer->next_reset_at);
                $this->assertNull($this->buyer->cycle_schedule);
                $this->assertSame($previous + 1, TrafficResetLog::count());
                $this->assertSame($order->id, TrafficResetLog::latest('id')->first()->metadata['order_id']);
                $this->buyer->update(['d' => self::GB]);
                (new OrderService($order))->paid('duplicate');
                $this->assertSame(self::GB, $this->buyer->fresh()->d);
                $this->assertSame($previous + 1, TrafficResetLog::count());
            }
        }
    }

    public function test_new_purchase_uses_target_schedule_and_retains_the_original_day_after_february(): void
    {
        admin_setting(['new_order_event_id' => 1, 'renew_order_event_id' => 2]);
        $this->travelTo(Carbon::parse('2032-01-31 11:15', 'Asia/Shanghai'));
        $this->buyer->update(['expired_at' => $this->at('2032-01-29')]);
        $this->pay($this->save());
        $this->assertSame($this->at('2032-02-29'), $this->buyer->refresh()->expired_at);
        $this->assertSame($this->buyer->expired_at, $this->buyer->next_reset_at);
        $this->assertSame(1, TrafficResetLog::count());
        $this->pay($this->save());
        $this->assertSame($this->at('2032-03-31'), $this->buyer->refresh()->expired_at);
        $this->assertSame($this->at('2032-02-29'), $this->buyer->next_reset_at);
        $this->assertSame(1, TrafficResetLog::count());
    }

    public function test_advanced_upgrade_uses_only_remaining_credit_and_one_target_reset(): void
    {
        $this->paid();
        admin_setting(['advance_cycle_enable' => true, 'change_order_event_id' => 1, 'surplus_enable' => 1]);
        $this->postJson(self::ADVANCE, ['confirmation' => $this->preview()['confirmation']])->assertOk();
        $this->buyer->refresh()->update(['d' => 50 * self::GB]);
        $target = Plan::create([
            'name' => 'Replacement', 'transfer_enable' => 60, 'capacity_limit' => null, 'sell' => true,
            'reset_traffic_method' => Plan::RESET_TRAFFIC_FIRST_DAY_MONTH,
            'prices' => [Plan::PERIOD_MONTHLY => 50, Plan::PERIOD_ONETIME => 50], 'show' => true, 'renew' => true,
        ]);
        $order = $this->save(['plan_id' => $target->id]);
        $this->assertSame(Order::TYPE_UPGRADE, $order->type);
        // One full unused month plus half of the current month, including leap February.
        $this->assertSame(1500, $order->surplus_amount);
        $this->assertSame(5000 - $order->surplus_amount, $order->total_amount);
        $this->pay($order);
        $this->assertSame(2, TrafficResetLog::count());
        $this->assertSame(0, $this->buyer->refresh()->d);
        $this->assertSame(Carbon::parse('2032-02-01 00:00', 'Asia/Shanghai')->timestamp, $this->buyer->next_reset_at);
        $this->assertNull($this->buyer->cycle_schedule);
        $this->pay($this->save(['plan_id' => $target->id, 'period' => 'onetime_price']));
        $this->assertNull($this->buyer->refresh()->expired_at);
        $this->assertNull($this->buyer->next_reset_at);
        $this->assertSame(3, TrafficResetLog::count());
    }

    public function test_change_to_one_time_and_reset_pack_ignore_duplicate_reset_events(): void
    {
        admin_setting(['new_order_event_id' => 1, 'change_order_event_id' => 1, 'renew_order_event_id' => 1]);
        $this->plan->update(['prices' => [Plan::PERIOD_RESET_TRAFFIC => 5]]);
        $this->pay($this->save(['period' => 'reset_price']));
        $this->assertSame(1, TrafficResetLog::count());
        $this->assertSame($this->at('2032-04-20'), $this->buyer->refresh()->expired_at);
        $plan = Plan::create(['name' => 'Once', 'transfer_enable' => 80, 'show' => true, 'renew' => true, 'capacity_limit' => null,
            'prices' => [Plan::PERIOD_ONETIME => 20]]);
        $this->buyer->update(['u' => self::GB]);
        $this->pay($this->save(['plan_id' => $plan->id, 'period' => 'onetime_price']));
        $this->assertSame(2, TrafficResetLog::count());
        $this->assertSame(80 * self::GB, $this->buyer->refresh()->getRemainingTraffic());
        $this->assertNull($this->buyer->next_reset_at);
    }

    public function test_reset_failure_rolls_back_the_entitlement_and_allows_one_retry(): void
    {
        $this->plan->update(['prices' => [Plan::PERIOD_ONETIME => 10]]);
        $order = $this->save(['period' => 'onetime_price']);
        $order->update(['status' => Order::STATUS_PROCESSING, 'paid_at' => now()->timestamp]);
        $this->partialMock(TrafficResetService::class)->shouldReceive('performReset')->once()->andReturnFalse();
        try {
            (new OrderService($order))->open();
            $this->fail('An unsuccessful reset cannot complete a paid order');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('流量重置失败', $e->getMessage());
        } finally {
            app()->forgetInstance(TrafficResetService::class);
        }
        $this->assertSame(Order::STATUS_PROCESSING, $order->fresh()->status);
        $this->assertSame(100 * self::GB, $this->buyer->refresh()->d);
        $this->assertSame($this->at('2032-04-20'), $this->buyer->expired_at);
        (new OrderService($order))->open();
        (new OrderService($order))->open();
        $this->assertSame(Order::STATUS_COMPLETED, $order->fresh()->status);
        $this->assertSame(1, TrafficResetLog::count());
    }
}
