<?php

namespace App\Services\Security\DeepLink;

/**
 * Kết quả kiểm tra Deep Link / URL phía Backend.
 */
final class DeepLinkValidationResult
{
    /**
     * @param array<int, array{url: string, code: string, reason: string}> $violations
     */
    public function __construct(
        public bool $valid,
        public array $violations = [],
    ) {
    }

    public function hasViolations(): bool
    {
        return ! $this->valid && count($this->violations) > 0;
    }

    /**
     * Trả về mảng thông báo lỗi tương thích Laravel HTTP 422 (errors.content_html).
     *
     * @return array<int, string>
     */
    public function errorMessages(): array
    {
        return array_map(
            static fn (array $item): string => sprintf(
                'Phát hiện liên kết không hợp lệ (%s): %s',
                $item['url'],
                $item['reason']
            ),
            $this->violations
        );
    }
}
