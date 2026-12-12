<?php

namespace Tests\Feature;

use App\Events\ConversationChange;
use App\Events\MessageSent;
use App\Models\User;
use App\Services\Security\HmacSigningService;
use App\Services\TwoFactor\TotpService;
use CloudinaryLabs\CloudinaryLaravel\Facades\Cloudinary;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class HmacRequestSigningTest extends TestCase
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
            'cloudinary.cloud_url' => 'cloudinary://123456:secret@demo',
            'services.crawler.secret' => 'crawler-test-secret',
        ]);

        DB::setDefaultConnection('sqlite');
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        DB::statement('PRAGMA foreign_keys=ON;');

        foreach ([
            'database/migrations/2014_10_12_000000_create_users_table.php',
            'database/migrations/2014_10_12_100000_create_password_resets_table.php',
            'database/migrations/2019_12_14_000001_create_personal_access_tokens_table.php',
            'database/migrations/2025_10_26_041607_create_categories_table.php',
            'database/migrations/2025_10_27_081708_create_posts_table.php',
            'database/migrations/2025_10_27_081812_create_follows_table.php',
            'database/migrations/2025_10_27_081914_create_messages_table.php',
            'database/migrations/2025_10_27_082338_create_comments_table.php',
            'database/migrations/2025_10_28_081758_create_conversations_table.php',
            'database/migrations/2025_10_28_153645_create_post_votes_table.php',
            'database/migrations/2026_10_04_154122_add_source_fields_to_posts_table.php',
            'database/migrations/2026_10_11_160600_create_crawler_sources_table.php',
            'database/migrations/2026_12_07_000001_add_two_factor_columns_to_users_table.php',
            'database/migrations/2026_12_08_000001_add_signing_key_to_personal_access_tokens_table.php',
        ] as $migrationPath) {
            $this->artisan('migrate', ['--path' => $migrationPath])->assertExitCode(0);
        }

        Cache::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_valid_get_with_complex_utf8_unsorted_query_succeeds_in_app_and_session_modes(): void
    {
        $uri = '/api/posts?sort=hot&q=tin+t%E1%BB%A9c&page=1';
        $canonicalQuery = 'page=1&q=tin%20t%E1%BB%A9c&sort=hot';

        // Verify service canonicalizer independently matches expected RFC 3986 output
        $service = app(HmacSigningService::class);
        $sampleRequest = Request::create($uri, 'GET');
        $this->assertSame('/api/posts', $service->canonicalPath($sampleRequest));
        $this->assertSame($canonicalQuery, $service->canonicalQuery($sampleRequest));

        // 1) App mode (unauthenticated public feed read)
        $appHeaders = $this->buildSignedHeaders(
            'GET',
            '/api/posts',
            $canonicalQuery,
            '',
            'app',
            self::APP_SECRET
        );

        $appResponse = $this->get($uri, array_merge(['Accept' => 'application/json'], $appHeaders));
        $appResponse->assertOk()
            ->assertHeader('X-Server-Time');

        // 2) Session mode (authenticated user feed read)
        $session = $this->createSignedUserSession();
        $sessionHeaders = $this->buildSignedHeaders(
            'GET',
            '/api/posts',
            $canonicalQuery,
            '',
            'session',
            $session['signing_key'],
            $session['token']
        );

        $sessionResponse = $this->get($uri, array_merge(['Accept' => 'application/json'], $sessionHeaders));
        $sessionResponse->assertOk()
            ->assertHeader('X-Server-Time');
    }

    public function test_valid_post_json_login_2fa_and_realtime_sendmessage_and_broadcast_auth(): void
    {
        Http::fake();
        Event::fake([MessageSent::class, ConversationChange::class]);

        $totp = app(TotpService::class);
        $secret = $totp->generateSecret();

        $user = User::factory()->create([
            'email' => 'hmac2fa@example.com',
            'password' => Hash::make('Strong@Password123'),
            'two_factor_secret' => Crypt::encryptString($secret),
            'two_factor_recovery_codes' => json_encode([]),
            'two_factor_confirmed_at' => now(),
        ]);

        // Step 1: POST /api/login (app mode) -> challenge, NO signing_key yet
        $loginPayload = json_encode([
            'email' => 'hmac2fa@example.com',
            'password' => 'Strong@Password123',
        ], JSON_THROW_ON_ERROR);

        $loginRes = $this->callRawSignedJson('POST', '/api/login', $loginPayload, 'app', self::APP_SECRET);
        $loginRes->assertOk()
            ->assertJson(['two_factor_required' => true])
            ->assertJsonMissingPath('signing_key');

        $challengeToken = (string) $loginRes->json('challenge_token');

        // Step 2: POST /api/login/2fa-verify (app mode) -> token + 64-hex signing_key
        $verifyPayload = json_encode([
            'challenge_token' => $challengeToken,
            'code' => $totp->getCode($secret),
        ], JSON_THROW_ON_ERROR);

        $verifyRes = $this->callRawSignedJson('POST', '/api/login/2fa-verify', $verifyPayload, 'app', self::APP_SECRET);
        $verifyRes->assertOk();

        $token = (string) $verifyRes->json('token');
        $signingKey = (string) $verifyRes->json('signing_key');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $signingKey);

        $tokenModel = PersonalAccessToken::findToken($token);
        $this->assertNotNull($tokenModel);
        $this->assertNotEmpty($tokenModel->signing_key_encrypted);
        $this->assertNotSame($signingKey, $tokenModel->signing_key_encrypted);
        $this->assertSame($signingKey, Crypt::decryptString($tokenModel->signing_key_encrypted));

        // Step 3: POST /realtime/sendmessage in session mode
        $receiver = User::factory()->create();
        $chatPayload = json_encode([
            'receiver_id' => $receiver->id,
            'content' => 'Tin nhắn đã ký HMAC-SHA256',
        ], JSON_THROW_ON_ERROR);

        $chatRes = $this->callRawSignedJson('POST', '/realtime/sendmessage', $chatPayload, 'session', $signingKey, $token);
        $chatRes->assertOk()
            ->assertJsonFragment(['content' => 'Tin nhắn đã ký HMAC-SHA256'])
            ->assertHeader('X-Server-Time');

        // Step 4: POST /broadcasting/auth (FormBody application/x-www-form-urlencoded)
        $formBody = http_build_query([
            'channel_name' => 'private-App.Models.User.' . $user->id,
            'socket_id' => '1234.5678',
        ]);
        $broadcastHeaders = $this->buildSignedHeaders(
            'POST',
            '/broadcasting/auth',
            '',
            $formBody,
            'session',
            $signingKey,
            $token
        );

        Broadcast::shouldReceive('auth')
            ->once()
            ->andReturn(response()->json(['auth' => 'mock-pusher-auth']));

        $serverVars = $this->headersToServerVars(array_merge($broadcastHeaders, [
            'Accept' => 'application/json',
            'Content-Type' => 'application/x-www-form-urlencoded',
        ]));

        $broadcastRes = $this->call('POST', '/broadcasting/auth', [
            'channel_name' => 'private-App.Models.User.' . $user->id,
            'socket_id' => '1234.5678',
        ], [], [], $serverVars, $formBody);

        $broadcastRes->assertOk()
            ->assertHeader('X-Server-Time');
    }

    public function test_multipart_upload_succeeds_with_valid_digest_and_rejects_tampered_file_or_field(): void
    {
        $session = $this->createSignedUserSession();
        $validFile = UploadedFile::fake()->image('avatar.png', 10, 10);
        $fileSha256 = (string) hash_file('sha256', $validFile->getRealPath());
        $validManifest = 'file:file=' . $fileSha256;
        $validDigest = HmacSigningService::MULTIPART_V1_PREFIX . hash('sha256', $validManifest);

        Cloudinary::shouldReceive('upload')
            ->once()
            ->andReturn(new class {
                public function getSecurePath(): string
                {
                    return 'https://res.cloudinary.com/demo/image/upload/v1/sample.png';
                }
            });

        $validHeaders = $this->buildSignedHeadersWithDigest(
            'POST',
            '/api/image-upload',
            '',
            $validDigest,
            'session',
            $session['signing_key'],
            $session['token']
        );

        $okRes = $this->post('/api/image-upload', ['file' => $validFile], array_merge(['Accept' => 'application/json'], $validHeaders));
        $okRes->assertOk()
            ->assertJson(['location' => 'https://res.cloudinary.com/demo/image/upload/v1/sample.png']);

        // Tamper image bytes while reusing newly signed old digest -> 403
        $tamperedFile = UploadedFile::fake()->image('avatar.png', 12, 12);
        $staleDigestHeaders = $this->buildSignedHeadersWithDigest(
            'POST',
            '/api/image-upload',
            '',
            $validDigest,
            'session',
            $session['signing_key'],
            $session['token']
        );

        $tamperRes = $this->post('/api/image-upload', ['file' => $tamperedFile], array_merge(['Accept' => 'application/json'], $staleDigestHeaders));
        $tamperRes->assertStatus(403)
            ->assertJson(['error_code' => 'HMAC_INVALID_SIGNATURE']);

        // Tamper field name in manifest (avatar instead of file) -> 403
        $thirdFile = UploadedFile::fake()->image('avatar.png', 10, 10);
        $thirdSha256 = (string) hash_file('sha256', $thirdFile->getRealPath());
        $wrongFieldDigest = HmacSigningService::MULTIPART_V1_PREFIX . hash('sha256', 'file:avatar=' . $thirdSha256);
        $wrongFieldHeaders = $this->buildSignedHeadersWithDigest(
            'POST',
            '/api/image-upload',
            '',
            $wrongFieldDigest,
            'session',
            $session['signing_key'],
            $session['token']
        );

        $wrongFieldRes = $this->post('/api/image-upload', ['file' => $thirdFile], array_merge(['Accept' => 'application/json'], $wrongFieldHeaders));
        $wrongFieldRes->assertStatus(403)
            ->assertJson(['error_code' => 'HMAC_INVALID_SIGNATURE']);
    }

    public function test_tampering_body_query_path_or_method_returns_403_invalid_signature(): void
    {
        Event::fake([MessageSent::class, ConversationChange::class]);
        $session = $this->createSignedUserSession();
        $receiver = User::factory()->create();

        // 1) Tamper JSON body (receiver_id changed)
        $origPayload = json_encode(['receiver_id' => $receiver->id, 'content' => 'Hello'], JSON_THROW_ON_ERROR);
        $tamperedPayload = json_encode(['receiver_id' => $receiver->id + 99, 'content' => 'Hello'], JSON_THROW_ON_ERROR);

        $bodySigHeaders = $this->buildSignedHeaders(
            'POST',
            '/realtime/sendmessage',
            '',
            $origPayload,
            'session',
            $session['signing_key'],
            $session['token']
        );

        $this->call('POST', '/realtime/sendmessage', [], [], [], $this->headersToServerVars(array_merge($bodySigHeaders, [
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ])), $tamperedPayload)
            ->assertStatus(403)
            ->assertJson(['error_code' => 'HMAC_INVALID_SIGNATURE']);

        // 2) Tamper query parameter
        $querySigHeaders = $this->buildSignedHeaders('GET', '/api/posts', 'page=1', '', 'app', self::APP_SECRET);
        $this->get('/api/posts?page=2', array_merge(['Accept' => 'application/json'], $querySigHeaders))
            ->assertStatus(403)
            ->assertJson(['error_code' => 'HMAC_INVALID_SIGNATURE']);

        // 3) Tamper path (/api/posts/1 -> /api/posts/999 must fail 403 before 404 model binding)
        $pathSigHeaders = $this->buildSignedHeaders('GET', '/api/posts/1', '', '', 'app', self::APP_SECRET);
        $this->get('/api/posts/999', array_merge(['Accept' => 'application/json'], $pathSigHeaders))
            ->assertStatus(403)
            ->assertJson(['error_code' => 'HMAC_INVALID_SIGNATURE']);

        // 4) Tamper HTTP method (signed GET, sent as DELETE)
        $methodSigHeaders = $this->buildSignedHeaders(
            'GET',
            '/api/posts/1',
            '',
            '',
            'session',
            $session['signing_key'],
            $session['token']
        );
        $this->delete('/api/posts/1', [], array_merge(['Accept' => 'application/json'], $methodSigHeaders))
            ->assertStatus(403)
            ->assertJson(['error_code' => 'HMAC_INVALID_SIGNATURE']);
    }

    public function test_bearer_token_with_app_mode_signature_is_blocked(): void
    {
        $session = $this->createSignedUserSession();

        // Client attaches Bearer token AND sets X-Signature-Mode: app signed by APP_SECRET -> MUST reject 403
        $downgradeHeaders = $this->buildSignedHeaders(
            'GET',
            '/api/user',
            '',
            '',
            'app',
            self::APP_SECRET,
            $session['token']
        );

        $this->get('/api/user', array_merge(['Accept' => 'application/json'], $downgradeHeaders))
            ->assertStatus(403)
            ->assertJson(['error_code' => 'HMAC_INVALID_SIGNATURE']);

        // Conversely, session mode without Bearer token -> MUST reject 403
        $missingBearerHeaders = $this->buildSignedHeaders(
            'GET',
            '/api/posts',
            '',
            '',
            'session',
            $session['signing_key']
        );

        $this->get('/api/posts', array_merge(['Accept' => 'application/json'], $missingBearerHeaders))
            ->assertStatus(403)
            ->assertJson(['error_code' => 'HMAC_INVALID_SIGNATURE']);
    }

    public function test_replay_with_same_nonce_is_rejected_with_403_nonce_replayed(): void
    {
        $session = $this->createSignedUserSession();
        $fixedNonce = 'replaynonce00000000000000000001';
        $headers = $this->buildSignedHeaders(
            'GET',
            '/api/user',
            '',
            '',
            'session',
            $session['signing_key'],
            $session['token'],
            now()->timestamp,
            $fixedNonce
        );

        // 1st attempt succeeds
        $this->get('/api/user', array_merge(['Accept' => 'application/json'], $headers))->assertOk();

        // 2nd identical replay fails with HMAC_NONCE_REPLAYED
        $this->get('/api/user', array_merge(['Accept' => 'application/json'], $headers))
            ->assertStatus(403)
            ->assertJson(['error_code' => 'HMAC_NONCE_REPLAYED']);

        // Forged signature with unused nonce must NOT consume that nonce
        $freshNonce = 'unusednonce00000000000000000002';
        $badHeaders = $this->buildSignedHeaders(
            'GET',
            '/api/user',
            '',
            '',
            'session',
            str_repeat('0', 64),
            $session['token'],
            now()->timestamp,
            $freshNonce
        );
        $this->get('/api/user', array_merge(['Accept' => 'application/json'], $badHeaders))
            ->assertStatus(403)
            ->assertJson(['error_code' => 'HMAC_INVALID_SIGNATURE']);

        $validSameNonce = $this->buildSignedHeaders(
            'GET',
            '/api/user',
            '',
            '',
            'session',
            $session['signing_key'],
            $session['token'],
            now()->timestamp,
            $freshNonce
        );
        $this->get('/api/user', array_merge(['Accept' => 'application/json'], $validSameNonce))->assertOk();
    }

    public function test_timestamp_outside_leeway_returns_403_with_server_time(): void
    {
        $now = 1796637600;
        Carbon::setTestNow(Carbon::createFromTimestamp($now, 'UTC'));

        $staleTimestamp = $now - 301;
        $headers = $this->buildSignedHeaders(
            'GET',
            '/api/posts',
            '',
            '',
            'app',
            self::APP_SECRET,
            null,
            $staleTimestamp
        );

        $this->get('/api/posts', array_merge(['Accept' => 'application/json'], $headers))
            ->assertStatus(403)
            ->assertHeader('X-Server-Time', (string) $now)
            ->assertJson([
                'error_code' => 'HMAC_TIMESTAMP_EXPIRED',
                'server_time' => $now,
            ]);
    }

    public function test_enforcement_modes_and_excluded_routes(): void
    {
        // Enforce + missing headers -> 403 HMAC_MISSING_HEADERS
        $this->get('/api/posts', ['Accept' => 'application/json'])
            ->assertStatus(403)
            ->assertJson(['error_code' => 'HMAC_MISSING_HEADERS']);

        // Enforce + unsupported version -> 403 HMAC_UNSUPPORTED_VERSION
        $badVerHeaders = $this->buildSignedHeaders('GET', '/api/posts', '', '', 'app', self::APP_SECRET);
        $badVerHeaders['X-Signature-Version'] = 'v2';
        $this->get('/api/posts', array_merge(['Accept' => 'application/json'], $badVerHeaders))
            ->assertStatus(403)
            ->assertJson(['error_code' => 'HMAC_UNSUPPORTED_VERSION']);

        // Excluded route (/api/crawler/sources) still works in enforce without HMAC headers
        $this->get('/api/crawler/sources?token=crawler-test-secret', ['Accept' => 'application/json'])->assertOk();

        // Optional mode: unsigned allowed, invalid signature still rejected 403
        config(['hmac.enforcement' => 'optional']);
        $this->get('/api/posts', ['Accept' => 'application/json'])->assertOk();

        $invalidHeaders = $this->buildSignedHeaders('GET', '/api/posts', '', '', 'app', 'wrong-secret');
        $this->get('/api/posts', array_merge(['Accept' => 'application/json'], $invalidHeaders))
            ->assertStatus(403)
            ->assertJson(['error_code' => 'HMAC_INVALID_SIGNATURE']);

        // Off mode: even missing or invalid headers bypass verification
        config(['hmac.enforcement' => 'off']);
        $this->get('/api/posts', ['Accept' => 'application/json'])->assertOk();
        $this->get('/api/posts', array_merge(['Accept' => 'application/json'], $invalidHeaders))->assertOk();
    }

    public function test_logout_and_password_change_revoke_old_token_and_signing_key(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('OldStrong@Password123'),
        ]);

        // Login Device A and Device B
        $loginBody = json_encode([
            'email' => $user->email,
            'password' => 'OldStrong@Password123',
        ], JSON_THROW_ON_ERROR);

        $devA = $this->callRawSignedJson('POST', '/api/login', $loginBody, 'app', self::APP_SECRET);
        $devA->assertOk();
        $tokenA = (string) $devA->json('token');
        $keyA = (string) $devA->json('signing_key');

        $devB = $this->callRawSignedJson('POST', '/api/login', $loginBody, 'app', self::APP_SECRET);
        $devB->assertOk();
        $tokenB = (string) $devB->json('token');
        $keyB = (string) $devB->json('signing_key');

        // Device A changes password -> Device B revoked, Device A stays active
        $pwBody = json_encode([
            'current_password' => 'OldStrong@Password123',
            'password' => 'NewStrong@Password456',
            'password_confirmation' => 'NewStrong@Password456',
        ], JSON_THROW_ON_ERROR);
        $this->callRawSignedJson('PATCH', '/api/profile/password', $pwBody, 'session', $keyA, $tokenA)
            ->assertOk();

        $devBCheck = $this->buildSignedHeaders('GET', '/api/user', '', '', 'session', $keyB, $tokenB);
        $this->get('/api/user', array_merge(['Accept' => 'application/json'], $devBCheck))
            ->assertStatus(403)
            ->assertJson(['error_code' => 'HMAC_INVALID_SIGNATURE']);

        $devACheck = $this->buildSignedHeaders('GET', '/api/user', '', '', 'session', $keyA, $tokenA);
        $this->get('/api/user', array_merge(['Accept' => 'application/json'], $devACheck))->assertOk();

        // Device A logs out -> tokenA + keyA immediately invalidated
        $this->callRawSignedJson('POST', '/api/logout', '', 'session', $keyA, $tokenA)
            ->assertOk();

        $postLogoutCheck = $this->buildSignedHeaders('GET', '/api/user', '', '', 'session', $keyA, $tokenA);
        $this->get('/api/user', array_merge(['Accept' => 'application/json'], $postLogoutCheck))
            ->assertStatus(403)
            ->assertJson(['error_code' => 'HMAC_INVALID_SIGNATURE']);
    }

    /**
     * @return array{user: User, token: string, signing_key: string}
     */
    private function createSignedUserSession(): array
    {
        $user = User::factory()->create();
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
     * @return array<string, string>
     */
    private function buildSignedHeaders(
        string $method,
        string $canonicalPath,
        string $canonicalQuery,
        string $rawBody,
        string $mode,
        string $key,
        ?string $bearerToken = null,
        ?int $timestamp = null,
        ?string $nonce = null
    ): array {
        $contentDigest = $rawBody === ''
            ? HmacSigningService::EMPTY_BODY_SHA256
            : hash('sha256', $rawBody);

        return $this->buildSignedHeadersWithDigest(
            $method,
            $canonicalPath,
            $canonicalQuery,
            $contentDigest,
            $mode,
            $key,
            $bearerToken,
            $timestamp,
            $nonce
        );
    }

    /**
     * @return array<string, string>
     */
    private function buildSignedHeadersWithDigest(
        string $method,
        string $canonicalPath,
        string $canonicalQuery,
        string $contentDigest,
        string $mode,
        string $key,
        ?string $bearerToken = null,
        ?int $timestamp = null,
        ?string $nonce = null
    ): array {
        $ts = (string) ($timestamp ?? now()->timestamp);
        $n = $nonce ?? bin2hex(random_bytes(16));

        $canonicalString = implode("\n", [
            strtoupper($method),
            $canonicalPath,
            $canonicalQuery,
            $ts,
            $n,
            $contentDigest,
        ]);

        $signature = hash_hmac('sha256', $canonicalString, $key);

        $headers = [
            'X-Signature-Version' => 'v1',
            'X-Signature-Mode' => $mode,
            'X-Timestamp' => $ts,
            'X-Nonce' => $n,
            'X-Content-SHA256' => $contentDigest,
            'X-Signature' => $signature,
        ];

        if ($bearerToken !== null && $bearerToken !== '') {
            $headers['Authorization'] = 'Bearer ' . $bearerToken;
        }

        return $headers;
    }

    private function callRawSignedJson(
        string $method,
        string $path,
        string $rawJson,
        string $mode,
        string $key,
        ?string $bearerToken = null
    ) {
        $headers = $this->buildSignedHeaders($method, $path, '', $rawJson, $mode, $key, $bearerToken);
        $serverVars = $this->headersToServerVars(array_merge($headers, [
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ]));

        return $this->call($method, $path, [], [], [], $serverVars, $rawJson);
    }

    /**
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    private function headersToServerVars(array $headers): array
    {
        $server = [];
        foreach ($headers as $name => $value) {
            $key = strtoupper(str_replace('-', '_', $name));
            if ($key === 'CONTENT_TYPE') {
                $server['CONTENT_TYPE'] = $value;
            } else {
                $server['HTTP_' . $key] = $value;
            }
        }

        return $server;
    }
}
