<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Services\Security\TokenService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class AuthenticatedSessionController extends Controller
{
    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request, TokenService $tokenService): JsonResponse
    {
        $request->authenticate();

        // $request->session()->regenerate();

        $user = $request->user();

        // 2. Kiểm tra xem user có bị ban không (Accessor trong Model User sẽ tự chạy)
        if ($user->is_banned) {

            // --- ĐÂY LÀ PHẦN SỬA LỖI ---
            $bannedUntilFormatted = 'không xác định'; // Giá trị dự phòng
            try {
                // Tự "parse" (phân tích) string (chuỗi) sang Carbon
                // vì $casts (ép kiểu) chưa chạy ở bước này.
                $bannedUntilDate = Carbon::parse($user->banned_until);
                $bannedUntilFormatted = $bannedUntilDate->format('d-m-Y H:i:s');
            } catch (\Exception $e) {
                // (Bỏ qua nếu parse (phân tích) lỗi, $bannedUntilFormatted
                // sẽ giữ giá trị "không xác định")
            }
            // --- KẾT THÚC SỬA LỖI ---

            $message = __('auth.banned', ['time' => $bannedUntilFormatted]);

            // Hủy tất cả token (tokens)
            $user->tokens()->delete();
            $user->refreshTokens()->whereNull('revoked_at')->update(['revoked_at' => now()]);

            // Ném lỗi Validation (Xác thực) 422
            throw ValidationException::withMessages([
                'email' => $message,
            ]);
        }

        // 4. (OK) Tạo cặp token và trả về
        $pair = $tokenService->issueTokenPair(
            $user,
            $request->header('X-Device-Id'),
            $request->header('X-Device-Name'),
            $request->ip()
        );
        unset($pair['refresh_model']);

        return response()->json(array_merge([
            'user' => new \App\Http\Resources\UserResource($user), // Trả về UserResource
        ], $pair));
    }

    /**
     * Refresh an access token using a valid refresh token.
     */
    public function refresh(Request $request, TokenService $tokenService): JsonResponse
    {
        $request->validate([
            'refresh_token' => ['required', 'string', 'max:128'],
        ]);

        try {
            $pair = $tokenService->rotateRefreshToken(
                $request->input('refresh_token'),
                $request->header('X-Device-Id'),
                $request->header('X-Device-Name'),
                $request->ip()
            );
            unset($pair['refresh_model']);

            return response()->json($pair);
        } catch (HttpException $e) {
            return response()->json([
                'code' => $e->getMessage(),
                'message' => match ($e->getMessage()) {
                    'TOKEN_REUSE_DETECTED' => 'Phát hiện phiên đăng nhập bất thường. Vui lòng đăng nhập lại.',
                    'USER_BANNED' => 'Tài khoản đã bị khóa.',
                    default => 'Refresh token không hợp lệ hoặc đã hết hạn.',
                },
            ], $e->getStatusCode());
        }
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request, TokenService $tokenService): JsonResponse
    {
        $currentAccessTokenId = $request->user()->currentAccessToken()?->id;
        $request->user()->currentAccessToken()?->delete();

        $tokenService->revokeOnLogout(
            $request->user(),
            $request->input('refresh_token'),
            $request->header('X-Device-Id'),
            $currentAccessTokenId
        );

        return response()->json([
            'message' => 'Logged out successfully',
        ]);
    }
}
