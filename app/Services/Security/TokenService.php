<?php

namespace App\Services\Security;

use App\Models\RefreshToken;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

class TokenService
{
    /**
     * Issue a new Sanctum access token and refresh token pair.
     */
    public function issueTokenPair(
        User $user,
        ?string $deviceId = null,
        ?string $deviceName = null,
        ?string $ip = null,
        string $tokenName = 'api-token',
        ?string $familyId = null
    ): array {
        $ttlMinutes = max(1, (int) config('sanctum.expiration', 15));
        $refreshDays = max(1, (int) config('sanctum.refresh_expiration_days', 14));
        $signingKey = bin2hex(random_bytes(32));

        $newAccess = $user->createToken($tokenName, ['*']);
        $newAccess->accessToken->forceFill([
            'expires_at' => now()->addMinutes($ttlMinutes),
            'signing_key_encrypted' => Crypt::encryptString($signingKey),
        ])->save();

        $plainRefresh = Str::random(64);

        $refreshRow = RefreshToken::create([
            'user_id' => $user->id,
            'family_id' => $familyId ?? (string) Str::uuid(),
            'token_hash' => hash('sha256', $plainRefresh),
            'access_token_id' => $newAccess->accessToken->id,
            'device_id' => $deviceId,
            'device_name' => $deviceName,
            'ip_address' => $ip,
            'expires_at' => now()->addDays($refreshDays),
        ]);

        if ($deviceId !== null && trim($deviceId) !== '') {
            app(DeviceBanService::class)->recordUserDevice($user->id, trim($deviceId), $deviceName, $ip);
        }

        return [
            'token' => $newAccess->plainTextToken,
            'access_token' => $newAccess->plainTextToken,
            'refresh_token' => $plainRefresh,
            'signing_key' => $signingKey,
            'token_type' => 'Bearer',
            'expires_in' => $ttlMinutes * 60,
            'refresh_model' => $refreshRow,
        ];
    }

    /**
     * Rotate a refresh token with reuse detection and device/ban checks.
     *
     * @throws HttpException
     */
    public function rotateRefreshToken(
        string $plainRefreshToken,
        ?string $deviceId = null,
        ?string $deviceName = null,
        ?string $ip = null
    ): array {
        $hash = hash('sha256', $plainRefreshToken);

        $result = DB::transaction(function () use ($hash, $deviceId, $deviceName, $ip) {
            $stored = RefreshToken::where('token_hash', $hash)->lockForUpdate()->first();

            if (!$stored) {
                return ['err' => ['INVALID_REFRESH_TOKEN', 401]];
            }

            if ($stored->used_at !== null) {
                $this->revokeFamily($stored->family_id);

                return ['err' => ['TOKEN_REUSE_DETECTED', 401]];
            }

            if ($stored->revoked_at !== null || $stored->expires_at->isPast()) {
                return ['err' => ['INVALID_REFRESH_TOKEN', 401]];
            }

            if ($stored->device_id !== null && $deviceId !== null && !hash_equals($stored->device_id, $deviceId)) {
                $this->revokeFamily($stored->family_id);

                return ['err' => ['INVALID_REFRESH_TOKEN', 401]];
            }

            $user = $stored->user;

            if (!$user || $user->is_banned) {
                $this->revokeFamily($stored->family_id);

                return ['err' => ['USER_BANNED', 403]];
            }

            if ($stored->access_token_id) {
                $user->tokens()->where('id', $stored->access_token_id)->delete();
            }

            $pair = $this->issueTokenPair(
                $user,
                $deviceId ?? $stored->device_id,
                $deviceName ?? $stored->device_name,
                $ip,
                'api-token',
                $stored->family_id
            );

            $stored->update([
                'used_at' => now(),
                'replaced_by_id' => $pair['refresh_model']->id,
            ]);

            unset($pair['refresh_model']);

            return ['pair' => $pair];
        });

        if (isset($result['err'])) {
            throw new HttpException($result['err'][1], $result['err'][0]);
        }

        return $result['pair'];
    }

    /**
     * Revoke all access and refresh tokens belonging to a token family.
     */
    public function revokeFamily(string $familyId): void
    {
        $accessTokenIds = RefreshToken::where('family_id', $familyId)
            ->whereNotNull('access_token_id')
            ->pluck('access_token_id')
            ->all();

        if (!empty($accessTokenIds)) {
            DB::table('personal_access_tokens')
                ->whereIn('id', $accessTokenIds)
                ->delete();
        }

        RefreshToken::where('family_id', $familyId)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);
    }

    /**
     * Revoke refresh token family on logout using refresh token, access token id, or device id.
     */
    public function revokeOnLogout(
        User $user,
        ?string $plainRefreshToken = null,
        ?string $deviceId = null,
        ?int $currentAccessTokenId = null
    ): void {
        if ($plainRefreshToken !== null && $plainRefreshToken !== '') {
            $row = RefreshToken::where('token_hash', hash('sha256', $plainRefreshToken))
                ->where('user_id', $user->id)
                ->first();

            if ($row) {
                $this->revokeFamily($row->family_id);

                return;
            }
        }

        if ($currentAccessTokenId !== null) {
            $row = RefreshToken::where('access_token_id', $currentAccessTokenId)
                ->where('user_id', $user->id)
                ->first();

            if ($row) {
                $this->revokeFamily($row->family_id);

                return;
            }
        }

        if ($deviceId !== null && $deviceId !== '') {
            $fids = RefreshToken::where('user_id', $user->id)
                ->where('device_id', $deviceId)
                ->whereNull('revoked_at')
                ->distinct()
                ->pluck('family_id');

            foreach ($fids as $fid) {
                $this->revokeFamily($fid);
            }
        }
    }
}
