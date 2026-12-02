<?php

namespace App\Console\Commands;

use App\Models\CommissionLog;
use Illuminate\Console\Command;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class CheckCommission extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'check:commission';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = '返佣服务';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle()
    {
        $this->autoCheck();
        $this->autoPayCommission();
    }

    public function autoCheck()
    {
        if ((int)admin_setting('commission_auto_check_enable', 1)) {
            Order::where('commission_status', 0)
                ->where('invite_user_id', '!=', NULL)
                ->where('status', 3)
                ->where('updated_at', '<=', strtotime('-3 day', time()))
                ->update([
                    'commission_status' => 1
                ]);
        }
    }

    public function autoPayCommission()
    {
        Order::where('commission_status', 1)->whereNotNull('invite_user_id')
            ->select('id')->chunkById(200, function ($orders) {
                foreach ($orders as $candidate) {
                    DB::transaction(function () use ($candidate) {
                        $order = Order::whereKey($candidate->id)->where('commission_status', 1)
                            ->whereIn('status', [Order::STATUS_COMPLETED, Order::STATUS_DISCOUNTED])
                            ->lockForUpdate()->first();
                        if (!$order) {
                            return;
                        }
                        // Serialize settlements from the same purchaser, including different orders.
                        $buyer = User::whereKey($order->user_id)->lockForUpdate()->first();
                        $orderCap = (int) round((float) admin_setting('commission_order_cap', 0) * 100);
                        $buyerCap = (int) round((float) admin_setting('commission_buyer_cap', 0) * 100);
                        if (!$buyer || ($orderCap > 0 && $order->commission_balance > $orderCap)) {
                            $order->update(['commission_status' => 3]);
                            return;
                        }
                        $remaining = $buyerCap > 0
                            ? max(0, $buyerCap - (int) CommissionLog::where('user_id', $buyer->id)->sum('get_amount'))
                            : PHP_INT_MAX;
                        $paid = $this->payInviters($order, min($remaining, (int) $order->commission_balance));
                        $order->update(['commission_status' => $paid > 0 ? 2 : 3,
                            'actual_commission_balance' => $paid]);
                    }, 5);
                }
            });
    }

    private function payInviters(Order $order, int $remaining): int
    {
        $shares = (int) admin_setting('commission_distribution_enable', 0)
            ? [admin_setting('commission_distribution_l1'), admin_setting('commission_distribution_l2'),
                admin_setting('commission_distribution_l3')]
            : [100];
        $account = (int) admin_setting('withdraw_close_enable', 0) ? 'balance' : 'commission_balance';
        $id = $order->invite_user_id;
        $seen = [$order->user_id => true];
        $total = 0;
        foreach ($shares as $share) {
            if (!$id || isset($seen[$id]) || $remaining <= 0) {
                break;
            }
            $seen[$id] = true;
            $inviter = User::whereKey($id)->lockForUpdate()->first();
            if (!$inviter) {
                break;
            }
            $id = $inviter->invite_user_id;
            $amount = min($remaining, (int) round($order->commission_balance * (float) $share / 100));
            if ($amount <= 0) {
                continue;
            }
            $inviter->increment($account, $amount);
            CommissionLog::create([
                'invite_user_id' => $inviter->id, 'user_id' => $order->user_id,
                'trade_no' => $order->trade_no, 'order_amount' => $order->total_amount, 'get_amount' => $amount,
            ]);
            $remaining -= $amount;
            $total += $amount;
        }
        return $total;
    }
}
