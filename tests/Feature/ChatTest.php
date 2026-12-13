<?php

namespace Tests\Feature;

use App\Events\ConversationChange;
use App\Events\MessageSent;
use App\Events\MessagesRead;
use App\Events\UserTyping;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ChatTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::setDefaultConnection('sqlite');
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        DB::statement('PRAGMA foreign_keys=ON;');

        $this->assertSame('sqlite', config('database.default'));

        foreach ([
            'database/migrations/2014_10_12_000000_create_users_table.php',
            'database/migrations/2019_12_14_000001_create_personal_access_tokens_table.php',
            'database/migrations/2025_10_27_081914_create_messages_table.php',
            'database/migrations/2025_10_28_081758_create_conversations_table.php',
        ] as $migrationPath) {
            $this->artisan('migrate', ['--path' => $migrationPath])->assertExitCode(0);
        }
    }

    public function test_send_message_saves_message_updates_conversation_and_dispatches_events(): void
    {
        $sender = User::factory()->create();
        $receiver = User::factory()->create();

        Event::fake([MessageSent::class, ConversationChange::class]);
        Sanctum::actingAs($sender);

        $response = $this->postJson('/realtime/sendmessage', [
            'receiver_id' => $receiver->id,
            'content' => 'Xin chào realtime!',
        ]);

        $response->assertOk()
            ->assertJsonFragment([
                'sender_id' => $sender->id,
                'receiver_id' => $receiver->id,
                'content' => 'Xin chào realtime!',
            ]);

        $messageId = (int) $response->json('id');

        $this->assertDatabaseHas('messages', [
            'id' => $messageId,
            'sender_id' => $sender->id,
            'receiver_id' => $receiver->id,
            'content' => 'Xin chào realtime!',
        ]);

        $conversation = Conversation::first();
        $this->assertNotNull($conversation);
        $this->assertSame($sender->id, (int) $conversation->user_one_id);
        $this->assertSame($receiver->id, (int) $conversation->user_two_id);
        $this->assertSame($messageId, (int) $conversation->last_message_id);
        $this->assertSame($messageId, (int) $conversation->last_read_message_id_one);
        $this->assertNull($conversation->last_read_message_id_two);

        Event::assertDispatched(MessageSent::class, function (MessageSent $event) use ($sender, $receiver, $messageId) {
            return (int) $event->SenderId === $sender->id
                && (int) $event->RecieverId === $receiver->id
                && (int) $event->MessageId === $messageId
                && $event->MessageText === 'Xin chào realtime!';
        });

        Event::assertDispatched(ConversationChange::class, 2);
        Event::assertDispatched(ConversationChange::class, function (ConversationChange $event) use ($receiver, $messageId) {
            return (int) $event->toId === $receiver->id
                && (int) $event->lastMessageId === $messageId
                && $event->lastReadId === null;
        });
        Event::assertDispatched(ConversationChange::class, function (ConversationChange $event) use ($sender, $messageId) {
            return (int) $event->toId === $sender->id
                && (int) $event->lastMessageId === $messageId
                && (int) $event->lastReadId === $messageId;
        });
    }

    public function test_send_message_returns_422_on_validation_errors(): void
    {
        $sender = User::factory()->create();
        $receiver = User::factory()->create();

        Sanctum::actingAs($sender);

        $this->postJson('/realtime/sendmessage', [
            'receiver_id' => $receiver->id,
        ])->assertStatus(422)
          ->assertJsonValidationErrors(['content', 'image_url']);

        $this->postJson('/realtime/sendmessage', [
            'receiver_id' => $sender->id,
            'content' => 'Nhắn cho chính mình',
        ])->assertStatus(422)
          ->assertJsonValidationErrors(['receiver_id']);
    }

    public function test_chat_endpoints_block_unverified_email_with_403(): void
    {
        $unverified = User::factory()->unverified()->create();
        $other = User::factory()->create();

        $existingMessage = Message::create([
            'sender_id' => $other->id,
            'receiver_id' => $unverified->id,
            'content' => 'Tin nhắn cũ',
            'created_at' => now(),
        ]);

        Sanctum::actingAs($unverified);

        $this->getJson('/realtime/conversations')->assertStatus(403);
        $this->getJson("/realtime/messages/{$other->id}")->assertStatus(403);
        $this->postJson('/realtime/sendmessage', [
            'receiver_id' => $other->id,
            'content' => 'Test',
        ])->assertStatus(403);
        $this->postJson('/realtime/updateReadMessageForReceiver', [
            'senderId' => $other->id,
            'lastMessageId' => $existingMessage->id,
        ])->assertStatus(403);
    }

    public function test_fetch_messages_pagination_has_no_duplicates_and_deterministic_order(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();

        $sameTimestamp = now()->startOfSecond();
        $lastCreatedMessage = null;

        for ($i = 1; $i <= 25; $i++) {
            $lastCreatedMessage = Message::create([
                'sender_id' => $i % 2 === 1 ? $userA->id : $userB->id,
                'receiver_id' => $i % 2 === 1 ? $userB->id : $userA->id,
                'content' => "Message {$i}",
                'created_at' => $sameTimestamp,
            ]);
        }

        Conversation::create([
            'user_one_id' => $userA->id,
            'user_two_id' => $userB->id,
            'last_message_id' => $lastCreatedMessage->id,
        ]);

        Sanctum::actingAs($userA);

        $page1Response = $this->getJson("/realtime/messages/{$userB->id}?per_page=20&page=1");
        $page1Response->assertOk()
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.per_page', 20)
            ->assertJsonPath('meta.total', 25)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.has_more', true);

        $page1Ids = array_column($page1Response->json('data'), 'id');
        $this->assertSame(range(6, 25), $page1Ids);

        $page2Response = $this->getJson("/realtime/messages/{$userB->id}?per_page=20&page=2");
        $page2Response->assertOk()
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.has_more', false);

        $page2Ids = array_column($page2Response->json('data'), 'id');
        $this->assertSame(range(1, 5), $page2Ids);
        $this->assertSame([], array_values(array_intersect($page1Ids, $page2Ids)));

        $page3Response = $this->getJson("/realtime/messages/{$userB->id}?per_page=20&page=3");
        $page3Response->assertOk()
            ->assertJsonPath('meta.current_page', 3)
            ->assertJsonPath('meta.has_more', false);
        $this->assertSame([], $page3Response->json('data'));
    }

    public function test_fetch_messages_older_page_does_not_regress_last_read_message_id(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();

        $lastCreatedMessage = null;
        for ($i = 1; $i <= 25; $i++) {
            $lastCreatedMessage = Message::create([
                'sender_id' => $userB->id,
                'receiver_id' => $userA->id,
                'content' => "Message {$i}",
                'created_at' => now()->addSeconds($i),
            ]);
        }

        $conversation = Conversation::create([
            'user_one_id' => $userA->id,
            'user_two_id' => $userB->id,
            'last_message_id' => $lastCreatedMessage->id,
        ]);

        Sanctum::actingAs($userA);

        $this->getJson("/realtime/messages/{$userB->id}?per_page=20&page=1")->assertOk();
        $this->assertSame(25, (int) $conversation->fresh()->last_read_message_id_one);

        $this->getJson("/realtime/messages/{$userB->id}?per_page=20&page=2")->assertOk();
        $this->assertSame(25, (int) $conversation->fresh()->last_read_message_id_one);
    }

    public function test_update_read_message_blocks_idor_preserves_last_message_id_and_is_monotonic(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $userC = User::factory()->create();

        $m1 = Message::create([
            'sender_id' => $userA->id,
            'receiver_id' => $userB->id,
            'content' => 'Tin 1',
            'created_at' => now()->addSeconds(1),
        ]);
        $m2 = Message::create([
            'sender_id' => $userA->id,
            'receiver_id' => $userB->id,
            'content' => 'Tin 2',
            'created_at' => now()->addSeconds(2),
        ]);
        $m3 = Message::create([
            'sender_id' => $userA->id,
            'receiver_id' => $userB->id,
            'content' => 'Tin 3',
            'created_at' => now()->addSeconds(3),
        ]);

        $conversation = Conversation::create([
            'user_one_id' => $userA->id,
            'user_two_id' => $userB->id,
            'last_message_id' => $m3->id,
            'last_read_message_id_one' => $m3->id,
            'last_read_message_id_two' => null,
        ]);

        $foreignMessage = Message::create([
            'sender_id' => $userA->id,
            'receiver_id' => $userC->id,
            'content' => 'Tin nhắn bí mật của C',
            'created_at' => now()->addSeconds(4),
        ]);

        Sanctum::actingAs($userB);

        // Chặn IDOR: tin nhắn thuộc cặp (A, C), không thuộc (A, B)
        $this->postJson('/realtime/updateReadMessageForReceiver', [
            'senderId' => $userA->id,
            'lastMessageId' => $foreignMessage->id,
        ])->assertStatus(403);

        $conversation->refresh();
        $this->assertSame($m3->id, (int) $conversation->last_message_id);
        $this->assertNull($conversation->last_read_message_id_two);

        // Đánh dấu đã đọc tới m2: chỉ cập nhật last_read_message_id_two, giữ nguyên last_message_id = m3
        $this->postJson('/realtime/updateReadMessageForReceiver', [
            'senderId' => $userA->id,
            'lastMessageId' => $m2->id,
        ])->assertOk()
          ->assertJsonPath('conversation_id', $conversation->id)
          ->assertJsonPath('last_read_message_id', $m2->id);

        $conversation->refresh();
        $this->assertSame($m2->id, (int) $conversation->last_read_message_id_two);
        $this->assertSame($m3->id, (int) $conversation->last_message_id);

        // Đánh dấu lại m1 cũ hơn m2: không được tụt lùi
        $this->postJson('/realtime/updateReadMessageForReceiver', [
            'senderId' => $userA->id,
            'lastMessageId' => $m1->id,
        ])->assertOk()
          ->assertJsonPath('last_read_message_id', $m2->id);

        $conversation->refresh();
        $this->assertSame($m2->id, (int) $conversation->last_read_message_id_two);
        $this->assertSame($m3->id, (int) $conversation->last_message_id);
    }

    public function test_mark_read_dispatches_messages_read_and_exposes_peer_last_read_message_id(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();

        $m1 = Message::create([
            'sender_id' => $userA->id,
            'receiver_id' => $userB->id,
            'content' => 'Tin 1',
            'created_at' => now()->addSeconds(1),
        ]);
        $m2 = Message::create([
            'sender_id' => $userA->id,
            'receiver_id' => $userB->id,
            'content' => 'Tin 2',
            'created_at' => now()->addSeconds(2),
        ]);

        $conversation = Conversation::create([
            'user_one_id' => min($userA->id, $userB->id),
            'user_two_id' => max($userA->id, $userB->id),
            'last_message_id' => $m2->id,
            'last_read_message_id_one' => null,
            'last_read_message_id_two' => null,
        ]);

        Event::fake([MessagesRead::class]);

        Sanctum::actingAs($userB);
        $this->postJson('/realtime/updateReadMessageForReceiver', [
            'senderId' => $userA->id,
            'lastMessageId' => $m2->id,
        ])->assertOk()
          ->assertJsonPath('last_read_message_id', $m2->id);

        Event::assertDispatched(MessagesRead::class, function (MessagesRead $event) use ($conversation, $userA, $userB, $m2) {
            return $event->conversationId === (int) $conversation->id
                && $event->readerId === $userB->id
                && $event->receiverId === $userA->id
                && $event->lastReadMessageId === $m2->id;
        });

        Sanctum::actingAs($userA);
        $this->getJson('/realtime/conversations')
            ->assertOk()
            ->assertJsonPath('data.0.peer_last_read_message_id', $m2->id);

        $this->getJson('/realtime/messages/' . $userB->id)
            ->assertOk()
            ->assertJsonPath('meta.peer_last_read_message_id', $m2->id);
    }

    public function test_conversation_list_returns_paginated_conversations(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $userC = User::factory()->create();

        Event::fake([MessageSent::class, ConversationChange::class]);
        Sanctum::actingAs($userA);

        $this->postJson('/realtime/sendmessage', [
            'receiver_id' => $userB->id,
            'content' => 'Chào B',
        ])->assertOk();

        $this->postJson('/realtime/sendmessage', [
            'receiver_id' => $userC->id,
            'content' => 'Chào C',
        ])->assertOk();

        $page1 = $this->getJson('/realtime/conversations?per_page=1&page=1');
        $page1->assertOk()
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.has_more', true)
            ->assertJsonPath('data.0.user.id', $userC->id)
            ->assertJsonPath('data.0.last_message.content', 'Chào C');

        $this->getJson('/realtime/conversations?per_page=0&page=1')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 1);
    }

    public function test_typing_endpoint_broadcasts_user_typing_event(): void
    {
        $sender = User::factory()->create();
        $receiver = User::factory()->create();

        Event::fake([UserTyping::class]);
        Sanctum::actingAs($sender);

        $this->postJson('/realtime/chat/typing', [
            'receiver_id' => $receiver->id,
            'typing' => true,
        ])->assertNoContent();

        Event::assertDispatched(UserTyping::class, function (UserTyping $event) use ($sender, $receiver) {
            return (int) $event->senderId === $sender->id
                && (int) $event->receiverId === $receiver->id
                && $event->isTyping === true;
        });
    }
}
