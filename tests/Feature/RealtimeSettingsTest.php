<?php

namespace Tests\Feature;

use App\Events\ConversationChange;
use App\Events\MessageSent;
use App\Services\Security\HmacSigningService;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Support\Str;
use Tests\TestCase;

class RealtimeSettingsTest extends TestCase
{
    private const APP_SECRET = 'socialapp-v1-app-hmac-key-9f3c7e2a8b1d4065e7a9c2f4810d6b3e';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'hmac.enforcement' => 'enforce',
            'hmac.app_secret' => self::APP_SECRET,
            'hmac.timestamp_leeway_seconds' => 300,
            'hmac.nonce_ttl_seconds' => 360,
        ]);
    }

    public function test_realtime_settings_requires_hmac_signature(): void
    {
        $this->getJson('/api/settings/realtime')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'HMAC_MISSING_HEADERS');
    }

    public function test_realtime_settings_returns_disabled_when_driver_is_not_pusher(): void
    {
        config([
            'broadcasting.default' => 'log',
            'broadcasting.connections.pusher.key' => 'public-key-should-not-leak-when-disabled',
            'broadcasting.connections.pusher.secret' => 'super-secret-value',
            'broadcasting.connections.pusher.app_id' => '999999',
            'broadcasting.connections.pusher.options.cluster' => 'ap1',
        ]);

        $response = $this->getJson('/api/settings/realtime', $this->signedAppHeaders('GET', '/api/settings/realtime'));

        $response->assertOk()
            ->assertExactJson([
                'enabled' => false,
                'driver' => 'log',
                'app_key' => null,
                'cluster' => null,
            ]);
    }

    public function test_realtime_settings_returns_public_key_and_cluster_without_secret_when_enabled(): void
    {
        config([
            'broadcasting.default' => 'pusher',
            'broadcasting.connections.pusher.key' => 'pusher-public-key-123',
            'broadcasting.connections.pusher.secret' => 'super-secret-value',
            'broadcasting.connections.pusher.app_id' => '999999',
            'broadcasting.connections.pusher.options.cluster' => 'ap1',
        ]);

        $response = $this->getJson('/api/settings/realtime', $this->signedAppHeaders('GET', '/api/settings/realtime'));

        $response->assertOk()
            ->assertExactJson([
                'enabled' => true,
                'driver' => 'pusher',
                'app_key' => 'pusher-public-key-123',
                'cluster' => 'ap1',
            ])
            ->assertJsonMissing(['secret' => 'super-secret-value'])
            ->assertJsonMissing(['app_id' => '999999']);
    }

    public function test_chat_broadcast_events_implement_should_broadcast_now(): void
    {
        $this->assertTrue(is_subclass_of(MessageSent::class, ShouldBroadcastNow::class));
        $this->assertTrue(is_subclass_of(ConversationChange::class, ShouldBroadcastNow::class));
    }

    /**
     * @return array<string, string>
     */
    private function signedAppHeaders(string $method, string $path, string $query = ''): array
    {
        $ts = (string) now()->timestamp;
        $nonce = Str::random(32);
        $digest = HmacSigningService::EMPTY_BODY_SHA256;
        $canonical = implode("\n", [strtoupper($method), $path, $query, $ts, $nonce, $digest]);
        $signature = hash_hmac('sha256', $canonical, self::APP_SECRET);

        return [
            HmacSigningService::HEADER_VERSION => 'v1',
            HmacSigningService::HEADER_MODE => 'app',
            HmacSigningService::HEADER_TIMESTAMP => $ts,
            HmacSigningService::HEADER_NONCE => $nonce,
            HmacSigningService::HEADER_CONTENT_SHA256 => $digest,
            HmacSigningService::HEADER_SIGNATURE => $signature,
        ];
    }
}
