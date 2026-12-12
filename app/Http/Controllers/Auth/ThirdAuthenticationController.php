<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\Security\TokenService;
use Illuminate\Http\Request;
use Laravel\Socialite\Facades\Socialite;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class ThirdAuthenticationController extends Controller
{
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
        ->user();//bỏ qua được, Intelephense đoán kiểu trả về là Laravel\Socialite\Contracts\Provider, tức là interface: nên sẽ báo lỗi stateless(), nhưng PHP không cần biết kiểu trả về tại thời điểm biên dịch như Java/C#. Miễn là object thực sự có method stateless() thì PHP vẫn chạy tốt.
        //dd($googleUser);
        $user = User::where('email', $googleUser->getEmail())->first();

        if (!$user) {
            $user = User::create([
                'email' => $googleUser->getEmail(),
                'name' => $googleUser->getName(),
                'google_id' => $googleUser->getId(),
                'avatar' => $googleUser->getAvatar(),
            ]);
        }

        $pair = $tokenService->issueTokenPair(
            $user,
            $request->header('X-Device-Id'),
            $request->header('X-Device-Name'),
            $request->ip(),
            'oauth-auth'
        );

        return view('callback', [
            'token' => $pair['access_token'],
            'access_token' => $pair['access_token'],
            'refresh_token' => $pair['refresh_token'],
            'expires_in' => $pair['expires_in'],
            'user' => $user,
            'status' => 'success'
        ]);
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

        if (!$user) {
            $user = User::create([
                'email' => $gitHubUser->getEmail(),
                'name' => $gitHubUser->getEmail(),
                'github_id' => $gitHubUser->getId(),
                'avatar' => $gitHubUser->getAvatar(),
            ]);
        }

        $pair = $tokenService->issueTokenPair(
            $user,
            $request->header('X-Device-Id'),
            $request->header('X-Device-Name'),
            $request->ip(),
            'oauth-auth'
        );

        return view('callback', [
            'token' => $pair['access_token'],
            'access_token' => $pair['access_token'],
            'refresh_token' => $pair['refresh_token'],
            'expires_in' => $pair['expires_in'],
            'user' => $user,
            'status' => 'success'
        ]);
    }
}
