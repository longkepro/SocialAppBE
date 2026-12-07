<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

class PasswordResetLinkController extends Controller
{
    /**
     * Handle an incoming password reset link request without revealing account state.
     */
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'email' => ['required', 'email'],
        ]);

        $normalizedEmail = Str::lower(trim((string) $request->input('email')));
        $user = User::whereRaw('LOWER(email) = ?', [$normalizedEmail])->first();

        // Chỉ gửi email khi user tồn tại và không bị khóa; luôn trả phản hồi trung tính chống enumeration.
        if ($user && ! $user->is_banned) {
            Password::sendResetLink(['email' => $user->email]);
        }

        return response()->json([
            'message' => 'Nếu địa chỉ email tồn tại và hợp lệ trong hệ thống, chúng tôi đã gửi hướng dẫn đặt lại mật khẩu.',
        ]);
    }
}
