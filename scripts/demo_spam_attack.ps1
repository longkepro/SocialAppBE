param(
    [string]$BaseUrl = "http://127.0.0.1:8000",
    [string]$Email = "",
    [string]$Password = "Password123!",
    [string]$DeviceId = "demo-spam-device-001"
)

Write-Host "=== DEMO KIEM THU BAO MAT SOCIALAPP ===" -ForegroundColor Cyan
Write-Host "Target: $BaseUrl | X-Device-Id: $DeviceId"

$headers = @{
    "Accept" = "application/json"
    "X-Device-Id" = $DeviceId
    "X-Device-Name" = "Demo-Spam-Runner"
}

if ([string]::IsNullOrWhiteSpace($Email)) {
    $rand = Get-Random -Minimum 1000 -Maximum 9999
    $Email = "demo_spam_$rand@example.com"
    Write-Host "`n[1] Dang ky tai khoan moi: $Email" -ForegroundColor Yellow
    $regBody = @{
        name = "Demo User $rand"
        email = $Email
        password = $Password
        password_confirmation = $Password
    } | ConvertTo-Json
    try {
        $reg = Invoke-RestMethod -Method Post -Uri "$BaseUrl/api/register" -Headers $headers -ContentType "application/json" -Body $regBody
        $token = $reg.access_token
        Write-Host " -> OK! Access Token TTL: $($reg.expires_in)s | Refresh Token: $($reg.refresh_token.Substring(0,12))..." -ForegroundColor Green
    } catch {
        Write-Host " -> Loi dang ky: $($_.Exception.Message)" -ForegroundColor Red
        exit 1
    }
} else {
    Write-Host "`n[1] Dang nhap: $Email" -ForegroundColor Yellow
    $loginBody = @{ email = $Email; password = $Password } | ConvertTo-Json
    $login = Invoke-RestMethod -Method Post -Uri "$BaseUrl/api/login" -Headers $headers -ContentType "application/json" -Body $loginBody
    $token = $login.access_token
    Write-Host " -> OK! Access Token TTL: $($login.expires_in)s" -ForegroundColor Green
}

$authHeaders = $headers.Clone()
$authHeaders["Authorization"] = "Bearer $token"

Write-Host "`n[2] Thu dang bai truoc khi xac thuc Email (Ky vong 403 EMAIL_NOT_VERIFIED):" -ForegroundColor Yellow
$postBody = @{ title = "Spam post"; content_html = "<p>Test</p>"; category_id = 1 } | ConvertTo-Json
try {
    Invoke-RestMethod -Method Post -Uri "$BaseUrl/api/posts" -Headers $authHeaders -ContentType "application/json" -Body $postBody | Out-Null
} catch {
    $resp = $_.ErrorDetails.Message
    Write-Host " -> Bi chan: $resp" -ForegroundColor Green
}

Write-Host "`n[3] Ban spam 15 request lien tiep de kich hoat Rate Limit (429), CAPTCHA (428) va Auto-Ban Device (403):" -ForegroundColor Yellow
for ($i = 1; $i -le 15; $i++) {
    $cmtBody = @{ post_id = 1; content = "Spam comment #$i" } | ConvertTo-Json
    try {
        $res = Invoke-RestMethod -Method Post -Uri "$BaseUrl/api/comments" -Headers $authHeaders -ContentType "application/json" -Body $cmtBody
        Write-Host ("  Req #{0:D2}: 201 Created" -f $i) -ForegroundColor Gray
    } catch {
        $status = [int]$_.Exception.Response.StatusCode
        $msg = $_.ErrorDetails.Message
        Write-Host ("  Req #{0:D2}: HTTP {1} -> {2}" -f $i, $status, $msg) -ForegroundColor Magenta
    }
}
