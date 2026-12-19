<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Order;
use App\Models\Plan;
use App\Models\TrafficResetLog;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class SubscriptionCycleService
{
    public const USER_CHOICE = 2;

    public function __construct(private TrafficResetService $resets) {}

    private function monthly(User $user): bool
    {
        return $user->plan && $this->resets->getEffectiveResetMethod($user->plan) === Plan::RESET_TRAFFIC_MONTHLY;
    }

    private function threshold(): int
    {
        $percent = (int) admin_setting('advance_cycle_percent', 100);
        return $percent >= 50 && $percent <= 100 ? $percent : 100;
    }

    /** Authenticated themes need the policy even when no cycle change is offered. */
    public function previewPolicy(): array
    {
        $mode = (int) admin_setting('renew_order_event_id', 0);
        return [
            'renew_order_event_id' => in_array($mode, [0, 1, self::USER_CHOICE], true) ? $mode : 0,
            'advance_cycle_enable' => (bool) admin_setting('advance_cycle_enable', false),
            'advance_cycle_percent' => $this->threshold(),
        ];
    }

    private function snapshot(User $user, ?string $period): array
    {
        return [
            'user' => $user->id, 'plan' => (int) $user->plan_id, 'period' => $period,
            'expiry' => (int) $user->expired_at, 'next' => $user->next_reset_at ?? $this->resets->calculateNextResetTime($user)?->timestamp,
            'count' => (int) $user->reset_count, 'quota' => (int) $user->transfer_enable,
            'percent' => $this->threshold(), 'plan_gb' => (int) $user->plan->transfer_enable,
        ];
    }

    private function eligibleReset(User $user, int $now): ?int
    {
        if ($user->banned || $user->expired_at <= $now || !$this->monthly($user) || $user->transfer_enable <= 0) {
            return null;
        }
        if ($user->u + $user->d < ceil($user->transfer_enable * $this->threshold() / 100)) {
            return null;
        }
        $next = $this->resets->calculateNextResetTime($user)?->timestamp;
        // Do not consume a cycle while the scheduler owes a reset or the stored
        // schedule differs from the current plan (e.g. an admin adjustment).
        if (!$next || ($user->next_reset_at !== null && $user->next_reset_at !== $next)) {
            return null;
        }
        return $next;
    }

    private function restartAllowed(User $user, string $period, int $now, ?int $next): bool
    {
        $months = OrderService::STR_TO_TIME[$period] ?? 0;
        return $months && $next === (int) $user->expired_at
            && SubscriptionPeriods::add($now, $months, SubscriptionPeriods::date($now)->day) > $user->expired_at;
    }

    private function advanceSchedule(User $user, int $now): ?array
    {
        if (!admin_setting('advance_cycle_enable', false)) {
            return null;
        }
        $next = $this->eligibleReset($user, $now);
        if (!$next || $next >= $user->expired_at) {
            return null;
        }
        return SubscriptionPeriods::advance($user, $next, $now);
    }

    /** A preview never clears usage, reserves credit or creates an order. */
    public function preview(User $user, ?string $period): array
    {
        $now = now()->timestamp;
        $denied = ['eligible' => false];
        if ($period !== null) {
            if ((int) admin_setting('renew_order_event_id', 0) !== self::USER_CHOICE || !isset(OrderService::STR_TO_TIME[$period])) {
                return $denied;
            }
            $next = $this->eligibleReset($user, $now);
            if ($next && $next < $user->expired_at) {
                // A buyer arriving directly at checkout may already own the next month.
                return $denied + [
                    'reason' => 'future_reset', 'old_next_reset_at' => $next,
                    'can_advance' => $this->advanceSchedule($user, $now) !== null
                        && !app(UserService::class)->isNotCompleteOrderByUserId($user->id),
                ];
            }
            if (!$this->restartAllowed($user, $period, $now, $next)) {
                return $denied;
            }
            (new PlanService($user->plan))->validatePurchase($user, $period);
            $months = OrderService::STR_TO_TIME[$period];
            $day = $user->monthlyResetDay(SubscriptionPeriods::date($user->expired_at)->day);
            $normalExpiry = SubscriptionPeriods::add($user->expired_at, $months, $day);
            $newExpiry = SubscriptionPeriods::add($now, $months, SubscriptionPeriods::date($now)->day);
        } else {
            $schedule = $this->advanceSchedule($user, $now);
            if (!$schedule) {
                return $denied;
            }
            $normalExpiry = (int) $user->expired_at;
            $newExpiry = $schedule['expiry'];
        }
        if (app(UserService::class)->isNotCompleteOrderByUserId($user->id)) {
            return $denied + ['reason' => 'pending_order'];
        }
        $state = $this->snapshot($user, $period);
        $proof = ['state' => $state, 'until' => min($now + 300, $state['next'] - 1, SubscriptionPeriods::date($now)->endOfDay()->timestamp)];
        return [
            'eligible' => true, 'action' => $period === null ? 'advance' : 'restart',
            'confirmation' => Crypt::encryptString(json_encode($proof, JSON_THROW_ON_ERROR)),
            'old_expired_at' => (int) $user->expired_at, 'normal_expired_at' => $normalExpiry,
            'old_next_reset_at' => $state['next'],
            'new_expired_at' => $newExpiry, 'new_next_reset_at' => SubscriptionPeriods::add($now, 1, SubscriptionPeriods::date($now)->day),
            'quota' => $period === null ? (int) $user->transfer_enable : (int) $user->plan->transfer_enable * 1073741824,
            'remaining' => max(0, $user->transfer_enable - $user->u - $user->d),
        ];
    }

    private function confirm(User $user, ?string $period, ?string $token): void
    {
        try {
            $proof = json_decode(Crypt::decryptString((string) $token), true);
        } catch (DecryptException) {
            $proof = null;
        }
        if (($proof['until'] ?? 0) < now()->timestamp || ($proof['state'] ?? null) !== $this->snapshot($user, $period)) {
            throw new ApiException('订阅状态已变化或确认已过期，请重新预览');
        }
    }

    public function advance(int $userId, string $token): array
    {
        return DB::transaction(function () use ($userId, $token) {
            $user = User::lockForUpdate()->findOrFail($userId);
            $schedule = $this->advanceSchedule($user, now()->timestamp);
            if (!$schedule || app(UserService::class)->isNotCompleteOrderByUserId($user->id)) {
                throw new ApiException('当前无法提前进入下一周期，请刷新订阅并检查未完成订单');
            }
            $this->confirm($user, null, $token);
            $this->resetAdvancedCycle($user, $schedule);
            return ['expired_at' => $user->expired_at, 'next_reset_at' => $user->next_reset_at];
        });
    }

    /** Called with the buyer locked, before deducting any balance. */
    public function prepare(Order $order, User $user, string $mode, ?string $token): void
    {
        $choice = (int) admin_setting('renew_order_event_id', 0) === self::USER_CHOICE;
        if ($mode === 'extend' && !$choice && !$user->cycle_schedule) {
            return;
        }
        $monthly = $order->type === Order::TYPE_RENEWAL && isset(OrderService::STR_TO_TIME[$order->period])
            && $user->expired_at && $this->monthly($user);
        if ($mode === 'restart') {
            $now = now()->timestamp;
            if (!$choice || !$monthly || !$this->restartAllowed($user, $order->period, $now, $this->eligibleReset($user, $now))) {
                throw new ApiException('当前订单不支持立即生效，请重新预览');
            }
            $this->confirm($user, $order->period, $token);
        }
        if ($monthly && ($choice || $user->cycle_schedule)) {
            $order->cycle_terms = [
                'mode' => $mode, 'state' => $this->snapshot($user, $order->period),
                'reset_on_extend' => !$choice && (int) admin_setting('renew_order_event_id', 0) === 1,
            ];
        }
    }

    /** Apply a recorded choice. OrderService persists it and performs the reset. */
    public function applyRenewal(Order $order, User $user, Plan $plan): bool
    {
        $terms = $order->cycle_terms;
        $now = now()->timestamp;
        if ((int) $user->plan_id !== (int) $order->plan_id || $user->expired_at === null) {
            throw new \RuntimeException('付款前套餐已变更，需人工核对续费订单');
        }
        $expiry = (int) $user->expired_at;
        // If the old subscription has expired, no time can be forfeited.
        // A new reset, extension or admin change invalidates an earlier consent.
        // MySQL JSON objects do not preserve key order. Compare canonical keys.
        $snapshot = $this->snapshot($user, $order->period);
        $original = $terms['state'];
        ksort($original);
        ksort($snapshot);
        $restart = $expiry <= $now || ($terms['mode'] === 'restart'
            && $original === $snapshot
            && $this->restartAllowed($user, $order->period, $now, $this->eligibleReset($user, $now)));
        $start = $restart ? $now : $expiry;
        $day = SubscriptionPeriods::date($start)->day;
        if (!$restart) {
            $day = $user->monthlyResetDay($day);
        }
        $end = SubscriptionPeriods::add($start, OrderService::STR_TO_TIME[$order->period], $day);
        $schedule = ['day' => $day, 'plan_id' => (int) $plan->id, 'expiry' => $end];
        if (!$restart && isset($user->cycle_schedule['periods'])) {
            $schedule['periods'] = $user->cycle_schedule['periods'];
        }

        $order->cycle_terms = $terms + compact('start', 'end', 'restart');
        $user->transfer_enable = $plan->transfer_enable * 1073741824;
        $user->group_id = $plan->group_id;
        $reset = $restart || $terms['reset_on_extend'] || ($user->next_reset_at && $user->next_reset_at <= $now);
        $user->expired_at = $end;
        $user->cycle_schedule = $schedule;
        if (!$reset) {
            $user->next_reset_at = $this->resets->calculateNextResetTime($user)?->timestamp;
        }
        return $reset;
    }

    private function resetAdvancedCycle(User $user, array $schedule): void
    {
        $metadata = [
            'action' => 'advance', 'order_id' => null,
            'old_expired_at' => $user->expired_at, 'old_next_reset_at' => $user->next_reset_at,
            'new_expired_at' => $schedule['expiry'],
        ];
        $user->cycle_schedule = $schedule;
        $user->expired_at = $schedule['expiry'];
        if (!$this->resets->performReset($user, TrafficResetLog::SOURCE_API, $metadata)) {
            throw new ApiException('流量重置未成功，请稍后重试');
        }
    }
}
