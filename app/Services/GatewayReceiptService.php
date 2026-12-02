<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class GatewayReceiptService
{
    /** Gateway fiat amounts use decimal strings and are never rounded up. */
    public static function cnyCents(mixed $amount): ?int
    {
        if ((!is_string($amount) && !is_int($amount)) ||
            !preg_match('/^(\d{1,10})(?:\.(\d{1,2})0*)?$/D', (string) $amount, $parts)) {
            return null;
        }
        return ((int) $parts[1]) * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
    }

    /** Returns the order only for the transaction that first schedules fulfilment. */
    public function receive(string $tradeNo, string $callbackNo, int $channel, ?int $amount,
        ?string $reviewReason = null, ?int $invoiceAmount = null): ?Order
    {
        if ($callbackNo === '' || mb_strlen($callbackNo) > 255 || ($amount !== null && $amount <= 0)) {
            throw new ApiException('支付流水无效');
        }

        return DB::transaction(function () use ($tradeNo, $callbackNo, $channel, $amount, $reviewReason, $invoiceAmount) {
            $order = Order::where('trade_no', $tradeNo)->lockForUpdate()->firstOrFail();
            $key = ['payment_id' => $channel, 'callback_no' => $callbackNo];
            $receipts = DB::table('v2_payment_receipt');
            $inserted = $receipts->insertOrIgnore($key + [
                'order_id' => $order->id, 'trade_no' => $order->trade_no, 'amount' => $amount,
                'state' => 'applied', 'received_at' => time(),
            ]);
            $receipt = $receipts->where($key)->lockForUpdate()->first();
            if (!$receipt || $receipt->order_id != $order->id || $receipt->amount != $amount) {
                throw new ApiException('支付流水与已登记记录冲突');
            }
            if (!$inserted) {
                return null;
            }

            $status = (int) $order->status;
            // Acquire the buyer before any non-locking order lookup establishes an InnoDB snapshot.
            $buyer = in_array($status, [Order::STATUS_PENDING, Order::STATUS_CANCELLED], true)
                ? User::whereKey($order->user_id)->lockForUpdate()->first() : null;
            $reason = null;
            if ((int) $order->payment_id !== $channel) {
                $reason = '支付渠道与订单不一致';
            } elseif ($reviewReason !== null) {
                $reason = $reviewReason;
            } elseif ($invoiceAmount !== null && $invoiceAmount !== (int) $order->total_amount + (int) $order->handling_amount) {
                $reason = '支付账单面额与订单不一致';
            } elseif ($amount !== null && $amount !== (int) $order->total_amount + (int) $order->handling_amount) {
                $reason = '实收金额与订单不一致';
            } elseif (Order::where('payment_id', $channel)->where('callback_no', $callbackNo)
                ->where('id', '<>', $order->id)->exists()) {
                $reason = '此渠道流水已用于其他历史订单';
            } elseif ($status === Order::STATUS_CANCELLED) {
                $reason = $this->latePaymentConflict($order, $buyer, $amount);
                if ($reason === null && $order->balance_amount > 0) {
                    $buyer->decrement('balance', (int) $order->balance_amount);
                }
            } elseif ($status === Order::STATUS_PENDING && (!$buyer || $buyer->banned)) {
                $reason = '付款用户已删除或停用';
            } elseif ($status !== Order::STATUS_PENDING) {
                if ($order->callback_no === $callbackNo) {
                    return null; // Callback originally processed before the receipts migration.
                }
                $reason = '订单已有其他付款或已完成处理';
            }

            if ($reason !== null) {
                DB::table('v2_payment_receipt')->where('id', $receipt->id)
                    ->update(['state' => 'review', 'reason' => $reason]);
                return null;
            }

            $order->status = Order::STATUS_PROCESSING;
            $order->paid_at = time();
            $order->callback_no = $callbackNo;
            $order->saveOrFail();
            return $order;
        }, 3);
    }

    private function latePaymentConflict(Order $order, ?User $buyer, ?int $amount): ?string
    {
        if ($amount === null || !$order->cancelled_at || !in_array($order->cancel_source, ['user', 'timeout'], true)) {
            return '缺少已核实金额、历史取消记录，或由管理员取消';
        }
        if (!$buyer || $buyer->banned || $buyer->plan_id != $order->cancel_plan_id
            || $buyer->expired_at != $order->cancel_expired_at) {
            return '用户状态或套餐已变更';
        }
        if (Order::where('user_id', $buyer->id)->where('id', '>', $order->id)->exists()) {
            return '用户已创建新订单';
        }
        if ($order->coupon_id) {
            return '原订单使用优惠券，需确认使用名额';
        }
        if ($order->surplus_amount || $order->surplus_credit || $order->surplus_order_ids) {
            return '原订单涉及套餐折抵，需核对剩余权益';
        }
        if ((int) $buyer->balance < (int) $order->balance_amount) {
            return '已退回的订单余额不足以重新扣回';
        }
        $plan = Plan::whereKey($order->plan_id)->lockForUpdate()->first();
        if (!$plan || (!$plan->sell && $buyer->plan_id != $plan->id)) {
            return '原套餐已停售或删除';
        }
        try {
            (new PlanService($plan))->validatePurchase($buyer, $order->period);
        } catch (ApiException $e) {
            return $e->getMessage();
        }
        if ($plan->capacity_limit !== null && $buyer->plan_id != $plan->id) {
            // Pending payments on a limited plan currently do not reserve stock.
            return '限量套餐需核实现有订单名额';
        }
        return null;
    }
}
