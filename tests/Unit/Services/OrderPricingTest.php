<?php

namespace Tests\Unit\Services;

use App\Models\Coupon;
use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use App\Services\OrderService;
use App\Utils\Helper;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderPricingTest extends TestCase
{
    use RefreshDatabase;

    public function test_coupon_and_vip_discount_apply_sequentially(): void
    {
        $user = $this->createUser('buyer@example.com', ['discount' => 50]);
        $plan = $this->createPlan(76.80);
        Coupon::create([
            'code' => 'PERCENT30',
            'name' => 'Thirty percent off',
            'type' => 2,
            'value' => 30,
            'show' => true,
            'started_at' => time() - 60,
            'ended_at' => time() + 60,
        ]);

        $order = OrderService::createFromRequest($user, $plan, Plan::PERIOD_MONTHLY, 'PERCENT30');

        $this->assertSame(2688, $order->total_amount);
        $this->assertSame(4992, $order->discount_amount);
    }

    public function test_commission_is_stored_in_whole_cents(): void
    {
        $inviter = $this->createUser('inviter@example.com', [
            'commission_type' => User::COMMISSION_TYPE_PERIOD,
            'commission_rate' => 20,
        ]);
        $buyer = $this->createUser('buyer@example.com', ['invite_user_id' => $inviter->id]);

        $order = OrderService::createFromRequest($buyer, $this->createPlan(6.99), Plan::PERIOD_MONTHLY);

        $this->assertSame(699, $order->total_amount);
        $this->assertSame(140, $order->commission_balance);
    }

    public function test_upgrade_uses_only_the_active_subscription_orders(): void
    {
        $currentPlan = $this->createPlan(10);
        $newPlan = $this->createPlan(20);
        $activeStart = Carbon::now()->subDays(10);
        $user = $this->createUser('buyer@example.com', [
            'plan_id' => $currentPlan->id,
            'expired_at' => $activeStart->copy()->addMonth()->timestamp,
        ]);

        $this->createCompletedOrder($user, $currentPlan, Carbon::now()->subMonths(6)->timestamp);
        $activeOrder = $this->createCompletedOrder($user, $currentPlan, $activeStart->timestamp);

        $upgrade = OrderService::createFromRequest($user, $newPlan, Plan::PERIOD_MONTHLY);

        $this->assertSame([$activeOrder->id], $upgrade->surplus_order_ids);
        $this->assertGreaterThan(0, $upgrade->surplus_amount);
        $this->assertSame(2000 - $upgrade->surplus_amount, $upgrade->total_amount);
    }

    public function test_quarterly_upgrade_caps_only_the_current_month_by_traffic_usage(): void
    {
        $plan = $this->createPlan(30, ['reset_traffic_method' => Plan::RESET_TRAFFIC_FIRST_DAY_MONTH]);
        $user = $this->createUser('buyer@example.com', [
            'plan_id' => $plan->id,
            'expired_at' => Carbon::parse('2026-04-01', 'UTC')->timestamp,
            'transfer_enable' => 100 * 1073741824,
            'd' => 80 * 1073741824,
        ]);
        $source = $this->createCompletedOrder($user, $plan, Carbon::parse('2026-01-01', 'UTC')->timestamp, [
            'period' => Plan::PERIOD_QUARTERLY,
            'total_amount' => 9000,
        ]);
        $target = $this->createPlan(60);
        config(['app.timezone' => 'UTC']);

        $this->travelTo(Carbon::parse('2026-02-15', 'UTC'), function () use ($user, $source, $target) {
            admin_setting(['change_order_event_id' => 0]);
            $timeOnly = new Order(['plan_id' => $target->id, 'period' => Plan::PERIOD_MONTHLY, 'total_amount' => 6000]);
            (new OrderService($timeOnly))->setOrderType($user);
            $this->assertSame(4500, $timeOnly->surplus_amount);

            admin_setting(['change_order_event_id' => 1]);
            $upgrade = OrderService::createFromRequest($user, $target, Plan::PERIOD_MONTHLY);

            // February is worth 2800 cents, capped at 20%. March is worth 3100 cents.
            $this->assertSame(3660, $upgrade->surplus_amount);
            $this->assertSame(2340, $upgrade->total_amount);
            $this->assertSame([$source->id], $upgrade->surplus_order_ids);
        });
    }

    public function test_exhausted_yearly_allowance_has_no_value_in_the_current_year(): void
    {
        admin_setting(['change_order_event_id' => 1]);
        $plan = $this->createPlan(100, ['reset_traffic_method' => Plan::RESET_TRAFFIC_YEARLY]);
        $user = $this->createUser('buyer@example.com', [
            'plan_id' => $plan->id,
            'expired_at' => Carbon::parse('2027-01-01', 'UTC')->timestamp,
            'transfer_enable' => 100 * 1073741824,
            'd' => 100 * 1073741824,
        ]);
        $this->createCompletedOrder($user, $plan, Carbon::parse('2026-01-01', 'UTC')->timestamp, [
            'period' => Plan::PERIOD_YEARLY,
            'total_amount' => 10000,
        ]);
        $target = $this->createPlan(60);

        $this->travelTo(Carbon::parse('2026-06-01', 'UTC'), function () use ($user, $target) {
            $upgrade = OrderService::createFromRequest($user, $target, Plan::PERIOD_MONTHLY);

            $this->assertSame(0, $upgrade->surplus_amount);
            $this->assertSame(6000, $upgrade->total_amount);
        });
    }

    public function test_early_renewal_keeps_its_own_paid_value_and_service_start(): void
    {
        admin_setting(['change_order_event_id' => 0]);
        $plan = $this->createPlan(31);
        $user = $this->createUser('buyer@example.com', [
            'plan_id' => $plan->id,
            'expired_at' => Carbon::parse('2026-03-01', 'UTC')->timestamp,
        ]);
        $this->createCompletedOrder($user, $plan, Carbon::parse('2026-01-01', 'UTC')->timestamp, ['total_amount' => 3100]);
        $renewal = $this->createCompletedOrder($user, $plan, Carbon::parse('2026-01-20', 'UTC')->timestamp, [
            'type' => Order::TYPE_RENEWAL,
            'total_amount' => 5600,
        ]);
        $target = $this->createPlan(60);

        $this->travelTo(Carbon::parse('2026-02-15', 'UTC'), function () use ($user, $target, $renewal) {
            $upgrade = OrderService::createFromRequest($user, $target, Plan::PERIOD_MONTHLY);

            $this->assertSame(2800, $upgrade->surplus_amount);
            $this->assertSame([$renewal->id], $upgrade->surplus_order_ids);
        });
    }

    public function test_one_time_upgrade_uses_only_the_current_paid_traffic_pack(): void
    {
        $plan = $this->createPlan(30);
        $otherPlan = $this->createPlan(50);
        $user = $this->createUser('buyer@example.com', [
            'plan_id' => $plan->id,
            'expired_at' => null,
            'transfer_enable' => 100 * 1073741824,
            'u' => 25 * 1073741824,
        ]);
        $source = $this->createCompletedOrder($user, $plan, time() - 200, [
            'period' => Plan::PERIOD_ONETIME,
            'total_amount' => 0,
            'surplus_amount' => 10000,
            'surplus_credit' => 2000,
        ]);
        $this->createCompletedOrder($user, $otherPlan, time() - 100, ['period' => Plan::PERIOD_ONETIME]);
        $target = $this->createPlan(80);

        $upgrade = OrderService::createFromRequest($user, $target, Plan::PERIOD_MONTHLY);

        $this->assertSame(6000, $upgrade->surplus_amount);
        $this->assertSame([$source->id], $upgrade->surplus_order_ids);
    }

    private function createUser(string $email, array $attributes = []): User
    {
        return User::create($attributes + [
            'email' => $email,
            'password' => 'unused',
            'uuid' => Helper::guid(true),
            'token' => Helper::guid(),
            'expired_at' => 0,
        ]);
    }

    private function createPlan(float $price, array $attributes = []): Plan
    {
        return Plan::create($attributes + [
            'name' => 'Test Plan',
            'transfer_enable' => 100,
            'prices' => [Plan::PERIOD_MONTHLY => $price],
            'show' => true,
            'sell' => true,
        ]);
    }

    private function createCompletedOrder(User $user, Plan $plan, int $paidAt, array $attributes = []): Order
    {
        return Order::create($attributes + [
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'type' => Order::TYPE_NEW_PURCHASE,
            'period' => Plan::PERIOD_MONTHLY,
            'trade_no' => Helper::guid(),
            'total_amount' => 1000,
            'status' => Order::STATUS_COMPLETED,
            'paid_at' => $paidAt,
            'created_at' => $paidAt,
        ]);
    }
}
