<?php

return [
    /*
    |--------------------------------------------------------------------------
    | [Kỹ thuật 1] Cấu hình Kiểm tra & Bảo vệ Deep Link trên bài viết
    |--------------------------------------------------------------------------
    */
    'deeplink' => [
        // Chỉ cho phép giao thức https:// cho liên kết trong bài viết
        'allowed_schemes' => ['https'],

        // Danh sách scheme bị chặn tường minh (ngoài việc từ chối mặc định theo allowlist)
        'blocked_schemes' => [
            'socialapp', 'intent', 'android-app', 'javascript', 'vbscript',
            'data', 'file', 'content', 'tel', 'sms', 'smsto', 'mailto',
            'market', 'geo', 'ftp', 'blob', 'about', 'chrome',
        ],

        // Tên miền dịch vụ rút gọn link cần kiểm soát / giải mã đích đến cuối
        'shortener_hosts' => [
            'bit.ly', 'tinyurl.com', 't.co', 'goo.gl', 'rb.gy', 'cutt.ly',
            'is.gd', 'shorturl.at', 'ow.ly', 's.id', 'rebrand.ly', 'tiny.cc',
        ],

        // Danh sách tên miền lừa đảo / độc hại bị chặn nội bộ
        'blocked_hosts' => array_filter(array_map(
            'trim',
            explode(',', (string) env('DEEPLINK_BLOCKED_HOSTS', 'phishing.test,malware.test,scam-example.com'))
        )),

        // Có giải mã chuyển hướng (tối đa 3 bước, có chặn SSRF IP nội bộ) cho link rút gọn hay chặn thẳng
        'resolve_shortener_redirects' => (bool) env('DEEPLINK_RESOLVE_REDIRECTS', false),
        'max_redirect_hops' => 3,
        'redirect_timeout_seconds' => 3,

        // Tùy chọn Google Safe Browsing API v4 (để trống nếu dùng blocklist nội bộ)
        'safe_browsing_api_key' => env('GOOGLE_SAFE_BROWSING_API_KEY', ''),
    ],

    /*
    |--------------------------------------------------------------------------
    | [Kỹ thuật 2] Cấu hình Kiểm duyệt Tự động Nội dung Trước Khi Đăng
    |--------------------------------------------------------------------------
    */
    'moderation' => [
        // Bật gọi AI Moderation (Server-to-Server, API key chỉ nằm trên server .env)
        'ai_enabled' => (bool) env('AI_MODERATION_ENABLED', false),

        // Provider: 'groq' (mặc định - gọi thẳng Groq Chat Completions) hoặc 'custom' (server riêng)
        'ai_provider' => env('AI_MODERATION_PROVIDER', 'groq'),

        // Cấu hình Groq API (OpenAI-compatible)
        'groq_endpoint' => env('GROQ_API_URL', 'https://api.groq.com/openai/v1/chat/completions'),
        'groq_api_key' => env('GROQ_API_KEY', env('AI_MODERATION_API_KEY', '')),
        'groq_model' => env('GROQ_MODERATION_MODEL', 'openai/gpt-oss-120b'),
        'groq_reasoning_effort' => env('GROQ_REASONING_EFFORT', 'low'),
        'groq_max_completion_tokens' => (int) env('GROQ_MAX_COMPLETION_TOKENS', 1024),

        // Cấu hình Custom endpoint (tùy chọn nếu dùng server Python riêng)
        'ai_endpoint' => env('AI_MODERATION_URL', 'https://kiendao744-backend-ooc.hf.space/api/v1/moderate'),
        'ai_api_key' => env('AI_MODERATION_API_KEY', ''),

        'ai_timeout_seconds' => (int) env('AI_MODERATION_TIMEOUT', 10),

        // Ngưỡng điểm rủi ro (Risk Thresholding)
        'reject_threshold' => (float) env('AI_MODERATION_REJECT_THRESHOLD', 0.85),
        'review_threshold' => (float) env('AI_MODERATION_REVIEW_THRESHOLD', 0.50),

        // Cơ chế Fail-safe khi dịch vụ AI bị timeout/lỗi 5xx: 'pending_review' hoặc 'reject'
        'ai_fail_safe_action' => env('AI_MODERATION_FAIL_SAFE', 'pending_review'),
    ],

    /*
    |--------------------------------------------------------------------------
    | [Kỹ thuật 3] Cấu hình Xóa Metadata Ảnh (EXIF Data Stripping)
    |--------------------------------------------------------------------------
    */
    'exif' => [
        'max_file_bytes' => (int) env('IMAGE_MAX_BYTES', 5 * 1024 * 1024), // 5 MB (avatar/post)
        'max_cover_bytes' => (int) env('COVER_MAX_BYTES', 10 * 1024 * 1024), // 10 MB (cover)
        'max_input_pixels' => (int) env('IMAGE_MAX_PIXELS', 25_000_000), // 25 MP chống Decompression Bomb
        'jpeg_quality' => 88,
        'max_dimension_post' => 2048,
        'max_dimension_avatar' => 1024,
        'max_dimension_cover' => 1920,
    ],
];
