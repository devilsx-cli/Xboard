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

    private function createPlan(float $price): Plan
    {
        return Plan::create([
            'name' => 'Test Plan',
            'transfer_enable' => 100,
            'prices' => [Plan::PERIOD_MONTHLY => $price],
            'show' => true,
            'sell' => true,
        ]);
    }

    private function createCompletedOrder(User $user, Plan $plan, int $paidAt): Order
    {
        return Order::create([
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
