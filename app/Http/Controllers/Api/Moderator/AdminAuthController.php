<?php

namespace App\Http\Controllers\Api\Moderator;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Services\Auth\AuthSessionService;
use App\Services\Security\TokenService;
use Illuminate\Validation\ValidationException;

class AdminAuthController extends Controller
{
    public function __construct(
        private readonly AuthSessionService $authSessionService
    ) {
    }

    /**
     * Đăng nhập dành riêng cho Admin/Mod
     */
    public function store(LoginRequest $request, TokenService $tokenService): \Illuminate\Http\JsonResponse
    {
        $user = $request->authenticateUser();

        // Nếu không phải Mod/Admin/Superadmin -> từ chối
        if (! in_array($user->role, ['admin', 'superadmin', 'moderator'])) {
            throw ValidationException::withMessages([
                'email' => 'Tài khoản này không có quyền truy cập quản trị.',
            ]);
        }

        $this->authSessionService->ensureNotBanned($user);
        $this->authSessionService->rehashPasswordIfNeeded($user, (string) $request->input('password'));

        if ($user->hasEnabledTwoFactorAuthentication()) {
            $challenge = $this->authSessionService->createTwoFactorChallenge(
                $user,
                'admin',
                $request->ip()
            );

            return response()->json([
                'two_factor_required' => true,
                'challenge_token' => $challenge['challenge_token'],
                'expires_in' => $challenge['expires_in'],
                'message' => 'Vui lòng nhập mã xác thực 2 yếu tố.',
            ]);
        }

        $pair = $tokenService->issueTokenPair(
            $user,
            $request->header('X-Device-Id'),
            $request->header('X-Device-Name'),
            $request->ip(),
            'admin-token'
        );
        unset($pair['refresh_model']);

        return response()->json(array_merge([
            'two_factor_required' => false,
            'user' => $this->authSessionService->formatAuthUser($user, $request, true),
        ], $pair));
    }
}
