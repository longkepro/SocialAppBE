<?php

namespace App\Services\Security;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\PersonalAccessToken;

class HmacSigningService
{
    public const EMPTY_BODY_SHA256 = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';
    public const MULTIPART_V1_PREFIX = 'multipart-v1:';

    public const HEADER_VERSION = 'X-Signature-Version';
    public const HEADER_MODE = 'X-Signature-Mode';
    public const HEADER_TIMESTAMP = 'X-Timestamp';
    public const HEADER_NONCE = 'X-Nonce';
    public const HEADER_CONTENT_SHA256 = 'X-Content-SHA256';
    public const HEADER_SIGNATURE = 'X-Signature';

    /**
     * Sinh khóa ký phiên ngẫu nhiên 256-bit (64 ký tự hex lowercase).
     */
    public function generateSigningKey(): string
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * Chuẩn hóa path URI giữ nguyên percent-encoding và bỏ dấu / cuối (trừ "/").
     */
    public function canonicalPath(Request $request): string
    {
        $path = parse_url($request->getRequestUri(), PHP_URL_PATH);

        if (! is_string($path) || $path === '') {
            $path = '/' . ltrim($request->getPathInfo(), '/');
        }

        if (! str_starts_with($path, '/')) {
            $path = '/' . $path;
        }

        if (strlen($path) > 1) {
            $path = rtrim($path, '/');
            if ($path === '') {
                $path = '/';
            }
        }

        return $path;
    }

    /**
     * Chuẩn hóa Query String theo RFC 3986 và sắp xếp từ điển tăng dần.
     */
    public function canonicalQuery(Request $request): string
    {
        $rawQuery = parse_url($request->getRequestUri(), PHP_URL_QUERY);

        if (! is_string($rawQuery) || $rawQuery === '') {
            $serverQuery = $request->server->get('QUERY_STRING');
            $rawQuery = is_string($serverQuery) ? $serverQuery : '';
        }

        if ($rawQuery === '') {
            return '';
        }

        $hashPos = strpos($rawQuery, '#');
        if ($hashPos !== false) {
            $rawQuery = substr($rawQuery, 0, $hashPos);
        }

        $pairs = [];
        foreach (explode('&', $rawQuery) as $segment) {
            if ($segment === '') {
                continue;
            }

            $eqPos = strpos($segment, '=');
            if ($eqPos === false) {
                $rawKey = $segment;
                $rawValue = '';
            } else {
                $rawKey = substr($segment, 0, $eqPos);
                $rawValue = substr($segment, $eqPos + 1);
            }

            $decodedKey = rawurldecode(str_replace('+', '%20', $rawKey));
            $decodedValue = rawurldecode(str_replace('+', '%20', $rawValue));

            $pairs[] = rawurlencode($decodedKey) . '=' . rawurlencode($decodedValue);
        }

        sort($pairs, SORT_STRING);

        return implode('&', $pairs);
    }

    /**
     * Tính SHA-256 digest cho body (raw bytes hoặc multipart-v1 manifest).
     */
    public function computeBodyDigest(Request $request): string
    {
        $contentType = (string) $request->header('Content-Type', '');
        $files = $request->allFiles();

        if (stripos($contentType, 'multipart/form-data') !== false || ! empty($files)) {
            return $this->computeMultipartDigest($request->post(), $files);
        }

        $rawBody = (string) $request->getContent();
        if ($rawBody === '') {
            return self::EMPTY_BODY_SHA256;
        }

        return hash('sha256', $rawBody);
    }

    /**
     * Tạo chuỗi chuẩn hóa 6 dòng đúng đặc tả v1 (phân cách bởi "\n").
     */
    public function buildCanonicalString(
        Request $request,
        string $timestamp,
        string $nonce,
        string $contentDigest
    ): string {
        return implode("\n", [
            strtoupper($request->getMethod()),
            $this->canonicalPath($request),
            $this->canonicalQuery($request),
            $timestamp,
            $nonce,
            $contentDigest,
        ]);
    }

    /**
     * Tạo chữ ký HMAC-SHA256 hex lowercase từ canonical string và khóa UTF-8.
     */
    public function sign(string $canonicalString, string $key): string
    {
        return hash_hmac('sha256', $canonicalString, $key);
    }

