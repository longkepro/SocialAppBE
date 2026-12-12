<?php

namespace App\Services\Security\DeepLink;

use DOMDocument;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * [Kỹ thuật 1 - Backend] Kiểm tra & ngăn chặn Deep Link độc hại trên bài viết (POST & PUT api/posts).
 *
 * Chức năng:
 * - Parse DOM HTML (DOMDocument) trích toàn bộ thẻ <a href> và URL văn bản thuần (chống bypass client).
 * - Allowlist scheme: chỉ chấp nhận https://; chặn custom scheme (socialapp://, intent://, tel:, file://, javascript:...).
 * - Chống phishing userinfo (user@host), SSRF tới IP nội bộ/loopback, tên miền Punycode (xn--), blocklist domain.
 * - Hỗ trợ chặn hoặc giải mã redirect tối đa 3 bước (có chống SSRF) cho link rút gọn, và kiểm tra Google Safe Browsing v4.
 */
class DeepLinkSecurityValidator
{
    private const MAX_REDIRECT_HOPS_FALLBACK = 3;

    /**
     * Kiểm tra toàn bộ liên kết trong tiêu đề, nội dung HTML và thumbnail_url.
     */
    public function scanPostContent(
        string $title,
        string $contentHtml,
        ?string $thumbnailUrl = null
    ): DeepLinkValidationResult {
        $urls = $this->extractAllUrls($title, $contentHtml, $thumbnailUrl);
        $violations = [];
        $validHttpsUrls = [];

        foreach ($urls as $rawUrl) {
            $violation = $this->validateSingleUrl($rawUrl);
            if ($violation !== null) {
                $violations[] = $violation;
            } else {
                $validHttpsUrls[] = $rawUrl;
            }
        }

        // Kiểm tra thêm với Google Safe Browsing API v4 nếu được cấu hình API key trên server
        if (count($validHttpsUrls) > 0) {
            $unsafeUrls = $this->checkGoogleSafeBrowsing($validHttpsUrls);
            foreach ($unsafeUrls as $unsafeUrl) {
                $violations[] = [
                    'url' => $unsafeUrl,
                    'code' => 'SAFE_BROWSING_MALICIOUS',
                    'reason' => 'Tên miền nằm trong danh sách cảnh báo mã độc/lừa đảo của Google Safe Browsing.',
                ];
            }
        }

        return new DeepLinkValidationResult(count($violations) === 0, $violations);
    }

    /**
     * Kiểm tra và ném ValidationException (HTTP 422) nếu có bất kỳ Deep Link/URL vi phạm nào.
     *
     * @throws ValidationException
     */
    public function assertValidPostLinks(
        string $title,
        string $contentHtml,
        ?string $thumbnailUrl = null
    ): void {
        $result = $this->scanPostContent($title, $contentHtml, $thumbnailUrl);
        if ($result->hasViolations()) {
            throw ValidationException::withMessages([
                'content_html' => $result->errorMessages(),
            ]);
        }
    }

    /**
     * Kiểm tra một URL đơn lẻ theo chính sách bảo mật.
     *
     * @return array{url: string, code: string, reason: string}|null
     */
    public function validateSingleUrl(string $rawUrl, int $redirectDepth = 0): ?array
    {
        $decoded = html_entity_decode($rawUrl, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $cleaned = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $decoded));

        if ($cleaned === '') {
            return [
                'url' => $rawUrl,
                'code' => 'MALFORMED_URI',
                'reason' => 'Liên kết trống hoặc chứa ký tự điều khiển không hợp lệ.',
            ];
        }

        $scheme = $this->extractScheme($cleaned);
        if ($scheme === null) {
            return [
                'url' => $cleaned,
                'code' => 'MALFORMED_URI',
                'reason' => 'Liên kết thiếu giao thức https:// hợp lệ.',
            ];
        }

        if ($scheme === 'http') {
            return [
                'url' => $cleaned,
                'code' => 'INSECURE_HTTP_SCHEME',
                'reason' => 'Không cho phép liên kết http:// chưa mã hóa; chỉ chấp nhận https://.',
            ];
        }

        $allowedSchemes = (array) config('security_content.deeplink.allowed_schemes', ['https']);
        $blockedSchemes = (array) config('security_content.deeplink.blocked_schemes', []);

        if (in_array($scheme, $blockedSchemes, true) || ! in_array($scheme, $allowedSchemes, true)) {
            return [
                'url' => $cleaned,
                'code' => 'BLOCKED_SCHEME',
                'reason' => "Giao thức '{$scheme}://' bị chặn (không cho phép Deep Link hoặc scheme tùy chỉnh).",
            ];
        }

