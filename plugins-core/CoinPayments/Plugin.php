<?php

namespace Plugin\CoinPayments;

use App\Services\Plugin\AbstractPlugin;
use App\Contracts\PaymentInterface;
use App\Exceptions\ApiException;
use App\Services\GatewayReceiptService;

class Plugin extends AbstractPlugin implements PaymentInterface
{
    public function boot(): void
    {
        $this->filter('available_payment_methods', function($methods) {
            if ($this->getConfig('enabled', true)) {
                $methods['CoinPayments'] = [
                    'name' => $this->getConfig('display_name', 'CoinPayments'),
                    'icon' => $this->getConfig('icon', '💰'),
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
            'coinpayments_merchant_id' => [
                'label' => 'Merchant ID',
                'type' => 'string',
                'required' => true,
                'description' => '商户 ID，填写您在 Account Settings 中得到的 ID'
            ],
            'coinpayments_ipn_secret' => [
                'label' => 'IPN Secret',
                'type' => 'string',
                'required' => true,
                'description' => '通知密钥，填写您在 Merchant Settings 中自行设置的值'
            ],
            'coinpayments_currency' => [
                'label' => '货币代码',
                'type' => 'string',
                'required' => true,
                'description' => '填写您的货币代码（大写），建议与 Merchant Settings 中的值相同'
            ]
        ];
    }

    public function pay($order): array
    {
        $parseUrl = parse_url($order['return_url']);
        $port = isset($parseUrl['port']) ? ":{$parseUrl['port']}" : '';
        $successUrl = "{$parseUrl['scheme']}://{$parseUrl['host']}{$port}";

        $params = [
            'cmd' => '_pay_simple',
            'reset' => 1,
            'merchant' => $this->getConfig('coinpayments_merchant_id'),
            'item_name' => $order['trade_no'],
            'item_number' => $order['trade_no'],
            'want_shipping' => 0,
            'currency' => $this->getConfig('coinpayments_currency'),
            'amountf' => sprintf('%.2f', $order['total_amount'] / 100),
            'success_url' => $successUrl,
            'cancel_url' => $order['return_url'],
            'ipn_url' => $order['notify_url']
        ];

        $params_string = http_build_query($params);

        return [
            'type' => 1,
            'data' => 'https://www.coinpayments.net/index.php?' . $params_string
        ];
    }

    public function notify($params): array
    {
        // The IPN signature covers the original form body, including its field order.
        // Never merge unsigned query parameters into the verified payload.
        $body = request()->getContent();
        $secret = trim((string) $this->getConfig('coinpayments_ipn_secret'));
        $signature = request()->header('HMAC', '');
        if ($secret === '' || $body === '' || !hash_equals(hash_hmac('sha512', $body, $secret), $signature)) {
            throw new ApiException('HMAC signature does not match', 400);
        }
        parse_str($body, $ipn);
        $merchant = trim((string) $this->getConfig('coinpayments_merchant_id'));
        if ($merchant === '' || ($ipn['merchant'] ?? null) !== $merchant || ($ipn['ipn_mode'] ?? null) !== 'hmac') {
            throw new ApiException('Invalid merchant or IPN mode', 400);
        }
        $status = filter_var($ipn['status'] ?? null, FILTER_VALIDATE_INT);
        if ($status === false) {
            throw new ApiException('Invalid IPN status', 400);
        }
        if ($status < 100 && $status !== 2) {
            return ['ignored' => true];
        }
        $result = [
            'trade_no' => $ipn['item_number'] ?? null,
            'callback_no' => $ipn['txn_id'] ?? null,
            'custom_result' => 'IPN OK',
        ];
        $currency = strtoupper(trim((string) $this->getConfig('coinpayments_currency')));
        $amount = GatewayReceiptService::cnyCents($ipn['amount1'] ?? null);
        if (!$amount || $currency === '' || ($ipn['currency1'] ?? null) !== $currency) {
            return $result + ['review_reason' => 'CoinPayments 原始币种或账单金额无法核对'];
        }
        // The original invoice amount is not proof of the exact amount received on a late payment.
        return $result + ['invoice_amount' => $amount];
    }
}
