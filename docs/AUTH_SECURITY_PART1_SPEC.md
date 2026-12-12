# Đặc tả Chuẩn Bảo mật Hệ thống — Phần 1: Xác thực, Khôi phục & Xác thực 2 yếu tố (2FA — TOTP + Recovery Codes)

- **Phạm vi hệ thống**:
  - **Backend (BE)**: `Socail_App` (Laravel `9.19`, Laravel Sanctum `^3.0`, Socialite `^5.23`, PHP `8.2`, triển khai Docker `php:8.2-fpm-alpine` trên Render).
  - **Android Client**: `appAndroidDetectOoc` (Java 11 + XML ViewBinding, `minSdk 24`, `compileSdk 36`, Retrofit `2.11.0`, OkHttp `4.12.0`, trỏ `BASE_URL = https://socialappbe-8tjc.onrender.com`).
- **Phạm vi 2FA chuẩn hóa**: **TOTP (RFC 6238 — Google Authenticator / Authy / Microsoft Authenticator)** + **Recovery Codes dùng một lần**. *(WebAuthn/Passkeys nằm ngoài phạm vi phiên bản hiện hành).*
- **Tiêu chuẩn tham chiếu**: OWASP Password Storage Cheat Sheet, OWASP ASVS v4.0 (Mục V2 Authentication & V3 Session Management), RFC 6238 (TOTP), RFC 4648 (Base32).
- **Trạng thái tài liệu**: **Chuẩn hệ thống chính thức (As-Built — Đã triển khai & Nghiệm thu trên Backend và Android)**.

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
9. [Quản trị Rủi ro, Vận hành & Rollback trên Render](#9-quản-trị-rủi-ro-vận-hành--rollback-trên-render)
10. [Bản đồ Triển khai Thực tế & Kết quả Nghiệm thu](#10-bản-đồ-triển-khai-thực-tế--kết-quả-nghiệm-thu)

---

## 1. Tổng quan & Mục tiêu Bảo mật

Mục tiêu của Phần 1 là nâng cấp toàn diện bề mặt xác thực (Authentication), quản lý phiên (Session/Token) và khôi phục tài khoản (Account Recovery) từ mức cơ bản lên đạt chuẩn an toàn bảo mật ứng dụng di động:

| Trụ cột | Trước nâng cấp (Baseline) | Chuẩn hệ thống hiện hành (Đã triển khai) |
| --- | --- | --- |
| **Băm mật khẩu & Độ mạnh** | `bcrypt` (`rounds = 10`), thiếu `Password::defaults()`, không rehash | **`Argon2id`** cân đối cho RAM container Render + `Hash::needsRehash()` nâng cấp tự động tài khoản cũ + bắt buộc mật khẩu mạnh |
| **Xác thực 2 yếu tố (2FA)** | Chưa có (`0%`) | **TOTP 6 số (RFC 6238)** có bước Confirm + **8 Recovery Codes** băm một chiều + đăng nhập 2 giai đoạn với `challenge_token` TTL 5 phút lưu trên **Redis** (`TwoFactorChallengeStore`) |
| **Quản lý vòng đời Token** | `sanctum.expiration => null` (vô thời hạn), reset/đổi mật khẩu không xóa token cũ, Android logout chỉ xóa local | Đặt `expiration` hữu hạn (`10080` phút = 7 ngày), thu hồi token khi reset/đổi mật khẩu/logout, đóng bypass OAuth đối với tài khoản bị khóa hoặc bật 2FA *(kèm `signing_key` ở Phần 2)* |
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

### 2.2 Kết quả kiểm tra mã nguồn ban đầu & Giải pháp đã xử lý

| ID | Mức độ | Lỗ hổng / Điểm chưa chuẩn trước đây | Vị trí mã nguồn | Đường khai thác & Tác động | Giải pháp đã triển khai & Kiểm chứng |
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

- **Trạng thái**: Đã chấp thuận & Triển khai (`Accepted / Implemented`)
- **Bối cảnh**: Hệ thống bắt buộc băm mật khẩu bằng **Argon2id** hoặc **bcrypt (kèm salt ngẫu nhiên)** với chi phí tính toán cao. PHP `8.2` (cả môi trường local lẫn Docker `php:8.2-fpm-alpine` trên Render) đã biên dịch sẵn `PASSWORD_ARGON2ID`; tuy nhiên Render giới hạn RAM container (~512 MB cho toàn bộ Nginx + PHP-FPM workers + Queue).
- **Lựa chọn đã cân nhắc**:
  1. `bcrypt` `rounds = 12`: Tốn ít RAM (~4 KB/hash), tương thích 100%, nhưng chống ASIC/GPU kém hơn Argon2id và chưa tận dụng memory-hardness.
  2. `argon2id` mặc định của Laravel (`memory = 65536` KB = 64 MiB, `time = 4`, `threads = 1`): Bảo mật cao, nhưng nếu 8 request đăng nhập/đăng ký chạy đồng thời có thể ngốn `8 x 64 MiB = 512 MiB` RAM → nguy cơ **OOM Kill** container trên Render.
  3. **`argon2id` tinh chỉnh theo OWASP (`memory = 19456` KB = 19 MiB, `time = 3`, `threads = 1`, cấu hình qua biến `.env`) + `Hash::needsRehash()`**: Vượt ngưỡng tối thiểu OWASP (`19 MiB, t=2, p=1`), giữ mức tiêu thụ RAM an toàn cho nhiều worker PHP-FPM đồng thời, đồng thời tự động nâng cấp mọi hash `bcrypt` cũ sang `argon2id` ngay ở lần đăng nhập thành công tiếp theo mà không ép người dùng đổi mật khẩu.
- **Quyết định**: Áp dụng **Phương án 3 (`argon2id` cấu hình via `.env` mặc định `19456` KB / `time=3` / `threads=1` + Progressive Rehash)**.
- **Hệ quả**: An toàn trước cracking bằng GPU, không gây sập RAM trên Render, tương thích 100% tài khoản cũ (`bcrypt`) trong CSDL hiện tại. *(Đã kiểm tra `defined('PASSWORD_ARGON2ID')` trong `Dockerfile` & runtime PHP `8.2`).*

---

### ADR-0002: Triển khai 2FA bằng TOTP (RFC 6238) + 8 Recovery Codes băm một chiều (Không dùng bên thứ 3)

- **Trạng thái**: Đã chấp thuận & Triển khai (`Accepted / Implemented`)
- **Bối cảnh**: Hệ thống cần hỗ trợ 2FA qua Authenticator App, hoạt động độc lập không phụ thuộc mạng email/SMS khi đăng nhập và sử dụng thuận tiện ngay cả khi người dùng mở Google Authenticator trên cùng một thiết bị Android.
- **Lựa chọn đã cân nhắc**:
  1. Cài gói `pragmarx/google2fa-laravel`: Thêm dependency ngoài, cấu trúc dư thừa cho Laravel 9.
  2. Tự cài đặt module **TOTP RFC 6238 thuần PHP (`hash_hmac('sha1', ...)` + Base32 RFC 4648)** gọn trong `App\Services\TwoFactor\TotpService` (dễ kiểm toán toàn bộ thuật toán mật mã học) thay cho package ngoài.
  3. Sinh ảnh QR trên BE vs trả `otpauth://` URI + `secret` để Android tự render QR nội bộ bằng `com.google.zxing:core` kèm nút **Sao chép khóa thiết lập**.
- **Quyết định**:
  - Tự cài `TotpService` chuẩn RFC 6238 (`HMAC-SHA1`, 6 chữ số, chu kỳ `30` giây, sai số đồng hồ `±1` window = `±30s`, chống dùng lại OTP trong cùng time-step bằng cột `two_factor_last_timestep`).
  - Mã hóa `two_factor_secret` trước khi lưu DB bằng `Crypt::encryptString()`.
  - Sinh **8 Recovery Codes** (định dạng `XXXX-XXXX-XXXX` dễ đọc từ nguồn `random_int`), chỉ hiển thị **1 lần duy nhất** lúc xác nhận bật 2FA hoặc tạo lại, và lưu vào DB ở dạng **mảng JSON các mã đã băm bằng `Hash::make()`** (tuyệt đối không lưu bản rõ).
  - BE trả `otpauth_uri` + `secret`, Android render QR nội bộ bằng `com.google.zxing:core` đồng thời cung cấp nút **Copy Secret** & **Mở ứng dụng Authenticator** hỗ trợ sử dụng trên 1 thiết bị.
- **Hệ quả**: Minh bạch 100% về mật mã học, không phụ thuộc Imagick/GD sinh QR trên server Docker.

---

### ADR-0003: Cơ chế Challenge Token tạm thời trên Redis cho Đăng nhập 2 bước & Chính sách Sanctum Token

- **Trạng thái**: Đã chấp thuận & Triển khai (`Accepted / Implemented`)
- **Bối cảnh**:
  1. Nếu cấp Sanctum Bearer token ngay sau bước kiểm tra email + password dù tài khoản đã bật 2FA, kẻ tấn công có thể dùng token đó gọi thẳng `/api/posts` hoặc `/realtime/sendmessage` để lách qua bước nhập OTP.
  2. Dữ liệu `challenge_token` chỉ sống ngắn hạn (`300s`), ghi/xóa tần suất cao theo từng lần đăng nhập; lưu vào bảng MySQL quan hệ sẽ làm phình B-tree index và đòi hỏi dọn rác định kỳ, đồng thời dễ phát sinh race condition nếu không khóa nguyên tử ở tầng cache/DB.
- **Quyết định**:
  1. **Lưu challenge trên Redis qua `TwoFactorChallengeStore`** ([TwoFactorChallengeStore.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/app/Services/TwoFactor/TwoFactorChallengeStore.php), cấu hình tại [two_factor.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/config/two_factor.php)): khi tài khoản có `two_factor_confirmed_at != null` đăng nhập đúng mật khẩu (hoặc qua OAuth), BE **chưa** tạo Sanctum token mà sinh `challenge_token` ngẫu nhiên 64 ký tự hex (`bin2hex(random_bytes(32))`), lưu bản băm `hash('sha256', $challengeToken)` tại key `2fa:challenge:{token_hash}` với native TTL `300s` và `attempts = 0` (tối đa `5` lần thử sai).
  2. **Khóa phân tán & chống giữ TTL vô hạn**: mỗi lượt `POST /api/login/2fa-verify` đi qua `2fa:challenge:lock:{token_hash}`. Khi đúng OTP hoặc Recovery Code, key challenge bị xóa ngay (`forget`) sau khi DB commit; khi nhập sai, `attempts` tăng thêm `1` với TTL còn lại `expires_at - now()` (tuyệt đối không gia hạn mốc hết hạn ban đầu) và xóa key + trả `429` ở lần sai thứ `5`.
  3. **Thu hồi `O(1)` theo user không cần quét `KEYS *`**: lưu bộ đếm thế hệ `2fa:user_epoch:{user_id}` (`TTL = 360s`, bảo vệ bằng `2fa:user_epoch:lock:{user_id}`). Khi đổi/đặt lại mật khẩu, tắt 2FA hoặc phát hiện `is_banned`, `revokeForUser()` tăng epoch lên `+1` để vô hiệu hóa tức thì mọi challenge cũ của user (an toàn kể cả khi tạo challenge mới trong cùng 1 giây).
  4. **Khóa hàng SQL chống OTP Replay**: giữ `DB::transaction` kèm `User::whereKey(...)->lockForUpdate()` khi cập nhật `two_factor_last_timestep` (và khi `confirm`/`disable`) để hai `challenge_token` hợp lệ của cùng một user không thể tiêu thụ trùng cùng một mã OTP trong chu kỳ `30s` hoặc dùng trùng một Recovery Code.
  5. Đặt `sanctum.expiration` mặc định `10080` phút (7 ngày), cấu hình qua `SANCTUM_TOKEN_EXPIRATION_MINUTES`; mọi thao tác đổi/đặt lại mật khẩu gọi `AuthSessionService::revokeAllSessions()`; mọi thao tác `setup` / `disable` / `regenerateRecoveryCodes` bắt buộc `current_password` (trừ OAuth có `password === null`).
- **Hệ quả**: Triệt tiêu hoàn toàn rủi ro dùng token chưa qua 2FA để gọi API nghiệp vụ, loại bỏ bảng tạm khỏi MySQL qua migration [2026_12_08_000002_drop_two_factor_challenges_table.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/database/migrations/2026_12_08_000002_drop_two_factor_challenges_table.php), tự động dọn bộ nhớ theo TTL trên Redis và hỗ trợ fallback `array` khi test PHPUnit (`phpunit.xml`).

---

### ADR-0004: Chống Account Enumeration, Rate-Limit 2 lớp & Hỗ trợ Khôi phục Mật khẩu trên Mobile

- **Trạng thái**: Đã chấp thuận & Triển khai (`Accepted / Implemented`)
- **Bối cảnh**: Cần ngăn chặn dò quét email/trạng thái khóa tài khoản tại `POST /api/forgot-password` và chống brute-force mật khẩu theo hướng xoay nhiều IP.
- **Quyết định**:
  1. `PasswordResetLinkController::store` luôn trả HTTP `200` với thông điệp trung tính (`"Nếu email tồn tại và hợp lệ trong hệ thống, hướng dẫn đặt lại mật khẩu đã được gửi."`), không phân biệt tài khoản có tồn tại hay bị khóa trước khi gửi email (tài khoản bị ban không được gửi mail khôi phục và phản hồi HTTP không làm lộ trạng thái này).
  2. `LoginRequest::authenticateUser()` siết khóa 2 lớp: `5` lần/phút theo `email|ip` **và** `15` lần/15 phút theo riêng `email` (chống brute-force phân tán).
  3. Giữ nguyên hợp đồng `POST /api/forgot-password` + `POST /api/reset-password` (gắn `throttle`), hiển thị hướng dẫn đặt mật khẩu mạnh đồng nhất trên Web và Android.

---

## 4. Thiết kế Cơ sở dữ liệu & Sơ đồ Luồng (Mermaid)

### 4.1 Sơ đồ Quan hệ Thực thể (`erDiagram`) & Kho lưu tạm Redis

```mermaid
erDiagram
    USERS ||--o{ PERSONAL_ACCESS_TOKENS : "owns (Sanctum)"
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

    PERSONAL_ACCESS_TOKENS {
        bigint id PK
        bigint tokenable_id FK
        varchar token UK
        text signing_key_encrypted "Added in Part 2 for HMAC session signing"
        timestamp last_used_at
        timestamp expires_at "7 days TTL via sanctum.expiration"
    }

    PASSWORD_RESETS {
        varchar email
        varchar token "Hashed reset token"
        timestamp created_at "60 min TTL"
    }
```

#### Cấu trúc Key-Value trên Redis (`TwoFactorChallengeStore`)

Phiên thử thách 2FA tạm thời không còn lưu trong CSDL quan hệ mà được quản lý qua `Cache::store(config('two_factor.challenge_store'))` (mặc định `redis` trong Docker/Render, `array` trong PHPUnit):

| Key Pattern | Cấu trúc giá trị | TTL | Mục đích & Đảm bảo an toàn |
| --- | --- | --- | --- |
| `2fa:challenge:{token_hash}` | JSON `{ user_id, provider, attempts, ip_address, user_epoch, issued_at, expires_at }` | `300s` (giữ nguyên `expires_at` gốc khi tăng `attempts`) | Chỉ lưu SHA-256 của `challenge_token`, tự hủy sau 5 phút, xóa ngay khi dùng hoặc chạm 5 lần sai. |
| `2fa:challenge:lock:{token_hash}` | Redis distributed lock (`owner`, timeout `10s`, wait `5s`) | `10s` | Tuần tự hóa các request `2fa-verify` song song trên cùng 1 challenge, chống race condition đếm `attempts` / dùng trùng. |
| `2fa:user_epoch:{user_id}` | Số nguyên `epoch` (mặc định `0` nếu chưa từng thu hồi) | `360s` (tự gia hạn nếu > 0 khi tạo challenge mới) | Thu hồi toàn bộ challenge còn hạn của `user_id` trong `O(1)` mà không phải quét `KEYS *`. |
| `2fa:user_epoch:lock:{user_id}` | Redis distributed lock (`owner`, timeout `10s`, wait `5s`) | `10s` | Tuần tự hóa thao tác đọc/tăng `user_epoch` giữa `create()` và `revokeForUser()`, an toàn ngay cả trong cùng 1 giây. |

### 4.2 Luồng Thiết lập & Xác nhận 2FA (Setup → Confirm)

```mermaid
sequenceDiagram
    actor U as Người dùng (Android App)
    participant BE as Laravel BE (/api/2fa/*)
    participant DB as Database
    participant AuthApp as Authenticator App

    U->>BE: POST /api/2fa/setup (Bearer token + current_password)
    BE->>BE: Hash::check(current_password, user.password)
    alt Xác thực mật khẩu hiện tại
    else Sai mật khẩu
        BE-->>U: 422 Validation Error
    else Đúng mật khẩu
        BE->>BE: Sinh 20-byte random secret -> Base32 (32 ký tự)
        BE->>DB: Lưu two_factor_secret = Crypt::encryptString(secret), confirmed_at = null
        BE-->>U: 200 OK { secret, otpauth_uri }
        U->>U: Render QR bằng ZXing + hiện nút Copy Secret
        U->>AuthApp: Quét QR hoặc dán Secret
        AuthApp-->>U: Hiển thị mã OTP 6 số (chu kỳ 30s)
        U->>BE: POST /api/2fa/confirm (code)
        BE->>BE: Giải mã secret + verify TOTP (±1 window) + chống replay timestep
        alt Xác thực mã OTP đầu tiên
        else OTP không hợp lệ
            BE-->>U: 422 Mã OTP không hợp lệ
        else OTP hợp lệ
            BE->>BE: Sinh 8 Recovery Codes + Hash::make() từng mã
            BE->>DB: Lưu two_factor_confirmed_at = now(), recovery_codes = hashed[]
            BE-->>U: 200 OK { enabled: true, recovery_codes: [8 mã gốc] }
        end
    end
```

### 4.3 Luồng Đăng nhập 2 bước, Tự động Rehash Argon2id & Dự phòng Recovery Code

```mermaid
sequenceDiagram
    actor U as Người dùng (Android App)
    participant BE as Laravel Auth API
    participant Redis as Redis (Challenge TTL)
    participant DB as Database

    U->>BE: POST /api/login (email, password)
    BE->>BE: Rate Limit 2 lớp (email|ip và email)
    BE->>DB: Truy vấn user & kiểm tra Hash::check(password)
    alt Kiểm tra thông tin đăng nhập
    else Sai thông tin hoặc tài khoản bị ban
        BE-->>U: 422 Validation Error (hủy token DB + tăng user_epoch Redis nếu banned)
    else Đúng mật khẩu
        opt Mật khẩu dùng hash bcrypt cũ (Hash::needsRehash == true)
            BE->>DB: Rehash ngay sang Argon2id và lưu DB
        end
        alt Kiểm tra trạng thái kích hoạt 2FA
        else Chưa bật 2FA (two_factor_confirmed_at == null)
            BE->>DB: Tạo token + signing_key_encrypted
            BE-->>U: 200 OK { two_factor_required: false, user, token, signing_key }
            U->>U: Lưu token + signing_key (KeystoreHelper AES-GCM) -> HomeActivity
        else Đã bật 2FA
            BE->>Redis: Khóa user_epoch, tạo 2fa:challenge:{token_hash} (TTL 300s)
            BE-->>U: 200 OK { two_factor_required: true, challenge_token, expires_in: 300 }
            U->>BE: POST /api/login/2fa-verify (challenge_token, code)
            BE->>Redis: Khóa challenge:lock:{token_hash}, kiểm tra TTL & user_epoch
            alt Kiểm tra tính hợp lệ của challenge trên Redis
            else Challenge không tồn tại, hết hạn hoặc đã bị thu hồi
                BE-->>U: 422 Phiên xác thực 2 bước đã hết hạn
            else Challenge còn hiệu lực (attempts < 5)
                BE->>DB: Lock user FOR UPDATE & xác thực TOTP hoặc Recovery Code
                alt Kiểm tra mã OTP hoặc Recovery Code
                else Mã hợp lệ (chưa dùng trong timestep hoặc recovery code đúng)
                    BE->>DB: Cập nhật two_factor_last_timestep / recovery_codes + tạo token & signing_key
                    BE->>Redis: Xóa ngay key 2fa:challenge:{token_hash} (single-use)
                    BE-->>U: 200 OK { user, token, signing_key, recovery_codes_remaining }
                    U->>U: Lưu token + signing_key (KeystoreHelper AES-GCM) -> HomeActivity
                else Mã sai
                    BE->>Redis: Tăng attempts (giữ nguyên expires_at, xóa key & 429 nếu đủ 5 lần)
                    BE-->>U: 422 Mã xác thực không đúng (hoặc 429 quá số lần thử)
                end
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
   - Trong callback `Password::reset(...)`, gọi `AuthSessionService::revokeAllSessions($user)` để thu hồi toàn bộ Sanctum tokens và gọi `TwoFactorChallengeStore::revokeForUser($user->id)` (tăng `user_epoch` trên Redis trong `O(1)`).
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

### 6.2 Migration, Mô hình Dữ liệu & Redis Challenge Store

1. **Migration 1: `add_two_factor_columns_to_users_table`**:
   - `two_factor_secret` (`text`, nullable) — lưu chuỗi `Crypt::encryptString($base32Secret)`.
   - `two_factor_recovery_codes` (`text`, nullable) — lưu chuỗi JSON các bcrypt/argon2id hashes.
   - `two_factor_confirmed_at` (`timestamp`, nullable) — chỉ khác `null` khi user xác nhận xong OTP đầu tiên.
   - `two_factor_last_timestep` (`unsignedBigInteger`, nullable) — timestep hợp lệ gần nhất đã tiêu thụ.
   - Bảo mật JSON: thêm `'two_factor_secret'` và `'two_factor_recovery_codes'` vào `User::$hidden` (tuyệt đối không rò rỉ trong bất kỳ response/resource nào).
   - Helper trên `User`: `hasEnabledTwoFactorAuthentication(): bool` trả `true` khi `two_factor_secret !== null && two_factor_confirmed_at !== null`.
2. **Migration lịch sử & chuyển đổi: `drop_two_factor_challenges_table`**:
   - File `2026_12_07_000002_create_two_factor_challenges_table` được giữ nguyên trong lịch sử migration để bảo toàn khả năng chạy nối tiếp; migration chuyển tiếp [2026_12_08_000002_drop_two_factor_challenges_table.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/database/migrations/2026_12_08_000002_drop_two_factor_challenges_table.php) thực thi `Schema::dropIfExists('two_factor_challenges')` để gỡ bỏ hoàn toàn bảng tạm khỏi CSDL quan hệ.
3. **Redis Challenge Store (`config/two_factor.php` & `TwoFactorChallengeStore`)**:
   - Cấu hình tại [two_factor.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/config/two_factor.php): `challenge_store` (`TWO_FACTOR_CHALLENGE_STORE=redis`), `challenge_ttl_seconds=300`, `max_attempts=5`, `lock_seconds=10`, `lock_wait_seconds=5`, `key_prefix=2fa`.
   - Service [TwoFactorChallengeStore.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/app/Services/TwoFactor/TwoFactorChallengeStore.php) cung cấp `create()`, `withLockedChallenge()`, `recordFailedAttempt()`, `consume()`, `revokeForUser()`, `findActive()` và kiểm tra tường minh `$expiresAt <= Carbon::now()->timestamp` bên cạnh TTL gốc Redis.

### 6.3 Quy tắc bảo vệ Nghiệp vụ 2FA

- **Chưa confirm thì chưa có hiệu lực**: Nếu user bấm `setup` rồi thoát giữa chừng (chưa gọi `confirm`), `two_factor_confirmed_at` vẫn là `null` → lần login sau **không** hỏi OTP, tránh kẹt khóa tài khoản do chưa kịp lưu vào Authenticator App.
- **Step-up Password Confirmation**: `POST /api/2fa/setup`, `POST /api/2fa/disable`, `POST /api/2fa/recovery-codes/regenerate` đều bắt buộc `current_password` (với `Hash::check`). Trong `confirm()` và `disable()`, `TwoFactorController` khóa hàng user bằng `DB::transaction` + `lockForUpdate()` rồi gọi `$user->refresh()`.
- **Tắt 2FA bằng Recovery Code**: Ở màn hình đăng nhập, người dùng nhập Recovery Code hợp lệ vào `POST /api/login/2fa-verify` để vào tài khoản; hệ thống tiêu hủy mã đó và trả `recovery_codes_remaining` để Android cảnh báo nếu còn `<= 2` mã.
- **Khóa Challenge khi thử sai nhiều lần & chống gia hạn TTL**: Mỗi `challenge_token` chỉ được thử sai tối đa `5` lần trong cửa sổ `300s` cố định từ lúc phát hành (`recordFailedAttempt` cập nhật với TTL còn lại `expires_at - now`). Đến lần sai thứ `5`, key `2fa:challenge:{token_hash}` bị xóa ngay khỏi Redis và endpoint trả `429` yêu cầu đăng nhập lại từ đầu.

---

## 7. Hợp đồng REST API Chuẩn

Tất cả endpoint sử dụng `Accept: application/json`, trả JSON UTF-8.

> **Liên kết với Phần 2 ([HMAC_SIGNING_PART2_SPEC.md](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/docs/HMAC_SIGNING_PART2_SPEC.md))**: Kể từ Phần 2, toàn bộ endpoint Auth bên dưới đều được bảo vệ bởi middleware `hmac.verify` (ngoại trừ `GET /api/verify-email/{id}/{hash}` dùng URL `signed` và luồng redirect/callback OAuth trình duyệt), và các endpoint cấp Sanctum token (`login`, `login/2fa-verify`, `register`, `admin/login`, OAuth callback) trả kèm trường **`signing_key`** (64 ký tự hex 256-bit) qua `AuthSessionService::createSignedToken()`.

### 7.1 `POST /api/login` *(Luồng 2 bước)*

- **Xác thực**: Công khai (`hmac.verify`, `guest`, `throttle`: 5/phút theo `email|ip` và 15/15p theo `email`).
- **Request Body**:
  ```json
  {
    "email": "user@example.com",
    "password": "Password@123",
    "remember": true
  }
  ```
- **Response `200 OK` (Trường hợp KHÔNG bật 2FA)**:
  ```json
  {
    "two_factor_required": false,
    "user": { "id": 12, "name": "Nguyen Van A", "email": "user@example.com", "role": "user" },
    "token": "18|abcdef...",
    "signing_key": "8f4b2e19c7d04a6b5f31e2c9a8d7b604112233445566778899aabbccddeeff00"
  }
  ```
- **Response `200 OK` (Trường hợp ĐÃ bật 2FA — CHƯA cấp Sanctum token & `signing_key`)**:
  ```json
  {
    "two_factor_required": true,
    "challenge_token": "9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08",
    "expires_in": 300,
    "message": "Vui lòng nhập mã xác thực 2 yếu tố."
  }
  ```
- **Mã lỗi**: `422` (sai thông tin / tài khoản đang bị ban), `429` (quá số lần thử).

### 7.2 `POST /api/login/2fa-verify`

- **Xác thực**: Công khai (`hmac.verify`, `throttle:10,1` theo IP + kiểm tra tối đa 5 lần sai/challenge).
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
    "signing_key": "8f4b2e19c7d04a6b5f31e2c9a8d7b604112233445566778899aabbccddeeff00",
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
3. **DTOs 2FA (`core/network/dto/`) & Outcome**:
   - `VerifyTwoFactorRequest`, `TwoFactorPasswordRequest`, `TwoFactorCodeRequest`, `TwoFactorDisableRequest`
   - `TwoFactorStatusResponse`, `TwoFactorSetupResponse`, `TwoFactorConfirmResponse`, `TwoFactorDisableResponse`, `TwoFactorRecoveryCodesResponse`
   - `LoginOutcome` (`feature/auth/`), `SettingsViewModel`, `SettingsViewModelFactory` (`feature/settings/`)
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

## 9. Quản trị Rủi ro, Vận hành & Rollback trên Render

### 9.1 Các kịch bản rủi ro vận hành đã kiểm soát

> Các điểm rủi ro trọng yếu trong vận hành (OOM container Render khi bật Argon2id, lệch đồng hồ TOTP thiết bị di động, kẹt phiên khi xoay `APP_KEY`, tương thích tài khoản `bcrypt` cũ) đều đã được xử lý bằng các cổng kiểm soát kỹ thuật bên dưới.

### 9.2 Danh mục Cổng Kiểm soát Vận hành (Operational Gates)

| # | Rủi ro vận hành | Điều kiện kích hoạt | Biện pháp phòng ngừa & Kiểm soát đã cài đặt |
| :-: | --- | --- | --- |
| **1** | **Render Container bị OOM Kill khi bật Argon2id** | `memory = 65536` KB (64 MiB) nhân với nhiều worker PHP-FPM đồng thời vượt ngưỡng RAM gói Render | Sử dụng `ARGON_MEMORY=19456` (19 MiB), `ARGON_TIME=3`, `ARGON_THREADS=1` cấu hình qua `.env`. Kiểm tra `defined('PASSWORD_ARGON2ID')` trong container PHP 8.2. |
| **2** | **Image `php:8.2-fpm-alpine` hoặc tài khoản `bcrypt` cũ không login được** | Đổi driver nhưng thiếu thư viện hoặc kiểm tra sai cơ chế `Hash::check()` | Bảo toàn progressive rehash: tài khoản tạo bằng `Hash::driver('bcrypt')` đăng nhập bình thường và tự nâng cấp lên `$argon2id$` (đã có PHPUnit kiểm chứng). |
| **3** | **Lệch đồng hồ giữa điện thoại Android và Server gây từ chối OTP hợp lệ** | Giờ trên điện thoại thật lệch ~20–30 giây so với UTC NTP | Chấp nhận cửa sổ `±1` timestep (`±30s`), server dùng `time()` UTC (độc lập timezone hiển thị), kiểm chứng đầy đủ timestep `-1`, `0`, `+1` và chống replay cùng timestep. |
| **4** | **Xoay/Mất `APP_KEY` trên Render làm khóa mã hóa DB mất khả năng giải mã** | Lưu `two_factor_secret` *(và `signing_key_encrypted` ở Phần 2)* bằng `Crypt::encryptString()` phụ thuộc `APP_KEY` | **Quy tắc vận hành bất biến**: Giữ `APP_KEY` cố định trên Environment Variables của Render; không thay đổi `APP_KEY` khi chưa có script re-encrypt dữ liệu. |
| **5** | **Client bản cũ không hiểu luồng `challenge_token` 2FA** | APK cũ chưa có màn hình 2FA cố đăng nhập tài khoản đã bật 2FA | Bản APK hiện hành đã tích hợp đầy đủ `VerifyTwoFactorFragment` + kiểm tra an toàn `challenge_token` và `token` null. |
| **6** | **Thiếu extension `phpredis` hoặc Managed Redis chỉ hỗ trợ DB `0`** | Image Docker thiếu `pecl redis` hoặc Upstash/Render Key Value từ chối `SELECT 1` trên cache store | [Dockerfile](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/Dockerfile) biên dịch và kiểm tra `extension_loaded('redis')` ngay lúc build; cấu hình mặc định `REDIS_CLIENT=phpredis`, `REDIS_CACHE_DB=0`, hỗ trợ fallback khẩn cấp `TWO_FACTOR_CHALLENGE_STORE=file` trên node đơn. |

### 9.3 Quy trình Triển khai & Rollback trên Render

- **Quy trình vận hành chuẩn**:
  1. Khi deploy Backend lên Render, [entrypoint.sh](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/docker/entrypoint.sh) (chuẩn line-ending `LF`) tự động thực thi `php /var/www/html/artisan migrate --force` trước khi khởi động `php-fpm` / `nginx` để bảo đảm các cột 2FA trên bảng `users` đồng bộ và bảng tạm `two_factor_challenges` cũ được gỡ bỏ sạch sẽ.
  2. Cấu hình Environment Variables tối thiểu trên Render: `HASH_DRIVER=argon2id`, `ARGON_MEMORY=19456`, `ARGON_TIME=3`, `ARGON_THREADS=1`, `SANCTUM_EXPIRATION_MINUTES=10080`, `REDIS_CLIENT=phpredis`, `REDIS_URL=<Managed Redis URL>`, `REDIS_CACHE_DB=0`, `TWO_FACTOR_CHALLENGE_STORE=redis` và giữ nguyên `APP_KEY`.
- **Quy trình Rollback khẩn (không làm hỏng dữ liệu)**:
  - Nếu sự cố Managed Redis xảy ra trên container đơn node Render: đổi tạm `TWO_FACTOR_CHALLENGE_STORE=file` (không cần sửa code hay deploy lại) để `TwoFactorChallengeStore` dùng local File Cache + File Lock cho tới khi Redis phục hồi.
  - Nếu gặp sự cố tải Argon2id: đổi biến môi trường Render `HASH_DRIVER=bcrypt` (không cần sửa code; mật khẩu mới dùng lại `bcrypt` và tài khoản đã rehash `argon2id` vẫn đăng nhập bình thường).
  - Nếu user mất đồng thời điện thoại và toàn bộ Recovery Code: quản trị viên xác minh danh tính ngoài luồng và đặt lại `two_factor_secret = null`, `two_factor_recovery_codes = null`, `two_factor_confirmed_at = null`, `two_factor_last_timestep = null` trong DB.

---

## 10. Bản đồ Triển khai Thực tế & Kết quả Nghiệm thu

### 10.1 Bản đồ Mã nguồn Đã Triển khai

| Chặng | Phạm vi đã hoàn thiện | File mã nguồn thực tế |
| --- | --- | --- |
| **Chặng 1A — BE** | Cấu hình `argon2id` + Progressive Rehash; `Password::defaults()`; Sanctum expiration `10080` + thu hồi token khi reset/đổi mật khẩu/ban; vá `is_banned` ở OAuth; anti-enumeration `forgot-password`; throttle 2 lớp; auto-migrate Docker | [hashing.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/config/hashing.php), [sanctum.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/config/sanctum.php), [AppServiceProvider.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/app/Providers/AppServiceProvider.php), [AuthSessionService.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/app/Services/Auth/AuthSessionService.php), [AuthenticatedSessionController.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/app/Http/Controllers/Auth/AuthenticatedSessionController.php), [LoginRequest.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/app/Http/Requests/Auth/LoginRequest.php), [PasswordResetLinkController.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/app/Http/Controllers/Auth/PasswordResetLinkController.php), [NewPasswordController.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/app/Http/Controllers/Auth/NewPasswordController.php), [UserProfileController.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/app/Http/Controllers/Api/UserProfileController.php), [ThirdAuthenticationController.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/app/Http/Controllers/Auth/ThirdAuthenticationController.php), [auth.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/routes/auth.php), [ProcessCrawledArticleJob.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/app/Jobs/ProcessCrawledArticleJob.php), [entrypoint.sh](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/docker/entrypoint.sh) |
| **Chặng 1A — Android** | `KeystoreHelper` fail-closed + `SessionManager`; sửa `UserResource.isEmailVerified()`; gọi `POST /api/logout` khi đăng xuất; loại trừ `SocialAppSession` khỏi backup; validation mật khẩu mạnh; tách cleartext cho debug | [KeystoreHelper.java](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/appAndroidDetectOoc/app/src/main/java/com/socialapp/core/security/KeystoreHelper.java), [SessionManager.java](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/appAndroidDetectOoc/app/src/main/java/com/socialapp/core/session/SessionManager.java), [UserResource.java](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/appAndroidDetectOoc/app/src/main/java/com/socialapp/core/network/dto/UserResource.java), [SettingsActivity.java](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/appAndroidDetectOoc/app/src/main/java/com/socialapp/feature/settings/SettingsActivity.java), [SettingsRepository.java](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/appAndroidDetectOoc/app/src/main/java/com/socialapp/feature/settings/SettingsRepository.java), [SettingsViewModel.java](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/appAndroidDetectOoc/app/src/main/java/com/socialapp/feature/settings/SettingsViewModel.java), [RegisterFragment.java](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/appAndroidDetectOoc/app/src/main/java/com/socialapp/feature/auth/RegisterFragment.java), [ResetPasswordFragment.java](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/appAndroidDetectOoc/app/src/main/java/com/socialapp/feature/auth/ResetPasswordFragment.java), [AndroidManifest.xml](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/appAndroidDetectOoc/app/src/main/AndroidManifest.xml), [debug/AndroidManifest.xml](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/appAndroidDetectOoc/app/src/debug/AndroidManifest.xml) |
| **Chặng 1B — BE** | Migrations 2FA + chuyển đổi xóa `two_factor_challenges`; `config/two_factor.php`; `TwoFactorChallengeStore` trên Redis/Cache (TTL, lock, `user_epoch`); `TotpService` (RFC 6238 + Recovery Codes); `TwoFactorController`; `AuthenticatedSessionController`, `AdminAuthController`, `ThirdAuthenticationController` phát hành `challenge_token`; `phpredis` trong Docker | [2026_12_07_000001_add_two_factor_columns_to_users_table.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/database/migrations/2026_12_07_000001_add_two_factor_columns_to_users_table.php), [2026_12_08_000002_drop_two_factor_challenges_table.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/database/migrations/2026_12_08_000002_drop_two_factor_challenges_table.php), [two_factor.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/config/two_factor.php), [User.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/app/Models/User.php), [TwoFactorChallengeStore.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/app/Services/TwoFactor/TwoFactorChallengeStore.php), [TotpService.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/app/Services/TwoFactor/TotpService.php), [TwoFactorController.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/app/Http/Controllers/Auth/TwoFactorController.php), [AdminAuthController.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/app/Http/Controllers/Api/Moderator/AdminAuthController.php), [api.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/routes/api.php), [UserResource.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/app/Http/Resources/UserResource.php), [Dockerfile](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/Dockerfile), [.env.example](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/.env.example), [phpunit.xml](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/phpunit.xml) |
| **Chặng 1B — Android** | `com.google.zxing:core`; DTOs 2FA; `AuthRepository`, `LoginOutcome`, `LoginFragment`, `VerifyTwoFactorFragment`; `TwoFactorSettingsActivity` (QR + Copy Secret + Intent Authenticator + Recovery Codes Dialog) | [libs.versions.toml](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/appAndroidDetectOoc/gradle/libs.versions.toml), [build.gradle](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/appAndroidDetectOoc/app/build.gradle), [SocialAppApiService.java](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/appAndroidDetectOoc/app/src/main/java/com/socialapp/core/network/SocialAppApiService.java), [AuthResponse.java](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/appAndroidDetectOoc/app/src/main/java/com/socialapp/core/network/dto/AuthResponse.java), [AuthRepository.java](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/appAndroidDetectOoc/app/src/main/java/com/socialapp/feature/auth/AuthRepository.java), [LoginOutcome.java](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/appAndroidDetectOoc/app/src/main/java/com/socialapp/feature/auth/LoginOutcome.java), [LoginFragment.java](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/appAndroidDetectOoc/app/src/main/java/com/socialapp/feature/auth/LoginFragment.java), [VerifyTwoFactorFragment.java](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/appAndroidDetectOoc/app/src/main/java/com/socialapp/feature/auth/VerifyTwoFactorFragment.java), [TwoFactorSettingsActivity.java](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/appAndroidDetectOoc/app/src/main/java/com/socialapp/feature/settings/TwoFactorSettingsActivity.java) |

### 10.2 Kết quả Kiểm thử Tự động Backend (PHPUnit — Đã xác minh)

Chạy kiểm thử tự động trên SQLite `:memory:` và `TWO_FACTOR_CHALLENGE_STORE=array` (toàn bộ 6 test suite hồi quy Phần 1 + Phần 2 + Chat đạt **38/38 PASS** sau khi chuyển Challenge Store sang Redis/Cache):

1. **[AuthSecurityHardeningTest.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/tests/Feature/AuthSecurityHardeningTest.php)** — **9/9 PASS**:
   - Băm `argon2id` đúng thông số cấu hình (`memory=19456, time=3, threads=1`) với salt ngẫu nhiên khác nhau giữa các tài khoản.
   - Từ chối `422` với mật khẩu yếu khi đăng ký, đổi mật khẩu và đặt lại mật khẩu.
   - Progressive rehash từ hash `bcrypt` cũ sang `$argon2id$` khi đăng nhập hợp lệ.
   - Đổi mật khẩu thu hồi các token khác nhưng giữ phiên hiện tại; đặt lại mật khẩu thu hồi 100% Sanctum token cũ.
   - Chặn `is_banned` đồng nhất ở login thường, admin login và OAuth callbacks.
   - `POST /api/forgot-password` trả phản hồi trung tính `200` chống account enumeration và bỏ qua user bị ban.
   - Rate-limit 2 lớp chặn đúng theo `email|ip` và theo `email` khi xoay IP; Sanctum token mặc định hết hạn sau `10080` phút.
2. **[TwoFactorAuthTest.php](file:///C:/Users/ADMIN/Desktop/Bai%20tap%20lon/Socail_App/tests/Feature/TwoFactorAuthTest.php)** — **10/10 PASS**:
   - `TotpService` khớp vector chuẩn RFC 6238 Appendix B, kiểm tra cửa sổ lệch `±1` timestep và chặn replay trong cùng timestep.
   - `/api/2fa/setup` khi chưa `/api/2fa/confirm` chưa bật 2FA và không làm lộ secret.
   - `/api/2fa/confirm` từ chối OTP sai, kích hoạt 2FA khi đúng OTP và chỉ lưu bản băm của 8 Recovery Codes trong DB.
   - Tài khoản bật 2FA khi đăng nhập thường / admin login / OAuth chỉ nhận `challenge_token`, không phát sinh Sanctum token cho tới khi `POST /api/login/2fa-verify` thành công.
   - Tiêu thụ đơn lẻ Recovery Code, xóa ngay key challenge và trả `429` ở lần nhập sai thứ 5, và bắt buộc `current_password` khi tạo lại Recovery Codes hoặc tắt 2FA.
   - Thu hồi phiên (`revokeAllSessions`) hoặc tắt 2FA vô hiệu hóa ngay mọi challenge cũ trong `O(1)` qua `user_epoch` mà vẫn giữ challenge mới tạo trong cùng một giây.
   - Sai mã OTP giữ nguyên mốc `expires_at` gốc (không tự động gia hạn TTL) và key lưu trong cache chỉ dùng SHA-256 hash (`2fa:challenge:{token_hash}`), không lưu plaintext token.

### 10.3 Kết quả Nghiệm thu E2E trên máy ảo `Pixel_6_Pro`

1. Xác minh luồng đăng nhập 1 bước & 2 bước (TOTP), thiết lập/xác nhận 2FA, dùng mã khôi phục, thu hồi token phía server khi đăng xuất từ `SettingsActivity`, và lưu trữ mã hóa AES-256-GCM trong `SocialAppSession.xml` (không rò rỉ bản rõ).
2. Toàn bộ luồng Phần 1 tiếp tục vượt qua bài test E2E tích hợp sau khi bổ sung lớp ký số Phần 2 ở chế độ `HMAC_ENFORCEMENT=enforce`.