        $parts = parse_url($cleaned);
        if (! is_array($parts) || empty($parts['host'])) {
            return [
                'url' => $cleaned,
                'code' => 'MALFORMED_URI',
                'reason' => 'Cấu trúc URL hoặc tên miền đích không hợp lệ.',
            ];
        }

        if (! empty($parts['user']) || ! empty($parts['pass'])) {
            return [
                'url' => $cleaned,
                'code' => 'USERINFO_SPOOFING',
                'reason' => "URL chứa phần xác thực 'user@host' có nguy cơ giả mạo tên miền (Phishing).",
            ];
        }

        $host = strtolower(trim($parts['host'], '[]'));

        if ($this->isPrivateOrLocalHost($host)) {
            return [
                'url' => $cleaned,
                'code' => 'PRIVATE_HOST_SSRF',
                'reason' => "Không cho phép liên kết tới địa chỉ nội bộ hoặc loopback ({$host}).",
            ];
        }

        if ($this->isPunycodeHost($host)) {
            return [
                'url' => $cleaned,
                'code' => 'PUNYCODE_HOMOGLYPH',
                'reason' => 'Tên miền sử dụng mã hóa Punycode (xn--) có nguy cơ giả mạo đồng hình.',
            ];
        }

        if ($this->isBlockedHost($host)) {
            return [
                'url' => $cleaned,
                'code' => 'BLOCKED_DOMAIN',
                'reason' => "Tên miền '{$host}' nằm trong danh sách chặn do nguy cơ lừa đảo/độc hại.",
            ];
        }

        if ($this->isShortenerHost($host)) {
            $shouldResolve = (bool) config('security_content.deeplink.resolve_shortener_redirects', false);
            $maxHops = (int) config('security_content.deeplink.max_redirect_hops', self::MAX_REDIRECT_HOPS_FALLBACK);

            if (! $shouldResolve || $redirectDepth >= $maxHops) {
                return [
                    'url' => $cleaned,
                    'code' => 'SUSPICIOUS_SHORTENER',
                    'reason' => "Không cho phép dùng dịch vụ rút gọn liên kết ({$host}) che giấu đích đến.",
                ];
            }

            $resolvedTarget = $this->resolveNextRedirectHop($cleaned);
            if ($resolvedTarget === null) {
                return [
                    'url' => $cleaned,
                    'code' => 'UNRESOLVABLE_SHORTENER',
                    'reason' => "Không thể xác minh đích đến an toàn của liên kết rút gọn ({$host}).",
                ];
            }

            return $this->validateSingleUrl($resolvedTarget, $redirectDepth + 1);
        }

