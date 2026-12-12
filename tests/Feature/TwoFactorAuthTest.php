<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Auth\AuthSessionService;
use App\Services\TwoFactor\TotpService;
use App\Services\TwoFactor\TwoFactorChallengeStore;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Tests\TestCase;

class TwoFactorAuthTest extends TestCase
{
    private TotpService $totp;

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

        foreach ([
            'database/migrations/2014_10_12_000000_create_users_table.php',
            'database/migrations/2014_10_12_100000_create_password_resets_table.php',
            'database/migrations/2019_12_14_000001_create_personal_access_tokens_table.php',
            'database/migrations/2026_12_07_000001_add_two_factor_columns_to_users_table.php',
            'database/migrations/2026_12_08_000001_add_signing_key_to_personal_access_tokens_table.php',
        ] as $migrationPath) {
            $this->artisan('migrate', ['--path' => $migrationPath])->assertExitCode(0);
        }

        Cache::store(config('two_factor.challenge_store'))->flush();
        $this->totp = app(TotpService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_totp_service_matches_rfc6238_test_vectors_window_and_replay_guard(): void
    {
        $rawKey = '12345678901234567890';
        $base32Secret = $this->totp->base32Encode($rawKey);

        $this->assertSame('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', $base32Secret);
        $this->assertSame($rawKey, $this->totp->base32Decode($base32Secret));

        // RFC 6238 Appendix B SHA-1 test vectors (mod 10^6)
        $this->assertSame('287082', $this->totp->getCode($base32Secret, 59));
        $this->assertSame('081804', $this->totp->getCode($base32Secret, 1111111109));
        $this->assertSame('005924', $this->totp->getCode($base32Secret, 1234567890));
        $this->assertSame('353130', $this->totp->getCode($base32Secret, 20000000000));

        // Clock skew window (±1 timestep = ±30s) vs ±2 timesteps
        $baseTimestamp = 1700000010; // timestep 56666667
        $prevCode = $this->totp->getCode($base32Secret, $baseTimestamp - 30);
        $nextCode = $this->totp->getCode($base32Secret, $baseTimestamp + 30);
        $tooOldCode = $this->totp->getCode($base32Secret, $baseTimestamp - 60);

        $this->assertSame(56666666, $this->totp->verifyCode($base32Secret, $prevCode, null, $baseTimestamp));
        $this->assertSame(56666668, $this->totp->verifyCode($base32Secret, $nextCode, null, $baseTimestamp));
        $this->assertNull($this->totp->verifyCode($base32Secret, $tooOldCode, null, $baseTimestamp));

        // Replay protection: already used timestep 56666667 cannot accept step <= 56666667
        $currentCode = $this->totp->getCode($base32Secret, $baseTimestamp);
        $this->assertNull($this->totp->verifyCode($base32Secret, $currentCode, 56666667, $baseTimestamp));
        $this->assertSame(56666668, $this->totp->verifyCode($base32Secret, $nextCode, 56666667, $baseTimestamp));
    }

    public function test_setup_without_confirm_does_not_enable_two_factor_or_expose_secret(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('Strong@123'),
        ]);
        $token = $user->createToken('phone')->plainTextToken;

        $this->withToken($token)
            ->postJson('/api/2fa/setup', ['current_password' => 'Wrong@123'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['current_password']);

        $setupResp = $this->withToken($token)
            ->postJson('/api/2fa/setup', ['current_password' => 'Strong@123']);

        $setupResp->assertOk()
            ->assertJsonStructure(['secret', 'otpauth_uri', 'message']);

        $secret = $setupResp->json('secret');
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $secret);
        $this->assertStringContainsString("secret={$secret}", $setupResp->json('otpauth_uri'));

        $fresh = $user->fresh();
        $this->assertNotNull($fresh->two_factor_secret);
        $this->assertNotSame($secret, $fresh->two_factor_secret);
        $this->assertSame($secret, Crypt::decryptString($fresh->two_factor_secret));
        $this->assertNull($fresh->two_factor_confirmed_at);
        $this->assertFalse($fresh->hasEnabledTwoFactorAuthentication());

        // /api/user must never serialize secret or recovery codes
        $meResp = $this->withToken($token)->getJson('/api/user')->assertOk();
        $meResp->assertJsonMissingPath('two_factor_secret')
            ->assertJsonMissingPath('two_factor_recovery_codes')
            ->assertJsonPath('two_factor_enabled', false);

