<?php

namespace App\Services\Security\Moderation;

use App\Models\ModerationAuditLog;
use Illuminate\Support\Facades\Log;
use Mews\Purifier\Facades\Purifier;

/**
 * [Kỹ thuật 2 - Backend Orchestrator] Đường ống kiểm duyệt tự động 4 tầng (Server-Enforced):
 * - Tầng 0: Phát hiện payload XSS/Script Injection & làm sạch HTML bằng HTMLPurifier.
 * - Tầng 1: Chuẩn hóa Anti-Evasion (Unicode NFKC, xóa zero-width, khử homoglyph).
 * - Tầng 2: Quét quy tắc vi phạm nghiêm trọng & dữ liệu nhạy cảm PII (CCCD, thẻ Luhn, Token).
 * - Tầng 3: Gọi AI Moderation Server-to-Server (hf.space) + phân ngưỡng + Fail-safe.
 * - Ghi Audit Log phục vụ chống chối bỏ (Non-repudiation).
 */
class ContentModerationService
{
    public function __construct(
        private TextAntiEvasionNormalizer $normalizer,
        private PolicyAndPiiScanner $policyScanner,
        private AiModerationClient $aiClient,
    ) {
    }

    /**
     * Thực thi kiểm duyệt đầy đủ trước khi lưu bài viết (POST & PUT).
     */
    public function moderatePost(
        string $title,
        string $rawContentHtml,
        ?string $thumbnailUrl = null,
        ?int $userId = null,
        string $action = 'CREATE',
        ?string $clientIp = null,
        ?int $postId = null,
    ): ModerationDecision {
        // Tầng 0: Phát hiện mã độc HTML/XSS trước khi purify (để chủ động chặn & ghi log kẻ tấn công)
        $xssFindings = $this->detectDangerousHtml($rawContentHtml);
        $sanitizedHtml = $this->purifyHtml($rawContentHtml);

        if (count($xssFindings) > 0) {
            $decision = new ModerationDecision(
                decision: ModerationDecision::REJECTED,
                sanitizedHtml: $sanitizedHtml,
                riskScore: 1.0,
                categories: ['xss_html_injection'],
                reason: $xssFindings[0]['reason'],
                findings: $xssFindings,
            );
            $this->writeAuditLog($userId, $postId, $action, $decision, $title, $rawContentHtml, $clientIp);

            return $decision;
        }

        // Tầng 1: Chuẩn hóa Anti-Evasion
        $normalizedPolicyText = $this->normalizer->normalizeForPolicyScan($title, $sanitizedHtml);
        $cleanPlainText = $this->normalizer->extractCleanPlainText($title, $sanitizedHtml);

        // Tầng 2: Quét Rule-based Policy & PII/Luhn/Token
        $ruleFindings = $this->policyScanner->scan($normalizedPolicyText, $cleanPlainText);
        if (count($ruleFindings) > 0) {
            $categories = array_values(array_unique(array_column($ruleFindings, 'category')));
            $decision = new ModerationDecision(
                decision: ModerationDecision::REJECTED,
                sanitizedHtml: $sanitizedHtml,
                riskScore: 0.95,
                categories: $categories,
                reason: $ruleFindings[0]['reason'],
                findings: $ruleFindings,
            );
            $this->writeAuditLog($userId, $postId, $action, $decision, $title, $sanitizedHtml, $clientIp);

            return $decision;
        }

        // Tầng 3: AI Moderation Server-to-Server (nếu được bật trong .env)
        if ((bool) config('security_content.moderation.ai_enabled', false)) {
            $imageUrls = $this->extractImageUrls($sanitizedHtml, $thumbnailUrl);
            $aiResult = $this->aiClient->evaluate($title, $cleanPlainText, $imageUrls);

            if (! $aiResult['ok']) {
                // Cơ chế Fail-safe khi AI timeout hoặc sự cố 5xx
                $failSafe = (string) config('security_content.moderation.ai_fail_safe_action', 'pending_review');
                $decisionState = $failSafe === 'reject'
                    ? ModerationDecision::REJECTED
                    : ModerationDecision::PENDING_REVIEW;

                $decision = new ModerationDecision(
                    decision: $decisionState,
                    sanitizedHtml: $sanitizedHtml,
                    riskScore: 0.50,
                    categories: ['ai_timeout_failsafe'],
                    reason: $decisionState === ModerationDecision::REJECTED
                        ? 'Hệ thống kiểm duyệt tự động tạm thời bận. Vui lòng thử lại sau.'
                        : 'Bài viết được chuyển sang hàng đợi chờ kiểm duyệt thủ công do hệ thống AI đang quá tải.',
                );
                $this->writeAuditLog($userId, $postId, $action, $decision, $title, $sanitizedHtml, $clientIp);

                return $decision;
            }

            $score = (float) ($aiResult['risk_score'] ?? 0.0);
            $rejectThreshold = (float) config('security_content.moderation.reject_threshold', 0.85);
            $reviewThreshold = (float) config('security_content.moderation.review_threshold', 0.50);
            $categories = (array) ($aiResult['categories'] ?? []);

            if (($aiResult['decision'] ?? '') === 'REJECT' || $score >= $rejectThreshold) {
                $reason = $aiResult['reason_vi']
                    ?: 'Hệ thống AI phát hiện nội dung có nguy cơ vi phạm chính sách cộng đồng.';
                $decision = new ModerationDecision(
                    decision: ModerationDecision::REJECTED,
                    sanitizedHtml: $sanitizedHtml,
                    riskScore: $score,
                    categories: $categories ?: ['ai_policy_violation'],
                    reason: $reason,
                );
                $this->writeAuditLog($userId, $postId, $action, $decision, $title, $sanitizedHtml, $clientIp);

                return $decision;
            }

            if (($aiResult['decision'] ?? '') === 'REVIEW' || $score >= $reviewThreshold) {
                $reason = $aiResult['reason_vi']
                    ?: 'Bài viết cần quản trị viên xem xét trước khi hiển thị công khai.';
                $decision = new ModerationDecision(
                    decision: ModerationDecision::PENDING_REVIEW,
                    sanitizedHtml: $sanitizedHtml,
                    riskScore: $score,
                    categories: $categories ?: ['ai_needs_review'],
                    reason: $reason,
                );
                $this->writeAuditLog($userId, $postId, $action, $decision, $title, $sanitizedHtml, $clientIp);

                return $decision;
            }

            $decision = new ModerationDecision(
                decision: ModerationDecision::PUBLISHED,
                sanitizedHtml: $sanitizedHtml,
                riskScore: $score,
                categories: $categories,
            );
            $this->writeAuditLog($userId, $postId, $action, $decision, $title, $sanitizedHtml, $clientIp);

            return $decision;
        }

        // Vượt qua đầy đủ Tầng 0, 1, 2 (khi AI Tầng 3 chưa bật)
        $decision = new ModerationDecision(
            decision: ModerationDecision::PUBLISHED,
            sanitizedHtml: $sanitizedHtml,
            riskScore: 0.0,
        );
        $this->writeAuditLog($userId, $postId, $action, $decision, $title, $sanitizedHtml, $clientIp);

        return $decision;
    }

