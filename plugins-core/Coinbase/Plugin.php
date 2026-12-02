<?php

namespace Plugin\Coinbase;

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
                $methods['Coinbase'] = [
                    'name' => $this->getConfig('display_name', 'Coinbase'),
                    'icon' => $this->getConfig('icon', '🪙'),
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
            'coinbase_url' => [
                'label' => '接口地址',
                'type' => 'string',
                'required' => true,
                'description' => 'Coinbase Commerce API地址'
            ],
            'coinbase_api_key' => [
                'label' => 'API KEY',
                'type' => 'string',
                'required' => true,
                'description' => 'Coinbase Commerce API密钥'
            ],
            'coinbase_webhook_key' => [
                'label' => 'WEBHOOK KEY',
                'type' => 'string',
                'required' => true,
                'description' => 'Webhook签名验证密钥'
            ],
        ];
    }

    public function pay($order): array
    {
        $params = [
            'name' => '订阅套餐',
            'description' => '订单号 ' . $order['trade_no'],
            'pricing_type' => 'fixed_price',
            'local_price' => [
                'amount' => sprintf('%.2f', $order['total_amount'] / 100),
                'currency' => 'CNY'
            ],
            'metadata' => [
                "outTradeNo" => $order['trade_no'],
            ],
        ];

        $params_string = http_build_query($params);
        $ret_raw = $this->curlPost($this->getConfig('coinbase_url'), $params_string);
        $ret = @json_decode($ret_raw, true);

        if (empty($ret['data']['hosted_url'])) {
            throw new ApiException("error!");
        }
        
        return [
            'type' => 1,
            'data' => $ret['data']['hosted_url'],
        ];
    }

    public function notify($params): array
    {
        $payload = request()->getContent();
        $secret = $this->getConfig('coinbase_webhook_key');
        if (!is_string($secret) || trim($secret) === '' ||
            !hash_equals(hash_hmac('sha256', $payload, $secret), (string) request()->header('X-CC-Webhook-Signature'))) {
            throw new ApiException('Invalid Coinbase signature', 400);
        }
        $event = json_decode($payload, true, flags: JSON_THROW_ON_ERROR)['event'] ?? [];
        if (($event['type'] ?? null) !== 'charge:confirmed') {
            return ['ignored' => true];
        }
        $charge = $event['data'] ?? [];
        $invoice = $charge['pricing']['local'] ?? [];
        $result = [
            'trade_no' => $charge['metadata']['outTradeNo'] ?? null,
            'callback_no' => $event['id'] ?? null,
            'invoice_amount' => GatewayReceiptService::cnyCents($invoice['amount'] ?? null),
        ];
        if (($invoice['currency'] ?? null) !== 'CNY' || $result['invoice_amount'] === null) {
            $result['review_reason'] = 'Coinbase 账单币种或面额需核对';
        }
        $payments = $charge['payments'] ?? [];
        $total = 0;
        foreach ($payments as $payment) {
            $local = $payment['value']['local'] ?? [];
            $amount = GatewayReceiptService::cnyCents($local['amount'] ?? null);
            if (($payment['status'] ?? null) !== 'CONFIRMED' || ($local['currency'] ?? null) !== 'CNY' || $amount === null) {
                return $result;
            }
            $total += $amount;
        }
        if ($payments && $total > 0) {
            $result['paid_amount'] = $total;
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
            array('X-CC-Api-Key:' . $this->getConfig('coinbase_api_key'), 'X-CC-Version: 2018-03-22')
        );
        $result = curl_exec($ch);
        curl_close($ch);
        return $result;
    }

}
