<?php

namespace Tests\Unit\Services;

use App\Exceptions\ApiException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Plugin\Btcpay\Plugin as Btcpay;
use Plugin\Coinbase\Plugin as Coinbase;
use Plugin\Mgate\Plugin as Mgate;
use Tests\TestCase;

class GatewayWebhookTest extends TestCase
{
    private function signedRequest(array $event, string $header, string $prefix = ''): void
    {
        $body = json_encode($event, JSON_THROW_ON_ERROR) . "\n";
        $request = Request::create('/test', 'POST', [], [], [], [], $body);
        $request->headers->set($header, $prefix . hash_hmac('sha256', $body, 'unit-test'));
        $this->app->instance('request', $request);
    }

    public function test_coinbase_only_confirms_terminal_events_and_distinguishes_invoice_from_received_money(): void
    {
        $plugin = new Coinbase('Coinbase');
        $plugin->setConfig(['coinbase_webhook_key' => 'unit-test']);
        $event = ['type' => 'charge:pending', 'id' => 'evt', 'data' => [
            'metadata' => ['outTradeNo' => 'order'], 'pricing' => ['local' => ['currency' => 'CNY', 'amount' => '9.10']]
        ]];
        $this->signedRequest(['event' => $event], 'X-CC-Webhook-Signature');
        $this->assertSame(['ignored' => true], $plugin->notify([]));
        $event['type'] = 'charge:confirmed';
        $this->signedRequest(['event' => $event], 'X-CC-Webhook-Signature');
        $this->assertSame(['trade_no' => 'order', 'callback_no' => 'evt', 'invoice_amount' => 910], $plugin->notify([]));
        $event['data']['payments'][] = ['status' => 'CONFIRMED', 'value' => ['local' => ['currency' => 'CNY', 'amount' => '9.1000']]];
        $this->signedRequest(['event' => $event], 'X-CC-Webhook-Signature');
        $this->assertSame(910, $plugin->notify([])['paid_amount']);
        $plugin->setConfig([]);
        $this->expectException(ApiException::class);
        $plugin->notify([]);
    }

    public function test_btcpay_queries_settled_invoice_and_flags_partial_payment(): void
    {
        $plugin = new Btcpay('Btcpay');
        $plugin->setConfig(['btcpay_webhook_key' => 'unit-test', 'btcpay_storeId' => 'store',
            'btcpay_api_key' => 'unit-test', 'btcpay_url' => 'https://merchant.example']);
        $event = ['type' => 'InvoiceProcessing', 'invoiceId' => 'invoice', 'storeId' => 'store'];
        $invoice = ['id' => 'invoice', 'storeId' => 'store', 'status' => 'Settled', 'additionalStatus' => 'None',
            'currency' => 'CNY', 'amount' => '9.10', 'metadata' => ['orderId' => 'order']];
        Http::preventStrayRequests();
        Http::fake(['https://merchant.example/api/v1/stores/store/invoices/invoice' => Http::sequence()
            ->push($invoice)->push(array_merge($invoice, ['additionalStatus' => 'PaidPartial']))
            ->push(array_merge($invoice, ['status' => 'Processing']))]);
        $this->signedRequest($event, 'BTCPay-Sig', 'sha256=');
        $this->assertSame(['ignored' => true], $plugin->notify([]));
        Http::assertNothingSent();
        $event['type'] = 'InvoiceSettled';
        $this->signedRequest($event, 'BTCPay-Sig', 'sha256=');
        $this->assertSame(['trade_no' => 'order', 'callback_no' => 'invoice', 'invoice_amount' => 910], $plugin->notify([]));
        $this->assertArrayHasKey('review_reason', $plugin->notify([]));
        $this->expectException(ApiException::class);
        $plugin->notify([]);
    }

    public function test_mgate_signed_status_contract(): void
    {
        $plugin = new Mgate('Mgate');
        $config = ['mgate_app_secret' => 'unit-test', 'mgate_app_id' => 'store'];
        $plugin->setConfig($config);
        $params = ['app_id' => 'store', 'out_trade_no' => 'order', 'status' => 'pending', 'trade_no' => 'receipt'];
        $sign = fn ($p) => $p + ['sign' => md5(http_build_query($p) . 'unit-test')];
        $this->assertArrayHasKey('review_reason', $plugin->notify($sign($params)));
        $plugin->setConfig($config + ['mgate_paid_status_field' => 'status', 'mgate_paid_status_value' => 'settled']);
        $this->assertSame(['ignored' => true], $plugin->notify($sign($params)));
        $params['status'] = 'settled';
        $this->assertSame(['trade_no' => 'order', 'callback_no' => 'receipt'], $plugin->notify($sign($params)));
    }
}
