<?php

namespace Tests\Unit\Security\DeepLink;

use App\Services\Security\DeepLink\DeepLinkSecurityValidator;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class DeepLinkSecurityValidatorTest extends TestCase
{
    private DeepLinkSecurityValidator $validator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->validator = new DeepLinkSecurityValidator();
    }

    public function test_allows_valid_https_links(): void
    {
        $html = '<p>Đọc thêm tại <a href="https://vnexpress.net/khoa-hoc">VNExpress</a>.</p>';
        $result = $this->validator->scanPostContent('Tin công nghệ', $html);

        $this->assertTrue($result->valid);
        $this->assertCount(0, $result->violations);
    }

    public function test_blocks_custom_deeplink_schemes_in_html_and_plain_text(): void
    {
        $html = '<p><a href="socialapp://reset-password?token=123">Reset</a> '
            . '<a href="intent://scan/#Intent;scheme=zxing;end">Intent</a> '
            . '<a href="tel:*21*0901234567#">Call</a></p>';

        $result = $this->validator->scanPostContent('Bài thử', $html);

        $this->assertFalse($result->valid);
        $this->assertCount(3, $result->violations);
        foreach ($result->violations as $violation) {
            $this->assertSame('BLOCKED_SCHEME', $violation['code']);
        }
    }

    public function test_blocks_insecure_http_userinfo_ssrf_punycode_and_shortener(): void
    {
        $this->assertSame('INSECURE_HTTP_SCHEME', $this->validator->validateSingleUrl('http://example.com')['code']);
        $this->assertSame('USERINFO_SPOOFING', $this->validator->validateSingleUrl('https://google.com@evil.test/login')['code']);
        $this->assertSame('PRIVATE_HOST_SSRF', $this->validator->validateSingleUrl('https://127.0.0.1/admin')['code']);
        $this->assertSame('PRIVATE_HOST_SSRF', $this->validator->validateSingleUrl('https://192.168.1.1/router')['code']);
        $this->assertSame('PUNYCODE_HOMOGLYPH', $this->validator->validateSingleUrl('https://xn--pple-43d.com/verify')['code']);
        $this->assertSame('SUSPICIOUS_SHORTENER', $this->validator->validateSingleUrl('https://bit.ly/3fake')['code']);
        $this->assertNull($this->validator->validateSingleUrl('https://developer.android.com/training/app-links'));
    }

    public function test_assert_valid_post_links_throws_validation_exception_422(): void
    {
        $this->expectException(ValidationException::class);

        $this->validator->assertValidPostLinks(
            'Demo',
            '<p><a href="javascript:alert(1)">Click</a></p>'
        );
    }
}
