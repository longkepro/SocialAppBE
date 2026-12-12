<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Services\Auth\AuthSessionService;
use App\Services\Security\TokenService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

class AuthenticatedSessionController extends Controller
{
    public function __construct(
        private readonly AuthSessionService $authSessionService
    ) {
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request, TokenService $tokenService): JsonResponse
    {
        $user = $request->authenticateUser();

        $this->authSessionService->ensureNotBanned($user);
        $this->authSessionService->rehashPasswordIfNeeded($user, (string) $request->input('password'));

        if ($user->hasEnabledTwoFactorAuthentication()) {
            $challenge = $this->authSessionService->createTwoFactorChallenge(
                $user,
                'password',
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
            $request->ip()
        );
        unset($pair['refresh_model']);

        return response()->json(array_merge([
            'two_factor_required' => false,
            'user' => $this->authSessionService->formatAuthUser($user, $request),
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
        $user = $request->user();
        $currentAccessTokenId = $user?->currentAccessToken()?->id;
        $user?->currentAccessToken()?->delete();

        if ($user !== null) {
            $tokenService->revokeOnLogout(
                $user,
                $request->input('refresh_token'),
                $request->header('X-Device-Id'),
                $currentAccessTokenId
            );
        }

        return response()->json([
            'message' => 'Logged out successfully',
        ]);
    }
}
