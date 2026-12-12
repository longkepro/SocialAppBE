<?php

namespace App\Services\Security;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class CaptchaVerifierService
{
    /**
     * Verify an invisible CAPTCHA token with Cloudflare Turnstile or Google reCAPTCHA.
     */
    public function verify(string $token, string $ip): bool
    {
        $token = trim($token);
        if ($token === '') {
            return false;
        }

        $provider = (string) config('services.captcha.provider', 'turnstile');

        if ($provider === 'recaptcha') {
            return $this->verifyRecaptcha($token, $ip);
        }

        return $this->verifyTurnstile($token, $ip);
    }

    private function verifyTurnstile(string $token, string $ip): bool
    {
        $secret = (string) config('services.turnstile.secret_key', '');
        if ($secret === '') {
            Log::warning('Turnstile secret_key is not configured.');

            return false;
        }

        try {
            $response = Http::asForm()
                ->timeout(5)
                ->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
                    'secret' => $secret,
                    'response' => $token,
                    'remoteip' => $ip,
                ]);

            return $response->successful() && (bool) ($response->json('success') ?? false);
        } catch (Throwable $e) {
            Log::error('Turnstile verification error: ' . $e->getMessage());

            return false;
        }
    }

    private function verifyRecaptcha(string $token, string $ip): bool
    {
        $secret = (string) config('services.recaptcha.secret_key', '');
        if ($secret === '') {
            Log::warning('reCAPTCHA secret_key is not configured.');

            return false;
        }

        try {
            $response = Http::asForm()
                ->timeout(5)
                ->post('https://www.google.com/recaptcha/api/siteverify', [
                    'secret' => $secret,
                    'response' => $token,
                    'remoteip' => $ip,
                ]);

            $data = $response->json();
            if (!$response->successful() || !($data['success'] ?? false)) {
                return false;
            }

            if (isset($data['score'])) {
                return ((float) $data['score']) >= (float) config('services.recaptcha.min_score', 0.5);
            }

            return true;
        } catch (Throwable $e) {
            Log::error('reCAPTCHA verification error: ' . $e->getMessage());

            return false;
        }
    }
}
