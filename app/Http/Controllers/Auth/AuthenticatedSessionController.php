<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Services\Auth\AuthSessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuthenticatedSessionController extends Controller
{
    public function __construct(
        private readonly AuthSessionService $authSessionService
    ) {
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): JsonResponse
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

        $signedToken = $this->authSessionService->createSignedToken($user, 'api-token');

        return response()->json([
            'two_factor_required' => false,
            'user' => $this->authSessionService->formatAuthUser($user, $request),
            'token' => $signedToken['plain_text_token'],
            'signing_key' => $signedToken['signing_key'],
        ]);
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): JsonResponse
    {
        $request->user()?->currentAccessToken()?->delete();

        return response()->json([
            'message' => 'Logged out successfully',
        ]);
    }
}
