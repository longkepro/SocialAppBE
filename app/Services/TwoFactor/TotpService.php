<?php

namespace App\Services\TwoFactor;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;

class TotpService
{
    public const SECRET_BYTES = 20;
    public const PERIOD = 30;
    public const DIGITS = 6;
    public const WINDOW = 1;
    public const RECOVERY_CODE_COUNT = 8;

    private const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    private const RECOVERY_ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

    /**
     * Sinh secret ngẫu nhiên 160-bit và mã hóa Base32 (RFC 4648) không padding.
     */
    public function generateSecret(): string
    {
        return $this->base32Encode(random_bytes(self::SECRET_BYTES));
    }

    /**
     * Mã hóa dữ liệu nhị phân sang Base32 chuẩn RFC 4648.
     */
    public function base32Encode(string $binary): string
    {
        if ($binary === '') {
            return '';
        }

        $output = '';
        $buffer = 0;
        $bitsLeft = 0;
        $length = strlen($binary);

        for ($i = 0; $i < $length; $i++) {
            $buffer = ($buffer << 8) | ord($binary[$i]);
            $bitsLeft += 8;

            while ($bitsLeft >= 5) {
                $bitsLeft -= 5;
                $output .= self::BASE32_ALPHABET[($buffer >> $bitsLeft) & 0x1F];
            }
        }

        if ($bitsLeft > 0) {
            $output .= self::BASE32_ALPHABET[($buffer << (5 - $bitsLeft)) & 0x1F];
        }

        return $output;
    }

    /**
     * Giải mã chuỗi Base32 (RFC 4648) thành dữ liệu nhị phân.
     */
    public function base32Decode(string $base32): string
    {
        $clean = strtoupper(preg_replace('/\s+/', '', $base32) ?? '');
        $clean = rtrim($clean, '=');

        if ($clean === '') {
            return '';
        }

        $output = '';
        $buffer = 0;
        $bitsLeft = 0;
        $length = strlen($clean);

        for ($i = 0; $i < $length; $i++) {
            $char = $clean[$i];
            $value = strpos(self::BASE32_ALPHABET, $char);

            if ($value === false) {
                throw new InvalidArgumentException("Invalid Base32 character [{$char}].");
            }

            $buffer = ($buffer << 5) | $value;
            $bitsLeft += 5;

            if ($bitsLeft >= 8) {
                $bitsLeft -= 8;
                $output .= chr(($buffer >> $bitsLeft) & 0xFF);
            }
        }

        return $output;
    }

    /**
     * Tính chỉ số bước thời gian 30 giây từ Unix timestamp UTC.
     */
    public function getTimestep(?int $timestamp = null): int
    {
        $unix = $timestamp ?? Carbon::now()->timestamp;

        return (int) floor($unix / self::PERIOD);
    }

    /**
     * Sinh mã OTP 6 chữ số theo RFC 6238 (HMAC-SHA1).
     */
    public function getCode(string $base32Secret, ?int $timestamp = null, ?int $timestepOverride = null): string
    {
        $key = $this->base32Decode($base32Secret);
        $timestep = $timestepOverride ?? $this->getTimestep($timestamp);

        $high = ($timestep >> 32) & 0xFFFFFFFF;
        $low = $timestep & 0xFFFFFFFF;
        $counter = pack('N2', $high, $low);

        $hmac = hash_hmac('sha1', $counter, $key, true);
        $offset = ord($hmac[19]) & 0x0F;

        $binary = ((ord($hmac[$offset]) & 0x7F) << 24)
            | ((ord($hmac[$offset + 1]) & 0xFF) << 16)
            | ((ord($hmac[$offset + 2]) & 0xFF) << 8)
            | (ord($hmac[$offset + 3]) & 0xFF);

        $otp = $binary % (10 ** self::DIGITS);

        return str_pad((string) $otp, self::DIGITS, '0', STR_PAD_LEFT);
    }

