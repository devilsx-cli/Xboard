<?php

namespace Tests\Feature;

use App\Jobs\SendTelegramJob;
use App\Models\User;
use App\Services\Plugin\HookManager;
use App\Services\TicketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Plugin\Telegram\Plugin;
use Tests\TestCase;

class TelegramTicketNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_ticket_hook_sends_escaped_html_with_a_bounded_body(): void
    {
        Queue::fake();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
        Http::preventStrayRequests();
        admin_setting(['telegram_bot_token' => '123456:synthetic-test-token']);
        $this->app->instance('request', Request::create('/', server: ['REMOTE_ADDR' => '2001:db8::1']));

        User::create([
            'email' => 'recipient@example.test',
            'password' => bcrypt('fixture'),
            'uuid' => '2774e185-c6af-43ba-941d-74b01cfe11ab',
            'token' => str_repeat('a', 32),
            'is_admin' => 1,
            'telegram_id' => 123456,
        ]);
        $customer = User::create([
            'email' => 'ticket_user@example.test',
            'password' => bcrypt('fixture'),
            'uuid' => 'c7153c93-655e-440a-af46-c5fa36fc0411',
            'token' => str_repeat('b', 32),
        ]);
        $subject = '问题 _[*] `<主题>&';
        $body = str_repeat("正文 `<tag>& _[*] 🙂\n", 400);
        $ticket = (new TicketService())->createTicket($customer->id, $subject, 0, $body);

        (new Plugin('telegram'))->boot();
        HookManager::call('ticket.create.after', $ticket);

        Queue::assertPushed(SendTelegramJob::class, 1);
        $job = Queue::pushed(SendTelegramJob::class)->sole();
        unserialize(serialize($job))->handle();

        Http::assertSentCount(1);
        Http::assertSent(function (HttpRequest $request) use ($ticket, $subject) {
            $this->assertSame('POST', $request->method());
            $this->assertStringEndsWith('/sendMessage', $request->url());
            $this->assertSame('HTML', $request['parse_mode']);
            $this->assertSame(123456, $request['chat_id']);
            $this->assertStringContainsString("<b>工单提醒</b> #{$ticket->id}", $request['text']);
            $this->assertStringContainsString(e($subject), $request['text']);
            $this->assertStringContainsString('正文 `&lt;tag&gt;&amp; _[*]', $request['text']);
            $this->assertStringEndsWith('…</code>', $request['text']);
            $this->assertLessThanOrEqual(4096, mb_strlen(html_entity_decode(strip_tags($request['text']), ENT_QUOTES, 'UTF-8'), 'UTF-8'));
            return true;
        });
        $this->assertSame($body, $ticket->messages()->sole()->message);
    }

    public function test_existing_telegram_jobs_still_use_markdown(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
        Http::preventStrayRequests();

        $job = new SendTelegramJob(123456, 'legacy_text');
        unserialize(serialize($job))->handle();

        Http::assertSentCount(1);
        Http::assertSent(fn (HttpRequest $request) => $request['parse_mode'] === 'markdown'
            && $request['text'] === 'legacy\\_text');
    }
}
