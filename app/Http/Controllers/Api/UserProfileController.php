<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Services\Auth\AuthSessionService;
use App\Services\Security\Exif\ImageMetadataStripper;
use CloudinaryLabs\CloudinaryLaravel\Facades\Cloudinary;
use CloudinaryLabs\CloudinaryLaravel\MediaAlly;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\File; // Sử dụng File rule
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class UserProfileController extends Controller
{
    use MediaAlly;
    /**
         * (MỚI) Cập nhật (Update) các chi tiết (details) (như 'name' (tên)) của user (người dùng)
         */
    public function updateProfile(Request $request)
        {
            /** @var \App\Models\User $user */
            $user = Auth::user();

            // Validate (Xác thực) (chỉ cho phép (allow) đổi (change) 'name' (tên))
            $validated = $request->validate([
                'name' => [
                    'required',
                    'string',
                    'max:50',
                    // (Tùy chọn) Đảm bảo tên mới không trùng
                    // Rule (Quy tắc)::unique('users')->ignore($user->id),
                ],
                // (Sau này bạn có thể thêm (add) 'bio' (tiểu sử), 'location' (vị trí)... vào đây)
            ]);

            // Cập nhật (Update) user (người dùng)
            $user->update([
                'name' => $validated['name'],
            ]);

            // Trả về (Return) UserResource (Định dạng Người dùng) đã được cập nhật (update)
            return new UserResource($user);
    }

    /**
     * (MỚI) Cập nhật (Update) mật khẩu (password) của user (người dùng)
     */
    public function updatePassword(Request $request)
    {
        /** @var \App\Models\User $user */
        $user = $request->user();

        // 1. Validate (Xác thực) (bao gồm (including) cả mật khẩu (password) mới)
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => [
                'required',
                'string',
                Password::defaults(), // Áp dụng (Apply) quy tắc (rule) phức tạp (mặc định (default) của Laravel)
                'confirmed', // Phải khớp (match) với 'password_confirmation'
                'different:current_password' // Mật khẩu (Password) mới phải khác (different) mật khẩu (password) cũ
            ],
        ]);

        // 2. (QUAN TRỌNG) Kiểm tra (Check) xem 'current_password' (mật khẩu hiện tại) có đúng không
        if ($user->password === null || ! Hash::check($validated['current_password'], $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => 'Mật khẩu hiện tại không chính xác.'
            ]);
        }

        // 3. Cập nhật (Update) mật khẩu (password) mới
        $user->update([
            'password' => Hash::make($validated['password'])
        ]);

        // Thu hồi toàn bộ token cũ trên các thiết bị khác (giữ lại phiên hiện tại) và xóa challenge 2FA chưa dùng.
        $currentTokenId = optional($request->user()->currentAccessToken())->id;
        app(AuthSessionService::class)->revokeAllSessions($user, $currentTokenId);

        return response()->json([
            'message' => 'Mật khẩu đã được cập nhật (updated) thành công.'
        ]);
    }
    /**
     * Cập nhật ảnh đại diện (avatar) của người dùng
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function updateAvatar(Request $request, ImageMetadataStripper $stripper)
    {
        $validated = $request->validate([
            'avatar' => [
                'required',
                File::image()
                    ->max(5 * 1024), // 5MB
            ],
        ]);

        /** @var \App\Models\User $user */
        $user = $request->user();

        // [Kỹ thuật 3] Kiểm tra Magic Bytes & xóa sạch EXIF/GPS trước khi đẩy avatar lên Cloudinary
        $sanitized = $stripper->stripUploadedFile(
            $validated['avatar'],
            ImageMetadataStripper::PRESET_AVATAR,
            'avatar'
        );

        try {
            $uploadedFile = Cloudinary::upload($sanitized->tempPath, [
                'folder' => 'user_avatars',
                'public_id' => $sanitized->publicIdUuid,
                'resource_type' => 'image',
                'transformation' => [
                    'quality' => 'auto:eco',
                    'fetch_format' => 'auto',
                ],
            ]);

            $url = $uploadedFile->getSecurePath();
            $user->update(['avatar' => $url]);

            return new UserResource($user->fresh());
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Upload thất bại: ' . $e->getMessage(),
            ], 500);
        } finally {
            $sanitized->cleanup();
        }
    }

    /**
     * Cập nhật (Update) ảnh bìa (cover photo) của user (người dùng)
     * Tích hợp [Kỹ thuật 3] EXIF Data Stripping trước khi upload lên Cloudinary.
     */
    public function updateCoverPhoto(Request $request, ImageMetadataStripper $stripper)
    {
        $validated = $request->validate([
            'cover' => 'required|image|mimes:jpeg,png,jpg,gif,webp|max:10240', // 10MB
        ]);

        /** @var \App\Models\User $user */
        $user = $request->user();

        // [Kỹ thuật 3] Kiểm tra Magic Bytes & xóa sạch EXIF/GPS trước khi đẩy ảnh bìa lên Cloudinary
        $sanitized = $stripper->stripUploadedFile(
            $validated['cover'],
            ImageMetadataStripper::PRESET_COVER,
            'cover'
        );

        try {
            $uploadedFile = Cloudinary::upload($sanitized->tempPath, [
                'folder' => 'user_covers',
                'public_id' => $sanitized->publicIdUuid,
                'resource_type' => 'image',
                'transformation' => [
                    'quality' => 'auto:low',
                    'fetch_format' => 'auto',
                ],
            ]);

            $coverPhotoUrl = $uploadedFile->getSecurePath();

            $user->update([
                'cover_photo_url' => $coverPhotoUrl,
            ]);

            return new UserResource($user->fresh());
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Upload thất bại: ' . $e->getMessage(),
            ], 500);
        } finally {
            $sanitized->cleanup();
        }
    }

    public function destroy(Request $request){
        $request->validate([
            'password'=> ['required', 'current_password'],
        ]);

        $user= $request->user();

        $user->tokens()->delete();

        $user-> delete();

        return response()->json([
            'message'=>'Tài khoản của bạn đã được xóa',
        ]);
    }
}
