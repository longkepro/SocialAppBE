# Đặc tả Kỹ thuật & Kế hoạch Triển khai Phần 1: Bảo mật Đăng nhập, Khôi phục & Xác thực 2 yếu tố (2FA — TOTP + Recovery Codes)

- **Phạm vi hệ thống**:
  - **Backend (BE)**: `Socail_App` (Laravel `9.19`, Laravel Sanctum `^3.0`, Socialite `^5.23`, PHP `8.2`, triển khai Docker `php:8.2-fpm-alpine` trên Render).
  - **Android Client**: `appAndroidDetectOoc` (Java 11 + XML ViewBinding, `minSdk 24`, `compileSdk 36`, Retrofit `2.11.0`, OkHttp `4.12.0`, trỏ `BASE_URL = https://socialappbe-8tjc.onrender.com`).
- **Phạm vi 2FA chốt thực hiện**: **TOTP (RFC 6238 — Google Authenticator / Authy / Microsoft Authenticator)** + **Recovery Codes dùng một lần**. *(WebAuthn/Passkeys nằm ngoài phạm vi tài liệu này).*
- **Tiêu chuẩn tham chiếu**: OWASP Password Storage Cheat Sheet, OWASP ASVS v4.0 (Mục V2 Authentication & V3 Session Management), RFC 6238 (TOTP), RFC 4648 (Base32).
- **Trạng thái tài liệu**: Sẵn sàng nghiệm thu thiết kế & phê duyệt triển khai (Chặng 1A → Chặng 1B).

---

## Mục lục

