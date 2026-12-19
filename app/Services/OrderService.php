<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Jobs\OrderHandleJob;
use App\Models\Order;
use App\Models\Plan;
use App\Models\TrafficResetLog;
use App\Models\User;
use App\Services\Plugin\HookManager;
use App\Utils\Helper;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use App\Services\PlanService;

class OrderService
{
    const STR_TO_TIME = [
        Plan::PERIOD_MONTHLY => 1,
        Plan::PERIOD_QUARTERLY => 3,
        Plan::PERIOD_HALF_YEARLY => 6,
        Plan::PERIOD_YEARLY => 12,
        Plan::PERIOD_TWO_YEARLY => 24,
        Plan::PERIOD_THREE_YEARLY => 36
    ];
    public $order;
    public $user;

    public function __construct(Order $order)
    {
        $this->order = $order;
    }

    private function lockCurrentOrder(): ?Order
    {
        return Order::whereKey($this->order->id)
            ->lockForUpdate()
            ->first();
    }

    private function lockCurrentOrderWhenStatus(int $status): ?Order
    {
        return Order::whereKey($this->order->id)
            ->where('status', $status)
            ->lockForUpdate()
            ->first();
    }

    /**
     * Create an order from a request.
     *
     * @param User $user
     * @param Plan $plan
     * @param string $period
     * @param string|null $couponCode
     * @return Order
     * @throws ApiException
     */
    public static function createFromRequest(
        User $user,
        Plan $plan,
        string $period,
        ?string $couponCode = null,
        string $renewalMode = 'extend',
        ?string $cycleConfirmation = null,
    ): Order {
        $userService = app(UserService::class);
        $planService = new PlanService($plan);

        $planService->validatePurchase($user, $period);
        HookManager::call('order.create.before', [$user, $plan, $period, $couponCode]);

        return DB::transaction(function () use ($user, $plan, $period, $couponCode, $userService, $renewalMode, $cycleConfirmation) {
            $user = User::lockForUpdate()->find($user->id);
            if (!$user) {
                throw new ApiException(__('The user does not exist'));
            }

            if ($userService->isNotCompleteOrderByUserId($user->id)) {
                throw new ApiException(__('You have an unpaid or pending order, please try again later or cancel it'));
            }

            $newPeriod = PlanService::getPeriodKey($period);

            $order = new Order([
                'user_id' => $user->id,
                'plan_id' => $plan->id,
                'period' => $newPeriod,
                'trade_no' => Helper::generateOrderNo(),
                'total_amount' => (int) round($plan->prices[$newPeriod] * 100),
            ]);

            $orderService = new self($order);

            if ($couponCode) {
                $orderService->applyCoupon($couponCode);
            }

            $orderService->setVipDiscount($user);
            $orderService->setOrderType($user);
            app(SubscriptionCycleService::class)->prepare($order, $user, $renewalMode, $cycleConfirmation);

            if ($user->balance && $order->total_amount > 0) {
                $orderService->handleUserBalance($user, $userService);
            }

            $orderService->setInvite(user: $user);

            if (!$order->save()) {
                throw new ApiException(__('Failed to create order'));
            }

            HookManager::call('order.create.after', $order);
            // 兼容旧钩子
            HookManager::call('order.after_create', $order);

            return $order;
        });
    }

    public function open(): void
    {
        $openedOrder = DB::transaction(function () {
            $order = $this->lockCurrentOrderWhenStatus(Order::STATUS_PROCESSING);
            if (!$order) {
                return null;
            }

            $plan = Plan::find($order->plan_id);
            if (!$plan) {
                throw new \RuntimeException('订阅不存在');
            }

            HookManager::call('order.open.before', $order);

            $this->user = User::lockForUpdate()->findOrFail($order->user_id);

            if ($order->surplus_credit) {
                $this->user->balance += $order->surplus_credit;
            }

            if ($order->surplus_order_ids) {
                Order::whereIn('id', $order->surplus_order_ids)
                    ->update(['status' => Order::STATUS_DISCOUNTED]);
            }

            // Apply the entire entitlement under the same lock as the order status.
            // performReset saves the dirty plan and quota together with the counters.
            $previousExpiry = $this->user->expired_at;
            $previousReset = $this->user->next_reset_at;
            $reset = $this->applyPurchase($order, $plan);
            if ($reset) {
                $resets = app(TrafficResetService::class);
                $metadata = [
                    'action' => (int) $order->type === Order::TYPE_RENEWAL ? 'renewal' : 'purchase',
                    'order_id' => $order->id,
                    'old_expired_at' => $previousExpiry, 'old_next_reset_at' => $previousReset,
                    'new_expired_at' => $this->user->expired_at,
                ];
                if (!$resets->performReset($this->user, TrafficResetLog::SOURCE_ORDER, $metadata)) {
                    throw new \RuntimeException('订单流量重置失败，未完成开通');
                }
            } elseif (!$this->user->save()) {
                throw new \RuntimeException('用户信息保存失败');
            }

            $order->status = Order::STATUS_COMPLETED;
            if (!$order->save()) {
                throw new \RuntimeException('订单信息保存失败');
            }

            return $order;
        });

        if (!$openedOrder) {
            return;
        }

        $order = $openedOrder;
        $this->order = $order;

        HookManager::call('order.open.after', $order);
    }


