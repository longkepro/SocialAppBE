<?php

namespace App\Services\Security;

use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class EmailOtpService
{
    private const CACHE_PREFIX = 'email_otp:';
    private const ATTEMPTS_PREFIX = 'email_otp_attempts:';
    private const TTL_SECONDS = 240;
    private const MAX_ATTEMPTS = 5;

    /**
     * Generate a 6-digit OTP, cache its hash for 4 minutes on Redis, and send it to the user's email.
     */
    public function sendOtp(User $user): void
    {
        $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        Cache::put(
            self::CACHE_PREFIX . $user->id,
            Hash::make($otp),
            now()->addSeconds(self::TTL_SECONDS)
        );
        Cache::forget(self::ATTEMPTS_PREFIX . $user->id);

        try {
            Mail::raw(
                "Mã xác thực OTP của bạn là: {$otp}. Mã có hiệu lực trong 4 phút.",
                function ($message) use ($user) {
                    $message->to($user->email)
                        ->subject('Mã xác thực email (OTP)');
                }
            );
        } catch (\Throwable $e) {
            Log::warning('Failed to send email OTP', [
                'user_id' => $user->id,
                'email' => $user->email,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Verify the 6-digit OTP and mark the user's email as verified.
     */
    public function verifyOtp(User $user, string $otp): bool
    {
        $cacheKey = self::CACHE_PREFIX . $user->id;
        $attemptsKey = self::ATTEMPTS_PREFIX . $user->id;
        $hashedOtp = Cache::get($cacheKey);

        if (! is_string($hashedOtp)) {
            return false;
        }

        if (! Hash::check($otp, $hashedOtp)) {
            $attempts = ((int) Cache::get($attemptsKey, 0)) + 1;
            if ($attempts >= self::MAX_ATTEMPTS) {
                Cache::forget($cacheKey);
                Cache::forget($attemptsKey);
            } else {
                Cache::put($attemptsKey, $attempts, now()->addSeconds(self::TTL_SECONDS));
            }

            return false;
        }

        if ($user->markEmailAsVerified()) {
            event(new Verified($user));
        }

        Cache::forget($cacheKey);
        Cache::forget($attemptsKey);

        return true;
    }
}
