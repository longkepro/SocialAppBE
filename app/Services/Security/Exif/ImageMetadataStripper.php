<?php

namespace App\Services\Security\Exif;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * [Kỹ thuật 3 - Backend] Xóa bỏ Metadata ảnh (EXIF Data Stripping) bắt buộc phía Server (chống bypass API).
 *
 * Quy trình bảo mật 4 lớp:
 * 1. Xác thực Magic Bytes thực tế từ header nhị phân (JPEG/PNG/WebP/GIF) — không tin tên file hay Content-Type.
 * 2. Kiểm tra kích thước tệp & tổng số điểm ảnh (<= 25MP) qua getimagesize() trước khi decode (chống Decompression Bomb).
 * 3. Đọc thẻ EXIF Orientation, xoay đúng chiều hiển thị và mã hóa lại pixel bằng Imagick (nếu có) hoặc PHP GD
 *    (đã cài sẵn trong Dockerfile cùng extension exif) -> xóa sạch 100% EXIF, GPS, XMP, IPTC, MakerNote, Thumbnail.
 * 4. Sinh tên định danh ngẫu nhiên UUID (chống Path Traversal / lộ tên tệp gốc) và hỗ trợ xóa file tạm ngay sau upload.
 */
class ImageMetadataStripper
{
    public const PRESET_POST = 'post';
    public const PRESET_AVATAR = 'avatar';
    public const PRESET_COVER = 'cover';

    /**
     * Xác thực và tước sạch EXIF cho một UploadedFile từ Laravel Request.
     *
     * @throws ValidationException
     */
    public function stripUploadedFile(
        UploadedFile $file,
        string $preset = self::PRESET_POST,
        string $fieldName = 'file'
    ): SanitizedUploadResult {
        $realPath = $file->getRealPath();
        if (! is_string($realPath) || ! is_file($realPath)) {
            throw ValidationException::withMessages([
                $fieldName => ['Không thể đọc tệp ảnh tải lên.'],
            ]);
        }

        return $this->stripFilePath($realPath, $preset, $fieldName);
    }

    /**
     * Xác thực và tước sạch EXIF từ đường dẫn tệp cục bộ (hỗ trợ cả Production và PHPUnit test).
     *
     * @throws ValidationException
     */
    public function stripFilePath(
        string $realPath,
        string $preset = self::PRESET_POST,
        string $fieldName = 'file'
    ): SanitizedUploadResult {
        if (! is_file($realPath) || ! is_readable($realPath)) {
            throw ValidationException::withMessages([
                $fieldName => ['Tệp ảnh không tồn tại hoặc không thể đọc.'],
            ]);
        }

        // 1. Kiểm tra dung lượng tối đa
        $fileSize = (int) filesize($realPath);
        $maxBytes = $preset === self::PRESET_COVER
            ? (int) config('security_content.exif.max_cover_bytes', 10 * 1024 * 1024)
            : (int) config('security_content.exif.max_file_bytes', 5 * 1024 * 1024);

        if ($fileSize <= 0 || $fileSize > $maxBytes) {
            $maxMb = (int) round($maxBytes / (1024 * 1024));
            throw ValidationException::withMessages([
                $fieldName => ["Dung lượng ảnh không hợp lệ (tối đa {$maxMb}MB)."],
            ]);
        }

        // 2. Xác thực Magic Bytes nhị phân thực sự (chống file giả mạo .jpg / polyglot / script)
        $detectedMime = $this->detectMimeByMagicBytes($realPath);
        if ($detectedMime === null) {
            throw ValidationException::withMessages([
                $fieldName => ['Tệp tải lên không khớp chữ ký ảnh hợp lệ (Magic Bytes). Chỉ chấp nhận JPEG, PNG, WebP hoặc GIF.'],
            ]);
        }

        // 3. Kiểm tra độ phân giải chống Decompression Bomb (<= 25MP) trước khi decode pixel
        $imageInfo = @getimagesize($realPath);
        if (! is_array($imageInfo) || empty($imageInfo[0]) || empty($imageInfo[1])) {
            throw ValidationException::withMessages([
                $fieldName => ['Không thể đọc cấu trúc ảnh hợp lệ.'],
            ]);
        }

        $rawWidth = (int) $imageInfo[0];
        $rawHeight = (int) $imageInfo[1];
        $maxPixels = (int) config('security_content.exif.max_input_pixels', 25_000_000);

        if ($rawWidth <= 0 || $rawHeight <= 0 || ($rawWidth * $rawHeight) > $maxPixels) {
            throw ValidationException::withMessages([
                $fieldName => ['Độ phân giải ảnh vượt quá giới hạn an toàn (tối đa 25MP).'],
            ]);
        }

        $maxDim = $this->resolveMaxDimension($preset);
        $quality = (int) config('security_content.exif.jpeg_quality', 88);
        $uuid = Str::uuid()->toString();

        // 4. Re-encode xóa sạch 100% EXIF/GPS/XMP/IPTC (ưu tiên Imagick nếu có, mặc định dùng GD sẵn trong Docker)
        if (extension_loaded('imagick') && class_exists(\Imagick::class)) {
            return $this->stripWithImagick($realPath, $detectedMime, $uuid, $maxDim, $quality, $fieldName);
        }

        if (extension_loaded('gd')) {
            return $this->stripWithGd($realPath, $detectedMime, $uuid, $maxDim, $quality, $fieldName);
        }

        throw ValidationException::withMessages([
            $fieldName => ['Máy chủ thiếu thư viện xử lý ảnh an toàn (GD/Imagick) để xóa siêu dữ liệu EXIF.'],
        ]);
    }

