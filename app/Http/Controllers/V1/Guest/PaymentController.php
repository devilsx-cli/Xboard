<?php

namespace App\Http\Controllers\V1\Guest;

use App\Http\Controllers\Controller;
use App\Jobs\OrderHandleJob;
use App\Services\GatewayReceiptService;
use App\Services\PaymentService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Services\Plugin\HookManager;

class PaymentController extends Controller
{
    public function notify($method, $uuid, Request $request)
    {
        HookManager::call('payment.notify.before', [$method, $uuid, $request]);
        try {
            $paymentService = new PaymentService($method, null, $uuid);
            $verify = $paymentService->notify($request->input());
            if ($verify === ['ignored' => true]) {
                return 'success';
            }
            if (!is_array($verify) || !is_scalar($verify['trade_no'] ?? null) || !is_scalar($verify['callback_no'] ?? null)
                || (isset($verify['paid_amount']) && !is_int($verify['paid_amount'])
                    && !(is_string($verify['paid_amount']) && ctype_digit($verify['paid_amount'])))) {
                HookManager::call('payment.notify.failed', [$method, $uuid, $request]);
                return $this->fail([422, 'verify error']);
            }
            HookManager::call('payment.notify.verified', $verify);
            $paidAmount = $verify['paid_amount'] ?? null;
            try {
                $order = app(GatewayReceiptService::class)->receive(
                    $verify['trade_no'], $verify['callback_no'], $paymentService->getPaymentId(), $paidAmount,
                    $verify['review_reason'] ?? null, $verify['invoice_amount'] ?? null
                );
            } catch (ModelNotFoundException) {
                return $this->fail([400, 'handle error']);
            }
            if ($order) {
                OrderHandleJob::dispatchSync($order->trade_no);
                HookManager::call('payment.notify.success', $order->fresh());
            }
            return (isset($verify['custom_result']) ? $verify['custom_result'] : 'success');
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, 'fail']);
        }
    }
}
