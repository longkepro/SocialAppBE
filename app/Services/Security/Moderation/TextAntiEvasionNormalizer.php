<?php

namespace App\Services\Security\Moderation;

/**
 * [Kỹ thuật 2 - Tầng 1 Backend] Chuẩn hóa văn bản chống kỹ thuật lách bộ lọc (Anti-Evasion):
 * - Tách plain text từ HTML.
 * - Chuẩn hóa Unicode NFKC (dùng intl Normalizer nếu có + bộ chuyển đổi fullwidth thuần PHP tương thích Docker Alpine).
 * - Xóa ký tự ẩn độ rộng bằng 0 (zero-width, bidi overrides, soft hyphen).
 * - Ánh xạ homoglyph Cyrillic/Greek sang Latin & gộp ký tự lặp kéo dài.
 */
class TextAntiEvasionNormalizer
{
    /** @var array<string, string> */
    private const HOMOGLYPH_MAP = [
        // Cyrillic -> Latin
        "\u{0430}" => 'a', "\u{0410}" => 'A',
        "\u{0435}" => 'e', "\u{0415}" => 'E',
        "\u{043E}" => 'o', "\u{041E}" => 'O',
        "\u{0440}" => 'p', "\u{0420}" => 'P',
        "\u{0441}" => 'c', "\u{0421}" => 'C',
        "\u{0443}" => 'y',
        "\u{0445}" => 'x', "\u{0425}" => 'X',
        "\u{0456}" => 'i', "\u{0406}" => 'I',
        "\u{043A}" => 'k', "\u{041A}" => 'K',
        "\u{043C}" => 'm', "\u{041C}" => 'M',
        "\u{0442}" => 't', "\u{0422}" => 'T',
        "\u{041D}" => 'H', "\u{0412}" => 'B',
        // Greek -> Latin
        "\u{03B1}" => 'a', "\u{03BF}" => 'o',
        "\u{039F}" => 'O', "\u{0391}" => 'A', "\u{0395}" => 'E',
    ];

    public function normalizeForPolicyScan(string $title, string $contentHtml): string
    {
        $combined = trim($title) . "\n" . $this->extractPlainText($contentHtml);

        return $this->normalizeText($combined);
    }

    public function extractCleanPlainText(string $title, string $contentHtml): string
    {
        $combined = trim($title) . "\n" . $this->extractPlainText($contentHtml);
        $step1 = $this->normalizeUnicodeNfkc($combined);
        $step2 = $this->stripZeroWidth($step1);

        return trim((string) preg_replace('/\s+/u', ' ', $step2));
    }

    public function normalizeText(string $raw): string
    {
        if ($raw === '') {
            return '';
        }

        // 1. Unicode NFKC + fullwidth ASCII folding
        $step1 = $this->normalizeUnicodeNfkc($raw);
        // 2. Xóa ký tự ẩn zero-width & bidi control
        $step2 = $this->stripZeroWidth($step1);
        // 3. Khử homoglyph Cyrillic/Greek -> Latin
        $step3 = strtr($step2, self::HOMOGLYPH_MAP);
        // 4. Đưa về chữ thường & gộp ký tự lặp kéo dài (VD: "lừaaaa" -> "lừa")
        $lower = mb_strtolower($step3, 'UTF-8');
        $collapsed = (string) preg_replace('/(\p{L})\1{2,}/u', '$1', $lower);

        return trim((string) preg_replace('/\s+/u', ' ', $collapsed));
    }

    private function extractPlainText(string $html): string
    {
        $decoded = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $noTags = (string) preg_replace('/<[^>]+>/u', ' ', $decoded);

        return trim($noTags);
    }

    private function normalizeUnicodeNfkc(string $input): string
    {
        $out = $input;
        if (class_exists(\Normalizer::class)) {
            $normalized = \Normalizer::normalize($out, \Normalizer::FORM_KC);
            if (is_string($normalized)) {
                $out = $normalized;
            }
        }

        // Chuyển đổi ký tự Fullwidth ASCII (U+FF01..U+FF5E) và Ideographic Space (U+3000) thuần PHP
        $out = str_replace("\u{3000}", ' ', $out);

        return (string) preg_replace_callback('/[\x{FF01}-\x{FF5E}]/u', static function (array $m): string {
            $code = mb_ord($m[0], 'UTF-8');

            return chr($code - 0xFEE0);
        }, $out);
    }

    private function stripZeroWidth(string $input): string
    {
        return (string) preg_replace(
            '/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{FEFF}\x{00AD}]/u',
            '',
            $input
        );
    }
}