1. [Tổng quan & Mục tiêu Bảo mật](#1-tổng-quan--mục-tiêu-bảo-mật)
2. [Threat Model & Kết quả Audit Thực tế (Red-Team Review)](#2-threat-model--kết-quả-audit-thực-tế-red-team-review)
3. [Quyết định Kiến trúc (ADRs)](#3-quyết-định-kiến-trúc-adrs)
4. [Thiết kế Cơ sở dữ liệu & Sơ đồ Luồng (Mermaid)](#4-thiết-kế-cơ-sở-dữ-liệu--sơ-đồ-luồng-mermaid)
5. [Đặc tả Chặng 1A: Argon2id, Khôi phục & Vá lỗ hổng Đăng nhập](#5-đặc-tả-chặng-1a-argon2id-khôi-phục--vá-lỗ-hổng-đăng-nhập)
6. [Đặc tả Chặng 1B: Xác thực 2 yếu tố (TOTP + Recovery Codes)](#6-đặc-tả-chặng-1b-xác-thực-2-yếu-tố-totp--recovery-codes)
7. [Hợp đồng REST API Chuẩn](#7-hợp-đồng-rest-api-chuẩn)
8. [Đặc tả Android Client (`appAndroidDetectOoc`)](#8-đặc-tả-android-client-appandroiddetectooc)
9. [Phân tích Pre-Mortem & Kế hoạch Rollout / Rollback](#9-phân-tích-pre-mortem--kế-hoạch-rollout--rollback)
10. [Kế hoạch Triển khai Cuốn chiếu & Ma trận Kiểm thử](#10-kế-hoạch-triển-khai-cuốn-chiếu--ma-trận-kiểm-thử)

---

## 1. Tổng quan & Mục tiêu Bảo mật

Mục tiêu của Phần 1 là nâng cấp toàn diện bề mặt xác thực (Authentication), quản lý phiên (Session/Token) và khôi phục tài khoản (Account Recovery) từ mức cơ bản lên đạt chuẩn an toàn bảo mật ứng dụng di động:

| Trụ cột | Hiện trạng quan sát được | Trạng thái đích sau Phần 1 |
| --- | --- | --- |
| **Băm mật khẩu & Độ mạnh** | `bcrypt` (`rounds = 10`), thiếu `Password::defaults()`, không rehash | **`Argon2id`** cân đối cho RAM container Render + `Hash::needsRehash()` nâng cấp tự động tài khoản cũ + bắt buộc mật khẩu mạnh |
| **Xác thực 2 yếu tố (2FA)** | Chưa có (`0%`) | **TOTP 6 số (RFC 6238)** có bước Confirm + **8 Recovery Codes** băm một chiều + đăng nhập 2 giai đoạn với `challenge_token` TTL 5 phút |
| **Quản lý vòng đời Token** | `sanctum.expiration => null` (vô thời hạn), reset/đổi mật khẩu không xóa token cũ, Android logout chỉ xóa local | Đặt `expiration` hữu hạn (`10080` phút = 7 ngày), thu hồi token khi reset/đổi mật khẩu/logout, đóng bypass OAuth đối với tài khoản bị khóa hoặc bật 2FA |
| **Chống dò & Brute-force** | `forgot-password` lộ email/ban, chưa có `throttle` cho register/reset, login rate-limit theo `email\|ip` | Thông báo trung tính ở `forgot-password`, `throttle` riêng từng endpoint auth, khóa kết hợp 2 lớp `email\|ip` + `email` |
| **Bảo mật Client Android** | `KeystoreHelper` fallback plaintext khi lỗi, `isEmailVerified()` hardcode `true`, `allowBackup="true"` | Fail-closed ở `KeystoreHelper`, khôi phục đúng trạng thái verify email, loại trừ session khỏi backup, UI/UX hỗ trợ 2FA cho máy dùng 1 thiết bị |

---

## 2. Threat Model & Kết quả Audit Thực tế (Red-Team Review)

### 2.1 Threat Model

- **Tài sản cần bảo vệ**: Mật khẩu người dùng (`users.password`), Sanctum Personal Access Tokens (`personal_access_tokens`), khóa bí mật 2FA (`two_factor_secret`), mã khôi phục (`two_factor_recovery_codes`), và quyền kiểm soát tài khoản (đặc biệt vai trò `moderator` / `admin` / `superadmin`).
- **Tác nhân đe dọa (Adversaries)**:
  1. **Kẻ tấn công bên ngoài chưa xác thực**: thử brute-force mật khẩu từ nhiều IP, dò email đăng ký hợp lệ, thử đoán mã OTP 6 số, spam API gửi email khôi phục.
  2. **Kẻ sở hữu Sanctum Token bị lộ (hoặc thiết bị cũ bị mất)**: tiếp tục dùng token cũ dù nạn nhân đã đổi mật khẩu, đặt lại mật khẩu, hoặc đăng xuất trên app.
  3. **Người dùng đang bị khóa (`is_banned = true`)**: tìm đường lách kiểm tra ban qua các điểm đăng nhập thay thế (OAuth).
  4. **Kẻ có quyền đọc CSDL bị rò rỉ (Offline Dump)**: cố gắng bẻ khóa mật khẩu hoặc giải mã khóa bí mật 2FA ngoại tuyến.

### 2.2 Các phát hiện thực tế qua kiểm tra mã nguồn

| ID | Mức độ | Lỗ hổng / Điểm chưa chuẩn | Vị trí mã nguồn kiểm chứng | Đường khai thác & Tác động thực tế | Biện pháp vá & Cách kiểm chứng |
| :-: | :-: | --- | --- | --- | --- |
| **F-01** | **CAO** | **Reset & Đổi mật khẩu không thu hồi token cũ; Token sống vĩnh viễn** | `Socail_App/app/Http/Controllers/Auth/NewPasswordController.php` (`L36-42`)<br>`Socail_App/app/Http/Controllers/Api/UserProfileController.php` (`L79-80`)<br>`Socail_App/config/sanctum.php` (`L34`) | Kẻ tấn công chiếm được token của nạn nhân → nạn nhân phát hiện bất thường và đổi mật khẩu hoặc reset mật khẩu → dòng xóa token đang bị comment tắt và `expiration => null` → kẻ tấn công **giữ quyền truy cập vĩnh viễn**. | Gọi `$user->tokens()->delete()` sau `Password::reset`; xóa mọi token khác `currentAccessToken()` khi đổi mật khẩu; đặt `sanctum.expiration = 10080`. Test bằng token cũ nhận `401`. |
| **F-02** | **CAO** | **Đăng nhập OAuth (Google/GitHub) vượt qua kiểm tra `is_banned` (và sẽ bypass 2FA)** | `Socail_App/app/Http/Controllers/Auth/ThirdAuthenticationController.php` (`L29-45`, `L63-79`) | Tài khoản bị ban (`banned_until` ở tương lai) bị `AuthenticatedSessionController` chặn khi login thường (`422 auth.banned`), nhưng đi qua callback Google/GitHub vẫn nhận token hợp lệ. | Tạo `AuthSessionService` dùng chung để kiểm tra `is_banned` (hủy token + báo lỗi) và kiểm tra 2FA cho cả login thường lẫn OAuth. |
| **F-03** | **CAO** | **Android Logout không thu hồi token phía Server** | `appAndroidDetectOoc/.../feature/settings/SettingsActivity.java` (`L93-96`) | User bấm "Đăng xuất" → Android chỉ gọi `sessionManager.logout()` (xóa local) mà không gọi `POST /api/logout` → bản ghi `personal_access_tokens` vẫn hoạt động trên server. | Gọi `POST /api/logout` (best-effort) trước khi xóa session local + ngắt `PusherManager`. |
| **F-04** | **TRUNG BÌNH - CAO** | **Dò email tồn tại (Account Enumeration) & thiếu Rate Limit cho đăng ký/khôi phục** | `Socail_App/app/Http/Controllers/Auth/PasswordResetLinkController.php` (`L29-77`)<br>`Socail_App/routes/auth.php` (`L12-26`) | Gửi `POST /api/forgot-password` với các email bất kỳ: server phân biệt rõ email không tồn tại (`422 passwords.user`), email bị ban (kèm ngày hết ban), và email hợp lệ (`200`). `/register`, `/forgot-password`, `/reset-password` chưa gắn `throttle`. | Luôn trả thông báo trung tính giống nhau ở `forgot-password`; gắn `throttle` cho `/register` (`5,1`), `/forgot-password` (`3,1`), `/reset-password` (`5,1`). |
| **F-05** | **TRUNG BÌNH** | **Chính sách băm mật khẩu chưa đạt Argon2id & thiếu `Password::defaults()`** | `Socail_App/config/hashing.php` (`L18-33`)<br>`Socail_App/app/Providers/AppServiceProvider.php` | Đang dùng `bcrypt` cost `10` (thấp hơn khuyến nghị kháng GPU hiện đại); `Password::defaults()` mặc định chỉ yêu cầu độ dài tối thiểu 8 ký tự (chấp nhận `"12345678"`). | Chuyển driver mặc định sang **`argon2id`** + progressive rehash lúc đăng nhập; cấu hình `Password::defaults()` trong `AppServiceProvider`. |
| **F-06** | **TRUNG BÌNH** | **Rate-limit đăng nhập dễ bị lách bằng xoay IP** | `Socail_App/app/Http/Requests/Auth/LoginRequest.php` (`L81-84`) | `throttleKey()` chỉ băm `email\|ip` (5 lần/phút). Kẻ tấn công đổi IP/proxy có thể thử hàng nghìn mật khẩu lên cùng 1 tài khoản mà không chạm ngưỡng chặn. | Áp dụng khóa kép: `email\|ip` (`5` lần / 60s) **VÀ** `login:email:<sha256>` (`15` lần / 15 phút). |
| **F-07** | **TRUNG BÌNH** | **Fallback lưu plaintext trong Android `KeystoreHelper`, `isEmailVerified()` bị hardcode `true` & cấu hình Backup** | `appAndroidDetectOoc/.../core/security/KeystoreHelper.java` (`L68-83`)<br>`.../dto/UserResource.java` (`L58-60`)<br>`AndroidManifest.xml` (`L21-25`) | 1) Khi Android KeyStore lỗi, `encrypt()` trả về nguyên bản rõ `plainText` và lưu thẳng vào `SharedPreferences`.<br>2) `UserResource.isEmailVerified()` luôn trả `true` làm vô hiệu hóa banner nhắc xác thực email.<br>3) `allowBackup="true"` có thể sao lưu XML session ra ngoài qua `adb backup`/cloud. | `KeystoreHelper` fail-closed (trả `null` / không lưu bản rõ nếu mã hóa thất bại); sửa `isEmailVerified()` kiểm tra đúng `emailVerifiedAt`/`emailVerified`; loại trừ `SocialAppSession` khỏi `backup_rules.xml` & `data_extraction_rules.xml`. |
| **F-08** | **TRUNG BÌNH** | **Chưa có 2FA (TOTP + Recovery Codes)** | Toàn bộ BE & Android | Lộ mật khẩu đồng nghĩa mất toàn quyền tài khoản ngay lập tức (kể cả Admin/Moderator). | Triển khai đầy đủ Chặng 1B bên dưới. |

---

## 3. Quyết định Kiến trúc (ADRs)

### ADR-0001: Chọn Argon2id với cấu hình bộ nhớ cân đối cho Render + Progressive Rehash

- **Trạng thái**: Đề xuất (chờ duyệt)
- **Bối cảnh**: Yêu cầu bắt buộc băm mật khẩu bằng **Argon2id** hoặc **bcrypt (kèm salt ngẫu nhiên)** với chi phí tính toán cao. PHP cục bộ (`8.2.12`) đã hỗ trợ `PASSWORD_ARGON2ID`; Render chạy Docker `php:8.2-fpm-alpine` với tài nguyên RAM giới hạn (thường 512 MB trên gói cơ bản cho toàn bộ Nginx + PHP-FPM workers + Queue).
- **Lựa chọn đã cân nhắc**:
  1. `bcrypt` `rounds = 12`: Tốn ít RAM (~4 KB/hash), tương thích 100%, nhưng chống ASIC/GPU kém hơn Argon2id và chưa tận dụng memory-hardness.
  2. `argon2id` mặc định của Laravel (`memory = 65536` KB = 64 MiB, `time = 4`, `threads = 1`): Bảo mật cao, nhưng nếu 8 request đăng nhập/đăng ký chạy đồng thời có thể ngốn `8 x 64 MiB = 512 MiB` RAM → nguy cơ **OOM Kill** container trên Render.
  3. **`argon2id` tinh chỉnh theo OWASP (`memory = 19456` KB = 19 MiB, `time = 2..3`, `threads = 1`, cấu hình qua biến `.env`) + `Hash::needsRehash()`**: Vượt ngưỡng tối thiểu OWASP (`19 MiB, t=2, p=1`), giữ mức tiêu thụ RAM an toàn cho nhiều worker PHP-FPM đồng thời, đồng thời tự động nâng cấp mọi hash `bcrypt` cũ sang `argon2id` ngay ở lần đăng nhập thành công tiếp theo mà không ép người dùng đổi mật khẩu.
- **Quyết định**: Chọn **Phương án 3 (`argon2id` cấu hình via `.env` mặc định `19456` KB / `time=3` / `threads=1` + Progressive Rehash)**.
- **Hệ quả**: An toàn trước cracking bằng GPU, không gây sập RAM trên Render, tương thích 100% tài khoản cũ (`bcrypt`) trong CSDL hiện tại. *(Gate bắt buộc: kiểm tra `defined('PASSWORD_ARGON2ID')` trong container Alpine trước khi bật mặc định).*

---

### ADR-0002: Triển khai 2FA bằng TOTP (RFC 6238) + 8 Recovery Codes băm một chiều (Không dùng bên thứ 3)

- **Trạng thái**: Đề xuất (chờ duyệt)
- **Bối cảnh**: Yêu cầu hỗ trợ 2FA qua Authenticator App. Hệ thống cần hoạt động không phụ thuộc mạng email/SMS khi đăng nhập và chạy được ngay cả khi người dùng mở Google Authenticator trên chính thiết bị Android đang cài app.
- **Lựa chọn đã cân nhắc**:
  1. Cài gói `pragmarx/google2fa-laravel`: Thêm dependency ngoài, cấu trúc dư thừa cho Laravel 9.
  2. Tự cài đặt module **TOTP RFC 6238 thuần PHP (`hash_hmac('sha1', ...)` + Base32 RFC 4648)** gọn trong `App\Services\TwoFactor\TotpService` (khoảng 120 dòng, dễ audit toàn bộ thuật toán cho đồ án ATBM) **HOẶC** dùng `spomky-labs/otphp` / `pragmarx/google2fa`.
  3. Sinh ảnh QR SVG/PNG trên BE vs trả `otpauth://` URI + `secret` để Android tự render QR bằng `com.google.zxing:core` + nút **Sao chép khóa thiết lập**.
- **Quyết định**:
  - Tự cài `TotpService` chuẩn RFC 6238 (SHA-1, 6 chữ số, chu kỳ `30` giây, sai số đồng hồ `±1` window = `±30s`, chống dùng lại OTP trong cùng time-step bằng `two_factor_last_used_at`).
  - Mã hóa `two_factor_secret` trước khi lưu DB bằng `Crypt::encryptString()`.
  - Sinh **8 Recovery Codes** (định dạng `XXXX-XXXX-XXXX` dễ đọc từ nguồn `random_int`), chỉ hiển thị **1 lần duy nhất** lúc xác nhận bật 2FA hoặc tạo lại, và lưu vào DB ở dạng **mảng JSON các mã đã băm bằng `Hash::make()`** (tuyệt đối không lưu bản rõ).
  - BE trả `otpauth_uri` + `secret` (kèm `masked_secret`), Android render QR nội bộ bằng `com.google.zxing:core` đồng thời cung cấp nút **Copy Secret** & **Mở ứng dụng Authenticator** cho trường hợp test chỉ có 1 điện thoại (Redmi Note 7).
- **Hệ quả**: Minh bạch 100% về mật mã học (dễ trình bày và kiểm thử từng bước HMAC-SHA1 trong TOTP), không phụ thuộc Imagick/GD QR trên server Docker.

---

### ADR-0003: Cơ chế Challenge Token tạm thời cho Đăng nhập 2 bước & Chính sách Sanctum Token

- **Trạng thái**: Đề xuất (chờ duyệt)
- **Bối cảnh**: `AuthenticatedSessionController::store` hiện cấp ngay Sanctum Bearer token khi đúng email + password. Nếu bật 2FA mà vẫn trả token (dù gắn flag `pending_2fa`) thì kẻ tấn công chỉ cần lấy token đó gọi thẳng `/api/posts` hoặc `/realtime/sendmessage` để lách qua bước nhập OTP.
- **Quyết định**:
  1. Tạo bảng `two_factor_challenges`: khi tài khoản có `two_factor_confirmed_at != null` đăng nhập đúng mật khẩu (hoặc qua OAuth), BE **chưa** tạo Sanctum token mà tạo 1 `challenge_token` ngẫu nhiên 64 ký tự (`bin2hex(random_bytes(32))`), lưu bản băm `hash('sha256', $challengeToken)` với `expires_at = now()->addMinutes(5)` và `attempts = 0` (tối đa 5 lần thử sai).
  2. Chỉ khi `POST /api/login/2fa-verify` xác thực đúng TOTP hoặc Recovery Code mới đánh dấu `consumed_at`, xóa challenge và cấp Sanctum token.
  3. Đặt `sanctum.expiration` mặc định `10080` phút (7 ngày), có thể chỉnh qua `SANCTUM_TOKEN_EXPIRATION_MINUTES`.
  4. Mọi thao tác thay đổi mật khẩu (Reset/Update Password) bắt buộc thu hồi token cũ; mọi thao tác quản trị 2FA nhạy cảm (Setup / Disable / Regenerate Recovery Codes) yêu cầu nhập lại `current_password` (trừ tài khoản tạo từ OAuth chưa từng có mật khẩu — xử lý riêng nếu `password === null`).
- **Hệ quả**: Triệt tiêu hoàn toàn rủi ro dùng token chưa qua 2FA để gọi API nghiệp vụ.

---

### ADR-0004: Chống Account Enumeration, Rate-Limit 2 lớp & Hỗ trợ Khôi phục Mật khẩu trên Mobile

- **Trạng thái**: Đề xuất (chờ duyệt)
- **Bối cảnh**: Hiện `POST /api/forgot-password` làm lộ sự tồn tại và trạng thái khóa của email; Android `ResetPasswordFragment` cần nhập token reset 64 ký tự hoặc nhận deep link `socialapp://reset-password`.
- **Quyết định**:
  1. `PasswordResetLinkController::store` luôn trả HTTP `200` với thông điệp trung tính (`"Nếu địa chỉ email hợp lệ tồn tại trong hệ thống, chúng tôi đã gửi hướng dẫn đặt lại mật khẩu."`), không phân biệt tài khoản có tồn tại hay bị khóa trước khi gửi email (tài khoản bị ban vẫn không được gửi link reset, nhưng phản hồi HTTP không tiết lộ thông tin này cho kẻ dò quét).
  2. `LoginRequest::authenticate()` siết khóa 2 lớp: `5` lần/phút theo `email|ip` **và** `15` lần/15 phút theo riêng `email` (chống brute-force phân tán).
  3. Trên email đặt lại mật khẩu / API reset tương thích mobile: giữ nguyên `POST /api/forgot-password` + `POST /api/reset-password` (có `throttle`), đồng thời cải thiện notification email để hiển thị rõ mã/token sao chép nhanh hoặc deep link mở thẳng `AuthActivity` trên Android mà không phá vỡ Web Frontend hiện có.

---

## 4. Thiết kế Cơ sở dữ liệu & Sơ đồ Luồng (Mermaid)

### 4.1 Sơ đồ Quan hệ Thực thể (`erDiagram`)

```mermaid
erDiagram
    USERS ||--o{ PERSONAL_ACCESS_TOKENS : "owns (Sanctum)"
    USERS ||--o{ TWO_FACTOR_CHALLENGES : "initiates"
    USERS ||--o| PASSWORD_RESETS : "requests"

    USERS {
        bigint id PK
        varchar name
        varchar email UK
        varchar password "Argon2id hash (nullable for OAuth)"
        timestamp email_verified_at
        timestamp banned_until
        text two_factor_secret "Encrypted Base32 via Crypt"
        text two_factor_recovery_codes "JSON array of Hash::make codes"
        timestamp two_factor_confirmed_at "Null until first OTP verified"
        bigint two_factor_last_timestep "Replay guard (int floor(time/30))"
    }

    TWO_FACTOR_CHALLENGES {
        bigint id PK
        bigint user_id FK
        varchar token_hash UK "SHA-256 of 64-char challenge token"
        varchar provider "password | google | github"
        tinyint attempts "Max 5 failed attempts"
        timestamp expires_at "Now + 5 minutes"
        timestamp consumed_at "Single-use lock"
        varchar ip_address
        timestamp created_at
    }

    PERSONAL_ACCESS_TOKENS {
        bigint id PK
        bigint tokenable_id FK
        varchar token UK
        timestamp last_used_at
        timestamp expires_at "Null or created_at + expiration"
    }

    PASSWORD_RESETS {
        varchar email
        varchar token "Hashed reset token"
        timestamp created_at "60 min TTL"
    }
```

### 4.2 Luồng Thiết lập & Xác nhận 2FA (Setup → Confirm)

```mermaid
sequenceDiagram
    actor U as Người dùng (Android)
    participant A as Auth/Settings UI
    participant BE as Laravel BE (/api/2fa/*)
    participant DB as MySQL DB
    participant AuthApp as Google Authenticator

    U->>A: Chọn "Bật xác thực 2 yếu tố" + nhập mật khẩu hiện tại
    A->>BE: POST /api/2fa/setup (Bearer token + current_password)
    BE->>BE: Hash::check(current_password, user.password)
    alt Sai mật khẩu
        BE-->>A: 422 Validation Error
    else Đúng mật khẩu
        BE->>BE: Sinh 20-byte random secret -> Base32 (32 ký tự)
        BE->>DB: Lưu two_factor_secret = Crypt::encryptString(secret), confirmed_at = null
        BE-->>A: 200 OK { secret, otpauth_uri }
        A->>A: Tạo ảnh QR bằng ZXing + hiện nút Copy Secret
        U->>AuthApp: Quét QR hoặc dán Secret
        AuthApp-->>U: Hiển thị mã OTP 6 số (mỗi 30s)
        U->>A: Nhập OTP 6 số đầu tiên để kích hoạt
        A->>BE: POST /api/2fa/confirm (code)
        BE->>BE: Giải mã secret + verify TOTP (±1 window) + chống replay timestep
        alt OTP sai
            BE-->>A: 422 Mã OTP không hợp lệ
        else OTP đúng
            BE->>BE: Sinh 8 Recovery Codes + Hash::make() từng mã
            BE->>DB: Lưu two_factor_confirmed_at = now(), recovery_codes = hashed[]
            BE-->>A: 200 OK { confirmed: true, recovery_codes: [8 mã gốc] }
            A-->>U: Hiện màn hình lưu 8 mã khôi phục (chỉ hiện 1 lần)
        end
    end
```

### 4.3 Luồng Đăng nhập 2 bước, Tự động Rehash Argon2id & Dự phòng Recovery Code

```mermaid
sequenceDiagram
    actor U as Người dùng (Android)
    participant A as LoginActivity / Verify2FA
    participant BE as Laravel BE
    participant DB as Database

    U->>A: Nhập Email + Mật khẩu
    A->>BE: POST /api/login (email, password)
    BE->>BE: Rate Limit 2 lớp (email|ip và email)
    BE->>DB: Kiểm tra mật khẩu bằng Hash::check()
    alt Sai thông tin hoặc tài khoản bị ban
        BE-->>A: 422 Validation Error (hủy token nếu banned)
    else Đúng mật khẩu
        alt Hash::needsRehash(user.password) == true (bcrypt cũ)
            BE->>DB: Rehash ngay sang Argon2id và lưu DB
        end
        alt Chưa bật 2FA (two_factor_confirmed_at == null)
            BE-->>A: 200 OK { two_factor_required: false, user, token }
            A->>A: Lưu token (KeystoreHelper AES-GCM) -> HomeActivity
        else Đã bật 2FA
            BE->>DB: Tạo bản ghi two_factor_challenges (SHA-256 token, TTL 5 phút)
            BE-->>A: 200 OK { two_factor_required: true, challenge_token, expires_in: 300 }
            A-->>U: Chuyển màn hình nhập OTP 6 số (hoặc tab "Dùng mã khôi phục")
            U->>A: Nhập mã OTP / Recovery Code
            A->>BE: POST /api/login/2fa-verify (challenge_token, code)
            BE->>DB: Kiểm tra challenge (còn hạn, attempts < 5, chưa consumed)
            alt Mã OTP hợp lệ (và chưa dùng trong timestep) HOẶC khớp Recovery Code
                BE->>DB: Đánh dấu consumed_at (+ xóa recovery code đã dùng nếu dùng khôi phục)
                BE-->>A: 200 OK { user, token, recovery_codes_remaining }
                A->>A: Lưu token (KeystoreHelper) -> HomeActivity
            else Mã sai
                BE->>DB: Tăng attempts (+1)
                BE-->>A: 422 Mã xác thực không đúng (hoặc 429 nếu hết 5 lượt)
            end
        end
    end
```

### 4.4 Luồng Khôi phục mật khẩu, Chống Enumeration & Thu hồi Token

```mermaid
flowchart TD
    Start(["User chọn Quên mật khẩu trên Android"]) --> RateCheck{"Kiểm tra throttle POST /api/forgot-password"}
    RateCheck -->|"Vượt ngưỡng"| TooMany["429 Too Many Requests"]
    RateCheck -->|"Hợp lệ"| Lookup["Tìm User theo email"]
    Lookup --> BanOrMissing{"Email không tồn tại hoặc User bị ban?"}
    BanOrMissing -->|"Có"| NeutralResp["Trả 200 OK với thông điệp trung tính (KHÔNG gửi mail, KHÔNG lộ trạng thái)"]
    BanOrMissing -->|"Không"| SendMail["Tạo reset token (TTL 60p) và gửi Email hướng dẫn"]
    SendMail --> NeutralResp
    NeutralResp --> ResetStep["User nhập email, token, mật khẩu mới và xác nhận"]
    ResetStep --> ResetValidate{"Kiểm tra Password::defaults() và token hợp lệ?"}
    ResetValidate -->|"Không hợp lệ"| ResetErr["422 Validation Error"]
    ResetValidate -->|"Hợp lệ"| SavePass["Cập nhật password Argon2id và xóa remember_token"]
    SavePass --> RevokeAll["Thu hồi 100% Sanctum token cũ ($user tokens delete)"]
    RevokeAll --> Done(["200 OK: Yêu cầu đăng nhập lại trên mọi thiết bị"])
```

---

## 5. Đặc tả Chặng 1A: Argon2id, Khôi phục & Vá lỗ hổng Đăng nhập

### 5.1 Băm mật khẩu Argon2id & Chính sách mật khẩu (`Socail_App`)

1. **Cấu hình `config/hashing.php`**:
   ```php
   'driver' => env('HASH_DRIVER', 'argon2id'),
   'argon' => [
       'memory' => (int) env('ARGON_MEMORY', 19456), // 19 MiB (chuẩn OWASP, an toàn RAM Render)
       'threads' => (int) env('ARGON_THREADS', 1),
       'time' => (int) env('ARGON_TIME', 3),
   ],
   ```
   - Mọi vị trí hiện dùng `Hash::make(...)` (`RegisteredUserController`, `NewPasswordController`, `UserProfileController`) và `bcrypt(...)` (`ProcessCrawledArticleJob`) đều tự động dùng driver `argon2id` kèm salt ngẫu nhiên 16 bytes do libsodium/PHP sinh. *(Đổi `bcrypt(...)` trong `ProcessCrawledArticleJob.php` thành `Hash::make(Str::random(32))` thay cho `rand(1000, 9999)`).*
2. **Progressive Rehash khi đăng nhập (`AuthenticatedSessionController::store`)**:
   - Ngay sau `$request->authenticate()`:
     ```php
     $user = $request->user();
     if (!$user->is_banned && Hash::needsRehash($user->password)) {
         $user->forceFill([
             'password' => Hash::make($request->input('password')),
         ])->save();
     }
     ```
   - Yêu cầu: Tài khoản đăng ký bằng `bcrypt` trước đây vẫn đăng nhập thành công (`Hash::check` tự đọc tiền tố `$2y$`), và ngay lập tức được nâng cấp lên tiền tố `$argon2id$` trong DB.
3. **Siết độ mạnh mật khẩu trong `AppServiceProvider::boot()`**:
   ```php
   Password::defaults(function () {
       $rule = Password::min(8)
           ->mixedCase()
           ->numbers()
           ->symbols();
       return app()->isProduction() ? $rule->uncompromised() : $rule;
   });
   ```
   *(Lưu ý: Trên `production` Render, `->uncompromised()` gọi HIBP k-anonymity API — bọc hoặc đánh giá timeout để không làm treo đăng ký nếu Render chậm mạng ngoài; ít nhất bắt buộc `min(8)->mixedCase()->numbers()->symbols()` ở mọi môi trường và đồng bộ thông báo lỗi rõ ràng tiếng Việt trên Android).*

### 5.2 Quản lý vòng đời Sanctum Token & Thu hồi phiên

1. **`config/sanctum.php`**:
   - Đổi `'expiration' => (int) env('SANCTUM_EXPIRATION_MINUTES', 10080),` (7 ngày).
2. **`NewPasswordController::store`**:
   - Trong callback `Password::reset(...)`, thêm `$user->tokens()->delete();` và hủy toàn bộ `two_factor_challenges` còn hiệu lực của user đó.
3. **`UserProfileController::updatePassword`**:
   - Bỏ comment dòng xóa token và giữ lại tối đa token hiện tại (hoặc thu hồi toàn bộ token khác):
     ```php
     $currentTokenId = optional($request->user()->currentAccessToken())->id;
     if ($currentTokenId) {
         $user->tokens()->where('id', '!=', $currentTokenId)->delete();
     } else {
         $user->tokens()->delete();
     }
     ```
4. **Android `SettingsActivity.java` / `SettingsRepository.java`**:
   - Khi người dùng xác nhận "Đăng xuất", gọi `apiService.logout()` ở background (timeout ngắn hoặc callback `finally`) để thu hồi bản ghi token hiện tại trên Server, đồng thời xóa trắng session local (`sessionManager.logout()`), dừng `PusherManager`, và đóng activity quay về luồng chưa đăng nhập.

### 5.3 Vá OAuth Bypass, Anti-Enumeration & Rate Limit 2 lớp

1. **Chặn tài khoản bị khóa ở OAuth (`ThirdAuthenticationController`)**:
   - Tách helper kiểm tra `$user->is_banned` dùng chung giữa `AuthenticatedSessionController` và `ThirdAuthenticationController`: nếu `$user->is_banned`, gọi `$user->tokens()->delete()` và trả về view/JSON lỗi `banned` thay vì cấp token.
   - Khi tài khoản OAuth đã bật 2FA (`two_factor_confirmed_at != null`), trả `two_factor_required = true` + `challenge_token` thay vì cấp Sanctum token thẳng trong `callback`.
2. **Chống Account Enumeration (`PasswordResetLinkController::store`)**:
   - Khi `$user` không tồn tại hoặc `$user->is_banned`: **không** gọi `Password::sendResetLink(...)`, **không** trả lỗi `422` lộ sự tồn tại hay ngày hết hạn ban; trả đồng nhất:
     `HTTP 200`: `{ "message": "Nếu email tồn tại và hợp lệ trong hệ thống, hướng dẫn đặt lại mật khẩu đã được gửi." }`
3. **Rate Limit (`routes/auth.php` & `LoginRequest.php`)**:
   - `routes/auth.php`: gắn `throttle:5,1` cho `/register` và `/reset-password`; `throttle:3,1` cho `/forgot-password`; `throttle:10,1` cho `/login/2fa-verify`.
   - `LoginRequest.php`: kiểm tra **cả 2 bucket** RateLimiter:
     - Bucket 1 (theo IP + email): `Str::lower($email) . '|' . $ip` — tối đa **5 lần / 60 giây**.
     - Bucket 2 (theo email độc lập với IP): `'login-email:' . sha1(Str::lower($email))` — tối đa **15 lần / 15 phút**.

### 5.4 Hardening phía Android Client

1. **`KeystoreHelper.java`**:
   - Loại bỏ fallback trả về `plainText` khi `KeyStore` hoặc `Cipher` ném ngoại lệ (`encrypt()` trả `null` và ghi log lỗi, `decrypt()` trả `null`).
   - Cập nhật `SessionManager.java`: nếu `encryptedToken == null` (mã hóa thất bại), không ghi plaintext xuống `SharedPreferences`; giữ token trong RAM phiên hiện tại (hoặc báo lỗi khởi tạo bảo mật) thay vì lưu lộ token ở disk.
2. **`UserResource.java`**:
   - Sửa `isEmailVerified()` từ `return true;` sang:
     ```java
     public boolean isEmailVerified() {
         if (emailVerified != null) {
             return emailVerified;
         }
         return emailVerifiedAt != null && !emailVerifiedAt.trim().isEmpty();
     }
     ```
3. **Backup Rules (`app/src/main/res/xml/backup_rules.xml` & `data_extraction_rules.xml`)**:
   - Loại trừ `<exclude domain="sharedpref" path="SocialAppSession.xml" />` để khóa phiên đã mã hóa không bị sao lưu ra cloud/ADB backup.
4. **Hỗ trợ HTTPS trên Release**:
   - Chuyển `android:usesCleartextTraffic` về `false` ở bản mặc định (`AndroidManifest.xml`), chỉ giữ `true` ở `src/debug/AndroidManifest.xml` nếu cần test local `http://10.0.2.2:8000/`.

---

## 6. Đặc tả Chặng 1B: Xác thực 2 yếu tố (TOTP + Recovery Codes)

### 6.1 Thông số Mật mã học Chuẩn RFC 6238 (`TotpService`)

| Tham số | Giá trị chuẩn | Ghi chú kỹ thuật |
| --- | --- | --- |
| Độ dài Secret | **20 bytes** (`160 bits`) từ `random_bytes(20)` | Mã hóa **Base32 (RFC 4648)** không padding `=` → 32 ký tự `A-Z2-7` |
| Thuật toán băm | **`HMAC-SHA1`** | Tương thích 100% Google Authenticator, Authy, Microsoft Authenticator |
| Chu kỳ bước thời gian (`T0`, `X`) | `T0 = 0`, `X = 30` giây | `timestep = floor(unixTimestamp / 30)` |
| Số chữ số OTP | **6 chữ số** (`modulo 10^6`, pad `'0'` đầu) | Dynamic Truncation chuẩn RFC 4226 / RFC 6238 |
| Sai số đồng hồ (`window`) | `±1` bước (`-1, 0, +1`, tức `±30s`) | Bảo vệ khi đồng hồ thiết bị lệch nhẹ so với server UTC |
| Chống Replay Attack | Lưu `two_factor_last_timestep` trong DB | Nếu OTP khớp ở bước `t` mà `t <= user->two_factor_last_timestep` → **từ chối** |
| So sánh OTP | `hash_equals($expected, $input)` | Chống Timing Side-Channel Attack |
| OTPauth URI | `otpauth://totp/SocialApp:{email}?secret={SECRET}&issuer=SocialApp&algorithm=SHA1&digits=6&period=30` | URL-encode chuẩn phần `label` & `issuer` |
| Recovery Codes | **8 mã**, mỗi mã `12` ký tự chia 3 nhóm (`XXXX-XXXX-XXXX`) từ bảng chữ số không nhầm lẫn (`23456789ABCDEFGHJKLMNPQRSTUVWXYZ`) | Sinh qua `random_int()`, lưu dưới dạng JSON mảng `Hash::make($normalizedCode)`, xóa ngay mã khỏi mảng sau khi sử dụng 1 lần (`$remaining`) |

### 6.2 Migration & Mô hình Dữ liệu mới

1. **Migration 1: `add_two_factor_columns_to_users_table`**:
   - `two_factor_secret` (`text`, nullable) — lưu chuỗi `Crypt::encryptString($base32Secret)`.
   - `two_factor_recovery_codes` (`text`, nullable) — lưu chuỗi JSON các bcrypt/argon2id hashes.
   - `two_factor_confirmed_at` (`timestamp`, nullable) — chỉ khác `null` khi user xác nhận xong OTP đầu tiên.
   - `two_factor_last_timestep` (`unsignedBigInteger`, nullable) — timestep hợp lệ gần nhất đã tiêu thụ.
   - Bảo mật JSON: thêm `'two_factor_secret'` và `'two_factor_recovery_codes'` vào `User::$hidden` (tuyệt đối không rò rỉ trong bất kỳ response/resource nào).
   - Helper trên `User`: `hasEnabledTwoFactorAuthentication(): bool` trả `true` khi `two_factor_secret !== null && two_factor_confirmed_at !== null`.
2. **Migration 2: `create_two_factor_challenges_table`**:
   - `id`, `user_id` (`foreignId()->constrained()->cascadeOnDelete()`), `token_hash` (`string(64)->unique()`), `provider` (`string(20)` mặc định `'password'`), `attempts` (`unsignedTinyInteger()->default(0)`), `expires_at` (`timestamp`), `consumed_at` (`timestamp()->nullable()`), `ip_address` (`string(45)->nullable()`), `timestamps()`.

### 6.3 Quy tắc bảo vệ Nghiệp vụ 2FA

- **Chưa confirm thì chưa có hiệu lực**: Nếu user bấm `setup` rồi thoát giữa chừng (chưa gọi `confirm`), `two_factor_confirmed_at` vẫn là `null` → lần login sau **không** hỏi OTP, tránh kẹt khóa tài khoản do chưa kịp lưu vào Authenticator App.
- **Step-up Password Confirmation**: `POST /api/2fa/setup`, `POST /api/2fa/disable`, `POST /api/2fa/recovery-codes/regenerate` đều bắt buộc `current_password` (với `Hash::check`).
- **Tắt 2FA bằng Recovery Code**: Ở màn hình đăng nhập, người dùng nhập Recovery Code hợp lệ vào `POST /api/login/2fa-verify` để vào tài khoản; hệ thống tiêu hủy mã đó và trả `recovery_codes_remaining` để Android cảnh báo nếu còn `<= 2` mã.
- **Khóa Challenge khi thử sai nhiều lần**: Mỗi `challenge_token` chỉ được thử sai tối đa `5` lần. Đến lần sai thứ 5, challenge bị vô hiệu hóa (`consumed_at = now()`) và trả `429` yêu cầu đăng nhập lại từ đầu.

---

## 7. Hợp đồng REST API Chuẩn

Tất cả endpoint sử dụng `Accept: application/json`, trả JSON UTF-8.

### 7.1 `POST /api/login` *(Cập nhật luồng 2 bước)*

- **Xác thực**: Công khai (`guest`, `throttle: 5/phút theo email|ip` và `15/15p theo email`).
- **Request Body**:
  ```json
  {
    "email": "user@example.com",
    "password": "Password@123",
    "remember": true
  }
  ```
- **Response `200 OK` (Trường hợp KHÔNG bật 2FA — giữ tương thích client)**:
  ```json
  {
    "two_factor_required": false,
    "user": { "id": 12, "name": "Nguyen Van A", "email": "user@example.com", "role": "user" },
    "token": "18|abcdef..."
  }
  ```
- **Response `200 OK` (Trường hợp ĐÃ bật 2FA — CHƯA cấp Sanctum token)**:
  ```json
  {
    "two_factor_required": true,
    "challenge_token": "9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08",
    "expires_in": 300,
    "message": "Vui lòng nhập mã xác thực 2 yếu tố."
  }
  ```
- **Mã lỗi**: `422` (sai thông tin / tài khoản đang bị ban), `429` (quá số lần thử).

### 7.2 `POST /api/login/2fa-verify` *(Mới)*

- **Xác thực**: Công khai (`throttle:10,1` theo IP + kiểm tra tối đa 5 lần sai/challenge).
- **Request Body** (`code` chấp nhận OTP 6 chữ số hoặc Recovery Code `XXXX-XXXX-XXXX`):
  ```json
  {
    "challenge_token": "9f86d081884c7d659a2feaa0c55ad015...",
    "code": "482910"
  }
  ```
- **Response `200 OK`**:
  ```json
  {
    "user": { "id": 12, "name": "Nguyen Van A", "email": "user@example.com", "two_factor_enabled": true },
    "token": "19|xyz123...",
    "used_recovery_code": false,
    "recovery_codes_remaining": 8
  }
  ```
- **Mã lỗi**:
  - `422`: Challenge không hợp lệ/đã hết hạn (`"Phiên xác thực 2 bước đã hết hạn. Vui lòng đăng nhập lại."`) hoặc OTP/recovery code sai.
  - `429`: Đã thử sai quá 5 lần (`"Bạn đã nhập sai quá số lần quy định. Vui lòng đăng nhập lại."`).

### 7.3 `GET /api/2fa/status` *(Mới)*

- **Xác thực**: `auth:sanctum` (`Bearer token`).
- **Response `200 OK`**:
  ```json
  {
    "enabled": true,
    "confirmed_at": "2026-12-07T01:15:00.000000Z",
    "recovery_codes_remaining": 8
  }
  ```

### 7.4 `POST /api/2fa/setup` *(Mới)*

- **Xác thực**: `auth:sanctum`, `throttle:5,1`.
- **Request Body**:
  ```json
  {
    "current_password": "Password@123"
  }
  ```
- **Response `200 OK`**:
  ```json
  {
    "secret": "JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP",
    "otpauth_uri": "otpauth://totp/SocialApp:user%40example.com?secret=JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP&issuer=SocialApp&algorithm=SHA1&digits=6&period=30",
    "message": "Quét mã QR hoặc sao chép khóa bí mật vào ứng dụng Authenticator, sau đó nhập mã 6 số để xác nhận."
  }
  ```
- **Mã lỗi**: `401` (chưa đăng nhập), `422` (sai `current_password` hoặc tài khoản đã bật 2FA sẵn).

### 7.5 `POST /api/2fa/confirm` *(Mới)*

- **Xác thực**: `auth:sanctum`, `throttle:10,1`.
- **Request Body**:
  ```json
  {
    "code": "123456"
  }
  ```
- **Response `200 OK`**:
  ```json
  {
    "enabled": true,
    "recovery_codes": [
      "ABCD-2345-EFGH",
      "JKLM-6789-NPQR",
      "..."
    ],
    "message": "Đã kích hoạt xác thực 2 yếu tố. Hãy lưu trữ các mã khôi phục này ở nơi an toàn."
  }
  ```
- **Mã lỗi**: `422` (chưa gọi `/api/2fa/setup` hoặc OTP 6 số không đúng).

### 7.6 `POST /api/2fa/disable` *(Mới)*

- **Xác thực**: `auth:sanctum`, `throttle:5,1`.
- **Request Body**:
  ```json
  {
    "current_password": "Password@123",
    "code": "654321"
  }
  ```
- **Response `200 OK`**:
  ```json
  {
    "enabled": false,
    "message": "Đã tắt xác thực 2 yếu tố."
  }
  ```
- **Mã lỗi**: `422` (sai mật khẩu hiện tại hoặc sai OTP/recovery code).

### 7.7 `POST /api/2fa/recovery-codes/regenerate` *(Mới)*

- **Xác thực**: `auth:sanctum`, `throttle:3,5` (3 lần / 5 phút).
- **Request Body**:
  ```json
  {
    "current_password": "Password@123"
  }
  ```
- **Response `200 OK`**:
  ```json
  {
    "recovery_codes": [
      "WXYZ-2345-ABCD",
      "..."
    ],
    "message": "Đã tạo bộ 8 mã khôi phục mới. Toàn bộ mã cũ đã bị vô hiệu hóa."
  }
  ```

### 7.8 Ví dụ kiểm thử nhanh bằng cURL

```bash
# 1) Đăng nhập bước 1 (trả về challenge_token nếu user bật 2FA)
curl -X POST "https://socialappbe-8tjc.onrender.com/api/login" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -d '{"email":"user@example.com","password":"Password@123"}'

# 2) Xác thực bước 2 lấy Sanctum Bearer token
curl -X POST "https://socialappbe-8tjc.onrender.com/api/login/2fa-verify" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -d '{"challenge_token":"<CHALLENGE_TOKEN>","code":"123456"}'
```

---

## 8. Đặc tả Android Client (`appAndroidDetectOoc`)

### 8.1 Tầng Security & Network

1. **`KeystoreHelper.java`**: Xóa đường fallback trả `plainText`; hàm `encrypt` trả `null` nếu thất bại; `SessionManager` chỉ ghi disk khi mã hóa thành công.
2. **`AuthResponse.java` & `UserResource.java`**:
   - Mở rộng `AuthResponse`: bổ sung `two_factor_required` (`boolean`), `challenge_token` (`String`), `expires_in` (`Integer`), `recovery_codes_remaining` (`Integer`).
   - Mở rộng `UserResource`: sửa `isEmailVerified()` đọc đúng `emailVerified`/`emailVerifiedAt`, thêm `@SerializedName("two_factor_enabled") public Boolean twoFactorEnabled`.
3. **DTOs 2FA mới (`core/network/dto/`)**:
   - `VerifyTwoFactorRequest`, `TwoFactorPasswordRequest`, `TwoFactorCodeRequest`, `TwoFactorDisableRequest`
   - `TwoFactorStatusResponse`, `TwoFactorSetupResponse`, `TwoFactorConfirmResponse`, `TwoFactorRecoveryCodesResponse`
4. **`SocialAppApiService.java`**:
   - Khai báo 6 endpoint: `login2faVerify`, `getTwoFactorStatus`, `setupTwoFactor`, `confirmTwoFactor`, `disableTwoFactor`, `regenerateRecoveryCodes`.
5. **Logout chuẩn trong `SettingsActivity.java`**:
   - Gọi `POST /api/logout` thu hồi token server trước khi xóa session cục bộ.

### 8.2 Tầng UI & Trải nghiệm 1 thiết bị (Single-Device Friendly)

1. **`LoginFragment.java` & `VerifyTwoFactorFragment.java` (mới trong `feature/auth/`)**:
   - Khi `POST /api/login` trả `two_factor_required = true`, chuyển sang `VerifyTwoFactorFragment` mang `challenge_token` + đồng hồ đếm ngược 5 phút (`expires_in`).
   - Cho phép chuyển đổi mượt giữa chế độ **Mã OTP 6 số** và **Mã khôi phục (`XXXX-XXXX-XXXX`)**.
   - Nếu `recovery_codes_remaining <= 2`, hiển thị SnackBar/Dialog nhắc tạo lại bộ mã khôi phục trong phần Cài đặt.
2. **`TwoFactorSettingsActivity.java` (mở từ mục mới trong `SettingsActivity.java`)**:
   - Xem trạng thái Bật/Tắt + số mã khôi phục còn lại.
   - Luồng **Bật 2FA**: nhập mật khẩu hiện tại → hiển thị ảnh **QR Code** (tạo trực tiếp trên Android bằng `com.google.zxing:core`) + **Khóa thiết lập Base32 có nút Sao chép** + nút **Mở ứng dụng Authenticator** (`Intent(Intent.ACTION_VIEW, Uri.parse(otpauthUri))` để dùng ngay trên cùng điện thoại) → ô nhập mã 6 số xác nhận → Dialog hiển thị 8 Recovery Codes kèm nút **Sao chép tất cả** (chặn đóng nhầm trước khi xác nhận đã lưu).
   - Luồng **Tạo lại mã khôi phục** và **Tắt 2FA**: đều có dialog xác nhận mật khẩu hiện tại (và OTP/recovery code khi tắt).
3. **Validation mật khẩu phía Client (`RegisterFragment`, `ResetPasswordFragment`, `SettingsActivity`)**:
   - Hiển thị hướng dẫn rõ ràng trước khi bấm gửi: tối thiểu 8 ký tự, gồm chữ hoa, chữ thường, số và ký tự đặc biệt để giảm lỗi 422 từ BE.

---

## 9. Phân tích Pre-Mortem & Kế hoạch Rollout / Rollback

### 9.1 Kịch bản giả lập thất bại (Pre-Mortem Framing)

> *"Giả sử vào ngày phát hành bản cập nhật Phần 1 lên Render, quá trình triển khai bị lỗi: container Render crash OOM khi nhiều user đăng nhập, người dùng cũ không đăng nhập được hoặc phải hỗ trợ khẩn cấp vì kẹt OTP."*

### 9.2 Top 5 đường gây lỗi & Cổng phòng ngừa bắt buộc (Prevention Gates)

| # | Rủi ro thất bại | Điều kiện kích hoạt | Yêu cầu phòng ngừa & Cổng kiểm tra trước khi ship (Ship Gate) |
| :-: | --- | --- | --- |
| **1** | **Render Container bị OOM Kill khi bật Argon2id** | `memory = 65536` KB (64 MiB) nhân với nhiều worker PHP-FPM đồng thời vượt ngưỡng RAM gói Render | **Gate**: Dùng `ARGON_MEMORY=19456` (19 MiB), `ARGON_TIME=3`, `ARGON_THREADS=1` cấu hình qua `.env`. Kiểm tra `php -r "defined('PASSWORD_ARGON2ID')"` trong Dockerfile khi build. |
| **2** | **Image `php:8.2-fpm-alpine` thiếu libargon2 hoặc tài khoản `bcrypt` cũ không login được** | Đổi driver nhưng thiếu thư viện hệ thống hoặc kiểm tra sai cơ chế `Hash::check()` | **Gate**: Thêm kiểm tra lúc deploy trên container Alpine; viết PHPUnit test chứng minh user tạo bằng `Hash::driver('bcrypt')->make(...)` đăng nhập thành công qua `Hash::driver('argon2id')` và tự rehash. |
| **3** | **Lệch đồng hồ giữa điện thoại Android và Server gây từ chối OTP hợp lệ** | Giờ trên điện thoại thật lệch ~20–30 giây so với UTC NTP | **Gate**: Chấp nhận cửa sổ `±1` timestep (`±30s`), bắt buộc server dùng `time()` UTC (độc lập timezone hiển thị), viết unit test kiểm tra timestep `-1`, `0`, `+1` và từ chối replay cùng timestep. |
| **4** | **Xoay/Mất `APP_KEY` trên Render làm toàn bộ `two_factor_secret` không giải mã được** | Lưu secret mã hóa bằng `Crypt::encryptString()` phụ thuộc `APP_KEY` mà không ghi chú backup | **Gate**: Ghi chú rõ trong checklist vận hành Render **tuyệt đối không đổi `APP_KEY`** khi chưa giải mã/re-encrypt, và luôn giữ `APP_KEY` cố định trên Environment Variables của Render. |
| **5** | **Deploy BE `2FA` + `expiration` trước làm app Android bản cũ không hiểu `challenge_token`** | User dùng APK cũ cố đăng nhập tài khoản đã bật 2FA → nhận `200 OK` không có `token` gây kẹt hoặc crash | **Gate Rollout**: Deploy BE trước nhưng chỉ kích hoạt UI 2FA sau khi phát hành APK mới (bản APK cũ chưa có UI bật 2FA nên người dùng chỉ có thể bật 2FA từ bản APK mới hoặc web đã nâng cấp); thêm kiểm tra null an toàn cho `token` trên Android. |

### 9.3 Chiến lược Rollout & Rollback an toàn

- **Thứ tự Rollout**:
  1. Tạo nhánh git checkpoint trước khi sửa cả BE và Android.
  2. Triển khai & chạy đủ PHPUnit test ở local cho **BE Chặng 1A + 1B**, push lên repo để Render chạy `php artisan migrate --force`.
  3. Xác minh các biến `.env` trên Render: `HASH_DRIVER=argon2id`, `ARGON_MEMORY=19456`, `ARGON_TIME=3`, `SANCTUM_EXPIRATION_MINUTES=10080`.
  4. Triển khai & build APK **Android Chặng 1A + 1B**, cài đặt kiểm tra thực tế trên Redmi Note 7 + Google Authenticator.
- **Kế hoạch Rollback nhanh (không làm hỏng dữ liệu)**:
  - Nếu gặp sự cố tải Argon2id: chỉ cần đổi biến môi trường Render `HASH_DRIVER=bcrypt` (không cần sửa code, mật khẩu mới sẽ quay lại bcrypt và mật khẩu đã là Argon2id vẫn đăng nhập bình thường).
  - Nếu user mất điện thoại lẫn Recovery Code: Admin xử lý khẩn qua Artisan/Admin command đặt lại `two_factor_secret = null, two_factor_recovery_codes = null, two_factor_confirmed_at = null` cho user sau khi xác minh danh tính ngoài luồng.

---

## 10. Kế hoạch Triển khai Cuốn chiếu & Ma trận Kiểm thử

### 10.1 Lộ trình Triển khai Đề xuất

| Chặng | Phạm vi công việc chính | File chính tác động |
| --- | --- | --- |
| **Chặng 1A — BE** | Cấu hình `argon2id` + Progressive Rehash; `Password::defaults()`; Sanctum expiration `10080` + thu hồi token khi reset/đổi mật khẩu; vá `is_banned` ở OAuth; anti-enumeration `forgot-password`; throttle 2 lớp | `config/hashing.php`, `config/sanctum.php`, `app/Providers/AppServiceProvider.php`, `AuthenticatedSessionController.php`, `LoginRequest.php`, `PasswordResetLinkController.php`, `NewPasswordController.php`, `UserProfileController.php`, `ThirdAuthenticationController.php`, `routes/auth.php`, `ProcessCrawledArticleJob.php` |
| **Chặng 1A — Android** | Sửa `KeystoreHelper` fail-closed + `SessionManager`; sửa `UserResource.isEmailVerified()`; gọi `POST /api/logout` khi đăng xuất; loại trừ session khỏi `backup_rules.xml`; cập nhật validation mật khẩu mạnh | `KeystoreHelper.java`, `SessionManager.java`, `UserResource.java`, `SettingsActivity.java`, `SettingsRepository.java`, `RegisterFragment.java`, `ResetPasswordFragment.java`, `AndroidManifest.xml`, `backup_rules.xml`, `data_extraction_rules.xml` |
| **Chặng 1B — BE** | 2 Migrations 2FA; `TotpService` (RFC 6238 + Recovery Codes); `TwoFactorController`; cập nhật `AuthenticatedSessionController` & `ThirdAuthenticationController` phát hành `challenge_token` | `database/migrations/*two_factor*`, `app/Models/User.php`, `app/Services/TwoFactor/TotpService.php`, `app/Http/Controllers/Auth/TwoFactorController.php`, `AuthenticatedSessionController.php`, `routes/auth.php`, `routes/api.php`, `app/Http/Resources/UserResource.php` |
| **Chặng 1B — Android** | Thêm `com.google.zxing:core`; DTOs & APIs 2FA; `VerifyTwoFactorFragment`; `TwoFactorSettingsActivity` (QR + Copy Secret + Intent Authenticator + Recovery Codes Dialog); nối vào `SettingsActivity` | `gradle/libs.versions.toml`, `app/build.gradle`, `SocialAppApiService.java`, DTOs mới, `LoginFragment.java`, `VerifyTwoFactorFragment.java`, `TwoFactorSettingsActivity.java`, `SettingsActivity.java`, `AndroidManifest.xml`, layouts & strings |

### 10.2 Ma trận Kiểm thử Tự động BE (PHPUnit Feature Tests)

Khi triển khai code, bắt buộc chạy và pass **100%** các test case dưới đây:

1. **`AuthSecurityHardeningTest.php`**:
   - Mật khẩu đăng ký/đổi/reset được băm bằng thuật toán `argon2id` (chuỗi hash bắt đầu bằng `$argon2id$`), không lưu bản rõ và dùng salt ngẫu nhiên khác nhau cho 2 user cùng mật khẩu.
   - Mật khẩu yếu (`"12345678"`, thiếu chữ hoa/số/ký tự đặc biệt) bị từ chối `422`.
   - User có hash `bcrypt` cũ đăng nhập thành công và mật khẩu tự động được rehash sang `$argon2id$` trong DB.
   - Đổi mật khẩu hoặc reset mật khẩu thu hồi toàn bộ Sanctum token cũ (gọi `/api/user` bằng token cũ trả `401`).
   - User bị `banned_until` ở tương lai bị chặn cả khi đăng nhập thường lẫn qua OAuth callback.
   - `POST /api/forgot-password` trả phản hồi giống hệt nhau (`200`) cho email tồn tại, email bị ban và email không tồn tại (chống enumeration).
   - Rate-limit login chặn đúng khi thử sai 5 lần cùng IP và khi thử sai 15 lần đổi nhiều IP cho cùng 1 email.
2. **`TwoFactorAuthTest.php`**:
   - `TotpService` sinh mã đúng theo vector chuẩn RFC 6238, giải mã được từ `two_factor_secret` đã mã hóa trong DB.
   - Gọi `/api/2fa/setup` nhưng chưa gọi `/api/2fa/confirm` → đăng nhập vẫn chưa bắt 2FA.
   - Gọi `/api/2fa/confirm` với OTP sai → `422`; với OTP đúng → `200` + trả 8 Recovery Codes và DB chỉ lưu bản băm (`!str_contains($rawDbValue, $plainCode)`).
   - Tài khoản đã bật 2FA gọi `POST /api/login` → trả `two_factor_required = true`, `token = null`, KHÔNG tạo dòng mới trong `personal_access_tokens`.
   - Cùng 1 mã OTP chỉ dùng được **1 lần** trong cùng khung 30 giây (replay attack bị trả `422`).
   - Dùng Recovery Code hợp lệ đăng nhập thành công, số recovery code còn lại giảm còn 7, dùng lại mã cũ lần 2 bị từ chối `422`.
   - Nhập sai OTP 5 lần cho cùng `challenge_token` → khóa challenge (`429`).
   - Tắt 2FA hoặc tạo lại Recovery Codes sai `current_password` → bị từ chối `422`.

### 10.3 Checklist Nghiệm thu Thực tế trên Redmi Note 7

1. Đăng ký tài khoản mới bằng mật khẩu mạnh → vào Cài đặt kiểm tra hiển thị trạng thái xác thực email thực tế (không còn bị luôn `true`).
2. Vào **Cài đặt → Xác thực 2 yếu tố (2FA)** → nhập mật khẩu → bấm **Sao chép khóa thiết lập** (hoặc mở Google Authenticator ngay trên Redmi Note 7) → nhập mã 6 số xác nhận bật → lưu lại 8 mã khôi phục hiển thị 1 lần.
3. Bấm **Đăng xuất** → kiểm tra token cũ bị thu hồi trên server → đăng nhập lại → kiểm tra app chuyển qua màn hình **Xác thực 2 bước** → nhập mã từ Google Authenticator để vào Trang chủ và mở tab **Tin nhắn**.
4. Thử đăng nhập lại bằng **1 mã khôi phục** → vào được app và mã đã dùng không thể tái sử dụng.