    public function setOrderType(User $user)
    {
        $order = $this->order;
        $now = now()->timestamp;
        if ($order->period === Plan::PERIOD_RESET_TRAFFIC) {
            $order->type = Order::TYPE_RESET_TRAFFIC;
        } else if ($user->plan_id !== NULL && $order->plan_id !== $user->plan_id && ($user->expired_at > $now || $user->expired_at === NULL)) {
            if (!(int) admin_setting('plan_change_enable', 1))
                throw new ApiException('目前不允许更改订阅，请联系客服或提交工单操作');
            $order->type = Order::TYPE_UPGRADE;
            if ((int) admin_setting('surplus_enable', 1))
                $this->getSurplusValue($user, $order, $now);
            if ($order->surplus_amount >= $order->total_amount) {
                $order->surplus_credit = (int) ($order->surplus_amount - $order->total_amount);
                $order->total_amount = 0;
            } else {
                $order->total_amount = (int) ($order->total_amount - $order->surplus_amount);
            }
        } else if (($user->expired_at === null || $user->expired_at > $now) && $order->plan_id == $user->plan_id) { // 用户订阅未过期或按流量订阅 且购买订阅与当前订阅相同 === 续费
            $order->type = Order::TYPE_RENEWAL;
        } else { // 新购
            $order->type = Order::TYPE_NEW_PURCHASE;
        }
    }

    public function setVipDiscount(User $user)
    {
        $order = $this->order;
        $amountAfterCoupon = $order->total_amount - ($order->discount_amount ?? 0);
        if ($user->discount) {
            $vipDiscount = (int) round($amountAfterCoupon * ($user->discount / 100));
            $order->discount_amount += $vipDiscount;
            $amountAfterCoupon -= $vipDiscount;
        }
        $order->total_amount = $amountAfterCoupon;
    }

    public function setInvite(User $user): void
    {
        $order = $this->order;
        if ($user->invite_user_id && ($order->total_amount <= 0))
            return;
        $order->invite_user_id = $user->invite_user_id;
        $inviter = User::find($user->invite_user_id);
        if (!$inviter)
            return;
        $commissionType = (int) $inviter->commission_type;
        if ($commissionType === User::COMMISSION_TYPE_SYSTEM) {
            $commissionType = (bool) admin_setting('commission_first_time_enable', true) ? User::COMMISSION_TYPE_ONETIME : User::COMMISSION_TYPE_PERIOD;
        }
        $isCommission = false;
        switch ($commissionType) {
            case User::COMMISSION_TYPE_PERIOD:
                $isCommission = true;
                break;
            case User::COMMISSION_TYPE_ONETIME:
                $isCommission = !$this->haveValidOrder($user);
                break;
        }

        if (!$isCommission)
            return;
        $commissionRate = $inviter->commission_rate ?: admin_setting('invite_commission', 10);
        $order->commission_balance = (int) round($order->total_amount * ($commissionRate / 100));
    }

    private function haveValidOrder(User $user): Order|null
    {
        return Order::where('user_id', $user->id)
            ->whereNotIn('status', [Order::STATUS_PENDING, Order::STATUS_CANCELLED])
            ->first();
    }

