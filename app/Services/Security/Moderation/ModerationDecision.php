<?php

namespace App\Services\Security\Moderation;

/**
 * Kết quả quyết định của đường ống kiểm duyệt bài viết 4 tầng phía Backend.
 */
final class ModerationDecision
{
    public const PUBLISHED = 'PUBLISHED';
    public const PENDING_REVIEW = 'PENDING_REVIEW';
    public const REJECTED = 'REJECTED';

    /**
     * @param array<int, string> $categories
     * @param array<int, array{category: string, reason: string, snippet?: string|null}> $findings
     */
    public function __construct(
        public string $decision,
        public string $sanitizedHtml,
        public float $riskScore,
        public array $categories = [],
        public ?string $reason = null,
        public array $findings = [],
    ) {
    }

    public function isPublished(): bool
    {
        return $this->decision === self::PUBLISHED;
    }

    public function isPendingReview(): bool
    {
        return $this->decision === self::PENDING_REVIEW;
    }

    public function isRejected(): bool
    {
        return $this->decision === self::REJECTED;
    }

    public function postStatus(): string
    {
        return $this->isPendingReview() ? 'pending_review' : 'published';
    }

    /**
     * @return array<int, string>
     */
    public function rejectionMessages(): array
    {
        if (count($this->findings) > 0) {
            return array_map(
                static fn (array $f): string => $f['reason'],
                $this->findings
            );
        }

        return [$this->reason ?: 'Nội dung bài viết vi phạm chính sách cộng đồng và đã bị từ chối.'];
    }
}
