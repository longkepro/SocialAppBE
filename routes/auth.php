<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\EmailVerificationNotificationController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\Auth\TwoFactorController;
use App\Http\Controllers\Auth\VerifyEmailController;
use App\Http\Controllers\Auth\ThirdAuthenticationController;
use Illuminate\Support\Facades\Route;

Route::post('/register', [RegisteredUserController::class, 'store'])
                ->middleware(['hmac.verify', 'guest', 'adaptive.captcha', 'tb.throttle:auth,5,5'])
                ->name('register');

Route::post('/login', [AuthenticatedSessionController::class, 'store'])
                ->middleware(['hmac.verify', 'guest', 'adaptive.captcha', 'tb.throttle:auth,5,5'])
                ->name('login');

Route::post('/login/2fa-verify', [TwoFactorController::class, 'verifyLogin'])
                ->middleware(['hmac.verify', 'guest', 'throttle:10,1,login-2fa-verify'])
                ->name('login.2fa.verify');

Route::post('/auth/refresh', [AuthenticatedSessionController::class, 'refresh'])
                ->middleware(['hmac.verify', 'throttle:10,1'])
                ->name('auth.refresh');

Route::post('/forgot-password', [PasswordResetLinkController::class, 'store'])
                ->middleware(['hmac.verify', 'guest', 'throttle:3,1,forgot-password'])
                ->name('password.email');

Route::post('/reset-password', [NewPasswordController::class, 'store'])
                ->middleware(['hmac.verify', 'guest', 'throttle:5,1,reset-password'])
                ->name('password.store');

Route::get('/verify-email/{id}/{hash}', VerifyEmailController::class)
                ->middleware([ 'signed', 'throttle:6,1'])
                ->name('verification.verify');

Route::post('/email/verification-notification', [EmailVerificationNotificationController::class, 'store'])
                ->middleware(['hmac.verify', 'auth:sanctum', 'throttle:6,1'])
                ->name('verification.send');

Route::post('/email/otp/send', [EmailVerificationNotificationController::class, 'sendOtp'])
                ->middleware(['hmac.verify', 'auth:sanctum', 'throttle:6,1'])
                ->name('verification.otp.send');

Route::post('/email/otp/verify', [EmailVerificationNotificationController::class, 'verifyOtp'])
                ->middleware(['hmac.verify', 'auth:sanctum', 'throttle:10,1'])
                ->name('verification.otp.verify');

Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])
                ->middleware(['hmac.verify', 'auth:sanctum'])
                ->name('logout');

Route::get('/login/google/redirect', [ThirdAuthenticationController::class, 'redirectToGoogle'])
                ->name('GoogleRedirect');

Route::get('/login/google/callback', [ThirdAuthenticationController::class, 'handleGoogleCallback'])
                ->name('GoogleCallback');

Route::get('/login/github/redirect', [ThirdAuthenticationController::class, 'redirectToGithub'])
                ->name('GithubRedirect');

Route::get('/login/github/callback', [ThirdAuthenticationController::class, 'handleGithubCallback'])
                ->name('GithubCallback');
