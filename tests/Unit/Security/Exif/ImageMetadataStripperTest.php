<?php

namespace Tests\Unit\Security\Exif;

use App\Services\Security\Exif\ImageMetadataStripper;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ImageMetadataStripperTest extends TestCase
{
    private ImageMetadataStripper $stripper;

    protected function setUp(): void
    {
        parent::setUp();
        $this->stripper = new ImageMetadataStripper();
    }

    public function test_rejects_php_script_disguised_as_jpg_by_magic_bytes(): void
    {
        $fakeJpg = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fake_' . uniqid() . '.jpg';
        file_put_contents($fakeJpg, '<?php echo "hacked"; ?>');

        try {
            $this->assertNull($this->stripper->detectMimeByMagicBytes($fakeJpg));

            $this->expectException(ValidationException::class);
            $this->stripper->stripFilePath($fakeJpg, ImageMetadataStripper::PRESET_POST, 'file');
        } finally {
            @unlink($fakeJpg);
        }
    }

    public function test_strips_embedded_exif_comment_metadata_from_jpeg(): void
    {
        if (! extension_loaded('gd')) {
            $this->markTestSkipped('Cần extension GD để tạo ảnh JPEG mẫu kiểm thử re-encode.');
        }

        // Tạo ảnh JPEG thật 20x20 và chèn một COM marker giả lập chuỗi GPS/EXIF nhạy cảm
        $rawPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'exif_src_' . uniqid() . '.jpg';
        $img = imagecreatetruecolor(20, 20);
        imagejpeg($img, $rawPath, 90);
        imagedestroy($img);

        $originalBytes = file_get_contents($rawPath);
        $secretExifMarker = "GPS_LAT=10.7769;GPS_LON=106.7009;MODEL=Pixel9Pro";
        $comPayload = pack('nn', 0xFFFE, strlen($secretExifMarker) + 2) . $secretExifMarker;
        // Chèn COM segment ngay sau SOI (FF D8)
        $injectedBytes = substr($originalBytes, 0, 2) . $comPayload . substr($originalBytes, 2);
        file_put_contents($rawPath, $injectedBytes);

        $this->assertStringContainsString($secretExifMarker, (string) file_get_contents($rawPath));

        $sanitized = null;
        try {
            $sanitized = $this->stripper->stripFilePath($rawPath, ImageMetadataStripper::PRESET_POST, 'file');

            $this->assertFileExists($sanitized->tempPath);
            $this->assertSame('image/jpeg', $this->stripper->detectMimeByMagicBytes($sanitized->tempPath));

            // Xác minh dữ liệu metadata nhạy cảm đã bị xóa sạch 100% sau re-encode
            $cleanBytes = (string) file_get_contents($sanitized->tempPath);
            $this->assertStringNotContainsString($secretExifMarker, $cleanBytes);
            $this->assertSame(20, $sanitized->width);
            $this->assertSame(20, $sanitized->height);
        } finally {
            @unlink($rawPath);
            if ($sanitized !== null) {
                $sanitized->cleanup();
                $this->assertFileDoesNotExist($sanitized->tempPath);
            }
        }
    }
}
