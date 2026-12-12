<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Security\Exif\ImageMetadataStripper;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use CloudinaryLabs\CloudinaryLaravel\Facades\Cloudinary; // <-- Giữ nguyên Facade (Giao diện) gốc của bạn

class ImageUploadController extends Controller
{
    /**
     * Xử lý việc upload (tải lên) ảnh từ trình soạn thảo (ví dụ: TinyMCE / Android Compose).
     * Tích hợp [Kỹ thuật 3] EXIF Data Stripping & Magic Bytes Validation phía Server trước khi đẩy lên Cloudinary.
     */
    public function upload(Request $request, ImageMetadataStripper $stripper)
    {
        // 1. Validate cơ bản từ Laravel
        $request->validate([
            'file' => 'required|image|mimes:jpeg,png,jpg,gif,webp|max:5120', // 5MB max
        ]);

        // 2. [Kỹ thuật 3] Kiểm tra Magic Bytes, chống Decompression Bomb & xóa sạch 100% EXIF/GPS
        $sanitized = $stripper->stripUploadedFile(
            $request->file('file'),
            ImageMetadataStripper::PRESET_POST,
            'file'
        );

        try {
            // 3. Upload tệp ảnh ĐÃ XÓA EXIF lên Cloudinary với tên định danh UUID ngẫu nhiên
            $uploadedFile = Cloudinary::upload($sanitized->tempPath, [
                'folder' => 'laravel_posts',
                'public_id' => $sanitized->publicIdUuid,
                'resource_type' => 'image',
                'transformation' => [
                    [
                        'quality' => 'auto:low',
                        'fetch_format' => 'auto',
                    ],
                ],
            ]);

            $optimizedUrl = $uploadedFile->getSecurePath();

            return response()->json(['location' => $optimizedUrl], 200);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            return response()->json(['message' => 'Upload thất bại: ' . $e->getMessage()], 500);
        } finally {
            // Dọn sạch file tạm trên server ngay sau khi upload xong hoặc gặp lỗi
            $sanitized->cleanup();
        }
    }
}
