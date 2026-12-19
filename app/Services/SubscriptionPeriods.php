<?php

namespace App\Services;

use App\Models\Order;
use App\Models\User;
use Carbon\Carbon;

/** Reconstruct paid time for plan changes and early use from the same order history. */
final class SubscriptionPeriods
{
    public static function date(int $timestamp): Carbon
    {
        return Carbon::createFromTimestamp($timestamp, config('app.timezone'));
    }

    public static function add(int $start, int $months, int $day): int
    {
        $end = self::date($start)->addMonthsNoOverflow($months);
        return $end->day(min($day, $end->daysInMonth))->timestamp;
    }

    public static function paidValue(Order $order): int
    {
        return max(0, (int) $order->total_amount + (int) $order->balance_amount
            + (int) $order->surplus_amount - (int) $order->surplus_credit);
    }

    public static function active(User $user): array
    {
        $orders = Order::where('user_id', $user->id)->where('plan_id', $user->plan_id)
            ->where('status', Order::STATUS_COMPLETED)
            // A native site can still be serving the previous schema during an upgrade.
            ->orderByRaw('COALESCE(paid_at, created_at)')->orderBy('id')->get();
        $schedule = $user->cycle_schedule;
        $adjustments = ($schedule['plan_id'] ?? null) === (int) $user->plan_id ? ($schedule['periods'] ?? []) : [];
        $rebased = false;
        $periods = [];
        $end = 0;
        foreach ($orders as $source) {
            $months = OrderService::STR_TO_TIME[PlanService::getPeriodKey($source->period)] ?? 0;
            if (!$months) {
                continue;
            }

            $id = $source->id;
            $value = self::paidValue($source);
            $terms = $source->cycle_terms;
            if (isset($adjustments[$id])) {
                // Keep the original order and its price intact. Only unconsumed
                // months survive, valued at that order's own discounted rate.
                $part = $adjustments[$id];
                // MySQL can return JSON object keys in a different order.
                if (!$rebased) {
                    $periods = [];
                    $rebased = true;
                }
                $start = $part['start'];
                $end = $part['end'];
                $value *= $part['months'] / $months;
                $months = $part['months'];
            } elseif (isset($terms['start'], $terms['end'])) {
                if ($terms['restart']) {
                    $periods = [];
                }
                $start = $terms['start'];
                $end = $terms['end'];
            } else {
                $paidAt = (int) ($source->paid_at ?: $source->created_at);
                if ($paidAt >= $end || in_array((int) $source->type, [Order::TYPE_NEW_PURCHASE, Order::TYPE_UPGRADE], true)) {
                    $end = $paidAt;
                    $periods = [];
                }
                $start = $end;
                // Preserve the original time valuation for pre-existing orders.
                $end = Carbon::createFromTimestamp($start)->addMonths($months)->timestamp;
            }
            $periods[] = compact('start', 'end', 'id', 'value', 'months');
        }
        return $periods;
    }

    /** A complete prepaid month must not gain value when moved out of February. */
    public static function forCredit(User $user): array
    {
        $periods = self::active($user);
        $schedule = $user->cycle_schedule;
        if (empty($schedule['periods']) || $schedule['plan_id'] !== (int) $user->plan_id) {
            return $periods;
        }
        $segments = [];
        foreach ($periods as $period) {
            if (!isset($schedule['periods'][$period['id']]) || $period['months'] === 1) {
                $segments[] = $period;
                continue;
            }
            $start = $period['start'];
            for ($i = 1; $i <= $period['months']; $i++) {
                $end = self::add($period['start'], $i, $schedule['day']);
                $segments[] = [
                    'start' => $start, 'end' => $end, 'id' => $period['id'],
                    'value' => $period['value'] / $period['months'],
                ];
                $start = $end;
            }
        }
        return $segments;
    }

    /** Return the unused months by order. Never turn a gifted extension into a paid month. */
    public static function advance(User $user, int $next, int $now): ?array
    {
        $expiry = self::date((int) $user->expired_at);
        $reset = self::date($next);
        $months = ($expiry->year - $reset->year) * 12 + $expiry->month - $reset->month;
        if ($months < 1 || self::add($next, $months, $user->monthlyResetDay($expiry->day)) !== $expiry->timestamp) {
            return null;
        }

        $day = self::date($now)->day;
        $newExpiry = self::add($now, $months, $day);
        if ($newExpiry >= $expiry->timestamp) {
            return null;
        }

        $remaining = $months;
        $cursor = $expiry->timestamp;
        $parts = [];
        $periods = self::active($user);
        if (array_sum(array_column($periods, 'months')) <= $months) {
            return null;
        }
        foreach (array_reverse($periods) as $period) {
            // Legacy order activation can lag payment by a few seconds.
            if (abs($period['end'] - $cursor) > 60) {
                return null;
            }
            $take = min($remaining, $period['months']);
            $remaining -= $take;
            $parts[$period['id']] = [
                'start' => $remaining ? self::add($now, $remaining, $day) : $now,
                'end' => self::add($now, $remaining + $take, $day),
                'months' => $take,
            ];
            $cursor = $period['start'];
            if (!$remaining) {
                break;
            }
        }
        if ($remaining || $cursor > $next + 60) {
            return null;
        }

        return [
            'plan_id' => (int) $user->plan_id, 'expiry' => $newExpiry, 'day' => $day,
            'periods' => array_reverse($parts, true),
        ];
    }
}