        return null;
    }

    /**
     * Trích xuất toàn bộ liên kết từ DOM HTML (<a href>), text thuần trong bài viết, tiêu đề và thumbnail_url.
     *
     * @return array<int, string>
     */
    private function extractAllUrls(string $title, string $contentHtml, ?string $thumbnailUrl): array
    {
        $found = [];

        if ($thumbnailUrl !== null && trim($thumbnailUrl) !== '') {
            $found[] = trim($thumbnailUrl);
        }

        // 1. Parse DOM HTML bằng DOMDocument để trích mọi href trong thẻ <a>/<area>
        if (trim($contentHtml) !== '') {
            $dom = new DOMDocument('1.0', 'UTF-8');
            $previous = libxml_use_internal_errors(true);
            $wrapped = '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>' . $contentHtml . '</body></html>';
            $dom->loadHTML($wrapped, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            libxml_clear_errors();
            libxml_use_internal_errors($previous);

            foreach (['a', 'area'] as $tagName) {
                foreach ($dom->getElementsByTagName($tagName) as $node) {
                    $href = trim((string) $node->getAttribute('href'));
                    if ($href !== '') {
                        $found[] = $href;
                    }
                }
            }

            // 2. Quét thêm URL / Deep Link dạng văn bản thuần
            $plainText = strip_tags($contentHtml);
            $this->collectPlainUrls($plainText, $found);
        }

        if (trim($title) !== '') {
            $this->collectPlainUrls($title, $found);
        }

        return array_values(array_unique($found));
    }

    /**
     * @param array<int, string> $out
     */
    private function collectPlainUrls(string $text, array &$out): void
    {
        $patterns = [
            '/\b((?:https?|socialapp|intent|android-app|file|content|ftp):\/\/[^\s<>"\'()]+|(?:javascript|vbscript|data|tel|sms|smsto):[^\s<>"\'()]+)/i',
            '/\b([a-z][a-z0-9+.-]{1,24}:\/\/[^\s<>"\'()]+)/i',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match_all($pattern, $text, $matches) && ! empty($matches[1])) {
                foreach ($matches[1] as $match) {
                    $trimmed = rtrim($match, '.,;!?');
                    if ($trimmed !== '') {
                        $out[] = $trimmed;
                    }
                }
            }
        }
    }

    private function extractScheme(string $url): ?string
    {
        $colonPos = strpos($url, ':');
        if ($colonPos === false || $colonPos === 0) {
            return null;
        }
        $beforeColon = preg_replace('/\s+/', '', substr($url, 0, $colonPos));
        if (! is_string($beforeColon) || ! preg_match('/^[a-zA-Z][a-zA-Z0-9+.-]*$/', $beforeColon)) {
            return null;
        }

        return strtolower($beforeColon);
    }

    private function isPrivateOrLocalHost(string $host): bool
    {
        if (
            $host === 'localhost'
            || $host === '::1'
            || $host === '0:0:0:0:0:0:0:1'
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal')
        ) {
            return true;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var(
                $host,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            ) === false;
        }

        return false;
    }

    private function isPunycodeHost(string $host): bool
    {
        foreach (explode('.', $host) as $label) {
            if (str_starts_with($label, 'xn--')) {
                return true;
            }
        }

        return false;
    }

    private function isBlockedHost(string $host): bool
    {
        $blocked = (array) config('security_content.deeplink.blocked_hosts', []);
        foreach ($blocked as $domain) {
            $domain = strtolower(trim((string) $domain));
            if ($domain !== '' && ($host === $domain || str_ends_with($host, '.' . $domain))) {
                return true;
            }
        }

        return false;
    }

    private function isShortenerHost(string $host): bool
    {
        $shorteners = (array) config('security_content.deeplink.shortener_hosts', []);
        foreach ($shorteners as $shortener) {
            $shortener = strtolower(trim((string) $shortener));
            if ($shortener !== '' && ($host === $shortener || str_ends_with($host, '.' . $shortener))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Giải mã một bước redirect HTTP HEAD (không tự theo redirect để kiểm tra SSRF từng bước).
     */
    private function resolveNextRedirectHop(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return null;
        }

        // Chống DNS rebinding / SSRF tới IP nội bộ trước khi mở kết nối ra ngoài
        $resolvedIp = gethostbyname($host);
        if ($resolvedIp !== $host && $this->isPrivateOrLocalHost($resolvedIp)) {
            return null;
        }

        try {
            $timeout = (int) config('security_content.deeplink.redirect_timeout_seconds', 3);
            $response = Http::timeout($timeout)
                ->withoutRedirecting()
                ->head($url);

            $location = $response->header('Location');
            if (is_string($location) && trim($location) !== '') {
                return trim($location);
            }
        } catch (\Throwable $e) {
            Log::warning('DeepLink redirect resolution failed', ['url' => $url, 'error' => $e->getMessage()]);
        }

        return null;
    }

    /**
     * Kiểm tra danh sách URL với Google Safe Browsing API v4 (chỉ chạy khi đã cấu hình API key).
     *
     * @param array<int, string> $urls
     * @return array<int, string>
     */
    private function checkGoogleSafeBrowsing(array $urls): array
    {
        $apiKey = (string) config('security_content.deeplink.safe_browsing_api_key', '');
        if ($apiKey === '' || count($urls) === 0) {
            return [];
        }

        try {
            $payload = [
                'client' => [
                    'clientId' => 'socialapp-backend',
                    'clientVersion' => '1.0.0',
                ],
                'threatInfo' => [
                    'threatTypes' => ['MALWARE', 'SOCIAL_ENGINEERING', 'UNWANTED_SOFTWARE', 'POTENTIALLY_HARMFUL_APPLICATION'],
                    'platformTypes' => ['ANY_PLATFORM'],
                    'threatEntryTypes' => ['URL'],
                    'threatEntries' => array_map(static fn (string $u): array => ['url' => $u], $urls),
                ],
            ];

            $response = Http::timeout(4)->post(
                'https://safebrowsing.googleapis.com/v4/threatMatches:find?key=' . urlencode($apiKey),
                $payload
            );

            if (! $response->successful()) {
                return [];
            }

            $matches = $response->json('matches', []);
            if (! is_array($matches)) {
                return [];
            }

            $flagged = [];
            foreach ($matches as $match) {
                $url = $match['threat']['url'] ?? null;
                if (is_string($url) && $url !== '') {
                    $flagged[] = $url;
                }
            }

            return array_values(array_unique($flagged));
        } catch (\Throwable $e) {
            Log::warning('Google Safe Browsing check failed', ['error' => $e->getMessage()]);

            return [];
        }
    }
}
