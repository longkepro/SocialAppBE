<?php

namespace Tests\Feature;

use App\Events\ConversationChange;
use App\Events\MessageSent;
use App\Models\E2eeDeviceKey;
use App\Models\E2eeOneTimePreKey;
use App\Models\Message;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class E2eeChatTest extends TestCase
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
            'database/migrations/2026_12_16_000001_create_e2ee_key_tables.php',
            'database/migrations/2026_12_16_000002_add_e2ee_columns_to_messages_table.php',
        ] as $migrationPath) {
            $this->artisan('migrate', ['--path' => $migrationPath])->assertExitCode(0);
        }
    }

    public function test_key_bundle_registration_reuses_e2ee_device_id_idempotently_for_same_device_uid(): void
    {
        $alice = User::factory()->create();
        Sanctum::actingAs($alice);

        $firstResponse = $this->putJson('/realtime/e2ee/keys', [
            'device_uid' => 'alice-pixel-1',
            'registration_id' => 11001,
            'identity_key' => base64_encode('alice-identity-key-1'),
            'signed_prekey_id' => 1,
            'signed_prekey' => base64_encode('alice-spk-1'),
            'signed_prekey_signature' => base64_encode('alice-spk-sig-1'),
            'kyber_prekey_id' => 10,
            'kyber_prekey' => base64_encode('alice-kyber-1'),
            'kyber_prekey_signature' => base64_encode('alice-kyber-sig-1'),
            'one_time_prekeys' => [
                ['key_id' => 1, 'public_key' => base64_encode('alice-opk-1')],
                ['key_id' => 2, 'public_key' => base64_encode('alice-opk-2')],
            ],
        ]);

        $firstResponse->assertOk()
            ->assertExactJson([
                'e2ee_device_id' => 1,
                'one_time_prekeys_remaining' => 2,
            ]);

        $secondResponse = $this->putJson('/realtime/e2ee/keys', [
            'device_uid' => 'alice-pixel-1',
            'registration_id' => 11001,
            'identity_key' => base64_encode('alice-identity-key-1'),
            'signed_prekey_id' => 2,
            'signed_prekey' => base64_encode('alice-spk-2'),
            'signed_prekey_signature' => base64_encode('alice-spk-sig-2'),
            'kyber_prekey_id' => 11,
            'kyber_prekey' => base64_encode('alice-kyber-2'),
            'kyber_prekey_signature' => base64_encode('alice-kyber-sig-2'),
            'one_time_prekeys' => [
                ['key_id' => 2, 'public_key' => base64_encode('alice-opk-2')],
                ['key_id' => 3, 'public_key' => base64_encode('alice-opk-3')],
            ],
        ]);

        $secondResponse->assertOk()
            ->assertExactJson([
                'e2ee_device_id' => 1,
                'one_time_prekeys_remaining' => 3,
            ]);

        $this->assertDatabaseCount('e2ee_device_keys', 1);
        $this->assertDatabaseHas('e2ee_device_keys', [
            'user_id' => $alice->id,
            'device_uid' => 'alice-pixel-1',
            'e2ee_device_id' => 1,
            'signed_prekey_id' => 2,
            'is_active' => true,
        ]);

        $newDeviceResponse = $this->putJson('/realtime/e2ee/keys', [
            'device_uid' => 'alice-pixel-2',
            'registration_id' => 11002,
            'identity_key' => base64_encode('alice-identity-key-2'),
            'signed_prekey_id' => 1,
            'signed_prekey' => base64_encode('alice-spk-dev2'),
            'signed_prekey_signature' => base64_encode('alice-spk-sig-dev2'),
        ]);

        $newDeviceResponse->assertOk()
            ->assertExactJson([
                'e2ee_device_id' => 2,
                'one_time_prekeys_remaining' => 0,
            ]);

        $firstDevice = E2eeDeviceKey::where('user_id', $alice->id)
            ->where('device_uid', 'alice-pixel-1')
            ->firstOrFail();
        $secondDevice = E2eeDeviceKey::where('user_id', $alice->id)
            ->where('device_uid', 'alice-pixel-2')
            ->firstOrFail();

        $this->assertFalse($firstDevice->is_active);
        $this->assertTrue($secondDevice->is_active);
    }

    public function test_fetching_prekey_bundle_consumes_opks_atomically_and_returns_null_when_exhausted(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();

        Sanctum::actingAs($bob);
        $this->putJson('/realtime/e2ee/keys', [
            'device_uid' => 'bob-device-1',
            'registration_id' => 22001,
            'identity_key' => base64_encode('bob-identity'),
            'signed_prekey_id' => 5,
            'signed_prekey' => base64_encode('bob-spk-5'),
            'signed_prekey_signature' => base64_encode('bob-spk-sig-5'),
            'kyber_prekey_id' => 20,
            'kyber_prekey' => base64_encode('bob-kyber-20'),
            'kyber_prekey_signature' => base64_encode('bob-kyber-sig-20'),
            'one_time_prekeys' => [
                ['key_id' => 101, 'public_key' => base64_encode('bob-opk-101')],
                ['key_id' => 102, 'public_key' => base64_encode('bob-opk-102')],
            ],
        ])->assertOk();

        Sanctum::actingAs($alice);

        $fetch1 = $this->getJson("/realtime/e2ee/keys/{$bob->id}");
        $fetch1->assertOk()
            ->assertJsonPath('user_id', $bob->id)
            ->assertJsonPath('e2ee_device_id', 1)
            ->assertJsonPath('registration_id', 22001)
            ->assertJsonPath('signed_prekey_id', 5)
            ->assertJsonPath('one_time_prekey.key_id', 101)
            ->assertJsonPath('one_time_prekey.public_key', base64_encode('bob-opk-101'));

        $fetch2 = $this->getJson("/realtime/e2ee/keys/{$bob->id}");
        $fetch2->assertOk()
            ->assertJsonPath('one_time_prekey.key_id', 102)
            ->assertJsonPath('one_time_prekey.public_key', base64_encode('bob-opk-102'));

        $this->assertNotSame(
            $fetch1->json('one_time_prekey.key_id'),
            $fetch2->json('one_time_prekey.key_id')
        );

        $fetch3 = $this->getJson("/realtime/e2ee/keys/{$bob->id}");
        $fetch3->assertOk()
            ->assertJsonPath('user_id', $bob->id)
            ->assertJsonPath('e2ee_device_id', 1)
            ->assertJsonPath('one_time_prekey', null);

        $this->assertSame(
            0,
            E2eeOneTimePreKey::whereNull('used_at')->count()
        );
    }

    public function test_replenish_prekeys_and_prekey_count_endpoints(): void
    {
        $bob = User::factory()->create();
        Sanctum::actingAs($bob);

        $this->putJson('/realtime/e2ee/keys', [
            'device_uid' => 'bob-device-1',
            'registration_id' => 33001,
            'identity_key' => base64_encode('bob-identity'),
            'signed_prekey_id' => 1,
            'signed_prekey' => base64_encode('bob-spk'),
            'signed_prekey_signature' => base64_encode('bob-spk-sig'),
            'one_time_prekeys' => [
                ['key_id' => 1, 'public_key' => base64_encode('opk-1')],
            ],
        ])->assertOk();

        $this->getJson('/realtime/e2ee/prekeys/count?device_uid=bob-device-1')
            ->assertOk()
            ->assertExactJson([
                'e2ee_device_id' => 1,
                'one_time_prekeys_remaining' => 1,
            ]);

        $this->postJson('/realtime/e2ee/prekeys', [
            'device_uid' => 'bob-device-1',
            'one_time_prekeys' => [
                ['key_id' => 1, 'public_key' => base64_encode('opk-1')],
                ['key_id' => 2, 'public_key' => base64_encode('opk-2')],
                ['key_id' => 3, 'public_key' => base64_encode('opk-3')],
            ],
        ])->assertOk()
            ->assertExactJson([
                'e2ee_device_id' => 1,
                'one_time_prekeys_remaining' => 3,
            ]);

        $this->getJson('/realtime/e2ee/prekeys/count?device_uid=bob-device-1')
            ->assertOk()
            ->assertExactJson([
                'e2ee_device_id' => 1,
                'one_time_prekeys_remaining' => 3,
            ]);
    }

    public function test_fetching_bundle_for_user_without_keys_returns_404_e2ee_not_enabled(): void
    {
        $alice = User::factory()->create();
        $userWithoutE2ee = User::factory()->create();

        Sanctum::actingAs($alice);

        $this->getJson("/realtime/e2ee/keys/{$userWithoutE2ee->id}")
            ->assertStatus(404)
            ->assertJsonPath('code', 'E2EE_NOT_ENABLED');
    }

    public function test_e2ee_message_send_fetch_conversation_list_and_broadcast_payloads(): void
    {
        $alice = User::factory()->create(['name' => 'Alice']);
        $bob = User::factory()->create(['name' => 'Bob']);

        $ciphertext = base64_encode(str_repeat('signal-ciphertext-', 8));
        $aad = "v1:{$alice->id}:1:{$bob->id}:2";

        Event::fake([MessageSent::class, ConversationChange::class]);
        Sanctum::actingAs($alice);

        $sendResponse = $this->postJson('/realtime/sendmessage', [
            'receiver_id' => $bob->id,
            'content' => $ciphertext,
            'e2ee_version' => 1,
            'sender_device_id' => 1,
            'receiver_device_id' => 2,
            'signal_message_type' => 3,
            'e2ee_aad' => $aad,
        ]);

        $sendResponse->assertOk()
            ->assertJsonFragment([
                'sender_id' => $alice->id,
                'receiver_id' => $bob->id,
                'content' => $ciphertext,
                'e2ee_version' => 1,
                'sender_device_id' => 1,
                'receiver_device_id' => 2,
                'signal_message_type' => 3,
                'e2ee_aad' => $aad,
            ]);

        $messageId = (int) $sendResponse->json('id');

        $this->assertDatabaseHas('messages', [
            'id' => $messageId,
            'sender_id' => $alice->id,
            'receiver_id' => $bob->id,
            'content' => $ciphertext,
            'e2ee_version' => 1,
            'sender_device_id' => 1,
            'receiver_device_id' => 2,
            'signal_message_type' => 3,
            'e2ee_aad' => $aad,
        ]);

        Event::assertDispatched(MessageSent::class, function (MessageSent $event) use ($alice, $bob, $messageId, $ciphertext, $aad) {
            $payload = $event->broadcastWith();

            return (int) $payload['SenderId'] === $alice->id
                && (int) $payload['RecieverId'] === $bob->id
                && (int) $payload['MessageId'] === $messageId
                && $payload['MessageText'] === $ciphertext
                && $payload['e2ee_version'] === 1
                && $payload['sender_device_id'] === 1
                && $payload['receiver_device_id'] === 2
                && $payload['signal_message_type'] === 3
                && $payload['e2ee_aad'] === $aad
                && $payload['fetch_required'] === false;
        });

        Event::assertDispatched(ConversationChange::class, 2);
        Event::assertDispatched(ConversationChange::class, function (ConversationChange $event) use ($bob, $messageId, $ciphertext, $aad) {
            $payload = $event->broadcastWith();

            return (int) $event->toId === $bob->id
                && (int) $payload['lastMessageId'] === $messageId
                && $payload['lastMessageContent'] === $ciphertext
                && $payload['e2ee_version'] === 1
                && $payload['sender_device_id'] === 1
                && $payload['receiver_device_id'] === 2
                && $payload['signal_message_type'] === 3
                && $payload['e2ee_aad'] === $aad
                && $payload['fetch_required'] === false;
        });

        Event::assertDispatched(ConversationChange::class, function (ConversationChange $event) use ($alice, $messageId, $ciphertext, $aad) {
            $payload = $event->broadcastWith();

            return (int) $event->toId === $alice->id
                && (int) $payload['lastMessageId'] === $messageId
                && $payload['lastMessageContent'] === $ciphertext
                && $payload['e2ee_version'] === 1
                && $payload['sender_device_id'] === 1
                && $payload['receiver_device_id'] === 2
                && $payload['signal_message_type'] === 3
                && $payload['e2ee_aad'] === $aad
                && $payload['fetch_required'] === false;
        });

        Sanctum::actingAs($bob);

        $this->getJson("/realtime/messages/{$alice->id}")
            ->assertOk()
            ->assertJsonPath('data.0.id', $messageId)
            ->assertJsonPath('data.0.content', $ciphertext)
            ->assertJsonPath('data.0.e2ee_version', 1)
            ->assertJsonPath('data.0.sender_device_id', 1)
            ->assertJsonPath('data.0.receiver_device_id', 2)
            ->assertJsonPath('data.0.signal_message_type', 3)
            ->assertJsonPath('data.0.e2ee_aad', $aad);

        $this->getJson('/realtime/conversations')
            ->assertOk()
            ->assertJsonPath('data.0.last_message.id', $messageId)
            ->assertJsonPath('data.0.last_message.content', $ciphertext)
            ->assertJsonPath('data.0.last_message.e2ee_version', 1)
            ->assertJsonPath('data.0.last_message.sender_device_id', 1)
            ->assertJsonPath('data.0.last_message.receiver_device_id', 2)
            ->assertJsonPath('data.0.last_message.signal_message_type', 3)
            ->assertJsonPath('data.0.last_message.e2ee_aad', $aad);
    }

    public function test_legacy_plaintext_and_e2ee_messages_coexist_in_same_conversation(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();

        Event::fake([MessageSent::class, ConversationChange::class]);

        Sanctum::actingAs($alice);
        $this->postJson('/realtime/sendmessage', [
            'receiver_id' => $bob->id,
            'content' => 'Legacy plaintext 1',
        ])->assertOk()
            ->assertJsonPath('e2ee_version', 0)
            ->assertJsonPath('sender_device_id', null)
            ->assertJsonPath('receiver_device_id', null)
            ->assertJsonPath('signal_message_type', null)
            ->assertJsonPath('e2ee_aad', null);

        Sanctum::actingAs($bob);
        $this->postJson('/realtime/sendmessage', [
            'receiver_id' => $alice->id,
            'content' => 'ciphertext-envelope-v1',
            'e2ee_version' => 1,
            'sender_device_id' => 2,
            'receiver_device_id' => 1,
            'signal_message_type' => 2,
            'e2ee_aad' => "v1:{$bob->id}:2:{$alice->id}:1",
        ])->assertOk()
            ->assertJsonPath('e2ee_version', 1);

        Sanctum::actingAs($alice);
        $this->postJson('/realtime/sendmessage', [
            'receiver_id' => $bob->id,
            'content' => 'Legacy plaintext 2',
            'e2ee_version' => 0,
            'sender_device_id' => 999,
        ])->assertOk()
            ->assertJsonPath('e2ee_version', 0)
            ->assertJsonPath('sender_device_id', null);

        $this->getJson("/realtime/messages/{$bob->id}")
            ->assertOk()
            ->assertJsonPath('data.0.content', 'Legacy plaintext 1')
            ->assertJsonPath('data.0.e2ee_version', 0)
            ->assertJsonPath('data.1.content', 'ciphertext-envelope-v1')
            ->assertJsonPath('data.1.e2ee_version', 1)
            ->assertJsonPath('data.1.signal_message_type', 2)
            ->assertJsonPath('data.2.content', 'Legacy plaintext 2')
            ->assertJsonPath('data.2.e2ee_version', 0)
            ->assertJsonPath('data.2.sender_device_id', null);

        $this->getJson('/realtime/conversations')
            ->assertOk()
            ->assertJsonPath('data.0.last_message.content', 'Legacy plaintext 2')
            ->assertJsonPath('data.0.last_message.e2ee_version', 0)
            ->assertJsonPath('data.0.last_message.sender_device_id', null);
    }

    public function test_oversized_e2ee_ciphertext_stores_full_payload_and_sets_fetch_required_on_broadcasts(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();

        $oversizedCiphertext = str_repeat('Z', 7501);
        $aad = "v1:{$alice->id}:1:{$bob->id}:1";

        Event::fake([MessageSent::class, ConversationChange::class]);
        Sanctum::actingAs($alice);

        $response = $this->postJson('/realtime/sendmessage', [
            'receiver_id' => $bob->id,
            'content' => $oversizedCiphertext,
            'e2ee_version' => 1,
            'sender_device_id' => 1,
            'receiver_device_id' => 1,
            'signal_message_type' => 2,
            'e2ee_aad' => $aad,
        ]);

        $response->assertOk()
            ->assertJsonPath('content', $oversizedCiphertext)
            ->assertJsonPath('e2ee_version', 1);

        $messageId = (int) $response->json('id');
        $stored = Message::findOrFail($messageId);
        $this->assertSame($oversizedCiphertext, $stored->content);
        $this->assertSame(7501, strlen($stored->content));

        Event::assertDispatched(MessageSent::class, function (MessageSent $event) use ($messageId, $aad) {
            $payload = $event->broadcastWith();

            return (int) $payload['MessageId'] === $messageId
                && $payload['MessageText'] === null
                && $payload['fetch_required'] === true
                && $payload['e2ee_version'] === 1
                && $payload['sender_device_id'] === 1
                && $payload['receiver_device_id'] === 1
                && $payload['signal_message_type'] === 2
                && $payload['e2ee_aad'] === $aad;
        });

        Event::assertDispatched(ConversationChange::class, 2);
        Event::assertDispatched(ConversationChange::class, function (ConversationChange $event) use ($bob, $messageId) {
            $payload = $event->broadcastWith();

            return (int) $event->toId === $bob->id
                && (int) $payload['lastMessageId'] === $messageId
                && $payload['lastMessageContent'] === null
                && $payload['fetch_required'] === true
                && $payload['e2ee_version'] === 1;
        });

        Event::assertDispatched(ConversationChange::class, function (ConversationChange $event) use ($alice, $messageId) {
            $payload = $event->broadcastWith();

            return (int) $event->toId === $alice->id
                && (int) $payload['lastMessageId'] === $messageId
                && $payload['lastMessageContent'] === null
                && $payload['fetch_required'] === true
                && $payload['e2ee_version'] === 1;
        });

        Sanctum::actingAs($bob);
        $this->getJson("/realtime/messages/{$alice->id}")
            ->assertOk()
            ->assertJsonPath('data.0.id', $messageId)
            ->assertJsonPath('data.0.content', $oversizedCiphertext);
    }

    public function test_send_e2ee_message_returns_422_when_required_metadata_or_content_is_missing(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();

        Sanctum::actingAs($alice);

        $this->postJson('/realtime/sendmessage', [
            'receiver_id' => $bob->id,
            'content' => 'ciphertext-without-metadata',
            'e2ee_version' => 1,
        ])->assertStatus(422)
            ->assertJsonValidationErrors([
                'sender_device_id',
                'receiver_device_id',
                'signal_message_type',
                'e2ee_aad',
            ]);

        $this->postJson('/realtime/sendmessage', [
            'receiver_id' => $bob->id,
            'image_url' => 'https://example.com/image.jpg',
            'content' => null,
            'e2ee_version' => 1,
            'sender_device_id' => 1,
            'receiver_device_id' => 1,
            'signal_message_type' => 3,
            'e2ee_aad' => "v1:{$alice->id}:1:{$bob->id}:1",
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['content']);

        $this->postJson('/realtime/sendmessage', [
            'receiver_id' => $bob->id,
            'content' => 'ciphertext-bad-type',
            'e2ee_version' => 1,
            'sender_device_id' => 1,
            'receiver_device_id' => 1,
            'signal_message_type' => 99,
            'e2ee_aad' => "v1:{$alice->id}:1:{$bob->id}:1",
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['signal_message_type']);
    }
}
