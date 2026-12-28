<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Providers\RouteServiceProvider;
use App\Services\Security\EmailOtpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class EmailVerificationNotificationController extends Controller
{
    /**
     * Send a new email verification notification (6-digit OTP).
     */
    public function store(Request $request): JsonResponse|RedirectResponse
    {
        if ($request->user()->hasVerifiedEmail()) {
            if ($request->expectsJson()) {
                return response()->json([
                    'status' => 'already-verified',
                    'message' => 'Email đã được xác minh trước đó.',
                ]);
            }

            return redirect()->intended(RouteServiceProvider::HOME);
        }

        $request->user()->sendEmailVerificationNotification();

        return response()->json([
            'status' => 'otp-sent',
            'message' => 'Đã gửi mã xác thực OTP đến email của bạn.',
        ]);
    }

    /**
     * Send a 6-digit email verification OTP.
     */
    public function sendOtp(Request $request, EmailOtpService $otpService): JsonResponse
    {
        if ($request->user()->hasVerifiedEmail()) {
            return response()->json([
                'status' => 'already-verified',
                'message' => 'Email đã được xác minh trước đó.',
            ]);
        }

        $otpService->sendOtp($request->user());

        return response()->json([
            'status' => 'otp-sent',
            'message' => 'Đã gửi mã xác thực OTP đến email của bạn.',
        ]);
    }

    /**
     * Verify the 6-digit email verification OTP.
     */
    public function verifyOtp(Request $request, EmailOtpService $otpService): JsonResponse
    {
        $validated = $request->validate([
            'otp' => ['required', 'string', 'size:6'],
        ]);

        $user = $request->user();

        if ($user->hasVerifiedEmail()) {
            return response()->json([
                'message' => 'Email đã được xác minh thành công.',
                'user' => $user,
            ]);
        }

        if (! $otpService->verifyOtp($user, $validated['otp'])) {
            return response()->json([
                'code' => 'INVALID_OTP',
                'message' => 'Mã OTP không hợp lệ hoặc đã hết hạn.',
            ], 422);
        }

        return response()->json([
            'message' => 'Email đã được xác minh thành công.',
            'user' => $user->fresh(),
        ]);
    }
}
