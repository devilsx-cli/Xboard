<?php

namespace Tests\Feature;

use App\Jobs\SendTelegramJob;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Plugin\HookManager;
use App\Services\TelegramService;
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

    public function test_plain_messages_omit_the_optional_parse_mode(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
        Http::preventStrayRequests();
        (new TelegramService())->sendMessage(123456, 'plain_text');
        Http::assertSent(fn (HttpRequest $request) => !array_key_exists('parse_mode', $request->data())
            && $request['text'] === 'plain_text');
    }

    public function test_ticket_webhook_acknowledges_closed_tickets_and_deduplicates_saved_replies(): void
    {
        Queue::fake();
        $notices = [];
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*' => function (HttpRequest $request) use (&$notices) {
            $notices[] = $request->data();
            return Http::response(['ok' => false, 'description' => 'Bad Request'], 400);
        }]);
        $token = '123456:synthetic-test-token';
        admin_setting(['telegram_bot_token' => $token]);
        $customer = User::create([
            'email' => 'customer@example.test', 'password' => bcrypt('fixture'),
            'uuid' => fake()->uuid(), 'token' => str_repeat('c', 32),
        ]);
        $staff = User::create([
            'email' => 'staff@example.test', 'password' => bcrypt('fixture'),
            'uuid' => fake()->uuid(), 'token' => str_repeat('s', 32),
            'is_staff' => 1, 'telegram_id' => 123456,
        ]);
        $service = new TicketService();
        $closed = $service->createTicket($customer->id, 'closed', 0, 'first');
        $closed->update(['status' => Ticket::STATUS_CLOSED]);
        $open = $service->createTicket($customer->id, 'open', 0, 'second');
        (new Plugin('telegram'))->boot();
        $url = '/api/v1/guest/telegram/webhook?access_token=' . md5($token);
        $deliver = fn (Ticket $ticket, int $id) => $this->postJson($url, [
            'update_id' => 1000 + $id,
            'message' => [
                'message_id' => $id, 'chat' => ['type' => 'private', 'id' => 123456],
                'text' => '客服回复', 'reply_to_message' => ['text' => "📮 工单提醒 #{$ticket->id}"],
            ],
        ])->assertOk();

        $deliver($closed, 1);
        $this->assertStringContainsString('已关闭', $notices[0]['text']);
        $this->assertArrayNotHasKey('parse_mode', $notices[0]);
        $this->assertSame(1, $closed->messages()->count());
        $deliver($open, 2);
        $deliver($open, 2);
        $this->assertSame(2, $open->messages()->count());
        $this->assertEquals($staff->id, $open->fresh()->last_reply_user_id);
        $deliver($open, 3);
        $this->assertSame(3, $open->messages()->count());
        $this->assertCount(3, $notices);
    }
}
