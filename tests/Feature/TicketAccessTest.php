<?php

namespace Tests\Feature;

use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use App\Utils\Helper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TicketAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_ticket_detail_only_returns_messages_to_the_owner(): void
    {
        $owner = $this->makeUser('owner@example.test');
        $otherUser = $this->makeUser('other@example.test');
        $ticket = Ticket::create(['user_id' => $owner->id, 'subject' => 'Test ticket', 'level' => 1]);
        TicketMessage::create(['ticket_id' => $ticket->id, 'user_id' => $owner->id, 'message' => 'Owner message']);
        $url = '/api/v1/user/ticket/fetch?id=' . $ticket->id;

        Sanctum::actingAs($otherUser);
        $this->getJson($url)->assertStatus(400)->assertJsonMissing(['message' => 'Owner message']);

        Sanctum::actingAs($owner);
        $this->getJson($url)->assertOk()->assertJsonFragment(['message' => 'Owner message']);
    }

    public function test_rolling_quota_counts_closed_tickets_and_releases_at_24_hours(): void
    {
        $buyer = $this->makeUser('tickets@example.test');
        $other = $this->makeUser('other@example.test');
        Sanctum::actingAs($buyer);
        $payload = ['subject' => '协助', 'level' => 1, 'message' => '工单内容'];
        $ids = [];
        $this->travelTo(now()->startOfMinute());
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/v1/user/ticket/save', $payload)->assertOk();
            $id = Ticket::where('user_id', $buyer->id)->max('id');
            $this->postJson('/api/v1/user/ticket/close', ['id' => $id])->assertOk();
            $ids[] = $id;
        }
        $this->postJson('/api/v1/user/ticket/save', $payload)->assertStatus(429);
        Sanctum::actingAs($other);
        $this->postJson('/api/v1/user/ticket/save', $payload)->assertOk();
        Sanctum::actingAs($buyer);
        Ticket::whereKey($ids[0])->update(['created_at' => now()->timestamp - 86400]);
        $this->postJson('/api/v1/user/ticket/save', $payload)->assertOk();
        $this->assertEquals(4, Ticket::where('user_id', $buyer->id)->count());
        $latest = Ticket::where('user_id', $buyer->id)->max('id');
        $this->postJson('/api/v1/user/ticket/close', ['id' => $latest])->assertOk();
        admin_setting(['ticket_daily_limit' => 0]);
        $this->postJson('/api/v1/user/ticket/save', $payload)->assertOk();
        $this->postJson('/api/v1/user/ticket/save', $payload)->assertStatus(400);
    }

    public function test_admin_email_search_includes_both_open_and_closed_tickets(): void
    {
        $buyer = $this->makeUser('history@example.test');
        $admin = $this->makeUser('staff@example.test');
        $admin->update(['is_admin' => 1]);
        foreach ([[$buyer, 0], [$admin, 0], [$buyer, 1]] as [$user, $status]) {
            Ticket::create(['user_id' => $user->id, 'subject' => '工单', 'level' => 1, 'status' => $status]);
        }
        Sanctum::actingAs($admin);
        $base = '/api/v2/' . admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key'))));
        $this->postJson($base . '/ticket/fetch', ['email' => ' HISTORY@example.test '])
            ->assertOk()->assertJsonPath('total', 2);
        $this->postJson($base . '/ticket/fetch', ['email' => $buyer->email, 'filter' => [['id' => 'status', 'value' => '1']]])
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.status', 1);
        $buyer->update(['invite_user_id' => $admin->id, 'u' => 333, 'd' => 777]);
        $this->postJson($base . '/user/fetch', ['filter' => [
            ['id' => 'invite_user.email', 'value' => 'eq:STAFF@example.test'],
            ['id' => 'total_used', 'value' => 'gte:1110'], ['id' => 'online_count', 'value' => 'eq:0'],
        ]])->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $buyer->id);
        $this->postJson($base . '/user/ban', ['scope' => 'filtered', 'filter' => []])->assertStatus(422);
        $this->assertFalse((bool) $buyer->fresh()->banned);
    }

    public function test_expiry_is_opt_in_and_replies_restart_the_clock(): void
    {
        $this->travelTo(now()->startOfMinute());
        $user = $this->makeUser('support@example.test');
        $staff = $this->makeUser('agent@example.test');
        Sanctum::actingAs($user);
        $this->postJson('/api/v1/user/ticket/save', [
            'subject' => '咨询', 'message' => '第一条', 'level' => 1, 'ticket_source' => 'withdrawal',
        ])->assertOk();
        $ticket = Ticket::firstOrFail();
        $this->assertSame(Ticket::SOURCE_SUPPORT, $ticket->ticket_source);
        $this->assertArrayNotHasKey('ticket_source', $ticket->toArray());
        $service = app(\App\Services\TicketService::class);
        $service->reply($ticket, '客服回复', $staff->id);
        $this->travel(5)->days();
        $this->artisan('check:ticket')->assertSuccessful();
        $this->assertEquals(Ticket::STATUS_OPENING, $ticket->fresh()->status);

        admin_setting(['ticket_auto_close_days' => 3]);
        $service->reply($ticket, '客服补充', $staff->id);
        $this->travel(3)->days();
        $this->travel(-1)->seconds();
        $this->artisan('check:ticket')->assertSuccessful();
        $this->assertEquals(Ticket::STATUS_OPENING, $ticket->fresh()->status);
        $this->travel(1)->seconds();
        $this->artisan('check:ticket')->assertSuccessful();
        $this->assertEquals(Ticket::STATUS_CLOSED, $ticket->fresh()->status);
        $this->assertFalse($service->reply($ticket, '过期请求', $user->id));
        $this->assertSame(3, $ticket->messages()->count());
    }

    public function test_unanswered_ticket_expires_after_72_hours_and_user_follow_up_restarts_timer(): void
    {
        $this->travelTo(now()->startOfMinute());
        admin_setting(['ticket_auto_close_days' => 3, 'ticket_must_wait_reply' => 0]);
        $service = app(\App\Services\TicketService::class);
        $first = $this->makeUser('first@example.test');
        $second = $this->makeUser('second@example.test');
        $idle = $service->createTicket($first->id, '未回复', 1, '咨询', Ticket::SOURCE_SUPPORT);
        $active = $service->createTicket($second->id, '补充', 1, '咨询', Ticket::SOURCE_SUPPORT);
        $this->travel(48)->hours();
        $this->assertNotFalse($service->reply($active, '补充内容', $second->id));
        $this->travel(24)->hours();
        $this->artisan('check:ticket')->assertSuccessful();
        $this->assertEquals(Ticket::STATUS_CLOSED, $idle->fresh()->status);
        $this->assertEquals(Ticket::STATUS_OPENING, $active->fresh()->status);
        $this->travel(48)->hours();
        $this->artisan('check:ticket')->assertSuccessful();
        $this->assertEquals(Ticket::STATUS_CLOSED, $active->fresh()->status);
        $this->assertSame(2, $active->messages()->count());
    }

    public function test_withdrawals_and_unclassified_history_are_never_auto_closed(): void
    {
        $user = $this->makeUser('withdraw@example.test');
        $staff = $this->makeUser('staff@example.test');
        $user->update(['commission_balance' => 50000]);
        admin_setting(['commission_withdraw_method' => ['fixture'], 'ticket_auto_close_days' => 1]);
        Sanctum::actingAs($user);
        $this->postJson('/api/v1/user/ticket/withdraw', [
            'withdraw_method' => 'fixture', 'withdraw_account' => 'fixture', 'ticket_source' => 'support',
        ])->assertOk();
        $ticket = Ticket::firstOrFail();
        $this->assertSame(Ticket::SOURCE_WITHDRAWAL, $ticket->ticket_source);
        $ticket->update(['subject' => 'Renamed']);
        app(\App\Services\TicketService::class)->reply($ticket, '处理中', $staff->id);
        $legacy = Ticket::create(['user_id' => $user->id, 'subject' => '历史工单', 'level' => 2,
            'reply_status' => Ticket::REPLY_STATUS_REPLIED, 'last_reply_user_id' => $staff->id]);
        $waiting = Ticket::create(['user_id' => $user->id, 'subject' => '等待客服', 'level' => 1,
            'ticket_source' => Ticket::SOURCE_SUPPORT, 'reply_status' => Ticket::REPLY_STATUS_WAITING]);
        $this->travel(30)->days();
        $this->artisan('check:ticket')->assertSuccessful();
        $this->assertEquals(Ticket::STATUS_CLOSED, $waiting->fresh()->status);
        $this->assertEquals(Ticket::STATUS_OPENING, $ticket->fresh()->status);
        $this->assertEquals(Ticket::STATUS_OPENING, $legacy->fresh()->status);
        $staff->update(['is_admin' => 1]);
        Sanctum::actingAs($staff);
        $this->postJson($this->adminUrl() . '/ticket/close', ['id' => $ticket->id])->assertOk();
        $this->assertEquals(Ticket::STATUS_CLOSED, $ticket->fresh()->status);
    }

    public function test_expiry_is_bounded_and_uses_last_update_even_without_a_staff_reply(): void
    {
        admin_setting(['ticket_auto_close_days' => 1]);
        $old = now()->subDays(2)->timestamp;
        $row = ['user_id' => 1, 'subject' => 'test', 'level' => 1, 'ticket_source' => Ticket::SOURCE_SUPPORT,
            'created_at' => $old, 'updated_at' => $old];
        Ticket::insert(array_fill(0, 202, $row));
        $recent = Ticket::firstOrFail();
        $recent->update(['subject' => '刚刚更新']);
        $this->artisan('check:ticket')->assertSuccessful();
        $this->assertSame(200, Ticket::where('status', Ticket::STATUS_CLOSED)->count());
        $this->artisan('check:ticket')->assertSuccessful();
        $this->assertSame(201, Ticket::where('status', Ticket::STATUS_CLOSED)->count());
        $this->assertEquals(Ticket::STATUS_OPENING, $recent->fresh()->status);
    }

    public function test_staff_can_configure_expiry_and_save_unicode_notices(): void
    {
        $staff = $this->makeUser('admin@example.test');
        $staff->update(['is_admin' => 1]);
        Sanctum::actingAs($staff);
        $base = $this->adminUrl();
        $this->postJson($base . '/config/save', [
            'ticket_auto_close_days' => -1,
        ])->assertStatus(422);
        $this->postJson($base . '/config/save', [
            'ticket_auto_close_days' => 3,
        ])->assertOk();
        $this->getJson($base . '/config/fetch?key=site')->assertOk()
            ->assertJsonPath('data.site.ticket_auto_close_days', 3);
        $notice = ['title' => '🎁 欢迎', 'content' => '<p>🌐 🔒 📖</p>', 'show' => 1];
        $this->postJson($base . '/notice/save', $notice)->assertOk();
        $id = \App\Models\Notice::where('title', $notice['title'])->firstOrFail()->id;
        $notice['content'] .= '✅';
        $this->postJson($base . '/notice/save', $notice + ['id' => $id])->assertOk();
        $this->assertDatabaseHas('v2_notice', ['id' => $id, 'content' => $notice['content']]);
    }

    private function adminUrl(): string
    {
        return '/api/v2/' . admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key'))));
    }

    private function makeUser(string $email): User
    {
        return User::create([
            'email' => $email,
            'password' => 'unused',
            'uuid' => Helper::guid(true),
            'token' => Helper::guid(),
        ]);
    }
}