    /**
     * Đọc 12 byte đầu tiên của tệp để xác thực định dạng thực (Magic Bytes).
     */
    public function detectMimeByMagicBytes(string $path): ?string
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return null;
        }
        $header = fread($handle, 12);
        fclose($handle);

        if (! is_string($header) || strlen($header) < 6) {
            return null;
        }

        // JPEG: FF D8 FF
        if (str_starts_with($header, "\xFF\xD8\xFF")) {
            return 'image/jpeg';
        }

        // PNG: 89 50 4E 47 0D 0A 1A 0A
        if (strlen($header) >= 8 && str_starts_with($header, "\x89\x50\x4E\x47\x0D\x0A\x1A\x0A")) {
            return 'image/png';
        }

        // WebP: RIFF....WEBP
        if (strlen($header) >= 12 && substr($header, 0, 4) === 'RIFF' && substr($header, 8, 4) === 'WEBP') {
            return 'image/webp';
        }

        // GIF: GIF87a / GIF89a
        if (str_starts_with($header, 'GIF87a') || str_starts_with($header, 'GIF89a')) {
            return 'image/gif';
        }

        return null;
    }

    /**
     * @throws ValidationException
     */
    private function stripWithImagick(
        string $realPath,
        string $detectedMime,
        string $uuid,
        int $maxDim,
        int $quality,
        string $fieldName
    ): SanitizedUploadResult {
        $ext = $detectedMime === 'image/png' ? 'png' : 'jpg';
        $outputMime = $detectedMime === 'image/png' ? 'image/png' : 'image/jpeg';
        $tempPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'clean_' . $uuid . '.' . $ext;

        try {
            $imagick = new \Imagick();
            $imagick->readImage($realPath);
            // Nếu là ảnh nhiều khung (GIF), gộp khung đầu để đảm bảo ảnh tĩnh an toàn
            if ($imagick->getNumberImages() > 1) {
                $imagick = $imagick->coalesceImages();
                $imagick->setIteratorIndex(0);
            }
            $imagick->autoOrient();
            $imagick->stripImage(); // Xóa toàn bộ EXIF, GPS, XMP, IPTC, ICC, Comments

            $width = $imagick->getImageWidth();
            $height = $imagick->getImageHeight();
            if ($maxDim > 0 && max($width, $height) > $maxDim) {
                $imagick->thumbnailImage($maxDim, $maxDim, true);
                $width = $imagick->getImageWidth();
                $height = $imagick->getImageHeight();
            }

            if ($outputMime === 'image/png') {
                $imagick->setImageFormat('png');
            } else {
                $imagick->setImageFormat('jpeg');
                $imagick->setImageCompressionQuality($quality);
            }

            $imagick->writeImage($tempPath);
            $imagick->clear();
            $imagick->destroy();

            return new SanitizedUploadResult(
                tempPath: $tempPath,
                publicIdUuid: $uuid,
                mimeType: $outputMime,
                width: $width,
                height: $height,
                sizeBytes: (int) filesize($tempPath),
                engineUsed: 'imagick',
            );
        } catch (\Throwable $e) {
            if (is_file($tempPath)) {
                @unlink($tempPath);
            }
            throw ValidationException::withMessages([
                $fieldName => ['Không thể làm sạch siêu dữ liệu ảnh bằng Imagick.'],
            ]);
        }
    }

    /**
     * @throws ValidationException
     */
    private function stripWithGd(
        string $realPath,
        string $detectedMime,
        string $uuid,
        int $maxDim,
        int $quality,
        string $fieldName
    ): SanitizedUploadResult {
        $orientation = 1;
        if ($detectedMime === 'image/jpeg' && function_exists('exif_read_data')) {
            $exif = @exif_read_data($realPath);
            if (is_array($exif) && isset($exif['Orientation'])) {
                $orientation = (int) $exif['Orientation'];
            }
        }

        $source = match ($detectedMime) {
            'image/jpeg' => @imagecreatefromjpeg($realPath),
            'image/png' => @imagecreatefrompng($realPath),
            'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($realPath) : false,
            'image/gif' => @imagecreatefromgif($realPath),
            default => false,
        };

        if ($source === false) {
            throw ValidationException::withMessages([
                $fieldName => ['Không thể giải mã nội dung hình ảnh để xóa metadata.'],
            ]);
        }

        $oriented = $this->applyGdOrientation($source, $orientation);
        $finalImg = $this->scaleGdIfNeeded($oriented, $maxDim, $detectedMime === 'image/png');

        $isPng = $detectedMime === 'image/png';
        $ext = $isPng ? 'png' : 'jpg';
        $outputMime = $isPng ? 'image/png' : 'image/jpeg';
        $tempPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'clean_' . $uuid . '.' . $ext;

        $saved = false;
        try {
            if ($isPng) {
                imagesavealpha($finalImg, true);
                $saved = imagepng($finalImg, $tempPath, 6);
            } else {
                $saved = imagejpeg($finalImg, $tempPath, $quality);
            }

            $outW = imagesx($finalImg);
            $outH = imagesy($finalImg);
        } finally {
            imagedestroy($finalImg);
        }

        if (! $saved || ! is_file($tempPath)) {
            if (is_file($tempPath)) {
                @unlink($tempPath);
            }
            throw ValidationException::withMessages([
                $fieldName => ['Không thể xuất tệp ảnh sạch metadata.'],
            ]);
        }

        return new SanitizedUploadResult(
            tempPath: $tempPath,
            publicIdUuid: $uuid,
            mimeType: $outputMime,
            width: $outW,
            height: $outH,
            sizeBytes: (int) filesize($tempPath),
            engineUsed: 'gd',
        );
    }

    /**
     * Áp dụng xoay/lật đúng chiều theo thẻ EXIF Orientation trước khi GD mã hóa lại bỏ toàn bộ EXIF.
     *
     * @param \GdImage $image
     * @return \GdImage
     */
    private function applyGdOrientation($image, int $orientation)
    {
        switch ($orientation) {
            case 2:
                imageflip($image, IMG_FLIP_HORIZONTAL);
                return $image;
            case 3:
                $rotated = imagerotate($image, 180, 0);
                if ($rotated !== false) {
                    imagedestroy($image);
                    return $rotated;
                }
                return $image;
            case 4:
                imageflip($image, IMG_FLIP_VERTICAL);
                return $image;
            case 5:
                imageflip($image, IMG_FLIP_HORIZONTAL);
                $rotated = imagerotate($image, -90, 0);
                if ($rotated !== false) {
                    imagedestroy($image);
                    return $rotated;
                }
                return $image;
            case 6:
                $rotated = imagerotate($image, -90, 0);
                if ($rotated !== false) {
                    imagedestroy($image);
                    return $rotated;
                }
                return $image;
            case 7:
                imageflip($image, IMG_FLIP_HORIZONTAL);
                $rotated = imagerotate($image, 90, 0);
                if ($rotated !== false) {
                    imagedestroy($image);
                    return $rotated;
                }
                return $image;
            case 8:
                $rotated = imagerotate($image, 90, 0);
                if ($rotated !== false) {
                    imagedestroy($image);
                    return $rotated;
                }
                return $image;
            default:
                return $image;
        }
    }

    /**
     * @param \GdImage $image
     * @return \GdImage
     */
    private function scaleGdIfNeeded($image, int $maxDim, bool $preserveAlpha)
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $longest = max($width, $height);

        if ($maxDim <= 0 || $longest <= $maxDim) {
            return $image;
        }

        $ratio = $maxDim / $longest;
        $targetW = max(1, (int) round($width * $ratio));
        $targetH = max(1, (int) round($height * $ratio));

        $resized = imagecreatetruecolor($targetW, $targetH);
        if ($resized === false) {
            return $image;
        }

        if ($preserveAlpha) {
            imagealphablending($resized, false);
            imagesavealpha($resized, true);
            $transparent = imagecolorallocatealpha($resized, 0, 0, 0, 127);
            if ($transparent !== false) {
                imagefilledrectangle($resized, 0, 0, $targetW, $targetH, $transparent);
            }
        }

        imagecopyresampled($resized, $image, 0, 0, 0, 0, $targetW, $targetH, $width, $height);
        imagedestroy($image);

        return $resized;
    }

    private function resolveMaxDimension(string $preset): int
    {
        return match ($preset) {
            self::PRESET_AVATAR => (int) config('security_content.exif.max_dimension_avatar', 1024),
            self::PRESET_COVER => (int) config('security_content.exif.max_dimension_cover', 1920),
            default => (int) config('security_content.exif.max_dimension_post', 2048),
        };
    }
}
