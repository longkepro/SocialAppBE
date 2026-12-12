<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\AuthSessionService;
use App\Services\Security\TokenService;
use Illuminate\Http\Request;
use Laravel\Socialite\Facades\Socialite;

class ThirdAuthenticationController extends Controller
{
    public function __construct(
        private readonly AuthSessionService $authSessionService
    ) {
    }

    public function redirectToGoogle()
    {
        return Socialite::driver('google')
            ->stateless()
            ->with(['prompt' => 'select_account'])
            ->redirectUrl(route('GoogleCallback'))
            ->redirect();
    }

    public function handleGoogleCallback(Request $request, TokenService $tokenService)
    {
        $googleUser = Socialite::driver('google')
            ->stateless()
            ->user();

        $user = User::where('email', $googleUser->getEmail())->first();

        if (! $user) {
            $user = User::create([
                'email' => $googleUser->getEmail(),
                'name' => $googleUser->getName(),
                'google_id' => $googleUser->getId(),
                'avatar' => $googleUser->getAvatar(),
            ]);
        }

        return $this->completeOAuthLogin($user, 'google', $request, $tokenService);
    }

    public function redirectToGithub()
    {
        return Socialite::driver('github')
            ->stateless()
            ->with(['prompt' => 'select_account'])
            ->redirectUrl(route('GithubCallback'))
            ->redirect();
    }

    public function handleGithubCallback(Request $request, TokenService $tokenService)
    {
        $gitHubUser = Socialite::driver('github')
            ->stateless()
            ->user();

        $user = User::where('email', $gitHubUser->getEmail())->first();

        if (! $user) {
            $user = User::create([
                'email' => $gitHubUser->getEmail(),
                'name' => $gitHubUser->getName() ?: $gitHubUser->getEmail(),
                'github_id' => $gitHubUser->getId(),
                'avatar' => $gitHubUser->getAvatar(),
            ]);
        }

        return $this->completeOAuthLogin($user, 'github', $request, $tokenService);
    }

    /**
     * Áp dụng đồng nhất kiểm tra khóa tài khoản và 2FA cho các callback OAuth.
     */
    private function completeOAuthLogin(User $user, string $provider, Request $request, TokenService $tokenService)
    {
        if ($user->is_banned) {
            $this->authSessionService->revokeAllSessions($user);

            return response()->view('callback', [
                'status' => 'error',
                'token' => '',
                'access_token' => '',
                'refresh_token' => '',
                'signing_key' => '',
                'user' => null,
                'challenge_token' => '',
                'expires_in' => 0,
                'message' => $this->authSessionService->formatBannedMessage($user),
            ], 403);
        }

        if ($user->hasEnabledTwoFactorAuthentication()) {
            $challenge = $this->authSessionService->createTwoFactorChallenge(
                $user,
                $provider,
                $request->ip()
            );

            return response()->view('callback', [
                'status' => 'two_factor_required',
                'token' => '',
                'access_token' => '',
                'refresh_token' => '',
                'signing_key' => '',
                'user' => null,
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
            $provider . '-auth'
        );

        return view('callback', [
            'status' => 'success',
            'token' => $pair['access_token'],
            'access_token' => $pair['access_token'],
            'refresh_token' => $pair['refresh_token'],
            'signing_key' => $pair['signing_key'],
            'user' => $this->authSessionService->formatAuthUser($user, $request),
            'challenge_token' => '',
            'expires_in' => $pair['expires_in'],
            'message' => '',
        ]);
    }
}
