<?php

namespace Plugin\Btcpay;

use App\Services\Plugin\AbstractPlugin;
use App\Contracts\PaymentInterface;
use App\Services\GatewayReceiptService;
use App\Exceptions\ApiException;

class Plugin extends AbstractPlugin implements PaymentInterface
{
    public function boot(): void
    {
        $this->filter('available_payment_methods', function($methods) {
            if ($this->getConfig('enabled', true)) {
                $methods['BTCPay'] = [
                    'name' => $this->getConfig('display_name', 'BTCPay'),
                    'icon' => $this->getConfig('icon', '₿'),
                    'plugin_code' => $this->getPluginCode(),
                    'type' => 'plugin'
                ];
            }
            return $methods;
        });
    }

    public function form(): array
    {
        return [
            'btcpay_url' => [
                'label' => 'API接口所在网址',
                'type' => 'string',
                'required' => true,
                'description' => '包含最后的斜杠，例如：https://your-btcpay.com/'
            ],
            'btcpay_storeId' => [
                'label' => 'Store ID',
                'type' => 'string',
                'required' => true,
                'description' => 'BTCPay商店标识符'
            ],
            'btcpay_api_key' => [
                'label' => 'API KEY',
                'type' => 'string',
                'required' => true,
                'description' => '个人设置中的API KEY(非商店设置中的)'
            ],
            'btcpay_webhook_key' => [
                'label' => 'WEBHOOK KEY',
                'type' => 'string',
                'required' => true,
                'description' => 'Webhook通知密钥'
            ],
        ];
    }

    public function pay($order): array
    {
        $params = [
            'jsonResponse' => true,
            'amount' => sprintf('%.2f', $order['total_amount'] / 100),
            'currency' => 'CNY',
            'metadata' => [
                'orderId' => $order['trade_no']
            ]
        ];

        $params_string = @json_encode($params);
        $ret_raw = $this->curlPost($this->getConfig('btcpay_url') . 'api/v1/stores/' . $this->getConfig('btcpay_storeId') . '/invoices', $params_string);
        $ret = @json_decode($ret_raw, true);

        if (empty($ret['checkoutLink'])) {
            throw new ApiException("error!");
        }
        
        return [
            'type' => 1,
            'data' => $ret['checkoutLink'],
        ];
    }

    public function notify($params): array
    {
        $payload = request()->getContent();
        $secret = $this->getConfig('btcpay_webhook_key');
        if (!is_string($secret) || trim($secret) === '' ||
            !hash_equals('sha256=' . hash_hmac('sha256', $payload, $secret), (string) request()->header('BTCPay-Sig'))) {
            throw new ApiException('Invalid BTCPay signature', 400);
        }
        $event = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
        if (($event['type'] ?? null) !== 'InvoiceSettled') {
            return ['ignored' => true];
        }
        $id = $event['invoiceId'] ?? '';
        $store = (string) $this->getConfig('btcpay_storeId');
        if (!is_string($id) || !preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $id) || ($event['storeId'] ?? null) !== $store) {
            throw new ApiException('BTCPay invoice or store mismatch', 400);
        }
        $url = rtrim($this->getConfig('btcpay_url'), '/');
        $invoice = \Illuminate\Support\Facades\Http::withToken($this->getConfig('btcpay_api_key'), 'token')
            ->withoutRedirecting()->timeout(10)
            ->get($url . '/api/v1/stores/' . rawurlencode($store) . '/invoices/' . rawurlencode($id))
            ->throw()->json();
        if (($invoice['id'] ?? null) !== $id || ($invoice['storeId'] ?? $store) !== $store ||
            ($invoice['status'] ?? null) !== 'Settled') {
            throw new ApiException('BTCPay invoice settlement unconfirmed', 503);
        }
        $result = [
            'trade_no' => $invoice['metadata']['orderId'] ?? null,
            'callback_no' => $id,
            'invoice_amount' => GatewayReceiptService::cnyCents($invoice['amount'] ?? null),
        ];
        if (($invoice['currency'] ?? null) !== 'CNY' || $result['invoice_amount'] === null ||
            !in_array($invoice['additionalStatus'] ?? null, ['None', 'PaidLate'], true)) {
            $result['review_reason'] = 'BTCPay 账单状态、币种或金额需核对';
        }
        return $result;
    }

    private function curlPost($url, $params = false)
    {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_HEADER, false);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 300);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $params);
        curl_setopt(
            $ch,
            CURLOPT_HTTPHEADER,
            array('Authorization:' . 'token ' . $this->getConfig('btcpay_api_key'), 'Content-Type: application/json')
        );
        $result = curl_exec($ch);
        curl_close($ch);
        return $result;
    }

}
