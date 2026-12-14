<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Security\HmacSigningService;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BroadcastChannelAuthorizationTest extends TestCase
{
    private const APP_SECRET = 'socialapp-v1-app-hmac-key-9f3c7e2a8b1d4065e7a9c2f4810d6b3e';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'hmac.enforcement' => 'enforce',
            'hmac.app_secret' => self::APP_SECRET,
            'hmac.timestamp_leeway_seconds' => 300,
            'hmac.nonce_ttl_seconds' => 360,
            'broadcasting.default' => 'pusher',
            'broadcasting.connections.pusher.key' => 'test-pusher-key',
            'broadcasting.connections.pusher.secret' => 'test-pusher-secret',
            'broadcasting.connections.pusher.app_id' => '123456',
            'broadcasting.connections.pusher.options.cluster' => 'ap1',
        ]);

        $this->app->make(BroadcastManager::class)->purge();
        require base_path('routes/channels.php');

        DB::setDefaultConnection('sqlite');
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        DB::statement('PRAGMA foreign_keys=ON;');

        foreach ([
            'database/migrations/2014_10_12_000000_create_users_table.php',
            'database/migrations/2019_12_14_000001_create_personal_access_tokens_table.php',
            'database/migrations/2026_12_08_000001_add_signing_key_to_personal_access_tokens_table.php',
        ] as $migrationPath) {
            $this->artisan('migrate', ['--path' => $migrationPath])->assertExitCode(0);
        }
    }

    public function test_regular_user_cannot_subscribe_to_any_report_channels(): void
    {
        $session = $this->createSignedSessionForRole('user');

        foreach (['private-reports.post', 'private-reports.comment', 'private-reports.user', 'private-moderation.pending-posts'] as $channel) {
            $this->callSignedBroadcastAuth($session, $channel)
                ->assertStatus(403);
        }
    }

    public function test_moderator_can_subscribe_to_post_and_comment_reports_but_not_user_reports(): void
    {
        $session = $this->createSignedSessionForRole('moderator');

        $this->callSignedBroadcastAuth($session, 'private-reports.post')
            ->assertOk()
            ->assertJsonStructure(['auth']);

        $this->callSignedBroadcastAuth($session, 'private-reports.comment')
            ->assertOk()
            ->assertJsonStructure(['auth']);

        $this->callSignedBroadcastAuth($session, 'private-reports.user')
            ->assertStatus(403);

        $this->callSignedBroadcastAuth($session, 'private-moderation.pending-posts')
            ->assertOk()
            ->assertJsonStructure(['auth']);
    }

    public function test_admin_and_superadmin_can_subscribe_to_all_report_channels(): void
    {
        foreach (['admin', 'superadmin'] as $role) {
            $session = $this->createSignedSessionForRole($role);

            foreach (['private-reports.post', 'private-reports.comment', 'private-reports.user', 'private-moderation.pending-posts'] as $channel) {
                $this->callSignedBroadcastAuth($session, $channel)
                    ->assertOk()
                    ->assertJsonStructure(['auth']);
            }
        }
    }

    public function test_cors_exposes_server_time_header(): void
    {
        $this->assertContains('X-Server-Time', config('cors.exposed_headers', []));
    }

    /**
     * @return array{user: User, token: string, signing_key: string}
     */
    private function createSignedSessionForRole(string $role): array
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => $role])->save();

        $signingKey = bin2hex(random_bytes(32));
        $newToken = $user->createToken('api-token');
        $newToken->accessToken->forceFill([
            'signing_key_encrypted' => Crypt::encryptString($signingKey),
        ])->save();

        return [
            'user' => $user,
            'token' => $newToken->plainTextToken,
            'signing_key' => $signingKey,
        ];
    }

    /**
     * @param array{user: User, token: string, signing_key: string} $session
     */
    private function callSignedBroadcastAuth(array $session, string $channelName)
    {
        $rawJson = (string) json_encode([
            'socket_id' => '1234.5678',
            'channel_name' => $channelName,
        ]);

        $ts = (string) now()->timestamp;
        $nonce = bin2hex(random_bytes(16));
        $contentDigest = $rawJson === ''
            ? HmacSigningService::EMPTY_BODY_SHA256
            : hash('sha256', $rawJson);

        $canonicalString = implode("\n", [
            'POST',
            '/broadcasting/auth',
            '',
            $ts,
            $nonce,
            $contentDigest,
        ]);

        $signature = hash_hmac('sha256', $canonicalString, $session['signing_key']);

        $serverVars = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer ' . $session['token'],
            'HTTP_X_SIGNATURE_VERSION' => 'v1',
            'HTTP_X_SIGNATURE_MODE' => 'session',
            'HTTP_X_TIMESTAMP' => $ts,
            'HTTP_X_NONCE' => $nonce,
            'HTTP_X_CONTENT_SHA256' => $contentDigest,
            'HTTP_X_SIGNATURE' => $signature,
        ];

        return $this->call('POST', '/broadcasting/auth', [], [], [], $serverVars, $rawJson);
    }
}
