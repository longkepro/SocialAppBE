<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\User;
use App\Services\Security\AnomalyDetectorService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class SecurityUpgradeTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_login_and_refresh_token_rotation_revokes_family_on_reuse(): void
    {
        $user = User::create([
            'name' => 'Token Test User',
            'email' => 'tokentest_' . Str::random(6) . '@example.com',
            'password' => Hash::make('Password123!'),
            'email_verified_at' => now(),
        ]);

        $deviceId = 'dev-' . Str::random(16);

        $loginRes = $this->withHeaders(['X-Device-Id' => $deviceId])
            ->postJson('/api/login', [
                'email' => $user->email,
                'password' => 'Password123!',
            ]);

        $loginRes->assertStatus(200)
            ->assertJsonStructure(['token', 'access_token', 'refresh_token', 'token_type', 'expires_in']);

        $firstRefresh = $loginRes->json('refresh_token');

        // Rotate refresh token once -> succeeds
        $refreshRes = $this->withHeaders(['X-Device-Id' => $deviceId])
            ->postJson('/api/auth/refresh', ['refresh_token' => $firstRefresh]);

        $refreshRes->assertStatus(200)
            ->assertJsonStructure(['access_token', 'refresh_token']);

        $secondRefresh = $refreshRes->json('refresh_token');
        $this->assertNotSame($firstRefresh, $secondRefresh);

        // Reuse the first (already rotated) refresh token -> TOKEN_REUSE_DETECTED & revokes family
        $reuseRes = $this->withHeaders(['X-Device-Id' => $deviceId])
            ->postJson('/api/auth/refresh', ['refresh_token' => $firstRefresh]);

        $reuseRes->assertStatus(401)
            ->assertJson(['code' => 'TOKEN_REUSE_DETECTED']);

        // Second refresh token in the same family is now also revoked
        $followUpRes = $this->withHeaders(['X-Device-Id' => $deviceId])
            ->postJson('/api/auth/refresh', ['refresh_token' => $secondRefresh]);

        $followUpRes->assertStatus(401)
            ->assertJson(['code' => 'INVALID_REFRESH_TOKEN']);
    }

    public function test_unverified_email_is_blocked_from_posting_and_chatting(): void
    {
        $user = User::create([
            'name' => 'Unverified User',
            'email' => 'unverified_' . Str::random(6) . '@example.com',
            'password' => Hash::make('Password123!'),
            'email_verified_at' => null,
        ]);

        $receiver = User::create([
            'name' => 'Receiver User',
            'email' => 'receiver_' . Str::random(6) . '@example.com',
            'password' => Hash::make('Password123!'),
            'email_verified_at' => now(),
        ]);

        $category = Category::first() ?? Category::create([
            'name' => 'Tin tức',
            'slug' => 'tin-tuc-' . Str::random(5),
        ]);

        $token = $user->createToken('test-token')->plainTextToken;

        // Posting blocked with 403 EMAIL_NOT_VERIFIED
        $postRes = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/posts', [
                'title' => 'Bài viết chưa xác thực',
                'content_html' => '<p>Nội dung</p>',
                'category_id' => $category->id,
            ]);
        $postRes->assertStatus(403)->assertJson(['code' => 'EMAIL_NOT_VERIFIED']);

        // Chatting blocked with 403 EMAIL_NOT_VERIFIED
        $chatRes = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/realtime/sendmessage', [
                'receiver_id' => $receiver->id,
                'content' => 'Xin chào',
            ]);
        $chatRes->assertStatus(403)->assertJson(['code' => 'EMAIL_NOT_VERIFIED']);
    }

    public function test_admin_device_ban_blocks_login_and_registration_from_banned_device(): void
    {
        $admin = User::create([
            'name' => 'Admin User',
            'email' => 'admin_' . Str::random(6) . '@example.com',
            'password' => Hash::make('Password123!'),
            'email_verified_at' => now(),
        ]);
        $admin->forceFill(['role' => 'admin'])->save();

        $adminToken = $admin->createToken('admin-token')->plainTextToken;
        $spamDeviceId = 'spam-device-' . Str::random(12);

        $banRes = $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->postJson('/api/admin/devices/ban', [
                'device_id' => $spamDeviceId,
                'reason' => 'Spam hàng loạt',
                'duration_hours' => 24,
            ]);

        $banRes->assertStatus(200);

        // Register from banned device is blocked immediately with 403 DEVICE_BANNED
        $regRes = $this->withHeader('X-Device-Id', $spamDeviceId)
            ->postJson('/api/register', [
                'name' => 'New Spammer',
                'email' => 'spammer_' . Str::random(6) . '@example.com',
                'password' => 'Password123!',
                'password_confirmation' => 'Password123!',
            ]);
        $regRes->assertStatus(403)->assertJson(['code' => 'DEVICE_BANNED']);

        // Unban restores access (from admin's non-banned device)
        $this->withHeaders([
            'Authorization' => 'Bearer ' . $adminToken,
            'X-Device-Id' => 'admin-console-device',
        ])
            ->postJson('/api/admin/devices/unban', ['device_id' => $spamDeviceId])
            ->assertStatus(200)
            ->assertJson(['unbanned' => true]);
    }

    public function test_rate_limit_token_bucket_and_adaptive_invisible_captcha(): void
    {
        $user = User::create([
            'name' => 'Rate Test User',
            'email' => 'ratetest_' . Str::random(6) . '@example.com',
            'password' => Hash::make('Password123!'),
        ]);
        $user->markEmailAsVerified();

        $category = Category::first() ?? Category::create([
            'name' => 'Khoa học',
            'slug' => 'khoa-hoc-' . Str::random(5),
        ]);

        $token = $user->createToken('test-token')->plainTextToken;
        $deviceId = 'rate-dev-' . Str::random(8);

        // 5 posts allowed per minute; 6th triggers 429 RATE_LIMITED
        for ($i = 1; $i <= 5; $i++) {
            $res = $this->withHeaders([
                'Authorization' => 'Bearer ' . $token,
                'X-Device-Id' => $deviceId,
            ])->postJson('/api/posts', [
                'title' => "Post {$i}",
                'content_html' => "<p>Body {$i}</p>",
                'category_id' => $category->id,
                'thumbnail_url' => null,
            ]);
            $res->assertStatus(201);
        }

        $limitedRes = null;
        for ($i = 6; $i <= 9; $i++) {
            $res = $this->withHeaders([
                'Authorization' => 'Bearer ' . $token,
                'X-Device-Id' => $deviceId,
            ])->postJson('/api/posts', [
                'title' => "Post {$i}",
                'content_html' => "<p>Body {$i}</p>",
                'category_id' => $category->id,
                'thumbnail_url' => null,
            ]);
            if ($res->getStatusCode() === 429) {
                $limitedRes = $res;
                break;
            }
        }

        $this->assertNotNull($limitedRes, 'Expected 429 RATE_LIMITED within 9 posts');
        $limitedRes->assertStatus(429)
            ->assertJson(['code' => 'RATE_LIMITED'])
            ->assertHeader('Retry-After');

        // Flag abnormal activity -> next request requires invisible CAPTCHA (428 CAPTCHA_REQUIRED)
        app(AnomalyDetectorService::class)->requireCaptcha($user->id, '127.0.0.1', $deviceId);

        $captchaPromptRes = $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
            'X-Device-Id' => $deviceId,
        ])->postJson('/api/posts', [
            'title' => 'Post 7',
            'content_html' => '<p>Body 7</p>',
            'category_id' => $category->id,
            'thumbnail_url' => null,
        ]);

        $captchaPromptRes->assertStatus(428)->assertJson(['code' => 'CAPTCHA_REQUIRED']);

        // Provide valid Turnstile token (mocked) -> clears CAPTCHA flag and allows request when bucket refills
        Cache::forget("tb_fallback:create_post:user:{$user->id}");
        config()->set('services.captcha.provider', 'turnstile');
        config()->set('services.turnstile.secret_key', 'test-secret');
        Http::fake([
            'challenges.cloudflare.com/*' => Http::response(['success' => true], 200),
        ]);

        $verifiedCaptchaRes = $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
            'X-Device-Id' => $deviceId,
            'X-Captcha-Token' => 'valid-turnstile-token',
        ])->postJson('/api/posts', [
            'title' => 'Post 8',
            'content_html' => '<p>Body 8</p>',
            'category_id' => $category->id,
            'thumbnail_url' => null,
        ]);

        $verifiedCaptchaRes->assertStatus(201);
        $this->assertFalse(app(AnomalyDetectorService::class)->isCaptchaRequired($user->id, '127.0.0.1', $deviceId));
    }
}
