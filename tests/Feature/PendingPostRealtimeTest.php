<?php

namespace Tests\Feature;

use App\Events\PendingPostQueued;
use App\Events\PendingPostResolved;
use App\Models\Category;
use App\Models\Post;
use App\Models\User;
use App\Services\Security\HmacSigningService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class PendingPostRealtimeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'hmac.enforcement' => 'enforce',
            'hmac.timestamp_leeway_seconds' => 300,
            'hmac.nonce_ttl_seconds' => 360,
            'security_content.moderation.ai_enabled' => true,
            'security_content.moderation.ai_provider' => 'groq',
            'security_content.moderation.groq_api_key' => '',
            'security_content.moderation.ai_fail_safe_action' => 'pending_review',
        ]);

        DB::setDefaultConnection('sqlite');
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        DB::statement('PRAGMA foreign_keys=ON;');

        foreach ([
            'database/migrations/2014_10_12_000000_create_users_table.php',
            'database/migrations/2019_12_14_000001_create_personal_access_tokens_table.php',
            'database/migrations/2026_12_08_000001_add_signing_key_to_personal_access_tokens_table.php',
            'database/migrations/2025_10_26_041607_create_categories_table.php',
            'database/migrations/2025_10_27_081708_create_posts_table.php',
            'database/migrations/2026_10_04_154122_add_source_fields_to_posts_table.php',
            'database/migrations/2025_10_27_082338_create_comments_table.php',
            'database/migrations/2025_10_28_153645_create_post_votes_table.php',
            'database/migrations/2025_10_27_081812_create_follows_table.php',
            'database/migrations/2025_10_30_082050_create_notifications_table.php',
            'database/migrations/2025_10_30_171853_create_user_notifications_table.php',
            'database/migrations/2026_12_11_000001_create_moderation_audit_logs_table.php',
        ] as $migrationPath) {
            $this->artisan('migrate', ['--path' => $migrationPath])->assertExitCode(0);
        }
    }

    public function test_store_pending_post_broadcasts_pending_post_queued_event(): void
    {
        Event::fake([PendingPostQueued::class, PendingPostResolved::class]);

        $author = $this->createSignedSessionForRole('user', true);
        $category = Category::create(['name' => 'Công nghệ', 'slug' => 'cong-nghe']);

        $response = $this->callSignedJson($author, 'POST', '/api/posts', [
            'title' => 'Bài viết mới cần duyệt realtime',
            'content_html' => '<p>Nội dung bài viết hợp lệ đang chờ kiểm duyệt.</p>',
            'category_id' => $category->id,
        ]);

        $response->assertStatus(202);
        $postId = (int) $response->json('data.id');

        Event::assertDispatched(PendingPostQueued::class, function (PendingPostQueued $event) use ($postId, $author, $category) {
            $payload = $event->broadcastWith();

            return $event->broadcastOn()->name === 'private-moderation.pending-posts'
                && $event->action === 'CREATE'
                && (int) ($payload['post']['id'] ?? 0) === $postId
                && ($payload['post']['title'] ?? '') === 'Bài viết mới cần duyệt realtime'
                && (int) ($payload['post']['author']['id'] ?? 0) === $author['user']->id
                && (int) ($payload['post']['category']['id'] ?? 0) === $category->id;
        });

        Event::assertNotDispatched(PendingPostResolved::class);
    }

    public function test_approve_pending_post_broadcasts_pending_post_resolved_event(): void
    {
        Event::fake([PendingPostQueued::class, PendingPostResolved::class]);

        $moderator = $this->createSignedSessionForRole('moderator', true);
        $author = User::factory()->create(['name' => 'Tác giả']);
        $category = Category::create(['name' => 'Tin tức', 'slug' => 'tin-tuc']);

        $post = Post::create([
            'user_id' => $author->id,
            'category_id' => $category->id,
            'title' => 'Bài chờ duyệt để approve',
            'content_html' => '<p>Nội dung</p>',
            'status' => 'pending_review',
        ]);

        $response = $this->callSignedJson($moderator, 'POST', "/api/moderator/posts/{$post->id}/approve");

        $response->assertOk();

        Event::assertDispatched(PendingPostResolved::class, function (PendingPostResolved $event) use ($post, $moderator) {
            $payload = $event->broadcastWith();

            return $event->broadcastOn()->name === 'private-moderation.pending-posts'
                && (int) $payload['post_id'] === $post->id
                && $payload['action'] === 'approved'
                && $payload['new_status'] === 'published'
                && (int) ($payload['actor']['id'] ?? 0) === $moderator['user']->id;
        });
    }

    public function test_destroy_pending_post_by_moderator_broadcasts_rejected_and_ignores_published(): void
    {
        Event::fake([PendingPostQueued::class, PendingPostResolved::class]);

        $moderator = $this->createSignedSessionForRole('moderator', true);
        $author = User::factory()->create();
        $category = Category::create(['name' => 'Tổng hợp', 'slug' => 'tong-hop']);

        $pendingPost = Post::create([
            'user_id' => $author->id,
            'category_id' => $category->id,
            'title' => 'Bài chờ duyệt bị gỡ',
            'content_html' => '<p>Nội dung</p>',
            'status' => 'pending_review',
        ]);

        $publishedPost = Post::create([
            'user_id' => $author->id,
            'category_id' => $category->id,
            'title' => 'Bài đã đăng bị gỡ',
            'content_html' => '<p>Nội dung</p>',
            'status' => 'published',
        ]);

        $this->callSignedJson($moderator, 'DELETE', "/api/posts/{$pendingPost->id}")
            ->assertOk();

        Event::assertDispatched(PendingPostResolved::class, function (PendingPostResolved $event) use ($pendingPost) {
            $payload = $event->broadcastWith();

            return (int) $payload['post_id'] === $pendingPost->id
                && $payload['action'] === 'rejected'
                && $payload['new_status'] === 'removed_by_mod';
        });

        Event::fake([PendingPostQueued::class, PendingPostResolved::class]);

        $this->callSignedJson($moderator, 'DELETE', "/api/posts/{$publishedPost->id}")
            ->assertOk();

        Event::assertNotDispatched(PendingPostResolved::class);
    }

    public function test_update_post_into_pending_review_broadcasts_pending_post_queued_event(): void
    {
        Event::fake([PendingPostQueued::class, PendingPostResolved::class]);

        $author = $this->createSignedSessionForRole('user', true);
        $category = Category::create(['name' => 'Kinh tế', 'slug' => 'kinh-te']);

        $post = Post::create([
            'user_id' => $author['user']->id,
            'category_id' => $category->id,
            'title' => 'Bài viết ban đầu',
            'content_html' => '<p>Nội dung ban đầu</p>',
            'status' => 'published',
        ]);

        $response = $this->callSignedJson($author, 'PUT', "/api/posts/{$post->id}", [
            'title' => 'Bài viết sau chỉnh sửa',
            'content_html' => '<p>Nội dung sau chỉnh sửa</p>',
            'category_id' => $category->id,
        ]);

        $response->assertStatus(202);

        Event::assertDispatched(PendingPostQueued::class, function (PendingPostQueued $event) use ($post) {
            return (int) $event->post->id === $post->id
                && $event->action === 'UPDATE';
        });
    }

    /**
     * @return array{user: User, token: string, signing_key: string}
     */
    private function createSignedSessionForRole(string $role, bool $verified = false): array
    {
        $user = User::factory()->create([
            'email_verified_at' => $verified ? now() : null,
        ]);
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
     * @param array<string, mixed>|null $payload
     */
    private function callSignedJson(array $session, string $method, string $path, ?array $payload = null)
    {
        $rawJson = $payload !== null ? (string) json_encode($payload) : '';
        $ts = (string) now()->timestamp;
        $nonce = bin2hex(random_bytes(16));
        $contentDigest = $rawJson === ''
            ? HmacSigningService::EMPTY_BODY_SHA256
            : hash('sha256', $rawJson);

        $canonicalString = implode("\n", [
            strtoupper($method),
            $path,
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

        return $this->call(strtoupper($method), $path, [], [], [], $serverVars, $rawJson);
    }
}
