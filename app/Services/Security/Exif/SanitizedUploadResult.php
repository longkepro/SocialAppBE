<?php

namespace App\Services\Security\Exif;

/**
 * Kết quả tệp ảnh tạm đã kiểm tra Magic Bytes và tước sạch 100% metadata EXIF/GPS phía Backend.
 */
final class SanitizedUploadResult
{
    public function __construct(
        public string $tempPath,
        public string $publicIdUuid,
        public string $mimeType,
        public int $width,
        public int $height,
        public int $sizeBytes,
        public string $engineUsed,
    ) {
    }

    /**
     * Xóa tệp ảnh tạm trên đĩa server ngay sau khi upload lên Cloudinary (hoặc khi xảy ra lỗi).
     */
    public function cleanup(): void
    {
        if ($this->tempPath !== '' && is_file($this->tempPath)) {
            @unlink($this->tempPath);
        }
    }
}