    /**
     * @return array<int, array{category: string, reason: string, snippet: string|null}>
     */
    private function detectDangerousHtml(string $html): array
    {
        $findings = [];

        if (preg_match('/<\s*(script|iframe|object|embed|applet|form|svg|math|base|meta)\b/i', $html, $m)) {
            $findings[] = [
                'category' => 'xss_html_injection',
                'reason' => "Phát hiện thẻ HTML nguy hiểm (<{$m[1]}>) có nguy cơ tấn công XSS/Injection.",
                'snippet' => '<' . $m[1] . '>',
            ];
        }

        if (preg_match('/\s+on[a-z]{2,24}\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', $html, $m)) {
            $findings[] = [
                'category' => 'xss_html_injection',
                'reason' => 'Phát hiện thuộc tính sự kiện JavaScript (on*) bị cấm trong nội dung HTML.',
                'snippet' => trim($m[0]),
            ];
        }

        if (preg_match('/\b(?:href|src|action)\s*=\s*(?:"\s*(?:javascript|vbscript|data\s*:\s*text\/html)|\'\s*(?:javascript|vbscript|data\s*:\s*text\/html))/i', $html)) {
            $findings[] = [
                'category' => 'xss_html_injection',
                'reason' => 'Phát hiện giao thức thực thi mã (javascript:/vbscript:) trong thuộc tính HTML.',
                'snippet' => null,
            ];
        }

        return $findings;
    }

    private function purifyHtml(string $rawHtml): string
    {
        try {
            if (class_exists(Purifier::class) && app()->bound('purifier')) {
                return (string) Purifier::clean($rawHtml);
            }
        } catch (\Throwable $e) {
            Log::warning('HTMLPurifier fallback triggered', ['error' => $e->getMessage()]);
        }

        // Fallback an toàn cho môi trường unit test không bootstrap Purifier container
        $clean = (string) preg_replace('/<(script|iframe|object|embed|style)\b[^>]*>.*?<\/\1>/is', '', $rawHtml);
        $clean = (string) preg_replace('/\s+on[a-z]{2,24}\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $clean);

        return trim($clean);
    }

    /**
     * @return array<int, string>
     */
    private function extractImageUrls(string $html, ?string $thumbnailUrl): array
    {
        $urls = [];
        if ($thumbnailUrl !== null && trim($thumbnailUrl) !== '') {
            $urls[] = trim($thumbnailUrl);
        }
        if (preg_match_all('/<img\b[^>]*\bsrc\s*=\s*(?:"([^"]+)"|\'([^\']+)\')/i', $html, $matches)) {
            foreach ($matches[1] as $idx => $src) {
                $val = $src !== '' ? $src : ($matches[2][$idx] ?? '');
                if ($val !== '') {
                    $urls[] = $val;
                }
            }
        }

        return array_values(array_unique($urls));
    }

    /**
     * Ghi Audit Log vào bảng moderation_audit_logs (chống lỗi khi bảng chưa migrate).
     */
    public function writeAuditLog(
        ?int $userId,
        ?int $postId,
        string $action,
        ModerationDecision $decision,
        string $title,
        string $contentHtml,
        ?string $clientIp
    ): void {
        $hash = hash('sha256', $title . "\n" . $contentHtml);

        try {
            ModerationAuditLog::create([
                'user_id' => $userId,
                'post_id' => $postId,
                'action' => $action,
                'decision' => $decision->decision,
                'risk_score' => $decision->riskScore,
                'categories' => $decision->categories,
                'reason' => $decision->reason,
                'content_sha256' => $hash,
                'client_ip' => $clientIp,
            ]);
        } catch (\Throwable $e) {
            // Không làm gián đoạn luồng nếu môi trường chưa chạy migration; vẫn ghi ra Laravel log
            Log::info('Moderation audit fallback log', [
                'user_id' => $userId,
                'post_id' => $postId,
                'action' => $action,
                'decision' => $decision->decision,
                'risk_score' => $decision->riskScore,
                'categories' => $decision->categories,
                'content_sha256' => $hash,
                'db_error' => $e->getMessage(),
            ]);
        }
    }
}
