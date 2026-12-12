<?php

namespace App\Http\Middleware;

use App\Services\Security\AnomalyDetectorService;
use App\Services\Security\CaptchaVerifierService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyAdaptiveCaptcha
{
    private AnomalyDetectorService $anomalyDetector;
    private CaptchaVerifierService $captchaVerifier;

    public function __construct(
        AnomalyDetectorService $anomalyDetector,
        CaptchaVerifierService $captchaVerifier
    ) {
        $this->anomalyDetector = $anomalyDetector;
        $this->captchaVerifier = $captchaVerifier;
    }

    /**
     * Require invisible CAPTCHA verification only when abnormal request frequency is flagged.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $userId = $request->user()?->id;
        $ip = $request->ip() ?: '0.0.0.0';
        $deviceId = $request->header('X-Device-Id');

        if (!$this->anomalyDetector->isCaptchaRequired($userId, $ip, $deviceId)) {
            return $next($request);
        }

        $captchaToken = (string) ($request->header('X-Captcha-Token') ?? $request->input('captcha_token', ''));

        if (trim($captchaToken) === '') {
            $provider = (string) config('services.captcha.provider', 'turnstile');
            $siteKey = $provider === 'recaptcha'
                ? config('services.recaptcha.site_key')
                : config('services.turnstile.site_key');

            return response()->json([
                'code' => 'CAPTCHA_REQUIRED',
                'message' => 'Phát hiện tần suất gửi yêu cầu bất thường. Vui lòng hoàn thành xác minh CAPTCHA.',
                'provider' => $provider,
                'site_key' => $siteKey,
            ], 428);
        }

        if (!$this->captchaVerifier->verify($captchaToken, $ip)) {
            $this->anomalyDetector->recordFailedCaptcha($userId, $ip, $deviceId);

            return response()->json([
                'code' => 'CAPTCHA_FAILED',
                'message' => 'Xác minh CAPTCHA không hợp lệ hoặc đã hết hạn.',
            ], 403);
        }

        $this->anomalyDetector->clearCaptchaRequirement($userId, $ip, $deviceId);

        return $next($request);
    }
}
