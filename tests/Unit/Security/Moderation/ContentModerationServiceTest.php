<?php

namespace Tests\Unit\Security\Moderation;

use App\Services\Security\Moderation\AiModerationClient;
use App\Services\Security\Moderation\ContentModerationService;
use App\Services\Security\Moderation\ModerationDecision;
use App\Services\Security\Moderation\PolicyAndPiiScanner;
use App\Services\Security\Moderation\TextAntiEvasionNormalizer;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ContentModerationServiceTest extends TestCase
{
    private ContentModerationService $service;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('security_content.moderation.ai_enabled', false);
        $this->service = new ContentModerationService(
            new TextAntiEvasionNormalizer(),
            new PolicyAndPiiScanner(),
            new AiModerationClient(),
        );
    }

    public function test_allows_clean_article_when_ai_disabled(): void
    {
        $decision = $this->service->moderatePost(
            'Tổng quan bảo mật Android',
            '<p>Áp dụng phòng thủ nhiều lớp giúp bảo vệ dữ liệu người dùng.</p>'
        );

        $this->assertTrue($decision->isPublished());
        $this->assertSame(ModerationDecision::PUBLISHED, $decision->decision);
    }

    public function test_rejects_xss_html_injection(): void
    {
        $decision = $this->service->moderatePost(
            'Bài thử XSS',
            '<p>Hello</p><script>alert(1)</script><img src="x" onerror="steal()">'
        );

        $this->assertTrue($decision->isRejected());
        $this->assertContains('xss_html_injection', $decision->categories);
    }

    public function test_anti_evasion_catches_zero_width_homoglyph_and_fullwidth(): void
    {
        // Cyrillic 'с' (\u{0441}), 'о' (\u{043E}) + zero-width space (\u{200B})
        $obfuscated = "<p>\u{0441}huy\u{200B}ển kh\u{043E}ản nh\u{200B}ận thưởng ngay!</p>";
        $decision1 = $this->service->moderatePost('Khuyến mãi', $obfuscated);
        $this->assertTrue($decision1->isRejected());
        $this->assertContains('scam_phishing', $decision1->categories);

        // Fullwidth ASCII -> "chuyen khoan nhan thuong"
        $fullwidth = "<p>\u{FF43}\u{FF48}\u{FF55}\u{FF59}\u{FF45}\u{FF4E} \u{FF4B}\u{FF48}\u{FF4F}\u{FF41}\u{FF4E} \u{FF4E}\u{FF48}\u{FF41}\u{FF4E} \u{FF54}\u{FF48}\u{FF55}\u{FF4F}\u{FF4E}\u{FF47}</p>";
        $decision2 = $this->service->moderatePost('Ưu đãi', $fullwidth);
        $this->assertTrue($decision2->isRejected());
    }

    public function test_detects_pii_cccd_luhn_card_and_jwt_token(): void
    {
        $cccd = $this->service->moderatePost('Thông tin', '<p>CCCD: 079203012345</p>');
        $this->assertTrue($cccd->isRejected());
        $this->assertContains('pii_sensitive_data', $cccd->categories);

        $card = $this->service->moderatePost('Thẻ', '<p>Số thẻ: 4111-1111-1111-1111</p>');
        $this->assertTrue($card->isRejected());
        $this->assertContains('pii_sensitive_data', $card->categories);

        $jwt = $this->service->moderatePost(
            'Debug',
            '<p>Bearer eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.dozjgNryP4J3jVmNHl0w5N_XgL0n3I9PlFUP0THsR8U</p>'
        );
        $this->assertTrue($jwt->isRejected());
        $this->assertContains('secret_token_leak', $jwt->categories);
    }

    public function test_ai_tier3_groq_rejects_high_risk_score(): void
    {
        config()->set('security_content.moderation.ai_enabled', true);
        config()->set('security_content.moderation.ai_provider', 'groq');
        config()->set('security_content.moderation.groq_endpoint', 'https://api.groq.com/openai/v1/chat/completions');
        config()->set('security_content.moderation.groq_api_key', 'gsk_test_secret');
        config()->set('security_content.moderation.groq_model', 'openai/gpt-oss-120b');

        Http::fake([
            'https://api.groq.com/*' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => json_encode([
                                'decision' => 'REJECT',
                                'risk_score' => 0.92,
                                'categories' => ['hate_speech'],
                                'reason_vi' => 'AI phát hiện ngôn từ thù ghét.',
                            ], JSON_UNESCAPED_UNICODE),
                        ],
                    ],
                ],
            ], 200),
        ]);

        $rejected = $this->service->moderatePost('Tiêu đề', '<p>Nội dung bình thường vượt tầng 2</p>');
        $this->assertTrue($rejected->isRejected());
        $this->assertContains('hate_speech', $rejected->categories);

        Http::assertSent(static function ($request): bool {
            return $request->hasHeader('Authorization', 'Bearer gsk_test_secret')
                && ($request['model'] ?? null) === 'openai/gpt-oss-120b'
                && ($request['reasoning_effort'] ?? null) === 'low';
        });
    }

    public function test_ai_tier3_groq_fails_safe_to_pending_review_on_error(): void
    {
        config()->set('security_content.moderation.ai_enabled', true);
        config()->set('security_content.moderation.ai_provider', 'groq');
        config()->set('security_content.moderation.groq_endpoint', 'https://api.groq.com/openai/v1/chat/completions');
        config()->set('security_content.moderation.groq_api_key', 'gsk_test_secret');
        config()->set('security_content.moderation.ai_fail_safe_action', 'pending_review');

        Http::fake([
            'https://api.groq.com/*' => Http::response(['error' => 'Service unavailable'], 503),
        ]);

        $pending = $this->service->moderatePost('Tiêu đề', '<p>Nội dung sạch cần AI xác nhận</p>');
        $this->assertTrue($pending->isPendingReview());
        $this->assertSame('pending_review', $pending->postStatus());
    }
}