    /**
     * Xác thực mã TOTP trong cửa sổ ±$window bước và chặn replay trong cùng/trước timestep đã dùng.
     *
     * Trả về timestep đã khớp nếu hợp lệ, ngược lại trả null.
     */
    public function verifyCode(
        string $base32Secret,
        string $code,
        ?int $lastUsedTimestep = null,
        ?int $timestamp = null,
        int $window = self::WINDOW
    ): ?int {
        $normalized = preg_replace('/\s+/', '', trim($code)) ?? '';

        if (! preg_match('/^\d{' . self::DIGITS . '}$/', $normalized)) {
            return null;
        }

        $currentTimestep = $this->getTimestep($timestamp);

        for ($delta = -$window; $delta <= $window; $delta++) {
            $candidateTimestep = $currentTimestep + $delta;

            if ($candidateTimestep < 0) {
                continue;
            }

            if ($lastUsedTimestep !== null && $candidateTimestep <= $lastUsedTimestep) {
                continue;
            }

            $expected = $this->getCode($base32Secret, null, $candidateTimestep);
            if (hash_equals($expected, $normalized)) {
                return $candidateTimestep;
            }
        }

        return null;
    }

    /**
     * Tạo URI chuẩn otpauth:// để quét QR hoặc mở trực tiếp ứng dụng Authenticator.
     */
    public function buildOtpAuthUri(string $email, string $base32Secret, string $issuer = 'SocialApp'): string
    {
        $encodedIssuer = rawurlencode($issuer);
        $encodedEmail = rawurlencode($email);

        return "otpauth://totp/{$encodedIssuer}:{$encodedEmail}?secret={$base32Secret}&issuer={$encodedIssuer}&algorithm=SHA1&digits="
            . self::DIGITS
            . '&period='
            . self::PERIOD;
    }

    /**
     * Chuẩn hóa mã khôi phục về dạng 12 ký tự viết hoa không dấu gạch/khoảng trắng.
     */
    public function normalizeRecoveryCode(string $code): string
    {
        return strtoupper(preg_replace('/[\s-]+/', '', trim($code)) ?? '');
    }

    /**
     * Sinh bộ mã khôi phục một lần kèm mảng hash lưu DB.
     *
     * @return array{plain: array<int, string>, hashed: array<int, string>}
     */
    public function generateRecoveryCodes(int $count = self::RECOVERY_CODE_COUNT): array
    {
        $plainCodes = [];
        $hashedCodes = [];
        $maxIndex = strlen(self::RECOVERY_ALPHABET) - 1;

        for ($i = 0; $i < $count; $i++) {
            $raw = '';
            for ($j = 0; $j < 12; $j++) {
                $raw .= self::RECOVERY_ALPHABET[random_int(0, $maxIndex)];
            }

            $formatted = substr($raw, 0, 4) . '-' . substr($raw, 4, 4) . '-' . substr($raw, 8, 4);
            $plainCodes[] = $formatted;
            $hashedCodes[] = Hash::make($raw);
        }

        return [
            'plain' => $plainCodes,
            'hashed' => $hashedCodes,
        ];
    }

    /**
     * Kiểm tra và tiêu thụ 1 Recovery Code.
     *
     * Trả về mảng hashedCodes còn lại sau khi xóa mã vừa dùng, hoặc null nếu không khớp.
     *
     * @param array<int, string> $hashedCodes
     * @return array<int, string>|null
     */
    public function consumeRecoveryCode(array $hashedCodes, string $inputCode): ?array
    {
        $normalized = $this->normalizeRecoveryCode($inputCode);

        if (! preg_match('/^[A-Z0-9]{12}$/', $normalized)) {
            return null;
        }

        foreach ($hashedCodes as $index => $hash) {
            if (is_string($hash) && Hash::check($normalized, $hash)) {
                unset($hashedCodes[$index]);

                return array_values($hashedCodes);
            }
        }

        return null;
    }
}