        // Unconfirmed setup must NOT block normal 1-step login
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $loginResp = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'Strong@123',
        ]);
        $loginResp->assertOk()
            ->assertJsonPath('two_factor_required', false);
        $this->assertNotEmpty($loginResp->json('token'));
    }

    public function test_confirm_rejects_invalid_otp_and_activates_two_factor_with_hashed_recovery_codes(): void
    {
        Carbon::setTestNow(Carbon::createFromTimestamp(1700000010));

        $user = User::factory()->create([
            'password' => Hash::make('Strong@123'),
        ]);
        $token = $user->createToken('phone')->plainTextToken;

        $secret = $this->withToken($token)
            ->postJson('/api/2fa/setup', ['current_password' => 'Strong@123'])
            ->assertOk()
            ->json('secret');

        $this->withToken($token)
            ->postJson('/api/2fa/confirm', ['code' => '000000'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['code']);

        $otp = $this->totp->getCode($secret, Carbon::now()->timestamp);

        $confirmResp = $this->withToken($token)
            ->postJson('/api/2fa/confirm', ['code' => $otp]);

        $confirmResp->assertOk()
            ->assertJsonPath('enabled', true);

        $recoveryCodes = $confirmResp->json('recovery_codes');
        $this->assertCount(8, $recoveryCodes);
        foreach ($recoveryCodes as $code) {
            $this->assertMatchesRegularExpression('/^[2-9A-HJ-NP-Z]{4}-[2-9A-HJ-NP-Z]{4}-[2-9A-HJ-NP-Z]{4}$/', $code);
        }

        $fresh = $user->fresh();
        $this->assertTrue($fresh->hasEnabledTwoFactorAuthentication());
        $this->assertNotNull($fresh->two_factor_confirmed_at);

        // Database must store hashes only, never plaintext recovery codes
        foreach ($recoveryCodes as $plainCode) {
            $normalized = str_replace('-', '', $plainCode);
            $this->assertStringNotContainsString($plainCode, (string) $fresh->two_factor_recovery_codes);
            $this->assertStringNotContainsString($normalized, (string) $fresh->two_factor_recovery_codes);
        }

        $this->withToken($token)
            ->getJson('/api/2fa/status')
            ->assertOk()
            ->assertJsonPath('enabled', true)
            ->assertJsonPath('recovery_codes_remaining', 8);
    }

    public function test_login_admin_login_and_oauth_require_second_factor_without_minting_sanctum_token(): void
    {
        Carbon::setTestNow(Carbon::createFromTimestamp(1700000010));

        ['user' => $user] = $this->createEnabledTwoFactorUser('admin', false);
        $this->assertSame(0, $user->tokens()->count());

        $loginResp = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'Strong@123',
        ]);
        $loginResp->assertOk()
            ->assertJsonPath('two_factor_required', true)
            ->assertJsonPath('expires_in', 300)
            ->assertJsonMissingPath('token');
        $this->assertNotEmpty($loginResp->json('challenge_token'));
        $this->assertSame(0, $user->tokens()->count());

        $adminResp = $this->postJson('/api/admin/login', [
            'email' => $user->email,
            'password' => 'Strong@123',
        ]);
        $adminResp->assertOk()
            ->assertJsonPath('two_factor_required', true)
            ->assertJsonMissingPath('token');
        $this->assertSame(0, $user->tokens()->count());

        $socialiteUser = Mockery::mock(SocialiteUser::class);
        $socialiteUser->shouldReceive('getId')->andReturn('g-2fa');
        $socialiteUser->shouldReceive('getEmail')->andReturn($user->email);
        $socialiteUser->shouldReceive('getName')->andReturn($user->name);
        $socialiteUser->shouldReceive('getAvatar')->andReturn('https://example.com/avatar.png');

        $provider = Mockery::mock(Provider::class);
        $provider->shouldReceive('stateless')->andReturnSelf();
        $provider->shouldReceive('user')->andReturn($socialiteUser);
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

        $oauthResp = $this->get('/api/login/google/callback');
        $oauthResp->assertOk()
            ->assertSee('status: "two_factor_required"', false)
            ->assertSee('token: ""', false);
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_verify_login_with_totp_succeeds_and_blocks_otp_and_challenge_replay(): void
    {
        $startTimestamp = 1700000010;
        Carbon::setTestNow(Carbon::createFromTimestamp($startTimestamp));

        ['user' => $user, 'secret' => $secret] = $this->createEnabledTwoFactorUser();

        $challenge1 = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'Strong@123',
        ])->assertOk()->json('challenge_token');

        // Confirm occurred at timestep 56666667, advance 30s to timestep 56666668
        Carbon::setTestNow(Carbon::createFromTimestamp($startTimestamp + 30));
        $otpStep2 = $this->totp->getCode($secret, Carbon::now()->timestamp);

        $verifyResp = $this->postJson('/api/login/2fa-verify', [
            'challenge_token' => $challenge1,
            'code' => $otpStep2,
        ]);

        $verifyResp->assertOk()
            ->assertJsonPath('used_recovery_code', false)
            ->assertJsonPath('recovery_codes_remaining', 8)
            ->assertJsonPath('user.two_factor_enabled', true)
            ->assertJsonMissingPath('user.banned_until');

        $bearer = $verifyResp->json('token');
        $this->assertNotEmpty($bearer);

        $this->withToken($bearer)->getJson('/api/user')->assertOk();

        // Consumed challenge token cannot be reused
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/login/2fa-verify', [
            'challenge_token' => $challenge1,
            'code' => $otpStep2,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['challenge_token']);

        // Same OTP in the same 30s timestep must be rejected even with a brand new challenge
        $challenge2 = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'Strong@123',
        ])->assertOk()->json('challenge_token');

        $this->postJson('/api/login/2fa-verify', [
            'challenge_token' => $challenge2,
            'code' => $otpStep2,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['code']);

        // Next 30s window succeeds cleanly
        Carbon::setTestNow(Carbon::createFromTimestamp($startTimestamp + 60));
        $otpStep3 = $this->totp->getCode($secret, Carbon::now()->timestamp);

        $this->postJson('/api/login/2fa-verify', [
            'challenge_token' => $challenge2,
            'code' => $otpStep3,
        ])->assertOk();
    }

    public function test_verify_login_with_recovery_code_consumes_code_single_use(): void
    {
        Carbon::setTestNow(Carbon::createFromTimestamp(1700000010));

        ['user' => $user, 'recovery_codes' => $recoveryCodes] = $this->createEnabledTwoFactorUser();
        $firstCode = $recoveryCodes[0];

        $challenge1 = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'Strong@123',
        ])->assertOk()->json('challenge_token');

        $verifyResp = $this->postJson('/api/login/2fa-verify', [
            'challenge_token' => $challenge1,
            'code' => strtolower(str_replace('-', '', $firstCode)),
        ]);

        $verifyResp->assertOk()
            ->assertJsonPath('used_recovery_code', true)
            ->assertJsonPath('recovery_codes_remaining', 7);
        $this->assertNotEmpty($verifyResp->json('token'));

        // Reusing the same recovery code must fail
        $challenge2 = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'Strong@123',
        ])->assertOk()->json('challenge_token');

        $this->postJson('/api/login/2fa-verify', [
            'challenge_token' => $challenge2,
            'code' => $firstCode,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['code']);
    }

    public function test_verify_login_locks_challenge_after_five_failed_attempts_and_rejects_expired_challenge(): void
    {
        Carbon::setTestNow(Carbon::createFromTimestamp(1700000010));

        ['user' => $user] = $this->createEnabledTwoFactorUser();

        $challengeToken = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'Strong@123',
        ])->assertOk()->json('challenge_token');

        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $this->postJson('/api/login/2fa-verify', [
                'challenge_token' => $challengeToken,
                'code' => '000000',
            ])->assertStatus(422)
                ->assertJsonValidationErrors(['code']);
        }

        /** @var TwoFactorChallengeStore $store */
        $store = app(TwoFactorChallengeStore::class);
        $activeAfterFour = $store->findActive($challengeToken);
        $this->assertNotNull($activeAfterFour);
        $this->assertSame(4, $activeAfterFour['attempts']);

        // 5th invalid attempt triggers lock, deletes challenge key, and returns 429
        $this->postJson('/api/login/2fa-verify', [
            'challenge_token' => $challengeToken,
            'code' => '000000',
        ])->assertStatus(429);

        $this->assertNull($store->findActive($challengeToken));
        $cacheRepo = Cache::store(config('two_factor.challenge_store'));
        $this->assertNull($cacheRepo->get($store->challengeKey($store->hashToken($challengeToken))));

        // 6th attempt must fail as expired/missing challenge_token
        $this->postJson('/api/login/2fa-verify', [
            'challenge_token' => $challengeToken,
            'code' => '000000',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['challenge_token']);

        // Fresh challenge expired after > 5 minutes must return 422
        $challengeToken2 = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'Strong@123',
        ])->assertOk()->json('challenge_token');

        Carbon::setTestNow(Carbon::createFromTimestamp(1700000010 + 305));

        $this->postJson('/api/login/2fa-verify', [
            'challenge_token' => $challengeToken2,
            'code' => '000000',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['challenge_token']);
    }

    public function test_regenerate_recovery_codes_and_disable_require_password_and_work_cleanly(): void
    {
        Carbon::setTestNow(Carbon::createFromTimestamp(1700000010));

        ['user' => $user, 'secret' => $secret, 'token' => $token, 'recovery_codes' => $oldCodes] =
            $this->createEnabledTwoFactorUser();

        // Regenerate rejects wrong current_password
        $this->withToken($token)
            ->postJson('/api/2fa/recovery-codes/regenerate', [
                'current_password' => 'WrongPass@123',
            ])->assertStatus(422)
            ->assertJsonValidationErrors(['current_password']);

        $regenResp = $this->withToken($token)
            ->postJson('/api/2fa/recovery-codes/regenerate', [
                'current_password' => 'Strong@123',
            ])->assertOk();

        $newCodes = $regenResp->json('recovery_codes');
        $this->assertCount(8, $newCodes);
        $this->assertNotEquals($oldCodes, $newCodes);

        // Old recovery code no longer works
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $challenge = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'Strong@123',
        ])->assertOk()->json('challenge_token');

        $this->postJson('/api/login/2fa-verify', [
            'challenge_token' => $challenge,
            'code' => $oldCodes[0],
        ])->assertStatus(422);

        // Disable rejects wrong password and wrong code
        $this->withToken($token)
            ->postJson('/api/2fa/disable', [
                'current_password' => 'WrongPass@123',
                'code' => $newCodes[0],
            ])->assertStatus(422)
            ->assertJsonValidationErrors(['current_password']);

        Carbon::setTestNow(Carbon::createFromTimestamp(1700000040));
        $validOtp = $this->totp->getCode($secret, Carbon::now()->timestamp);

        $this->withToken($token)
            ->postJson('/api/2fa/disable', [
                'current_password' => 'Strong@123',
                'code' => $validOtp,
            ])->assertOk()
            ->assertJsonPath('enabled', false);

        $fresh = $user->fresh();
        $this->assertFalse($fresh->hasEnabledTwoFactorAuthentication());
        $this->assertNull($fresh->two_factor_secret);
        $this->assertNull($fresh->two_factor_recovery_codes);
        $this->assertNull($fresh->two_factor_confirmed_at);

        // Login returns to 1-step without 2FA
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'Strong@123',
        ])->assertOk()
            ->assertJsonPath('two_factor_required', false);
    }

    public function test_revoking_sessions_and_disabling_two_factor_invalidate_active_challenges_in_cache_same_second(): void
    {
        $baseTimestamp = 1700000010;
        Carbon::setTestNow(Carbon::createFromTimestamp($baseTimestamp));

        ['user' => $user, 'secret' => $secret] = $this->createEnabledTwoFactorUser();

        // Advance 30s to next timestep, then keep clock fixed within the exact same second
        $sameSecond = $baseTimestamp + 30;
        Carbon::setTestNow(Carbon::createFromTimestamp($sameSecond));

        $challengeA = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'Strong@123',
        ])->assertOk()->json('challenge_token');

        app(AuthSessionService::class)->revokeAllSessions($user);

        // New challenge issued within the exact same second after revoke must remain valid
        $challengeB = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'Strong@123',
        ])->assertOk()->json('challenge_token');

        $otpStep2 = $this->totp->getCode($secret, $sameSecond);

        /** @var TwoFactorChallengeStore $store */
        $store = app(TwoFactorChallengeStore::class);
        $cacheRepo = Cache::store(config('two_factor.challenge_store'));

        // Revoked challengeA fails 422 and gets purged from cache
        $this->postJson('/api/login/2fa-verify', [
            'challenge_token' => $challengeA,
            'code' => $otpStep2,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['challenge_token']);

        $this->assertNull($cacheRepo->get($store->challengeKey($store->hashToken($challengeA))));

        // Newer challengeB issued in the same second succeeds
        $this->postJson('/api/login/2fa-verify', [
            'challenge_token' => $challengeB,
            'code' => $otpStep2,
        ])->assertOk();

        // Next timestep: create challengeC, then disable 2FA -> challengeC must fail 422
        $nextSecond = $baseTimestamp + 60;
        Carbon::setTestNow(Carbon::createFromTimestamp($nextSecond));

        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $challengeC = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'Strong@123',
        ])->assertOk()->json('challenge_token');

        $activeToken = $user->createToken('manage-device')->plainTextToken;
        $this->withToken($activeToken)
            ->postJson('/api/2fa/disable', [
                'current_password' => 'Strong@123',
                'code' => $this->totp->getCode($secret, $nextSecond),
            ])->assertOk()
            ->assertJsonPath('enabled', false);

        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/login/2fa-verify', [
            'challenge_token' => $challengeC,
            'code' => '000000',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['challenge_token']);
    }

    public function test_failed_attempts_do_not_extend_original_ttl_and_cache_never_uses_plaintext_token(): void
    {
        $issuedTimestamp = 1700000010;
        Carbon::setTestNow(Carbon::createFromTimestamp($issuedTimestamp));

        ['user' => $user] = $this->createEnabledTwoFactorUser();

        $challengeToken = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'Strong@123',
        ])->assertOk()->json('challenge_token');

        /** @var TwoFactorChallengeStore $store */
        $store = app(TwoFactorChallengeStore::class);
        $cacheRepo = Cache::store(config('two_factor.challenge_store'));

        // Raw plaintext token must never be used as cache key; SHA-256 hashed key holds metadata
        $this->assertNull($cacheRepo->get('2fa:challenge:' . $challengeToken));
        $storedPayload = $cacheRepo->get($store->challengeKey($store->hashToken($challengeToken)));
        $this->assertIsArray($storedPayload);
        $this->assertSame($issuedTimestamp + 300, $storedPayload['expires_at']);

        // Advance 200s and record a failed attempt -> original expires_at must stay unchanged
        Carbon::setTestNow(Carbon::createFromTimestamp($issuedTimestamp + 200));
        $this->postJson('/api/login/2fa-verify', [
            'challenge_token' => $challengeToken,
            'code' => '000000',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['code']);

        $afterFail = $store->findActive($challengeToken);
        $this->assertNotNull($afterFail);
        $this->assertSame(1, $afterFail['attempts']);
        $this->assertSame($issuedTimestamp + 300, $afterFail['expires_at']);

        // Advance to 5s past original 300s deadline (only 105s after wrong attempt) -> must expire
        Carbon::setTestNow(Carbon::createFromTimestamp($issuedTimestamp + 305));
        $this->postJson('/api/login/2fa-verify', [
            'challenge_token' => $challengeToken,
            'code' => '000000',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['challenge_token']);

        $this->assertNull($store->findActive($challengeToken));
    }

    /**
     * @return array{user: User, secret: string, token: string|null, recovery_codes: array<int, string>}
     */
    private function createEnabledTwoFactorUser(string $role = 'user', bool $issueActiveToken = true): array
    {
        $user = User::factory()->create([
            'password' => Hash::make('Strong@123'),
            'role' => $role,
        ]);

        $token = $user->createToken('setup-device')->plainTextToken;

        $secret = $this->withToken($token)
            ->postJson('/api/2fa/setup', ['current_password' => 'Strong@123'])
            ->assertOk()
            ->json('secret');

        $otp = $this->totp->getCode($secret, Carbon::now()->timestamp);

        $recoveryCodes = $this->withToken($token)
            ->postJson('/api/2fa/confirm', ['code' => $otp])
            ->assertOk()
            ->json('recovery_codes');

        // Delete setup token so callers can inspect exact token counts cleanly
        $user->tokens()->delete();
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $freshToken = $issueActiveToken ? $user->createToken('active-device')->plainTextToken : null;

        return [
            'user' => $user->fresh(),
            'secret' => $secret,
            'token' => $freshToken,
            'recovery_codes' => $recoveryCodes,
        ];
    }
}
