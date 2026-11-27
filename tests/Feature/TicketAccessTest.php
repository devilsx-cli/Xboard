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
