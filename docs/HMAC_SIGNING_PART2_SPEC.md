# Đặc tả Chuẩn Bảo mật Hệ thống — Phần 2: Ký số Request (HMAC-SHA256 Request Signing)

- **Phạm vi hệ thống**:
  - **Backend (BE)**: `Socail_App` (Laravel `9.19`, Laravel Sanctum `^3.0`, PHP `8.2`, Docker `nginx` + `php-fpm` trên Render tại `https://socialappbe-8tjc.onrender.com`).
  - **Android Client**: `appAndroidDetectOoc` (Java 11, OkHttp `4.12.0`, Retrofit `2.11.0`, `com.pusher:pusher-java-client:2.4.4`, `package com.socialapp`).
- **Chế độ mặc định đã chốt**: **`HMAC_ENFORCEMENT=enforce`** *(từ chối mọi request thiếu chữ ký, sai chữ ký, quá hạn hoặc phát lại trên các nhóm API được bảo vệ; có công tắc `.env` chuyển về `optional` hoặc `off` khi cần tương thích ngược / rollback khẩn)*.
- **Tiêu chuẩn tham chiếu**: RFC 2104 (HMAC), FIPS 180-4 (SHA-256), RFC 3986 (URI Percent-Encoding), OWASP API Security Top 10 (API2 / API8), OWASP MASVS-NETWORK & MASVS-CRYPTO.
- **Trạng thái tài liệu**: **Chuẩn hệ thống chính thức (As-Built — Đã triển khai & Nghiệm thu trên Backend và Android)**.

---

## Mục lục

