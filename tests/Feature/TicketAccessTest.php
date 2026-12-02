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
