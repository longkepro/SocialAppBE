<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Xác minh bảo mật</title>
    <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
    <style>
        body { font-family: system-ui, -apple-system, sans-serif; display: flex; align-items: center; justify-content: center; min-height: 180px; margin: 0; background: #fff; }
    </style>
</head>
<body>
    <div class="cf-turnstile"
         data-sitekey="{{ $siteKey }}"
         data-appearance="interaction-only"
         data-callback="onTurnstileSuccess"
         data-error-callback="onTurnstileError"></div>
    <script>
        function onTurnstileSuccess(token) {
            if (window.AndroidCaptchaBridge && typeof window.AndroidCaptchaBridge.onTokenReceived === 'function') {
                window.AndroidCaptchaBridge.onTokenReceived(token);
            }
        }
        function onTurnstileError(code) {
            if (window.AndroidCaptchaBridge && typeof window.AndroidCaptchaBridge.onError === 'function') {
                window.AndroidCaptchaBridge.onError(String(code || 'turnstile_error'));
            }
        }
    </script>
</body>
</html>
