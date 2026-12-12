<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Tests\TestCase;

class AuthSecurityHardeningTest extends TestCase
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
    }

    public function test_passwords_are_hashed_with_argon2id_and_unique_salts(): void
    {
        Http::fake();
        $this->assertSame('argon2id', config('hashing.driver'));
        $this->assertSame(19456, config('hashing.argon.memory'));
        $this->assertSame(3, config('hashing.argon.time'));
        $this->assertSame(1, config('hashing.argon.threads'));

        $plainPassword = 'Strong@Password123';

        $this->postJson('/api/register', [
            'name' => 'User One',
            'email' => 'argon1@example.com',
            'password' => $plainPassword,
            'password_confirmation' => $plainPassword,
        ])->assertOk();

        $this->postJson('/api/register', [
            'name' => 'User Two',
            'email' => 'argon2@example.com',
            'password' => $plainPassword,
            'password_confirmation' => $plainPassword,
        ])->assertOk();

        $user1 = User::where('email', 'argon1@example.com')->firstOrFail();
        $user2 = User::where('email', 'argon2@example.com')->firstOrFail();

        $this->assertStringStartsWith('$argon2id$', $user1->password);
        $this->assertStringStartsWith('$argon2id$', $user2->password);
        $this->assertNotSame($user1->password, $user2->password);
        $this->assertNotSame($plainPassword, $user1->password);
        $this->assertTrue(Hash::check($plainPassword, $user1->password));
    }

    public function test_weak_passwords_are_rejected_on_register_update_and_reset(): void
    {
        Http::fake();
        Notification::fake();

        foreach (['12345678', 'lowercase1!', 'NoSpecialChar1', 'Short1!'] as $idx => $weakPassword) {
            $this->postJson('/api/register', [
                'name' => 'Weak User',
                'email' => "weak{$idx}@example.com",
                'password' => $weakPassword,
                'password_confirmation' => $weakPassword,
            ])->assertStatus(422)
                ->assertJsonValidationErrors(['password']);
        }

        $user = User::factory()->create([
            'password' => Hash::make('OldStrong@123'),
        ]);
        $token = $user->createToken('device-1')->plainTextToken;

        $this->withToken($token)
            ->patchJson('/api/profile/password', [
                'current_password' => 'OldStrong@123',
                'password' => '12345678',
                'password_confirmation' => '12345678',
            ])->assertStatus(422)
            ->assertJsonValidationErrors(['password']);

        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/forgot-password', ['email' => $user->email])->assertOk();

        Notification::assertSentTo($user, ResetPassword::class, function (object $notification) use ($user) {
            $this->postJson('/api/reset-password', [
                'token' => $notification->token,
                'email' => $user->email,
                'password' => 'weakpass',
                'password_confirmation' => 'weakpass',
            ])->assertStatus(422)
                ->assertJsonValidationErrors(['password']);

            return true;
        });
    }

    public function test_legacy_bcrypt_user_can_login_and_progressively_rehashes_to_argon2id(): void
    {
        $plain = 'LegacyPass@123';
        $bcryptHash = Hash::driver('bcrypt')->make($plain);
        $this->assertStringStartsWith('$2y$', $bcryptHash);

        $user = User::factory()->create([
            'email' => 'legacy@example.com',
            'password' => $bcryptHash,
        ]);

        $response = $this->postJson('/api/login', [
            'email' => 'legacy@example.com',
            'password' => $plain,
        ]);

        $response->assertOk()
            ->assertJsonPath('two_factor_required', false)
            ->assertJsonMissingPath('user.banned_until');
        $this->assertNotEmpty($response->json('token'));

        $freshHash = $user->fresh()->password;
        $this->assertStringStartsWith('$argon2id$', $freshHash);
        $this->assertTrue(Hash::check($plain, $freshHash));
    }

    public function test_updating_password_revokes_other_sanctum_tokens_but_keeps_current_token(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('Current@123'),
        ]);

        $currentToken = $user->createToken('current-device')->plainTextToken;
        $otherToken = $user->createToken('stolen-device')->plainTextToken;

        $this->withToken($currentToken)
            ->patchJson('/api/profile/password', [
                'current_password' => 'Current@123',
                'password' => 'Updated@1234',
                'password_confirmation' => 'Updated@1234',
            ])->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withToken($otherToken)->getJson('/api/user')->assertStatus(401);

        $this->app['auth']->forgetGuards();
        $this->withToken($currentToken)->getJson('/api/user')->assertOk();
    }

    public function test_resetting_password_revokes_all_existing_sanctum_tokens(): void
    {
        Notification::fake();

        $user = User::factory()->create([
            'password' => Hash::make('Initial@123'),
        ]);
        $oldToken1 = $user->createToken('device-a')->plainTextToken;
        $oldToken2 = $user->createToken('device-b')->plainTextToken;

        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/forgot-password', ['email' => $user->email])->assertOk();

        Notification::assertSentTo($user, ResetPassword::class, function (object $notification) use ($user) {
            $this->postJson('/api/reset-password', [
                'token' => $notification->token,
                'email' => $user->email,
                'password' => 'ResetStrong@456',
                'password_confirmation' => 'ResetStrong@456',
            ])->assertOk();

            return true;
        });

        $this->assertSame(0, $user->fresh()->tokens()->count());

        $this->app['auth']->forgetGuards();
        $this->withToken($oldToken1)->getJson('/api/user')->assertStatus(401);

        $this->app['auth']->forgetGuards();
        $this->withToken($oldToken2)->getJson('/api/user')->assertStatus(401);
    }

    public function test_banned_user_is_blocked_on_login_admin_login_and_oauth_callbacks(): void
    {
        $bannedUser = User::factory()->create([
            'email' => 'banned@example.com',
            'password' => Hash::make('ValidPass@123'),
            'role' => 'admin',
            'banned_until' => now()->addDays(7),
        ]);
        $bannedUser->createToken('old-token');

        $this->postJson('/api/login', [
            'email' => 'banned@example.com',
            'password' => 'ValidPass@123',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['email']);

        $this->assertSame(0, $bannedUser->tokens()->count());

        $this->postJson('/api/admin/login', [
            'email' => 'banned@example.com',
            'password' => 'ValidPass@123',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['email']);

        $bannedUser->createToken('old-oauth-token');

        $this->mockSocialiteDriver('google', 'g-banned', $bannedUser->email, $bannedUser->name);
        $googleResp = $this->get('/api/login/google/callback');
        $googleResp->assertStatus(403);
        $googleResp->assertSee('status: "error"', false);
        $this->assertSame(0, $bannedUser->tokens()->count());

        $this->mockSocialiteDriver('github', 'gh-banned', $bannedUser->email, $bannedUser->name);
        $githubResp = $this->get('/api/login/github/callback');
        $githubResp->assertStatus(403);
        $githubResp->assertSee('status: "error"', false);
        $this->assertSame(0, $bannedUser->tokens()->count());
    }

    public function test_forgot_password_prevents_account_enumeration_and_skips_banned_users(): void
    {
        Notification::fake();

        $activeUser = User::factory()->create(['email' => 'active@example.com']);
        $bannedUser = User::factory()->create([
            'email' => 'banned-reset@example.com',
            'banned_until' => now()->addDays(2),
        ]);

        $rActive = $this->postJson('/api/forgot-password', ['email' => $activeUser->email]);
        $rBanned = $this->postJson('/api/forgot-password', ['email' => $bannedUser->email]);
        $rMissing = $this->postJson('/api/forgot-password', ['email' => 'does-not-exist@example.com']);

        $rActive->assertOk();
        $rBanned->assertOk();
        $rMissing->assertOk();

        $this->assertSame($rActive->json(), $rBanned->json());
        $this->assertSame($rActive->json(), $rMissing->json());

        Notification::assertSentTo($activeUser, ResetPassword::class);
        Notification::assertNotSentTo($bannedUser, ResetPassword::class);
    }

    public function test_two_layer_login_rate_limiting_blocks_same_ip_and_rotating_ips(): void
    {
        $userSameIp = User::factory()->create([
            'email' => 'ratelimit1@example.com',
            'password' => Hash::make('Strong@123'),
        ]);

        for ($i = 0; $i < 5; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
                ->postJson('/api/login', [
                    'email' => $userSameIp->email,
                    'password' => 'WrongPass@123',
                ])->assertStatus(422);
        }

        $throttledSameIp = $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
            ->postJson('/api/login', [
                'email' => $userSameIp->email,
                'password' => 'Strong@123',
            ]);
        $throttledSameIp->assertStatus(422)
            ->assertJsonValidationErrors(['email']);
        $this->assertMatchesRegularExpression('/Quá nhiều lần đăng nhập sai|Too many login attempts/i', $throttledSameIp->json('errors.email.0'));

        $userRotatingIp = User::factory()->create([
            'email' => 'ratelimit2@example.com',
            'password' => Hash::make('Strong@123'),
        ]);

        for ($ipIdx = 1; $ipIdx <= 15; $ipIdx++) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.0.1.{$ipIdx}"])
                ->postJson('/api/login', [
                    'email' => $userRotatingIp->email,
                    'password' => 'WrongPass@123',
                ])->assertStatus(422);
        }

        $throttledEmailBucket = $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.99'])
            ->postJson('/api/login', [
                'email' => $userRotatingIp->email,
                'password' => 'Strong@123',
            ]);
        $throttledEmailBucket->assertStatus(422)
            ->assertJsonValidationErrors(['email']);
        $this->assertMatchesRegularExpression('/Quá nhiều lần đăng nhập sai|Too many login attempts/i', $throttledEmailBucket->json('errors.email.0'));
    }

    public function test_sanctum_token_expiration_defaults_to_10080_and_rejects_expired_tokens(): void
    {
        $this->assertSame(10080, config('sanctum.expiration'));

        $user = User::factory()->create();
        $newAccessToken = $user->createToken('expiring-device');
        $plainToken = $newAccessToken->plainTextToken;

        $this->withToken($plainToken)->getJson('/api/user')->assertOk();

        DB::table('personal_access_tokens')
            ->where('id', $newAccessToken->accessToken->id)
            ->update(['created_at' => now()->subMinutes(10081)]);

        $this->app['auth']->forgetGuards();
        $this->withToken($plainToken)->getJson('/api/user')->assertStatus(401);
    }

    private function mockSocialiteDriver(string $driver, string $id, string $email, string $name): void
    {
        $socialiteUser = Mockery::mock(SocialiteUser::class);
        $socialiteUser->shouldReceive('getId')->andReturn($id);
        $socialiteUser->shouldReceive('getEmail')->andReturn($email);
        $socialiteUser->shouldReceive('getName')->andReturn($name);
        $socialiteUser->shouldReceive('getAvatar')->andReturn('https://example.com/avatar.png');

        $provider = Mockery::mock(Provider::class);
        $provider->shouldReceive('stateless')->andReturnSelf();
        $provider->shouldReceive('user')->andReturn($socialiteUser);

        Socialite::shouldReceive('driver')->with($driver)->andReturn($provider);
    }
}
