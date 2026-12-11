<?php

namespace Plugin\Mgate;

use App\Services\Plugin\AbstractPlugin;
use App\Contracts\PaymentInterface;
use App\Exceptions\ApiException;
use Curl\Curl;

class Plugin extends AbstractPlugin implements PaymentInterface
{
    public function boot(): void
    {
        $this->filter('available_payment_methods', function ($methods) {
            if ($this->getConfig('enabled', true)) {
                $methods['MGate'] = [
                    'name' => $this->getConfig('display_name', 'MGate'),
                    'icon' => $this->getConfig('icon', '🏛️'),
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
            'mgate_url' => [
                'label' => 'API地址',
                'type' => 'string',
                'required' => true,
                'description' => 'MGate支付网关API地址'
            ],
            'mgate_app_id' => [
                'label' => 'APP ID',
                'type' => 'string',
                'required' => true,
                'description' => 'MGate应用标识符'
            ],
            'mgate_app_secret' => [
                'label' => 'App Secret',
                'type' => 'string',
                'required' => true,
                'description' => 'MGate应用密钥'
            ],
            'mgate_paid_status_field' => [
                'label' => '已签名的支付状态字段',
                'type' => 'string',
                'description' => '按网关文档填写，如 trade_status。未配置时默认人工复核。仅限已单独启用成功通知兼容模式的渠道可同时留空两项。'
            ],
            'mgate_paid_status_value' => [
                'label' => '已结算状态值',
                'type' => 'string',
                'description' => '须与网关定义的最终成功状态完全一致。'
            ],
            'mgate_source_currency' => [
                'label' => '源货币',
                'type' => 'string',
                'description' => '默认CNY，源货币类型'
            ]
        ];
    }

    public function pay($order): array
    {
        $params = [
            'out_trade_no' => $order['trade_no'],
            'total_amount' => $order['total_amount'],
            'notify_url' => $order['notify_url'],
            'return_url' => $order['return_url']
        ];

        if ($this->getConfig('mgate_source_currency')) {
            $params['source_currency'] = $this->getConfig('mgate_source_currency');
        }

        $params['app_id'] = $this->getConfig('mgate_app_id');
        ksort($params);
        $str = http_build_query($params) . $this->getConfig('mgate_app_secret');
        $params['sign'] = md5($str);

        $curl = new Curl();
        $curl->setUserAgent('MGate');
        if (strtolower((string) parse_url($this->getConfig('mgate_url'), PHP_URL_SCHEME)) !== 'https') {
            throw new ApiException('MGate 支付网关必须使用 HTTPS');
        }
        $curl->setOpt(CURLOPT_SSL_VERIFYPEER, true);
        $curl->setOpt(CURLOPT_SSL_VERIFYHOST, 2);
        $curl->post($this->getConfig('mgate_url') . '/v1/gateway/fetch', http_build_query($params));
        $result = $curl->response;

        if (!$result) {
            throw new ApiException('网络异常');
        }

        if ($curl->error) {
            if (isset($result->errors)) {
                $errors = (array) $result->errors;
                throw new ApiException($errors[array_keys($errors)[0]][0]);
            }
            if (isset($result->message)) {
                throw new ApiException($result->message);
            }
            throw new ApiException('未知错误');
        }

        $curl->close();

        if (!isset($result->data->trade_no)) {
            throw new ApiException('接口请求失败');
        }

        return [
            'type' => 1,
            'data' => $result->data->pay_url
        ];
    }

    public function notify($params): array|bool
    {
        $secret = $this->getConfig('mgate_app_secret');
        if (!is_string($secret) || trim($secret) === '' || !is_array($params)) {
            return false;
        }
        foreach ($params as $value) {
            if (!is_string($value) && !is_int($value)) {
                return false;
            }
        }
        if (!is_string($params['sign'] ?? null)
            || !is_string($params['out_trade_no'] ?? null) || trim($params['out_trade_no']) === ''
            || !is_string($params['trade_no'] ?? null) || trim($params['trade_no']) === '') {
            return false;
        }

        $sign = $params['sign'];
        unset($params['sign']);
        ksort($params);
        reset($params);
        $str = http_build_query($params) . $secret;

        if (!hash_equals(md5($str), $sign)) {
            return false;
        }

        $result = ['trade_no' => $params['out_trade_no'], 'callback_no' => $params['trade_no']];
        if (isset($params['app_id']) && (string) $params['app_id'] !== (string) $this->getConfig('mgate_app_id')) {
            return false;
        }
        $field = trim((string) $this->getConfig('mgate_paid_status_field'));
        $paid = trim((string) $this->getConfig('mgate_paid_status_value'));
        // Some original MGate merchants receive signed notifications only on success.
        // Enable that contract explicitly for one payment channel. Keep strict mode elsewhere.
        $legacyId = (string) config('services.mgate.success_only_payment_id');
        $legacy = $field === '' && $paid === '' && ctype_digit($legacyId)
            && (int) $legacyId > 0 && $legacyId === (string) $this->getConfig('id');
        if ($legacy) {
            foreach ($params as $key => $value) {
                $key = strtolower((string) $key);
                if (preg_match('/refund|chargeback|reversal/', $key)) {
                    return $result + ['review_reason' => 'MGate 通知含退款或撤销信息，请核对网关'];
                }
                if (!preg_match('/status|state|paid|success|result/', $key)) {
                    continue;
                }
                $state = strtolower(trim((string) $value));
                if (in_array($state, ['pending', 'unpaid', 'waiting', 'failed', 'cancelled', 'canceled', 'expired', 'closed', 'false'], true)) {
                    return ['ignored' => true];
                }
                if (!in_array($state, ['paid', 'settled', 'trade_success', 'trade_finished', 'success', 'succeeded', 'completed'], true)) {
                    return $result + ['review_reason' => 'MGate 回调包含未确认的支付状态，请核对网关'];
                }
            }
            $currency = strtoupper(trim((string) $this->getConfig('mgate_source_currency')) ?: 'CNY');
            foreach (['source_currency', 'currency'] as $key) {
                if (isset($params[$key]) && strtoupper(trim((string) $params[$key])) !== $currency) {
                    return $result + ['review_reason' => 'MGate 账单币种不符'];
                }
            }
            // The original callback may contain only the two signed trade numbers.
            // Never invent a paid amount. Cancelled orders stay subject to manual review.
            if (!array_key_exists('total_amount', $params)) {
                if (array_intersect(['amount', 'money', 'paid_amount', 'total_fee'], array_keys($params))) {
                    return $result + ['review_reason' => 'MGate 金额字段无法按账单金额核对'];
                }
                return $result;
            }
        } else {
            if ($field === '' || $paid === '') {
                $result['review_reason'] = 'MGate 缺少可核对的已签名结算状态';
                return $result;
            }
            if (!array_key_exists($field, $params)) {
                return false;
            }
            if ((string) $params[$field] !== $paid) {
                return ['ignored' => true];
            }
        }

        // Match the signed invoice total in the same minor units used by pay().
        $amount = filter_var($params['total_amount'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $currency = strtoupper(trim((string) $this->getConfig('mgate_source_currency')) ?: 'CNY');
        if ($amount === false || (isset($params['source_currency']) && strtoupper((string) $params['source_currency']) !== $currency)) {
            return $result + ['review_reason' => 'MGate 缺少可核对的已签名账单金额或币种不符'];
        }
        return $result + ['invoice_amount' => $amount];
    }
}