    /**
     * Kiểm tra request có mang bất kỳ header chữ ký HMAC nào hay không.
     */
    public function hasAnyHmacHeader(Request $request): bool
    {
        foreach ([
            self::HEADER_VERSION,
            self::HEADER_MODE,
            self::HEADER_TIMESTAMP,
            self::HEADER_NONCE,
            self::HEADER_CONTENT_SHA256,
            self::HEADER_SIGNATURE,
        ] as $headerName) {
            if ($request->headers->has($headerName)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Xác định khóa ký hợp lệ cho chế độ app hoặc session.
     *
     * @return array{ok: bool, key?: string, scope?: string, error_code?: string, message?: string}
     */
    public function resolveVerificationKey(Request $request, string $mode): array
    {
        $bearerToken = $request->bearerToken();
        $strictSessionOnBearer = (bool) config('hmac.strict_session_key_on_bearer', true);

        if (is_string($bearerToken) && $bearerToken !== '') {
            if ($strictSessionOnBearer && $mode !== 'session') {
                return [
                    'ok' => false,
                    'error_code' => 'HMAC_INVALID_SIGNATURE',
                    'message' => 'Chữ ký xác thực request không hợp lệ hoặc sai phạm vi phiên.',
                ];
            }

            $accessToken = PersonalAccessToken::findToken($bearerToken);
            if (! $accessToken || empty($accessToken->signing_key_encrypted)) {
                return [
                    'ok' => false,
                    'error_code' => 'HMAC_INVALID_SIGNATURE',
                    'message' => 'Phiên đăng nhập không có khóa ký hợp lệ. Vui lòng đăng nhập lại.',
                ];
            }

            try {
                $signingKey = Crypt::decryptString($accessToken->signing_key_encrypted);
            } catch (\Throwable $e) {
                return [
                    'ok' => false,
                    'error_code' => 'HMAC_INVALID_SIGNATURE',
                    'message' => 'Không thể giải mã khóa ký phiên. Vui lòng đăng nhập lại.',
                ];
            }

            if ($signingKey === '') {
                return [
                    'ok' => false,
                    'error_code' => 'HMAC_INVALID_SIGNATURE',
                    'message' => 'Khóa ký phiên không hợp lệ. Vui lòng đăng nhập lại.',
                ];
            }

            return [
                'ok' => true,
                'key' => $signingKey,
                'scope' => 'token:' . $accessToken->id,
            ];
        }

        if ($mode === 'session') {
            return [
                'ok' => false,
                'error_code' => 'HMAC_INVALID_SIGNATURE',
                'message' => 'Chế độ session yêu cầu Bearer token hợp lệ.',
            ];
        }

        $appSecret = (string) config('hmac.app_secret', '');
        if ($appSecret === '') {
            Log::error('HMAC_APP_SECRET is missing while verifying app-mode request signature.');

            return [
                'ok' => false,
                'error_code' => 'HMAC_INVALID_SIGNATURE',
                'message' => 'Cấu hình khóa ký ứng dụng chưa sẵn sàng.',
            ];
        }

        return [
            'ok' => true,
            'key' => $appSecret,
            'scope' => 'app',
        ];
    }

    /**
     * Xác minh toàn diện 6 header, thời gian UTC, chữ ký HMAC-SHA256, digest body và chống replay Nonce.
     *
     * @return array{ok: bool, bypassed?: bool, mode?: string, scope?: string, error_code?: string, message?: string, server_time: int}
     */
    public function verifyRequest(Request $request): array
    {
        $serverTime = now()->timestamp;
        $enforcement = strtolower(trim((string) config('hmac.enforcement', 'enforce')));

        if ($enforcement === 'off') {
            return ['ok' => true, 'bypassed' => true, 'server_time' => $serverTime];
        }

        if ($enforcement === 'optional' && ! $this->hasAnyHmacHeader($request)) {
            return ['ok' => true, 'bypassed' => true, 'server_time' => $serverTime];
        }

        $version = trim((string) $request->header(self::HEADER_VERSION, ''));
        $mode = trim((string) $request->header(self::HEADER_MODE, ''));
        $timestamp = trim((string) $request->header(self::HEADER_TIMESTAMP, ''));
        $nonce = trim((string) $request->header(self::HEADER_NONCE, ''));
        $contentDigest = trim((string) $request->header(self::HEADER_CONTENT_SHA256, ''));
        $signature = trim((string) $request->header(self::HEADER_SIGNATURE, ''));

        if (
            $version === '' ||
            $mode === '' ||
            $timestamp === '' ||
            $nonce === '' ||
            $contentDigest === '' ||
            $signature === ''
        ) {
            return [
                'ok' => false,
                'error_code' => 'HMAC_MISSING_HEADERS',
                'message' => 'Thiếu header chữ ký xác thực request.',
                'server_time' => $serverTime,
            ];
        }

        $expectedVersion = (string) config('hmac.version', 'v1');
        if ($version !== $expectedVersion || ! in_array($mode, ['app', 'session'], true)) {
            return [
                'ok' => false,
                'error_code' => 'HMAC_UNSUPPORTED_VERSION',
                'message' => 'Phiên bản hoặc chế độ chữ ký request không được hỗ trợ.',
                'server_time' => $serverTime,
            ];
        }

        $leeway = max(0, (int) config('hmac.timestamp_leeway_seconds', 300));
        if (! preg_match('/^\d{10,13}$/', $timestamp) || abs($serverTime - (int) $timestamp) > $leeway) {
            return [
                'ok' => false,
                'error_code' => 'HMAC_TIMESTAMP_EXPIRED',
                'message' => 'Dấu thời gian của request đã quá hạn hoặc lệch giờ quá mức cho phép.',
                'server_time' => $serverTime,
            ];
        }

        if (
            ! preg_match('/^[A-Za-z0-9_-]{16,64}$/', $nonce) ||
            ! preg_match('/^(?:multipart-v1:)?[0-9a-f]{64}$/', $contentDigest) ||
            ! preg_match('/^[0-9a-f]{64}$/', $signature)
        ) {
            return [
                'ok' => false,
                'error_code' => 'HMAC_INVALID_SIGNATURE',
                'message' => 'Định dạng chữ ký hoặc thành phần xác thực không hợp lệ.',
                'server_time' => $serverTime,
            ];
        }

        $keyResolution = $this->resolveVerificationKey($request, $mode);
        if (! $keyResolution['ok']) {
            return [
                'ok' => false,
                'error_code' => $keyResolution['error_code'],
                'message' => $keyResolution['message'],
                'server_time' => $serverTime,
            ];
        }

        $canonicalString = $this->buildCanonicalString($request, $timestamp, $nonce, $contentDigest);
        $expectedSignature = $this->sign($canonicalString, $keyResolution['key']);
        $expectedBodyDigest = $this->computeBodyDigest($request);

        if (
            ! hash_equals($expectedSignature, $signature) ||
            ! hash_equals($expectedBodyDigest, $contentDigest)
        ) {
            return [
                'ok' => false,
                'error_code' => 'HMAC_INVALID_SIGNATURE',
                'message' => 'Chữ ký xác thực request không hợp lệ hoặc dữ liệu đã bị chỉnh sửa.',
                'server_time' => $serverTime,
            ];
        }

        $nonceTtl = max(60, (int) config('hmac.nonce_ttl_seconds', 360));
        $cacheKey = 'hmac_nonce:' . $keyResolution['scope'] . ':' . $nonce;

        if (! Cache::add($cacheKey, 1, $nonceTtl)) {
            return [
                'ok' => false,
                'error_code' => 'HMAC_NONCE_REPLAYED',
                'message' => 'Request đã được sử dụng trước đó (phát hiện phát lại Nonce).',
                'server_time' => $serverTime,
            ];
        }

        return [
            'ok' => true,
            'bypassed' => false,
            'mode' => $mode,
            'scope' => $keyResolution['scope'],
            'server_time' => $serverTime,
        ];
    }

    /**
     * Tính multipart-v1 manifest digest không nạp file lớn vào RAM.
     *
     * @param array<string|int, mixed> $postFields
     * @param array<string|int, mixed> $files
     */
    private function computeMultipartDigest(array $postFields, array $files): string
    {
        $entries = [];
        $this->collectMultipartFieldEntries($postFields, '', $entries);
        $this->collectMultipartFileEntries($files, '', $entries);

        sort($entries, SORT_STRING);
        $manifest = implode("\n", $entries);

        return self::MULTIPART_V1_PREFIX . hash('sha256', $manifest);
    }

    /**
     * @param array<string|int, mixed> $fields
     * @param list<string> $entries
     */
    private function collectMultipartFieldEntries(array $fields, string $prefix, array &$entries): void
    {
        foreach ($fields as $key => $value) {
            $fieldName = $prefix === '' ? (string) $key : $prefix . '[' . $key . ']';

            if (is_array($value)) {
                $this->collectMultipartFieldEntries($value, $fieldName, $entries);
            } else {
                $entries[] = 'field:' . rawurlencode($fieldName) . '=' . rawurlencode((string) $value);
            }
        }
    }

    /**
     * @param array<string|int, mixed> $files
     * @param list<string> $entries
     */
    private function collectMultipartFileEntries(array $files, string $prefix, array &$entries): void
    {
        foreach ($files as $key => $value) {
            $fieldName = $prefix === '' ? (string) $key : $prefix . '[' . $key . ']';

            if (is_array($value)) {
                $this->collectMultipartFileEntries($value, $fieldName, $entries);
            } elseif ($value instanceof UploadedFile) {
                $realPath = $value->getRealPath();
                $fileHash = is_string($realPath) && $realPath !== '' && is_file($realPath)
                    ? hash_file('sha256', $realPath)
                    : hash('sha256', (string) $value->getContent());

                $entries[] = 'file:' . rawurlencode($fieldName) . '=' . $fileHash;
            }
        }
    }
}