    private function getSurplusValue(User $user, Order $order, int $now): void
    {
        $order->surplus_amount = 0;
        $order->surplus_order_ids = [];
        $quota = (int) $user->transfer_enable;
        $used = max(0, (int) $user->u + (int) $user->d);
        $remainingBytes = max(0, $quota - $used);

        if ($user->expired_at === null) {
            $source = Order::where('user_id', $user->id)->where('plan_id', $user->plan_id)
                ->where('status', Order::STATUS_COMPLETED)
                ->where('period', Plan::PERIOD_ONETIME)->latest('id')->first();
            if ($source && $quota > 0) {
                $order->surplus_amount = (int) (SubscriptionPeriods::paidValue($source) * $remainingBytes / $quota);
                $order->surplus_order_ids = [$source->id];
            }
            return;
        }

        $periods = SubscriptionPeriods::forCredit($user);
        $expiresAt = min(last($periods)['end'] ?? 0, (int) $user->expired_at);
        if ($expiresAt <= $now) {
            return;
        }

        $value = $this->paidValueInRange($periods, $now, $expiresAt);
        if ((int) admin_setting('change_order_event_id', 0) === 1 && $quota > 0) {
            // Future reset windows keep their unused time value. Only the current allowance depends on current usage.
            $window = app(TrafficResetService::class)->getCurrentResetWindow($user, Carbon::createFromTimestamp($now));
            [$start, $end] = $window ?? [$periods[0]['start'], $expiresAt];
            $end = min($end, $expiresAt);
            $currentTimeValue = $this->paidValueInRange($periods, $now, $end);
            $currentQuotaValue = $this->paidValueInRange($periods, $start, $end) * $remainingBytes / $quota;
            $value = $this->paidValueInRange($periods, $end, $expiresAt) + min($currentTimeValue, $currentQuotaValue);
        }

        $order->surplus_amount = (int) round($value, 8);
        $order->surplus_order_ids = array_values(array_unique(array_column(array_filter(
            $periods, fn(array $period) => $period['end'] > $now && $period['start'] < $expiresAt,
        ), 'id')));
    }

    private function paidValueInRange(array $periods, int $start, int $end): float
    {
        $value = 0.0;
        foreach ($periods as $period) {
            $seconds = max(0, min($end, $period['end']) - max($start, $period['start']));
            $value += $period['value'] * ($seconds / ($period['end'] - $period['start']));
        }
        return $value;
    }

    public function paid(string $callbackNo, ?int $paymentId = null, ?int $paidAmount = null)
    {
        try {
            [$order, $shouldDispatch] = DB::transaction(function () use ($callbackNo, $paymentId, $paidAmount) {
                $order = $this->lockCurrentOrder();
                if (!$order) {
                    throw new \RuntimeException('Order not found.');
                }
                if ($paidAmount !== null && ($paidAmount <= 0
                    || (int) $order->payment_id !== $paymentId
                    || (int) $order->total_amount + (int) $order->handling_amount !== $paidAmount)) {
                    throw new \RuntimeException('Payment does not match the order.');
                }
                if ((int) $order->status !== Order::STATUS_PENDING) {
                    return [$order, false];
                }

                $order->status = Order::STATUS_PROCESSING;
                $order->paid_at = now()->timestamp;
                $order->callback_no = $callbackNo;
                if (!$order->save()) {
                    throw new \RuntimeException('Failed to save order status.');
                }

                return [$order, true];
            });

            $this->order = $order;

            if ($shouldDispatch) {
                OrderHandleJob::dispatchSync($order->trade_no);
            }
        } catch (\Exception $e) {
            Log::error($e);
            return false;
        }
        return true;
    }

    public function cancel(string $source = 'user'): bool
    {
        try {
            $cancelledOrder = DB::transaction(function () use ($source) {
                $order = $this->lockCurrentOrderWhenStatus(Order::STATUS_PENDING);
                if (!$order) {
                    return null;
                }

                HookManager::call('order.cancel.before', $order);

                $buyer = User::whereKey($order->user_id)->lockForUpdate()->first();
                $order->cancelled_at = time();
                $order->cancel_source = $source;
                $order->cancel_plan_id = $buyer?->plan_id;
                $order->cancel_expired_at = $buyer?->expired_at;
                $order->status = Order::STATUS_CANCELLED;
                if (!$order->save()) {
                    throw new \RuntimeException('Failed to save order status.');
                }
                if ($order->balance_amount) {
                    $userService = new UserService();
                    if (!$userService->addBalance($order->user_id, $order->balance_amount)) {
                        throw new \RuntimeException('Failed to add balance.');
                    }
                }

                return $order;
            });

            if (!$cancelledOrder) {
                return false;
            }

            $this->order = $cancelledOrder;
            HookManager::call('order.cancel.after', $cancelledOrder);
            return true;
        } catch (\Exception $e) {
            Log::error($e);
            return false;
        }
    }

