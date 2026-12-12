<?php

namespace App\Services\Security\Moderation;

/**
 * [Kỹ thuật 2 - Tầng 2 Backend] Quét quy tắc nhanh (Policy Blacklist) và rò rỉ dữ liệu nhạy cảm (PII / DLP).
 */
class PolicyAndPiiScanner
{
    /** @var array<int, string> */
    private const SCAM_PHRASES = [
        'chuyển khoản nhận thưởng',
        'chuyen khoan nhan thuong',
        'nạp tiền nhận thưởng',
        'nap tien nhan thuong',
        'nhận quà miễn phí click',
        'tuyển cộng tác viên làm việc tại nhà thu nhập khủng',
        'cá độ bóng đá',
        'ca do bong da',
        'tài xỉu online',
        'tai xiu online',
        'đánh bạc trực tuyến',
        'vay tiền nóng không cần thế chấp',
        'bán tài khoản ngân hàng',
        'mua bán cccd',
    ];

    /** @var array<int, string> */
    private const SEVERE_POLICY_PHRASES = [
        'mua bán ma túy',
        'mua ban ma tuy',
        'bán súng quân dụng',
        'chế tạo bom',
        'hướng dẫn chế tạo chất nổ',
        'mua bán vũ khí',
        'kích động khủng bố',
        'hack tài khoản ngân hàng',
        'bán phần mềm nghe lén',
    ];

    /**
     * @return array<int, array{category: string, reason: string, snippet: string|null}>
     */
    public function scan(string $normalizedPolicyText, string $cleanPlainText): array
    {
        $findings = [];

        foreach (self::SCAM_PHRASES as $phrase) {
            if (str_contains($normalizedPolicyText, $phrase)) {
                $findings[] = [
                    'category' => 'scam_phishing',
                    'reason' => "Nội dung có dấu hiệu lừa đảo hoặc quảng bá cờ bạc trái phép (\"{$phrase}\").",
                    'snippet' => $phrase,
                ];
                break;
            }
        }

        foreach (self::SEVERE_POLICY_PHRASES as $phrase) {
            if (str_contains($normalizedPolicyText, $phrase)) {
                $findings[] = [
                    'category' => 'policy_violation',
                    'reason' => "Nội dung chứa từ khóa vi phạm nghiêm trọng chính sách cộng đồng (\"{$phrase}\").",
                    'snippet' => $phrase,
                ];
                break;
            }
        }

        // Quét rò rỉ CCCD (12 chữ số kèm ngữ cảnh)
        if (preg_match('/\b(?:cccd|cmnd|căn\s*cước|can\s*cuoc|số\s*định\s*danh)\s*[:#\-]?\s*(\d{12})\b/iu', $cleanPlainText, $cccdMatch)) {
            $findings[] = [
                'category' => 'pii_sensitive_data',
                'reason' => 'Phát hiện rò rỉ số CCCD/CMND cá nhân (' . $this->maskDigits($cccdMatch[1]) . ') trong bài viết.',
                'snippet' => $this->maskDigits($cccdMatch[1]),
            ];
        }

        // Quét số thẻ thanh toán (13-19 chữ số hợp lệ theo thuật toán Luhn)
        if (preg_match_all('/(?<!\d)((?:\d[\s\-]?){13,19})(?!\d)/', $cleanPlainText, $cardMatches)) {
            foreach ($cardMatches[1] as $candidate) {
                $digits = preg_replace('/[^0-9]/', '', $candidate) ?? '';
                if ($this->isValidLuhn($digits)) {
                    $findings[] = [
                        'category' => 'pii_sensitive_data',
                        'reason' => 'Phát hiện rò rỉ số thẻ thanh toán/ngân hàng (' . $this->maskDigits($digits) . ') trong bài viết.',
                        'snippet' => $this->maskDigits($digits),
                    ];
                    break;
                }
            }
        }

        // Quét rò rỉ Bearer JWT / Private Key / API Key
        if (preg_match('/(?:bearer\s+[a-z0-9\-_]{16,}\.[a-z0-9\-_]{16,}\.[a-z0-9\-_]{16,}|-----BEGIN\s+(?:RSA\s+)?PRIVATE\s+KEY-----|\b(?:sk_live_|ghp_|AIza)[A-Za-z0-9_\-]{16,}\b)/i', $cleanPlainText)) {
            $findings[] = [
                'category' => 'secret_token_leak',
                'reason' => 'Phát hiện chuỗi khóa bí mật / JWT Token / API Key nhạy cảm trong bài viết.',
                'snippet' => null,
            ];
        }

        return $findings;
    }

    /**
     * Thuật toán Luhn xác thực số thẻ thanh toán.
     */
    public function isValidLuhn(string $digits): bool
    {
        $len = strlen($digits);
        if ($len < 13 || $len > 19 || ! ctype_digit($digits)) {
            return false;
        }

        $sum = 0;
        $double = false;
        for ($i = $len - 1; $i >= 0; $i--) {
            $d = (int) $digits[$i];
            if ($double) {
                $d *= 2;
                if ($d > 9) {
                    $d -= 9;
                }
            }
            $sum += $d;
            $double = ! $double;
        }

        return $sum > 0 && ($sum % 10 === 0);
    }

    private function maskDigits(string $digits): string
    {
        if (strlen($digits) <= 4) {
            return '****';
        }

        return '****' . substr($digits, -4);
    }
}