1. [Tổng quan, Phạm vi Bảo vệ & Mục tiêu Bảo mật](#1-tổng-quan-phạm-vi-bảo-vệ--mục-tiêu-bảo-mật)
2. [Threat Model & Kết quả Audit Thực tế (Red-Team Review)](#2-threat-model--kết-quả-audit-thực-tế-red-team-review)
3. [Quyết định Kiến trúc (ADRs)](#3-quyết-định-kiến-trúc-adrs)
4. [Thiết kế Cơ sở dữ liệu & Sơ đồ Luồng (Mermaid)](#4-thiết-kế-cơ-sở-dữ-liệu--sơ-đồ-luồng-mermaid)
5. [Đặc tả Mật mã học & Chuẩn hóa Request (`v1`)](#5-đặc-tả-mật-mã-học--chuẩn-hóa-request-v1)
6. [Đặc tả Backend (`Socail_App`)](#6-đặc-tả-backend-socail_app)
7. [Đặc tả Android Client (`appAndroidDetectOoc`)](#7-đặc-tả-android-client-appandroiddetectooc)
8. [Hợp đồng REST API, Mã lỗi `403` & Ví dụ Demo Tấn công](#8-hợp-đồng-rest-api-mã-lỗi-403--ví-dụ-demo-tấn-công)
9. [Quản trị Rủi ro, Vận hành & Rollback trên Render](#9-quản-trị-rủi-ro-vận-hành--rollback-trên-render)
10. [Bản đồ Triển khai Thực tế & Kết quả Nghiệm thu](#10-bản-đồ-triển-khai-thực-tế--kết-quả-nghiệm-thu)

---

## 1. Tổng quan, Phạm vi Bảo vệ & Mục tiêu Bảo mật

Sau Phần 1 (Argon2id + Session Revocation + 2FA TOTP), lớp xác thực tài khoản đã an toàn trước lộ mật khẩu. Phần 2 bổ sung **Kỹ thuật Ký số Request (`HMAC-SHA256`)** hoạt động trong suốt ở tầng HTTP (`HmacSigningInterceptor` trên Android ↔ Middleware `VerifyHmacSignature` trên Laravel) nhằm đảm bảo **tính toàn vẹn (Integrity)** và **chống phát lại (Anti-Replay)** cho mọi thông điệp trao đổi giữa app và Backend.

### 1.1 Mục tiêu chuyển đổi

| Trụ cột | Trước nâng cấp (Baseline) | Chuẩn hệ thống hiện hành (Đã triển khai) |
| --- | --- | --- |
| **Chống chỉnh sửa Request** | Request JSON/Query/Multipart chỉ đi qua TLS mà không có chữ ký ứng dụng/phiên | Ký số toàn bộ Method + Path + Query RFC 3986 + SHA-256 Body bằng **`HMAC-SHA256`**; sửa 1 byte → **`403 HMAC_INVALID_SIGNATURE`** |
| **Chống Replay Attack** | Bắt 1 gói `POST /realtime/sendmessage` hoặc `upvote` rồi gửi lại nhiều lần vẫn thực thi | Chặn 2 lớp: `X-Timestamp` (`±300s` UTC) + `X-Nonce` dùng 1 lần lưu Cache nguyên tử (`Cache::add`) → **`403 HMAC_NONCE_REPLAYED`** |
| **Quản lý khóa ký** | Chưa có khóa ký phiên hoặc khóa ứng dụng | **Hybrid Dual-Scope**: `signing_key` 256-bit ngẫu nhiên riêng cho từng Sanctum token (cấp lúc login, hủy lúc logout) + `HMAC_APP_SECRET` cho API chưa đăng nhập |
| **Tương thích Upload Multipart** | Băm raw body trực tiếp sẽ gãy khi PHP-FPM tiêu thụ `php://input` | Chuẩn hóa **`multipart-v1`** băm từng field & từng file theo stream không tốn RAM |
| **Kháng lệch đồng hồ thiết bị** | Thiết bị lệch giờ sẽ hỏng toàn bộ request | Trả `server_time` trong `403 HMAC_TIMESTAMP_EXPIRED` và header `X-Server-Time` để Android tự tính `clockOffset` & thử lại 1 lần |

### 1.2 Phạm vi chức năng áp dụng & Ngoại lệ tường minh

| Nhóm chức năng | Các API cụ thể trong hệ thống | Scope HMAC |
| --- | --- | --- |
| **Xác thực, Khôi phục & 2FA** | `POST /api/register`, `/api/login`, `/api/login/2fa-verify`, `/api/forgot-password`, `/api/reset-password`; `POST /api/logout`, `/api/email/verification-notification`, `/api/2fa/*` | **Bắt buộc** (`app` cho route khách; `session` cho route đã đăng nhập) |
| **Nhắn tin Realtime & Pusher** | `/realtime/sendmessage`, `/realtime/conversations`, `/realtime/messages/{receiverId}`, `/realtime/updateReadMessageForReceiver`, `/realtime/chat/typing`, `/realtime/notifications*`, **`POST /broadcasting/auth`** | **Bắt buộc** (`session` mode) |
| **Bài viết, Bình luận & Tương tác** | `POST/PUT/DELETE /api/posts*`, `/api/comments*`, `upvote`, `downvote`, `follow`, `report` | **Bắt buộc** (`session` khi đã login; `app` nếu gọi public) |
| **Hồ sơ & Upload Media** | `/api/user`, `/api/profile/*`, `/api/user/avatar`, `/api/user/cover-photo`, `/api/image-upload` | **Bắt buộc** (`session` mode, dùng digest `multipart-v1` cho file) |
| **Quản trị (Mod / Admin / Superadmin)** | `/api/admin/login`, `/api/moderator/*`, `/api/admin/*`, `/api/superadmin/*` | **Bắt buộc** (`app` lúc login; `session` sau khi có token) |
| **Public Read APIs của app** | `GET /api/posts*`, `/api/categories*`, `/api/profiles*`, `/api/users/search`, `/api/advertisements`, `/api/settings/*` | **Bắt buộc** (`session` nếu có token; `app` nếu khách) |
| **Ngoại lệ KHÔNG áp dụng** | 1) FactCheck AI (`FACTCHECK_BASE_URL` qua `factCheckOkHttpClient` riêng trên Hugging Face)<br>2) Tải ảnh CDN (Glide / Cloudinary)<br>3) Route trình duyệt & webhook riêng: `GET /api/verify-email/{id}/{hash}` (đã có `signed` URL), OAuth redirect/callback Google & GitHub, `/api/crawler/trigger` & `/api/crawler/sources` (dùng `X-Crawler-Token` / `token` riêng) | Miễn trừ có chủ đích |

---

## 2. Threat Model & Kết quả Audit Thực tế (Red-Team Review)

### 2.1 Threat Model

- **Tài sản cần bảo vệ**: Tính toàn vẹn payload và tham số của mọi lời gọi API (`receiver_id`, `content`, `password`, `role`, `banned_until`), tính duy nhất của thao tác nhạy cảm (không gửi đúp tin nhắn, không replay lệnh đổi/xóa), và bí mật của khóa ký phiên (`signing_key`).
- **Tác nhân đe dọa (Adversaries)**:
  1. **MITM / Proxy Tampering (Burp Suite / Frida SSL Unpinning)**: Chặn request hợp lệ từ app, sửa `receiver_id` hoặc `role` hoặc body JSON rồi chuyển tiếp lên server.
  2. **Replay Attacker**: Thu lại 1 request hợp lệ (ví dụ `POST /realtime/sendmessage` hoặc `POST /api/2fa/recovery-codes/regenerate`) và bắn lại nhiều lần.
  3. **Trình dịch ngược APK (`jadx` / `apktool`)**: Giải mã APK để trích xuất hằng số nhúng trong `BuildConfig` nhằm cố gắng ký giả request cho tài khoản của người khác.
  4. **Kẻ đánh cắp Bearer token đơn lẻ**: Lấy được chuỗi `Authorization: Bearer ...` từ log HTTP hoặc bộ nhớ trung gian nhưng không trích xuất được `signing_key` lưu trong Android KeyStore.

### 2.2 Kết quả Audit Mã nguồn Ban đầu & Giải pháp đã triển khai

| ID | Mức độ | Vấn đề kỹ thuật ban đầu | Vị trí mã nguồn | Tác động nếu không xử lý đúng | Giải pháp đã triển khai |
| :-: | :-: | --- | --- | --- | --- |
| **F2-01** | **CAO** | **Toàn bộ API chưa có chữ ký toàn vẹn hay Nonce chống phát lại** | `Socail_App/routes/api.php`, `routes/auth.php`, `routes/realtime.php`, `BroadcastServiceProvider.php` | Sửa body/query hoặc replay packet đều được BE thực thi bình thường. | Áp dụng middleware `hmac.verify` cho toàn bộ nhóm route `api`, `realtime` và `/broadcasting/auth`. |
| **F2-02** | **CAO** | **Dùng 1 App Secret tĩnh trong APK sẽ vô nghĩa nếu bị dịch ngược** | `appAndroidDetectOoc/app/build.gradle` (`BuildConfig`) | Kẻ tấn công đọc secret từ `BuildConfig` bằng `jadx` là có thể giả mạo chữ ký cho **mọi user** nếu có token. | Áp dụng mô hình **Hybrid Dual-Scope**: sau đăng nhập bắt buộc ký bằng **`signing_key` động 256-bit** riêng từng token (`session` mode). |
| **F2-03** | **CAO** | **`AuthInterceptor` cưỡng bức đăng xuất cho mọi lỗi `401`** | `appAndroidDetectOoc/.../core/network/AuthInterceptor.java` (`L35-37`) | Nếu BE trả `401` khi HMAC lệch đồng hồ hay lỗi nonce → `SessionManager.handleGlobalUnauthorized()` xóa sạch session dù token còn sống. | BE trả **`403 Forbidden`** + `error_code` tường minh cho mọi lỗi HMAC (không dùng `401`), giữ nguyên ranh giới Sanctum `401`. |
| **F2-04** | **CAO** | **PHP-FPM tiêu thụ `php://input` với `multipart/form-data`** | `Socail_App/app/Http/Controllers/Api/ImageUploadController.php`, `UserProfileController.php` (`updateAvatar`, `updateCoverPhoto`) | `$request->getContent()` rỗng `""` với `multipart/form-data`, còn OkHttp băm raw multipart sẽ làm **100% API upload ảnh bị `403`**. | Thiết kế chuẩn **`multipart-v1`** thống nhất giữa Android `MultipartBody` và Laravel `$request->post()` / `$request->allFiles()`. |
| **F2-05** | **TRUNG BÌNH** | **Nginx mặc định bỏ header chứa `_`; `getQueryString()` của Symfony tự sắp xếp khác OkHttp** | `Socail_App/docker/nginx.conf`, `routes/api.php` (`/posts?page=1&sort=hot`) | Header có `_` mất trên Render; query parameter lệch thứ tự gây sai hash trên GET. | Toàn bộ header chỉ dùng `-` (`X-Signature-*`, `X-Content-SHA256`) và chuẩn hóa **Canonical Query RFC 3986** giống nhau ở 2 đầu. |
| **F2-06** | **TRUNG BÌNH** | **Pusher `/broadcasting/auth` dùng `FormBody` gửi trực tiếp qua `okHttpClient`** | `appAndroidDetectOoc/.../core/realtime/SanctumHttpAuthorizer.java` (`L45-58`) | Nếu quên gắn interceptor lên `socialAppOkHttpClient` dùng chung hoặc sai form-body hashing, Realtime Pusher sẽ lỗi `403`. | Gắn `HmacSigningInterceptor` sau `AuthInterceptor` vào `socialAppOkHttpClient` — tự động bảo vệ cả Retrofit lẫn `SanctumHttpAuthorizer` (và hỗ trợ `factCheckOkHttpClient` độc lập không bị ảnh hưởng). |

---

## 3. Quyết định Kiến trúc (ADRs)

### ADR-0005: Hybrid Dual-Scope Key Model (`session` + `app`) và chế độ mặc định `HMAC_ENFORCEMENT=enforce`

- **Trạng thái**: Đã chấp thuận & Triển khai (`Accepted / Implemented`)
- **Bối cảnh**: Yêu cầu *Kỹ thuật Ký số Request (HMAC Request Signing): chống làm giả hoặc chỉnh sửa request* trên ứng dụng di động kết nối Laravel API. Nếu chỉ dùng App Secret tĩnh nhúng trong APK, bất kỳ ai giải nén APK đều lấy được khóa chung.
- **Lựa chọn đã cân nhắc**:
  1. **Chỉ 1 Static App Secret**: Dễ làm, nhưng lộ 1 khóa là giả mạo được mọi request (kể cả đã đăng nhập).
  2. **Chỉ Session Signing Key**: An toàn sau đăng nhập, nhưng không bảo vệ được các API nhạy cảm trước đăng nhập (`/api/login`, `/api/register`, `/api/login/2fa-verify`, `/api/forgot-password`, `/api/reset-password`).
  3. **Hybrid Dual-Scope (`session` cho route có Sanctum token + `app` cho route khách/public) và mặc định `HMAC_ENFORCEMENT=enforce`**:
     - Route công khai / tiền đăng nhập ký bằng `HMAC_APP_SECRET` (`X-Signature-Mode: app`).
     - Mọi route có Bearer token **bắt buộc** dùng `X-Signature-Mode: session` ký bằng `signing_key` 256-bit (`bin2hex(random_bytes(32))`) riêng cho chính token đó, lưu mã hóa `signing_key_encrypted` trên `personal_access_tokens` và lưu bằng Android KeyStore `AES-256-GCM` trên thiết bị.
     - Công tắc `.env` `HMAC_ENFORCEMENT=enforce|optional|off` cho phép bật nghiêm ngặt mặc định (`enforce`) nhưng vẫn có đường lùi an toàn tức thì mà không cần sửa code.
- **Quyết định**: Áp dụng **Phương án 3 (`Hybrid Dual-Scope` + `HMAC_ENFORCEMENT=enforce`)**.
- **Hệ quả**: Khóa ký phiên tách biệt hoàn toàn giữa các user và các thiết bị; thu hồi token (đổi mật khẩu / reset / logout / ban) đồng thời thu hồi ngay quyền ký request; không dùng khóa `app` để thay thế `session` trên route `auth:sanctum`.

---

### ADR-0006: Chuẩn Canonical String `v1`, RFC 3986 Query và Streaming Multipart Digest (`multipart-v1`)

- **Trạng thái**: Đã chấp thuận & Triển khai (`Accepted / Implemented`)
- **Bối cảnh**: Trên Production Render dùng `Nginx -> PHP-FPM` (`docker/nginx.conf`), đối với request `multipart/form-data`, PHP-FPM đã phân tích xong phần thân trước khi Laravel nhận request nên `$request->getContent()` trả chuỗi rỗng. Nếu dùng chung 1 cách băm raw body thì toàn bộ chức năng tải ảnh (`uploadImage`, `updateAvatar`, `updateCoverPhoto`) sẽ thất bại.
- **Lựa chọn đã cân nhắc**:
  1. Miễn trừ HMAC cho tất cả endpoint `multipart/form-data`: Tạo lỗ hổng hở sườn (kẻ tấn công tráo file upload hoặc đổi `Content-Type` sang multipart để né chữ ký).
  2. Chuẩn hóa riêng **`multipart-v1`** cho `multipart/form-data` song song với **raw byte SHA-256** cho `application/json`, `application/x-www-form-urlencoded` và request rỗng (`GET`/`DELETE`).
- **Quyết định**: Áp dụng **Phương án 2**:
  - Request không phải multipart: `X-Content-SHA256 = lowercase_hex(SHA256(raw_body_bytes))`.
  - Request `multipart/form-data`: `X-Content-SHA256 = "multipart-v1:" + lowercase_hex(SHA256(normalized_parts_manifest))`, trong đó mỗi field và mỗi file được chuẩn hóa theo tên field sắp xếp tăng dần (`strcmp`) và đọc file stream qua `hash_file('sha256', ...)` trên PHP / **`DigestSink implements okio.Sink`** (bọc `MessageDigest.getInstance("SHA-256")` qua `Okio.buffer(...)`, tránh xung đột Kotlin Companion của Okio trên Java 11) để **0 phát sinh tràn RAM** với ảnh 5–10 MB.
- **Hệ quả**: Bảo vệ toàn vẹn 100% cả payload JSON, form URL-encoded (Pusher `/broadcasting/auth`) lẫn upload ảnh Multipart.

---

### ADR-0007: Chống Replay 2 lớp (`±300s` Timestamp + Atomic Nonce Cache) & Giao thức lỗi `403`

- **Trạng thái**: Đã chấp thuận & Triển khai (`Accepted / Implemented`)
- **Bối cảnh**: [cache.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/config/cache.php) mặc định dùng `file` store (và `array` khi test); container Render chạy đơn node (hoặc mở rộng Redis sau này); Android chạy trên đồng hồ người dùng có thể lệch múi giờ/giờ hệ thống vài phút.
- **Quyết định**:
  1. Kiểm tra `abs(now()->timestamp - (int) $timestamp) <= 300` (5 phút).
  2. Chống phát lại nguyên tử qua `Cache::add("hmac_nonce:{$scopeKey}:{$nonce}", 1, 360)` (TTL `360s` > `300s` để chặn hoàn toàn phát lại ở rìa cửa sổ thời gian). Key `scopeKey` phân tách theo `token_id` (với `session`) hoặc `app` (với khách) để user này không gây xung đột nonce với user khác.
  3. Mọi từ chối của tầng HMAC trả **`403 Forbidden`** (tuyệt đối **không** trả `401`) kèm JSON `{ error_code, message, server_time }`. Đồng thời mọi phản hồi thành công cũng có header `X-Server-Time` (Unix UTC) để `HmacClockSync` chủ động hiệu chỉnh độ lệch đồng hồ mà không cần retry.
  4. Khi Android nhận `403 HMAC_TIMESTAMP_EXPIRED` cùng `server_time`, `HmacSigningInterceptor` tự cập nhật offset và **thử lại đúng 1 lần duy nhất** bằng header mới.
- **Hệ quả**: Không bao giờ gây đăng xuất nhầm trên [AuthInterceptor.java](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/appAndroidDetectOoc/app/src/main/java/com/socialapp/core/network/AuthInterceptor.java), xử lý lệch đồng hồ mượt mà hoàn toàn tự động.

---

## 4. Thiết kế Cơ sở dữ liệu & Sơ đồ Luồng (Mermaid)

### 4.1 Sơ đồ Quan hệ Thực thể (`erDiagram`)

```mermaid
erDiagram
    USERS ||--o{ PERSONAL_ACCESS_TOKENS : "owns (Sanctum)"
    PERSONAL_ACCESS_TOKENS ||--o{ HMAC_NONCE_STORE : "scopes replay protection"

    USERS {
        bigint id PK
        varchar email UK
        varchar password "Argon2id hash"
        timestamp two_factor_confirmed_at
        timestamp banned_until
    }

    PERSONAL_ACCESS_TOKENS {
        bigint id PK
        bigint tokenable_id FK
        varchar name "api-token | admin-token | oauth"
        varchar token UK "SHA-256 of Bearer token"
        text signing_key_encrypted "NEW: Crypt::encryptString(64-hex signing_key)"
        timestamp last_used_at
        timestamp expires_at "7 days TTL"
    }

    HMAC_NONCE_STORE {
        string cache_key PK "hmac_nonce:{scope}:{nonce}"
        tinyint used "1 via atomic Cache::add"
        int ttl_seconds "360 seconds"
    }
```

### 4.2 Luồng Cấp phát Khóa Ký Phiên (`signing_key`) khi Đăng nhập / 2FA (`sequenceDiagram`)

```mermaid
sequenceDiagram
    actor U as Android App (UI & KeyStore)
    participant Net as HmacSigningInterceptor
    participant BE as Laravel Auth API
    participant DB as Database

    U->>Net: Gửi POST /api/login hoặc /api/login/2fa-verify
    Net->>BE: Ký request bằng X-Signature-Mode app (HMAC_APP_KEY)
    BE->>BE: Middleware hmac.verify xác minh chữ ký app + anti-replay
    alt Kiểm tra trạng thái 2FA
    else Tài khoản bật 2FA ở bước 1
        BE-->>U: 200 OK { two_factor_required: true, challenge_token } (CHƯA cấp signing_key)
    else Xác thực hoàn tất (1 bước hoặc sau 2fa-verify)
        BE->>BE: AuthSessionService.createSignedToken() sinh signing_key 256-bit
        BE->>DB: Lưu token + signing_key_encrypted = Crypt::encryptString(signing_key)
        BE-->>Net: 200 OK { user, token, signing_key }
        Net-->>U: Chuyển tiếp AuthResponse + cập nhật HmacClockSync
        U->>U: saveSession() mã hóa AES-256-GCM lưu SharedPreferences
    end
```

### 4.3 Luồng Ký & Xác minh Request Đầu-Cuối + Tự đồng bộ Lệch giờ (`sequenceDiagram`)

```mermaid
sequenceDiagram
    participant App as Android App (Retrofit / Pusher)
    participant Net as OkHttp (Auth + HMAC Interceptor)
    participant MW as Laravel VerifyHmacSignature
    participant API as Controller / DB / Cache

    App->>Net: Gửi request nghiệp vụ (ví dụ POST /realtime/sendmessage)
    Net->>Net: Gắn Authorization Bearer + chọn mode (session hoặc app) + tính 6 header X-*
    Net->>MW: Gửi HTTPS request kèm 6 header X-*
    MW->>MW: Kiểm tra enforcement, 6 header, ±300s UTC và canonical signature
    MW->>API: Tra signing_key_encrypted từ DB & kiểm tra chữ ký + Nonce
    alt Kết quả xác minh HMAC
    else Hợp lệ (chữ ký khớp & Nonce chưa dùng)
        MW->>API: Tiêu thụ Nonce (Cache::add 360s) & chuyển tiếp vào Controller
        API-->>App: 200 OK + Header X-Server-Time
    else Lệch đồng hồ quá 300s (HMAC_TIMESTAMP_EXPIRED)
        MW-->>Net: 403 Forbidden { error_code, server_time }
        Net->>Net: Cập nhật HmacClockSync(server_time) -> ký lại với X-Timestamp & X-Nonce mới
        Net->>MW: Thử lại đúng 1 lần duy nhất
        MW->>API: Xác minh chữ ký & tiêu thụ Nonce -> chuyển tiếp Controller
        API-->>App: 200 OK + Header X-Server-Time
    else Sai chữ ký hoặc phát lại Nonce
        MW-->>App: 403 Forbidden { error_code: HMAC_INVALID_SIGNATURE / HMAC_NONCE_REPLAYED }
    end
```

### 4.4 Cây Quyết định trong Middleware `VerifyHmacSignature` (`flowchart TD`)

```mermaid
flowchart TD
    Start(["Request đi vào VerifyHmacSignature"]) --> ModeCheck{"Config HMAC_ENFORCEMENT là gì?"}
    ModeCheck -->|"off"| PassThrough["Cho qua trực tiếp (không kiểm tra)"]
    ModeCheck -->|"optional & thiếu header X-Signature*"| PassThrough
    ModeCheck -->|"enforce hoặc có gửi header HMAC"| HeaderCheck{"Đủ 6 header & Version = v1?"}
    HeaderCheck -->|"Thiếu / sai version"| Err403Header["403 HMAC_MISSING_HEADERS / HMAC_UNSUPPORTED_VERSION"]
    HeaderCheck -->|"Đủ"| TimeCheck{"|now_utc - X_Timestamp| <= 300s?"}
    TimeCheck -->|"Không"| Err403Time["403 HMAC_TIMESTAMP_EXPIRED + server_time"]
    TimeCheck -->|"Có"| ScopeCheck{"Kiểm tra X-Signature-Mode & Bearer Token"}
    ScopeCheck -->|"Bearer hợp lệ nhưng mode != session"| Err403Sig["403 HMAC_INVALID_SIGNATURE"]
    ScopeCheck -->|"mode = session nhưng thiếu/sai token hoặc thiếu signing_key"| Err403Sig
    ScopeCheck -->|"Khóa hợp lệ (session signing_key hoặc app secret)"| DigestCheck["Tái tạo Canonical String & expected HMAC-SHA256"]
    DigestCheck --> SigMatch{"hash_equals(expected, X-Signature)?"}
    SigMatch -->|"Không khớp"| Err403Sig
    SigMatch -->|"Khớp"| NonceCheck{"Cache::add(hmac_nonce:scope:nonce, 1, 360) thành công?"}
    NonceCheck -->|"False (đã tồn tại)"| Err403Replay["403 HMAC_NONCE_REPLAYED"]
    NonceCheck -->|"True (lần đầu)"| Allow(["Cho qua Controller & gắn header X-Server-Time"])
```

*(Lưu ý thực thi: Kiểm tra `hash_equals` cho cả chữ ký HMAC lẫn body digest **trước** khi ghi Nonce qua `Cache::add`, để kẻ tấn công không thể spam `X-Nonce` kèm chữ ký rác nhằm làm đầy Cache mà vẫn bảo toàn chống replay 100% cho request đã ký hợp lệ).*

---

## 5. Đặc tả Mật mã học & Chuẩn hóa Request (`v1`)

### 5.1 Bộ 6 Header HTTP bắt buộc

Tất cả tên header **chỉ dùng dấu gạch ngang (`-`)** để không bị Nginx loại bỏ:

| Header | Định dạng / Ràng buộc | Ví dụ |
| --- | --- | --- |
| `X-Signature-Version` | Hằng chuỗi chính xác `"v1"` | `v1` |
| `X-Signature-Mode` | `"session"` (khi có Bearer token) hoặc `"app"` (khi chưa đăng nhập / public) | `session` |
| `X-Timestamp` | Số nguyên Unix Epoch UTC tính theo giây (`^\d{10,13}$` → chuẩn 10 số UTC) | `1796637600` |
| `X-Nonce` | Chuỗi ASCII an toàn dài `16..64` ký tự `[A-Za-z0-9_-]`, duy nhất cho mỗi request (UUID v4 không dấu hoặc random 16 bytes hex) | `9a8f12c4e7b341098c5f3a2e1d4b6c70` |
| `X-Content-SHA256` | Hex lowercase 64 ký tự (`^[0-9a-f]{64}$`) hoặc chuỗi `multipart-v1:<64-hex>` | `e3b0c44298fc1c14...` |
| `X-Signature` | Hex lowercase 64 ký tự của `HMAC-SHA256` | `3c91f40ab28e...` |

### 5.2 Quy tắc mã hóa khóa & Canonical String

- **Khóa HMAC**:
  - `session` mode: chuỗi `signing_key` dài **64 ký tự lowercase hex** do BE tạo từ `bin2hex(random_bytes(32))`. Cả PHP (`hash_hmac('sha256', $canonical, $signingKey)`) lẫn Java (`Mac.getInstance("HmacSHA256")` với `signingKey.getBytes(StandardCharsets.UTF_8)`) dùng **chính xác 64 bytes ASCII UTF-8 của chuỗi `signing_key`** làm key HMAC. *(Tương tự với `app` mode dùng chuỗi `HMAC_APP_SECRET` UTF-8 bytes — khuyến nghị chuỗi hex/ASCII ngẫu nhiên ≥ 32 ký tự).*
  - Quy ước dùng chuỗi UTF-8 bytes trực tiếp giúp loại bỏ hoàn toàn sai khác decode hex/Base64 giữa PHP và Java mà vẫn bảo toàn đủ `256` bit entropy.

- **Cấu trúc `CANONICAL_STRING` (đúng 6 dòng, phân cách bằng đúng ký tự `\n` = `0x0A`, không có `\n` cuối)**:
  ```text
  <METHOD>\n<CANONICAL_PATH>\n<CANONICAL_QUERY>\n<X-TIMESTAMP>\n<X-NONCE>\n<X-CONTENT-SHA256>
  ```
  1. `<METHOD>`: Chữ in hoa (`GET`, `POST`, `PUT`, `PATCH`, `DELETE`).
  2. `<CANONICAL_PATH>`: Đường dẫn bắt đầu bằng `/`, giữ nguyên percent-encoding nếu có, **xóa dấu `/` ở cuối** trừ khi path là `"/"` (ví dụ `/api/posts`, `/realtime/messages/12`, `/broadcasting/auth`). Trên PHP lấy từ `rawurldecode`? **KHÔNG** decode — dùng đúng path đã chuẩn hóa từ URI gốc: `'/' . ltrim($request->getPathInfo(), '/')`? *(Lưu ý cẩn trọng ở Mục 5.3 bên dưới về `getPathInfo()` vs `$_SERVER['REQUEST_URI']`)*.
  3. `<CANONICAL_QUERY>`: Chuỗi rỗng `""` nếu không có query; ngược lại chuẩn hóa RFC 3986 và sắp xếp từ điển (Mục 5.3).
  4. `<X-TIMESTAMP>`: Giá trị chính xác từ header `X-Timestamp`.
  5. `<X-NONCE>`: Giá trị chính xác từ header `X-Nonce`.
  6. `<X-CONTENT-SHA256>`: Giá trị chính xác từ header `X-Content-SHA256`.

### 5.3 Chuẩn hóa Path & Query RFC 3986 (Tránh lệch giữa OkHttp và Laravel)

1. **Canonical Path**:
   - Laravel không dùng `$request->getQueryString()` cho path; lấy `parse_url($request->getRequestUri(), PHP_URL_PATH)` (giữ đúng từng ký tự path thực mà OkHttp gửi qua dây mạng thay vì để Symfony biến đổi), bỏ `/` dư ở cuối (trừ `/` gốc).
   - OkHttp lấy `request.url().encodedPath()`, bỏ `/` ở cuối nếu dài hơn 1 ký tự.
   - Ví dụ:
     - `https://socialappbe-8tjc.onrender.com/api/posts?page=2&q=tin%20t%E1%BB%A9c` → `<CANONICAL_PATH>` = `/api/posts`.
2. **Canonical Query (RFC 3986 deterministic sort)**:
   - Không dựa vào `$request->getQueryString()` của Symfony (vì Symfony tự sắp xếp & re-encode khác RFC 3986 với dấu `+` vs `%20` hoặc tham số lặp/rỗng).
   - **Thuật toán giống hệt nhau ở Android & PHP**:
     1. Tách raw query string (phần sau `?`, trước `#`) theo dấu `&`. Bỏ qua phần tử rỗng.
     2. Mỗi phần tử tách theo dấu `=` đầu tiên thành `(rawKey, rawValue)` (`rawValue = ""` nếu không có dấu `=`).
     3. URL-decode chuẩn **RFC 3986 / Query**: ở phần query, đổi `+` → `%20` trước khi `rawurldecode` (trên Java `URLDecoder.decode` hoặc tự decode %XX) → thu được cặp UTF-8 gốc `(k, v)`. *(Cẩn trọng: dùng đúng `rawurldecode` + đổi `+` thành khoảng trắng ở query để khớp hành vi Retrofit `@Query`!)*.
     4. Encode lại từng `(k, v)` theo **RFC 3986 thuần** (`A-Za-z0-9-._~` giữ nguyên, khoảng trắng thành **`%20`**, mọi byte khác thành **`%XX` chữ in hoa**): PHP dùng `rawurlencode()`, Java tự viết hàm `rfc3986Encode()` 15 dòng.
     5. Tạo danh sách chuỗi `"encodedKey=encodedValue"`, sắp xếp tăng dần theo thứ tự mã ASCII byte (`SORT_STRING` trên PHP / `Collections.sort` Unicode code point / UTF-8 unsigned byte comparison trên Java).
     6. Nối bằng `&`.
   - **Ví dụ kiểm chứng**:
     - Request OkHttp: `GET /api/posts?sort=hot&q=tin+tức&page=1`
     - Các cặp sau encode RFC 3986: `["sort=hot", "q=tin%20t%E1%BB%A9c", "page=1"]`
     - Sau sắp xếp tăng dần: `"page=1&q=tin%20t%E1%BB%A9c&sort=hot"`.

### 5.4 Chuẩn hóa Body Digest (`X-Content-SHA256`)

1. **Request không có body (`GET`, `HEAD`, `DELETE` không body, `POST` body rỗng `""`)**:
   - SHA-256 của mảng byte rỗng `""`:
     `e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855`
2. **Request JSON / `application/x-www-form-urlencoded` / Raw body**:
   - Android: dùng `DigestSink` (`implements okio.Sink` bọc `MessageDigest.getInstance("SHA-256")`) ghi qua `Okio.buffer(digestSink)` từ `RequestBody.writeTo(bufferedSink)` để tính SHA-256 hex lowercase chính xác từng byte mà OkHttp sắp gửi (không bị Gson re-serialize lệch khoảng trắng). *(Chỉ băm khi `!body.isOneShot()`).*
   - Laravel: `hash('sha256', (string) $request->getContent())`.
   - **Lưu ý quan trọng với Pusher `SanctumHttpAuthorizer`**: dùng `FormBody` (`application/x-www-form-urlencoded`, ví dụ `channel_name=private-App.Models.User.1&socket_id=123.456`), đọc được raw bytes nguyên vẹn ở cả OkHttp và `$request->getContent()` của Laravel!
3. **Request `multipart/form-data` (Upload Avatar, Cover Photo, Image Upload)**:
   - Giải quyết hoàn toàn bài toán PHP-FPM đã phân tích xong `php://input` trước khi vào Laravel:
   - Định dạng header: `X-Content-SHA256: multipart-v1:<64-hex-của-manifest>`
   - Cách dựng **`manifest`** ở **cả Android & Laravel**:
     1. Duyệt các **field text thông thường**: mỗi field tạo dòng `field:<rawurlencode(name)>=<rawurlencode(value)>` (hỗ trợ đệ quy field mảng nếu có).
     2. Duyệt các **part file** (`UploadedFile` trên Laravel / `MultipartBody.Part` có `filename` trên OkHttp): trích `name` từ `Content-Disposition`, băm nội dung file stream bằng `hash_file('sha256', $file->getRealPath())` trên PHP và `DigestSink` (`SHA-256`) từ `part.body().writeTo(...)` trên OkHttp → tạo dòng:
        `file:<rawurlencode(name)>=<sha256_hex_lowercase_of_file_bytes>`
     3. Gom toàn bộ dòng (cả `field:` và `file:`), sắp xếp tăng dần `strcmp`, nối bằng `\n`.
     4. Tính `<64-hex-của-manifest> = hash('sha256', $manifest)` → gán `X-Content-SHA256 = "multipart-v1:" + <64-hex-của-manifest>`.

> **Lưu ý kiểm thử thực tế cho `multipart-v1`**: Vì các ảnh upload (`updateAvatar`, `updateCoverPhoto`, `uploadImage`) đi qua Multipart, chỉ cần sai 1 byte nội dung ảnh trên đường truyền hoặc đổi tên field (`avatar` ↔ `cover`), `file:avatar=<sha256>` thay đổi ngay → server trả `403 HMAC_INVALID_SIGNATURE`.

---

## 6. Đặc tả Backend (`Socail_App`)

### 6.1 Migration & Model Sanctum

- **Migration `2026_12_08_000001_add_signing_key_to_personal_access_tokens_table.php`**:
  - Thêm cột `signing_key_encrypted` (`text`, `nullable`, `after('token')`) vào bảng `personal_access_tokens`.
  - Hỗ trợ tương thích ngược: các token cũ tạo trước khi deploy (hoặc tạo trong PHPUnit test cũ bằng `$user->createToken(...)`) có `signing_key_encrypted = null`.
- **`AuthSessionService::createSignedToken(User $user, string $name = 'api-token'): array`**:
  - Tạo token qua `$newAccessToken = $user->createToken($name);`
  - Sinh `$signingKey = bin2hex(random_bytes(32));` (64 ký tự hex, 256-bit CSPRNG).
  - Lưu `$newAccessToken->accessToken->forceFill(['signing_key_encrypted' => Crypt::encryptString($signingKey)])->save();`
  - Trả về `['plain_text_token' => $newAccessToken->plainTextToken, 'signing_key' => $signingKey]`.

### 6.2 Cấu hình `config/hmac.php`

```php
return [
    'enforcement' => env('HMAC_ENFORCEMENT', 'enforce'), // enforce | optional | off
    'version' => 'v1',
    'app_secret' => env('HMAC_APP_SECRET', ''),
    'timestamp_leeway_seconds' => (int) env('HMAC_TIMESTAMP_LEEWAY_SECONDS', 300),
    'nonce_ttl_seconds' => (int) env('HMAC_NONCE_TTL_SECONDS', 360),
    'strict_session_key_on_bearer' => true,
];
```
*(Ghi chú kỹ thuật cho môi trường PHPUnit / Render: `phpunit.xml` đặt `<env name="HMAC_ENFORCEMENT" value="off"/>` và `HMAC_APP_SECRET` để các bộ test cũ giữ nguyên tương thích trong khi `HmacRequestSigningTest` ép bật `config(['hmac.enforcement' => 'enforce'])`; trên Render khai báo `HMAC_ENFORCEMENT=enforce` và `HMAC_APP_SECRET` đồng nhất với `HMAC_APP_KEY` của Android — nếu `app_secret` rỗng khi `enforce`, `HmacSigningService` fail-closed từ chối mode `app` và ghi log lỗi).*

### 6.3 Service `App\Services\Security\HmacSigningService`

Chịu trách nhiệm toàn bộ phần tính toán và kiểm định (pure & testable):
- `canonicalPath(Request $request): string`
- `canonicalQuery(Request $request): string`
- `computeBodyDigest(Request $request): string` (nhận diện multipart khi `Content-Type` chứa `multipart/form-data` **hoặc** `!empty($request->allFiles())` → `multipart-v1:...`; ngược lại băm raw bytes `hash('sha256', ...)`)
- `buildCanonicalString(Request $request, string $timestamp, string $nonce, string $contentDigest): string`
- `sign(string $canonicalString, string $key): string`
- `resolveVerificationKey(Request $request, string $mode): array{ok: bool, key?: string, scope?: string, error_code?: string, message?: string}`:
  - **Ràng buộc an toàn quan trọng (`strict_session_key_on_bearer`)**: Nếu request có gửi `Authorization: Bearer ...`, **bắt buộc** `$mode === 'session'` và resolve token qua `PersonalAccessToken::findToken($bearerToken)` để:
    1. Chặn hoàn toàn việc client cố tình gửi `X-Signature-Mode: app` kèm Bearer token nhằm dùng App Secret thay thế cho khóa phiên.
    2. Giải mã `$token->signing_key_encrypted` bằng `Crypt::decryptString(...)`.
    3. Đặt `$scope = 'token:' . $token->id` (nếu token bị thu hồi / thiếu `signing_key_encrypted` → trả lỗi `HMAC_INVALID_SIGNATURE`).
  - Nếu **không** có Bearer token: từ chối nếu `$mode === 'session'`; với `$mode === 'app'`, dùng `HMAC_APP_SECRET` và `$scope = 'app'` (`auth:sanctum` ở lớp kế tiếp vẫn chặn các route yêu cầu đăng nhập).
- `verifyRequest(Request $request): array`: Kiểm tra `enforcement` (`off` / `optional` không có header HMAC) → 6 header bắt buộc → phiên bản `v1` & mode → lệch thời gian `±300s` → định dạng Nonce/Digest/Signature → khóa theo scope → kiểm tra constant-time `hash_equals` cho cả signature lẫn body digest **trước** khi gọi `Cache::add("hmac_nonce:{$scope}:{$nonce}", 1, 360)`.

### 6.4 Middleware `VerifyHmacSignature` (`app/Http/Middleware/VerifyHmacSignature.php`)

1. Đăng ký alias `'hmac.verify' => \App\Http\Middleware\VerifyHmacSignature::class` trong [Kernel.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/app/Http/Kernel.php).
2. Gắn lên:
   - [routes/api.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/routes/api.php) & [routes/auth.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/routes/auth.php): Bọc toàn bộ route API (`auth.php` + public + `auth:sanctum` + `moderator` + `admin` + `superadmin`), **ngoại trừ** các route miễn trừ có chủ đích (`verify-email/{id}/{hash}`, `login/google/*`, `login/github/*`, `/crawler/trigger`, `/crawler/sources`).
   - [routes/realtime.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/routes/realtime.php): Gắn `['hmac.verify', 'auth:sanctum']` cho toàn bộ nhóm `/realtime/*`.
   - [BroadcastServiceProvider.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/app/Providers/BroadcastServiceProvider.php): Đặt `Broadcast::routes(['middleware' => ['hmac.verify', 'auth:sanctum']])` để `/broadcasting/auth` của Pusher cũng được ký số bảo vệ.
3. Gắn header `X-Server-Time: <unix_timestamp>` lên **mọi** HTTP response đi qua middleware (cả lỗi `403` lẫn thành công) để client đồng bộ thời gian thụ động.
4. Thứ tự ưu tiên middleware trong [Kernel.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/app/Http/Kernel.php) (`$middlewarePriority`):
   - Khai báo tường minh `VerifyHmacSignature::class` đứng **trước** `AuthenticatesRequests::class` (`auth:sanctum`) và **trước** `SubstituteBindings::class` để mọi request giả mạo / phát lại / sai path đều bị chặn `403` ngay ở vòng ngoài, không làm lộ `404` model binding hay `401`. *(Nhóm `api` vẫn áp dụng `'throttle:api'` từ cấu hình route group).*

### 6.5 Cập nhật các Controller cấp Token

Các điểm cấp Sanctum token đều chuyển sang dùng `$this->authSessionService->createSignedToken(...)` để trả kèm `'signing_key'`:
1. `AuthenticatedSessionController::store`
2. `TwoFactorController::verifyLogin`
3. `RegisteredUserController::store`
4. `AdminAuthController::store`
5. `ThirdAuthenticationController::completeOAuthLogin` *(trả kèm `signing_key` trong `callback.blade.php` giống `token`)*

---

## 7. Đặc tả Android Client (`appAndroidDetectOoc`)

### 7.1 Lưu trữ khóa phiên & Tương thích phiên cũ

1. **`app/build.gradle` & `local.properties`**:
   - Độ ưu tiên đọc `HMAC_APP_KEY`: Gradle property (`-PHMAC_APP_KEY=...`) → `local.properties` (`HMAC_APP_KEY`) → fallback dùng chung (`socialapp-v1-app-hmac-key-9f3c7e2a8b1d4065e7a9c2f4810d6b3e`), tạo `buildConfigField "String", "HMAC_APP_KEY", toBuildConfigString(hmacAppKey)`.
   - Khóa `session` sau đăng nhập hoàn toàn không phụ thuộc `HMAC_APP_KEY` mà sử dụng khóa ngẫu nhiên 256-bit lưu trong Android KeyStore.
2. **`AuthResponse.java`**:
   - Bổ sung `@SerializedName("signing_key") @Nullable public String signingKey;`.
3. **`SessionManager.java`**:
   - Thêm hằng `KEY_SIGNING_KEY = "encrypted_signing_key"` và biến RAM `@Nullable private String cachedSigningKey;`.
   - Bổ sung `saveSession(@NonNull String token, @NonNull UserResource user, @Nullable String signingKey)` (vẫn giữ overload 2 tham số cũ nếu cần gọi fallback).
   - Bổ sung `@Nullable public synchronized String getSigningKey()`.
   - Trong `logout()`: xóa cả `cachedSigningKey = null` và `KEY_SIGNING_KEY` khỏi `SharedPreferences`.
   - Trong `saveSession`: mã hóa `signingKey` qua `KeystoreHelper` fail-closed (chỉ ghi disk khi encrypt thành công).
   - **Xử lý nâng cấp từ APK Phần 1 lên Phần 2**: Nếu user đang có token cũ từ trước nhưng chưa có `signingKey` (`isLoggedIn() && getSigningKey() == null`), các request đầu tiên gửi bằng session cũ lên `enforce` sẽ nhận `403 HMAC_INVALID_SIGNATURE` → phát hiện thiếu `signing_key` và gọi `sessionManager.logout()` kèm thông báo mời đăng nhập lại 1 lần để nhận `signing_key`.
4. **`AuthRepository.java`**:
   - Ở `completeAuthenticatedLogin(...)` và `register(...)`: đọc `authResponse.signingKey` và truyền vào `sessionManager.saveSession(token, user, signingKey)`.

### 7.2 Tầng Ký số trên OkHttp (`com.socialapp.core.security`)

1. **`HmacClockSync.java`**:
   - Singleton nhẹ giữ `private final AtomicLong offsetSeconds = new AtomicLong(0L);`.
   - `currentUnixSeconds()`: trả `System.currentTimeMillis() / 1000L + offsetSeconds.get()`.
   - `updateFromServerTime(long serverEpochSeconds)`: tính `serverEpochSeconds - (System.currentTimeMillis() / 1000L)` để tự động cân đồng hồ khi thiết bị chạy nhanh/chậm so với UTC.
2. **`HmacSigner.java`**:
   - `rfc3986Encode(String input)`: tuân thủ nghiêm ngặt RFC 3986 trên UTF-8 bytes (giữ nguyên `A-Za-z0-9-._~`, đổi toàn bộ byte khác thành `%XX` chữ in hoa).
   - `canonicalQuery(HttpUrl url)`: tách raw query `url.encodedQuery()`, chuẩn hóa từng cặp `(key, value)` về `rfc3986Encode(key) + "=" + rfc3986Encode(value)`, sort theo thứ tự chuỗi UTF-8/ASCII chuẩn, nối bằng `&`.
   - `computeContentDigest(@Nullable RequestBody body)`:
     - Nếu `body == null` (hoặc `body.isOneShot()`): trả hằng SHA-256 rỗng `e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855`.
     - Nếu `body instanceof MultipartBody`: trích `Content-Disposition` của từng `MultipartBody.Part` (lấy `name` và kiểm tra có `filename`), stream nội dung part file qua `DigestSink` (`implements okio.Sink` bọc `MessageDigest("SHA-256")`) thông qua `Okio.buffer(digestSink)`, format `file:<encName>=<sha256>` hoặc `field:<encName>=<rfc3986Encode(utf8Value)>`, sort tăng dần, nối bằng `\n`, trả `"multipart-v1:" + sha256(manifest)`.
     - Các `RequestBody` còn lại (`FormBody`, JSON): stream qua `DigestSink` + `Okio.buffer(digestSink)` lấy 64-char hex.
   - `buildCanonicalString(String method, String canonicalPath, String canonicalQuery, String timestamp, String nonce, String contentSha256)`.
   - `hmacSha256Hex(String key, String data)`: dùng `javax.crypto.Mac` (`"HmacSHA256"`) với `key.getBytes(StandardCharsets.UTF_8)` và `data.getBytes(StandardCharsets.UTF_8)` → 64 ký tự lowercase hex.
3. **`HmacSigningInterceptor.java`**:
   - Đọc `X-Server-Time` từ response để cập nhật `HmacClockSync` sau mỗi request thành công.
   - Kiểm tra xem request đã có header `Authorization: Bearer ...` hay chưa:
     - Có Bearer & có `sessionManager.getSigningKey()` → `mode = "session"`, `key = signingKey`.
     - Không có Bearer → `mode = "app"`, `key = BuildConfig.HMAC_APP_KEY`.
   - Sinh `nonce` ngẫu nhiên 32 hex chars (`UUID.randomUUID().toString().replace("-", "")`), `timestamp = String.valueOf(clockSync.currentUnixSeconds())`.
   - Gắn đủ 6 header (`X-Signature-Version: v1`, `X-Signature-Mode`, `X-Timestamp`, `X-Nonce`, `X-Content-SHA256`, `X-Signature`).
   - **Auto-retry khi lệch giờ (`403 HMAC_TIMESTAMP_EXPIRED`)**:
     - Đọc JSON lỗi `response.peekBody(4096)` (không tiêu thụ stream trước khi cần); nếu HTTP `403` và `error_code == "HMAC_TIMESTAMP_EXPIRED"` và `server_time > 0`:
       - Đóng response cũ (`response.close()`), gọi `clockSync.updateFromServerTime(serverTime)`, ký lại request với `timestamp` mới + **`nonce` mới** và gọi `chain.proceed(...)` đúng **1 lần duy nhất**!
     - Nếu HTTP `403` với `HMAC_INVALID_SIGNATURE` khi user đang có session mà không có `signing_key` cục bộ → reset session hợp lệ về màn hình đăng nhập.
4. **Đấu nối trong `AppContainer.java`**:
   ```java
   this.socialAppOkHttpClient = new OkHttpClient.Builder()
           .addInterceptor(new AuthInterceptor(this.sessionManager))
           .addInterceptor(new HmacSigningInterceptor(
                   this.sessionManager,
                   BuildConfig.HMAC_APP_KEY,
                   this.hmacClockSync
           ))
           .connectTimeout(60, TimeUnit.SECONDS)
           .readTimeout(60, TimeUnit.SECONDS)
           .writeTimeout(60, TimeUnit.SECONDS)
           .build();
   ```
   - Nhờ đặt sau `AuthInterceptor`, `HmacSigningInterceptor` luôn nhìn thấy đúng header `Authorization: Bearer ...` cho cả **Retrofit** lẫn **Pusher `SanctumHttpAuthorizer`** (`/broadcasting/auth`), trong khi `factCheckOkHttpClient` hoàn toàn tách biệt nên không gửi header HMAC sang server Hugging Face.

---

## 8. Hợp đồng REST API, Mã lỗi `403` & Ví dụ Demo Tấn công

### 8.1 Mở rộng JSON Response khi Cấp Token (`200 OK`)

Áp dụng cho `POST /api/login` (khi không bật 2FA), `POST /api/login/2fa-verify`, `POST /api/register`, `POST /api/admin/login`:

```json
{
  "two_factor_required": false,
  "user": {
    "id": 12,
    "name": "Nguyen Van A",
    "email": "user@example.com",
    "two_factor_enabled": true
  },
  "token": "19|xyz123...",
  "signing_key": "8f4b2e19c7d04a6b5f31e2c9a8d7b604112233445566778899aabbccddeeff00"
}
```
*(Lưu ý: Khi `POST /api/login` trả `two_factor_required: true`, **CHƯA** cấp `token` và **CHƯA** cấp `signing_key`; chỉ cấp sau `POST /api/login/2fa-verify` thành công).*

### 8.2 Quy chuẩn Phản hồi Lỗi HMAC (`403 Forbidden`)

Tất cả lỗi vi phạm HMAC đều trả HTTP **`403`** và JSON đồng nhất:

```json
{
  "message": "Chữ ký xác thực request không hợp lệ hoặc dữ liệu đã bị chỉnh sửa.",
  "error_code": "HMAC_INVALID_SIGNATURE",
  "server_time": 1796637605
}
```

| `error_code` | Nguyên nhân kích hoạt | Hành vi phía Android |
| --- | --- | --- |
| `HMAC_MISSING_HEADERS` | Thiếu 1 trong 6 header bắt buộc khi `enforcement=enforce` | Hiển thị thông báo lỗi hệ thống |
| `HMAC_UNSUPPORTED_VERSION` | `X-Signature-Version` khác `"v1"` hoặc `X-Signature-Mode` không hợp lệ | Không retry |
| `HMAC_TIMESTAMP_EXPIRED` | `\|server_time - X-Timestamp\| > 300` giây | Tự động hiệu chỉnh `HmacClockSync` theo `server_time` và retry 1 lần với nonce mới |
| `HMAC_NONCE_REPLAYED` | `X-Nonce` đã được sử dụng trong 360 giây gần nhất | Không tự retry cùng nonce, báo lỗi |
| `HMAC_INVALID_SIGNATURE` | Sai khóa ký, sửa body/query/path/method, hoặc dùng `app` mode kèm Bearer token | Báo lỗi; nếu thiếu `signing_key` cục bộ thì dọn session để đăng nhập lại |

### 8.3 Kịch bản cURL / PowerShell Demo Chặn Tấn công cho Báo cáo

```bash
# Giả sử đã có token & signing_key từ POST /api/login:
# Request hợp lệ gửi tin nhắn:
# CANONICAL = "POST\n/realtime/sendmessage\n\n1796637600\nnonce000000000001\n<sha256_body>"

# Test 1: Sửa 1 ký tự trong body JSON (receiver_id từ 2 -> 99) nhưng giữ nguyên X-Signature cũ
curl -X POST "https://socialappbe-8tjc.onrender.com/realtime/sendmessage" \
  -H "Accept: application/json" \
  -H "Authorization: Bearer <TOKEN>" \
  -H "Content-Type: application/json" \
  -H "X-Signature-Version: v1" \
  -H "X-Signature-Mode: session" \
  -H "X-Timestamp: <VALID_UTC_TS>" \
  -H "X-Nonce: nonce000000000001" \
  -H "X-Content-SHA256: <ORIGINAL_DIGEST>" \
  -H "X-Signature: <ORIGINAL_SIG>" \
  -d '{"receiver_id":99,"content":"Xin chao"}'
# -> HTTP 403 { "error_code": "HMAC_INVALID_SIGNATURE", ... }

# Test 2: Gửi lại đúng 100% gói tin hợp lệ vừa bắn thành công ở lần trước (Replay Attack)
# -> HTTP 403 { "error_code": "HMAC_NONCE_REPLAYED", ... }

# Test 3: Gửi request có Bearer token nhưng xóa sạch header chữ ký X-*
curl -X GET "https://socialappbe-8tjc.onrender.com/api/user" \
  -H "Accept: application/json" \
  -H "Authorization: Bearer <TOKEN>"
# -> HTTP 403 { "error_code": "HMAC_MISSING_HEADERS", ... }
```

---

## 9. Quản trị Rủi ro, Vận hành & Rollback trên Render

### 9.1 Các kịch bản rủi ro vận hành đã kiểm soát

> Các kịch bản sự cố trọng yếu khi chạy `HMAC_ENFORCEMENT=enforce` (nâng cấp từ phiên cũ thiếu `signing_key`, PHP-FPM tiêu thụ `php://input` khi upload `multipart/form-data`, lệch khóa giữa Render `.env` và APK, đồng hồ thiết bị lệch > 5 phút, hoặc cần chạy song song Web chưa ký) đều đã có cổng kiểm soát và cơ chế tự phục hồi tương ứng.

### 9.2 Danh mục Cổng Kiểm soát Vận hành (Operational Gates)

| # | Rủi ro vận hành | Điều kiện kích hoạt | Biện pháp phòng ngừa & Kiểm soát đã cài đặt |
| :-: | --- | --- | --- |
| **1** | **Client ngoài Android (chưa ký HMAC) bị chặn khi `enforce`** | Chế độ `enforce` từ chối mọi request thiếu header `X-*` | Cung cấp công tắc `HMAC_ENFORCEMENT=enforce\|optional\|off` qua `.env` trên Render để chuyển sang `optional` ngay lập tức nếu cần tương thích song song client cũ; mặc định là `enforce`. |
| **2** | **Lệch `Multipart` hoặc `FormBody` digest giữa PHP-FPM và OkHttp** | Truyền ảnh PNG/JPEG hoặc `/broadcasting/auth` form-urlencoded lên Production | Áp dụng chuẩn `multipart-v1` (stream SHA-256) tách biệt với raw digest JSON/`FormBody`; đã nghiệm thu trên cả PHPUnit (kèm `UploadedFile::fake()->image(...)`) lẫn E2E thật. |
| **3** | **Khác biệt `HMAC_APP_SECRET` giữa Render `.env` và APK** | Khai báo `HMAC_APP_SECRET` trên Render không khớp `BuildConfig.HMAC_APP_KEY` | Khóa mặc định trên APK (`app/build.gradle`) và checklist biến môi trường Render đồng bộ dùng cùng chuỗi bí mật; kiểm tra `BuildConfig.java` của cả bản `debug` lẫn `release`. |
| **4** | **Đồng hồ điện thoại lệch > 5 phút khiến request bị từ chối** | Máy thiết bị đặt sai ngày giờ hoặc lệch múi giờ hệ thống | Phản hồi `403 HMAC_TIMESTAMP_EXPIRED` trả kèm `server_time` và header `X-Server-Time`; `HmacSigningInterceptor` tự cập nhật `HmacClockSync` và retry tối đa 1 lần với nonce mới. |
| **5** | **Phiên đăng nhập cũ từ APK Phần 1 chưa có `signing_key`** | User nâng cấp đè APK Phần 2 lên dữ liệu đăng nhập cũ | `HmacSigningInterceptor` nhận diện `hasBearer && sessionSigningKey == null` — không hạ cấp sang `app` mode; khi gặp `403`, gọi `sessionManager.handleGlobalUnauthorized()` dọn sạch phiên để user đăng nhập lại nhận `signing_key`. |

### 9.3 Quy trình Triển khai & Rollback trên Render

1. **Vận hành chuẩn khi deploy Backend lên Render**:
   - [entrypoint.sh](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/docker/entrypoint.sh) tự động chạy `php /var/www/html/artisan migrate --force` khi container khởi động để cập nhật cột `signing_key_encrypted` trên `personal_access_tokens`.
   - Cấu hình Environment Variables trên Render:
     - `HMAC_ENFORCEMENT=enforce`
     - `HMAC_APP_SECRET=<khớp HMAC_APP_KEY của Android>`
2. **Rollback 1 bước không cần sửa code**:
   - Nếu cần tạm nới lỏng cho client chưa hỗ trợ ký số hoặc xử lý khẩn, chỉ cần đổi Environment Variable trên Render sang `HMAC_ENFORCEMENT=optional` (vẫn chặn chữ ký sai nhưng cho qua request không kèm header HMAC) hoặc `HMAC_ENFORCEMENT=off`.

---

## 10. Bản đồ Triển khai Thực tế & Kết quả Nghiệm thu

### 10.1 Bản đồ Mã nguồn Đã Triển khai

| Chặng | Phạm vi đã hoàn thiện | File mã nguồn thực tế |
| --- | --- | --- |
| **Chặng 2A — Backend (`Socail_App`)** | Cấu hình HMAC; migration `signing_key_encrypted`; `HmacSigningService` (RFC 3986 + `multipart-v1` + anti-replay); middleware `VerifyHmacSignature` + `$middlewarePriority`; `AuthSessionService::createSignedToken()`; cập nhật 5 điểm cấp token & `callback.blade.php`; gắn `hmac.verify` cho `auth.php`, `api.php`, `realtime.php`, `BroadcastServiceProvider.php` | [hmac.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/config/hmac.php), [phpunit.xml](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/phpunit.xml), [.env.example](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/.env.example), [2026_12_08_000001_add_signing_key_to_personal_access_tokens_table.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/database/migrations/2026_12_08_000001_add_signing_key_to_personal_access_tokens_table.php), [HmacSigningService.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/app/Services/Security/HmacSigningService.php), [VerifyHmacSignature.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/app/Http/Middleware/VerifyHmacSignature.php), [Kernel.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/app/Http/Kernel.php), [AuthSessionService.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/app/Services/Auth/AuthSessionService.php), [AuthenticatedSessionController.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/app/Http/Controllers/Auth/AuthenticatedSessionController.php), [TwoFactorController.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/app/Http/Controllers/Auth/TwoFactorController.php), [RegisteredUserController.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/app/Http/Controllers/Auth/RegisteredUserController.php), [AdminAuthController.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/app/Http/Controllers/Api/Moderator/AdminAuthController.php), [ThirdAuthenticationController.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/app/Http/Controllers/Auth/ThirdAuthenticationController.php), [callback.blade.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/resources/views/callback.blade.php), [auth.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/routes/auth.php), [api.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/routes/api.php), [realtime.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/routes/realtime.php), [BroadcastServiceProvider.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/app/Providers/BroadcastServiceProvider.php) |
| **Chặng 2B — Android (`appAndroidDetectOoc`)** | Cấu hình `HMAC_APP_KEY`; lưu `signing_key` fail-closed AES-256-GCM trong `SessionManager`; mở rộng `AuthResponse` & `AuthRepository`; tầng ký số `HmacClockSync`, `HmacSigner` (`DigestSink`), `HmacSigningInterceptor`; gắn vào `socialAppOkHttpClient` trong `AppContainer` | [build.gradle](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/appAndroidDetectOoc/app/build.gradle), [AuthResponse.java](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/appAndroidDetectOoc/app/src/main/java/com/socialapp/core/network/dto/AuthResponse.java), [SessionManager.java](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/appAndroidDetectOoc/app/src/main/java/com/socialapp/core/session/SessionManager.java), [AuthRepository.java](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/appAndroidDetectOoc/app/src/main/java/com/socialapp/feature/auth/AuthRepository.java), [HmacClockSync.java](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/appAndroidDetectOoc/app/src/main/java/com/socialapp/core/security/HmacClockSync.java), [HmacSigner.java](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/appAndroidDetectOoc/app/src/main/java/com/socialapp/core/security/HmacSigner.java), [HmacSigningInterceptor.java](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/appAndroidDetectOoc/app/src/main/java/com/socialapp/core/network/HmacSigningInterceptor.java), [AppContainer.java](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/appAndroidDetectOoc/app/src/main/java/com/socialapp/core/di/AppContainer.java) |

### 10.2 Kết quả Kiểm thử Tự động Backend (PHPUnit — `36/36 PASS`)

Kiểm tra cú pháp (`php -l`) đạt `0` lỗi trên toàn bộ `18/18` file PHP tạo mới/chỉnh sửa; chạy từng suite trên PHP 8.2.36 (SQLite `:memory:`):

1. **[HmacRequestSigningTest.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/tests/Feature/HmacRequestSigningTest.php)** — **9/9 PASS** (`4.01s`):
   - `GET /api/posts?sort=hot&q=tin+t%E1%BB%A9c&page=1` chuẩn hóa RFC 3986 qua cả `app` và `session` mode (`200 OK` + `X-Server-Time`).
   - `POST /api/login` (2FA challenge không lộ `signing_key`), `/api/login/2fa-verify` (trả `signing_key` 64-hex lưu mã hóa trong DB), `/realtime/sendmessage` JSON và `/broadcasting/auth` `FormBody` (`200 OK`).
   - `POST /api/image-upload` `multipart-v1` thành công khi digest đúng; đổi ảnh hoặc đổi tên field → `403 HMAC_INVALID_SIGNATURE`.
   - Sửa JSON body, query, path (`/api/posts/1` → `/api/posts/999` bị chặn `403` trước model binding) hoặc method HTTP → `403 HMAC_INVALID_SIGNATURE`.
   - Gửi Bearer token kèm `X-Signature-Mode: app` hoặc gửi `session` không Bearer → `403 HMAC_INVALID_SIGNATURE`.
   - Replay cùng `X-Nonce` → `403 HMAC_NONCE_REPLAYED`; chữ ký rác không làm tiêu hao nonce hợp lệ.
   - `X-Timestamp` lệch > 300s → `403 HMAC_TIMESTAMP_EXPIRED` kèm `server_time` & header `X-Server-Time`.
   - Công tắc `enforce` / `optional` / `off` và route miễn trừ `/api/crawler/sources` hoạt động chính xác.
   - Đổi mật khẩu và `POST /api/logout` thu hồi ngay quyền ký của cặp `token` + `signing_key` cũ.
2. **Hồi quy toàn hệ thống Backend** — **27/27 PASS**:
   - [AuthSecurityHardeningTest.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/tests/Feature/AuthSecurityHardeningTest.php): **9/9 PASS** (`3.48s`)
   - [TwoFactorAuthTest.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/tests/Feature/TwoFactorAuthTest.php): **8/8 PASS** (`6.83s`)
   - [ChatTest.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/tests/Feature/ChatTest.php): **8/8 PASS** (`1.50s`)
   - `Feature/ExampleTest.php`: **1/1 PASS** (`0.39s`) | `Unit/ExampleTest.php`: **1/1 PASS** (`0.02s`)

### 10.3 Kết quả Kiểm thử Bytecode, Build & E2E trên `Pixel_6_Pro`

1. **Đối chiếu chéo bytecode Android ↔ Python (`6/6` khớp từng byte)**:
   - Thực thi trực tiếp `HmacSigner.class` + `HmacClockSync.class` với OkHttp `4.12.0` đối chiếu với script Python độc lập: khớp 100% cho `canonicalPath`, `canonicalQuery` UTF-8 RFC 3986, digest `empty` / `JSON` / `FormBody` / `multipart-v1`, `HMAC-SHA256` và `HmacClockSync`.
2. **Android Build (`appAndroidDetectOoc`)**:
   - Gradle `:app:assembleDebug :app:assembleRelease --no-daemon` bằng JBR 21: **`BUILD SUCCESSFUL`**; xác nhận `BuildConfig.java` của cả bản debug và release trỏ `BASE_URL = https://socialappbe-8tjc.onrender.com` cùng `HMAC_APP_KEY`.
3. **E2E trên máy ảo `Pixel_6_Pro` với Server `HMAC_ENFORCEMENT=enforce` (`5/5` UI Flow + `6/6` Live Attack PASS)**:
   - **UI E2E (`5/5 PASS`)**: Public Feed `app` mode → Đăng nhập 1 bước (xác nhận `encrypted_token` + `encrypted_signing_key` lưu mã hóa trong `SocialAppSession.xml`) → Tìm người dùng & Gửi tin nhắn chat qua `session` mode (khẳng định lưu DB `messages`) → Đăng xuất qua Settings (`/api/logout`, xóa sạch session local) → Đăng nhập 2 bước TOTP & mở bài viết chi tiết thành công.
   - **Live Attack Simulation (`6/6 PASS`)**: Thực thi trực tiếp qua HTTP tới server đang bật `enforce`: Thiếu header (`HMAC_MISSING_HEADERS`), Sửa 1 byte body (`HMAC_INVALID_SIGNATURE`), Phát lại Nonce (`200` → `403 HMAC_NONCE_REPLAYED`), Hạ cấp scope Bearer + `app` (`HMAC_INVALID_SIGNATURE`), Lệch đồng hồ `-600s` (`HMAC_TIMESTAMP_EXPIRED` + `server_time`), và Tái sử dụng token/key sau `/api/logout` (`HMAC_INVALID_SIGNATURE`).