    /** Stage the entitlement and return whether this order needs one traffic reset. */
    private function applyPurchase(Order $order, Plan $plan): bool
    {
        $user = $this->user;
        $period = PlanService::getPeriodKey((string) $order->period);
        $type = (int) $order->type;
        $now = now()->timestamp;
        $previousExpiry = $user->expired_at;
        if ($period === Plan::PERIOD_RESET_TRAFFIC && (int) $user->plan_id !== (int) $plan->id) {
            throw new \RuntimeException('流量包与当前套餐不匹配，需核对订单');
        }
        $user->setRelation('plan', $plan);
        $user->speed_limit = $plan->speed_limit;
        $user->device_limit = $plan->device_limit;
        if ($period === Plan::PERIOD_RESET_TRAFFIC) {
            return true;
        }
        if ($type === Order::TYPE_RENEWAL && $order->cycle_terms) {
            return app(SubscriptionCycleService::class)->applyRenewal($order, $user, $plan);
        }

        $user->plan_id = $plan->id;
        $user->group_id = $plan->group_id;
        $user->transfer_enable = $plan->transfer_enable * 1073741824;
        if ($user->cycle_schedule !== null) {
            $user->cycle_schedule = null;
        }
        if ($period === Plan::PERIOD_ONETIME) {
            // Each paid order replaces the quota, even for consecutive purchases.
            $user->expired_at = null;
            return true;
        }

        $months = self::STR_TO_TIME[$period] ?? throw new ApiException('无效的套餐周期');
        $start = $type === Order::TYPE_UPGRADE ? $now : max($now, (int) $previousExpiry);
        if ($type !== Order::TYPE_RENEWAL
            && (admin_setting('advance_cycle_enable', false)
                || (int) admin_setting('renew_order_event_id', 0) === SubscriptionCycleService::USER_CHOICE)
            && app(TrafficResetService::class)->getEffectiveResetMethod($plan) === Plan::RESET_TRAFFIC_MONTHLY) {
            $day = SubscriptionPeriods::date($start)->day;
            $end = SubscriptionPeriods::add($start, $months, $day);
            $user->cycle_schedule = ['plan_id' => (int) $plan->id, 'day' => $day, 'expiry' => $end];
            $order->cycle_terms = ['start' => $start, 'end' => $end, 'restart' => true];
            $user->expired_at = $end;
        } else {
            $user->expired_at = Carbon::createFromTimestamp($start)->addMonths($months)->timestamp;
        }
        return match ($type) {
            Order::TYPE_NEW_PURCHASE => true,
            Order::TYPE_UPGRADE => (int) admin_setting('change_order_event_id', 0) === 1,
            Order::TYPE_RENEWAL => $previousExpiry <= $now || (int) admin_setting('renew_order_event_id', 0) === 1,
            default => false,
        };
    }

    protected function applyCoupon(string $couponCode): void
    {
        $couponService = new CouponService($couponCode);
        if (!$couponService->use($this->order)) {
            throw new ApiException(__('Coupon failed'));
        }
        $this->order->coupon_id = $couponService->getId();
    }

    /**
     * Summary of handleUserBalance
     * @param User $user
     * @param UserService $userService
     * @return void
     */
    protected function handleUserBalance(User $user, UserService $userService): void
    {
        $remainingBalance = $user->balance - $this->order->total_amount;

        if ($remainingBalance >= 0) {
            if (!$userService->addBalance($this->order->user_id, -$this->order->total_amount)) {
                throw new ApiException(__('Insufficient balance'));
            }
            $this->order->balance_amount = $this->order->total_amount;
            $this->order->total_amount = 0;
        } else {
            if (!$userService->addBalance($this->order->user_id, -$user->balance)) {
                throw new ApiException(__('Insufficient balance'));
            }
            $this->order->balance_amount = $user->balance;
            $this->order->total_amount = $this->order->total_amount - $user->balance;
        }
    }
}
