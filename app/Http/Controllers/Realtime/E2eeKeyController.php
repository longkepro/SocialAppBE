<?php

namespace App\Http\Controllers\Realtime;

use App\Http\Controllers\Controller;
use App\Models\E2eeDeviceKey;
use App\Models\E2eeOneTimePreKey;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class E2eeKeyController extends Controller
{
    /**
     * Đăng ký hoặc cập nhật E2EE prekey bundle cho thiết bị hiện tại.
     */
    public function registerBundle(Request $request): JsonResponse
    {
        if ($unverified = $this->ensureEmailVerified()) {
            return $unverified;
        }

        $validated = $request->validate([
            'device_uid' => 'required|string|max:128',
            'registration_id' => 'required|integer|min:1',
            'identity_key' => 'required|string',
            'signed_prekey_id' => 'required|integer|min:0',
            'signed_prekey' => 'required|string',
            'signed_prekey_signature' => 'required|string',
            'kyber_prekey_id' => 'nullable|integer|min:0',
            'kyber_prekey' => 'nullable|string|required_with:kyber_prekey_id',
            'kyber_prekey_signature' => 'nullable|string|required_with:kyber_prekey_id',
            'one_time_prekeys' => 'nullable|array|max:200',
            'one_time_prekeys.*.key_id' => 'required|integer|min:0',
            'one_time_prekeys.*.public_key' => 'required|string',
        ]);

        $userId = (int) auth()->id();

        $result = DB::transaction(function () use ($userId, $validated): array {
            E2eeDeviceKey::where('user_id', $userId)
                ->where('device_uid', '!=', $validated['device_uid'])
                ->update(['is_active' => false]);

            $deviceKey = E2eeDeviceKey::where('user_id', $userId)
                ->where('device_uid', $validated['device_uid'])
                ->lockForUpdate()
                ->first();

            $bundleAttributes = [
                'registration_id' => (int) $validated['registration_id'],
                'identity_key' => $validated['identity_key'],
                'signed_prekey_id' => (int) $validated['signed_prekey_id'],
                'signed_prekey' => $validated['signed_prekey'],
                'signed_prekey_signature' => $validated['signed_prekey_signature'],
                'kyber_prekey_id' => isset($validated['kyber_prekey_id']) ? (int) $validated['kyber_prekey_id'] : null,
                'kyber_prekey' => $validated['kyber_prekey'] ?? null,
                'kyber_prekey_signature' => $validated['kyber_prekey_signature'] ?? null,
                'is_active' => true,
            ];

            if ($deviceKey) {
                $deviceKey->fill($bundleAttributes);
                $deviceKey->save();
            } else {
                $nextDeviceId = ((int) E2eeDeviceKey::where('user_id', $userId)
                    ->lockForUpdate()
                    ->max('e2ee_device_id')) + 1;

                $deviceKey = E2eeDeviceKey::create(array_merge($bundleAttributes, [
                    'user_id' => $userId,
                    'device_uid' => $validated['device_uid'],
                    'e2ee_device_id' => $nextDeviceId,
                ]));
            }

            $remaining = $this->insertOneTimePreKeysIdempotently(
                (int) $deviceKey->id,
                $validated['one_time_prekeys'] ?? []
            );

            return [
                'e2ee_device_id' => (int) $deviceKey->e2ee_device_id,
                'one_time_prekeys_remaining' => $remaining,
            ];
        });

        return response()->json($result, 200);
    }

    /**
     * Bổ sung danh sách one-time prekeys cho thiết bị đã đăng ký.
     */
    public function replenishPreKeys(Request $request): JsonResponse
    {
        if ($unverified = $this->ensureEmailVerified()) {
            return $unverified;
        }

        $validated = $request->validate([
            'device_uid' => 'required|string|max:128',
            'one_time_prekeys' => 'required|array|min:1|max:200',
            'one_time_prekeys.*.key_id' => 'required|integer|min:0',
            'one_time_prekeys.*.public_key' => 'required|string',
        ]);

        $userId = (int) auth()->id();

        $deviceKey = E2eeDeviceKey::where('user_id', $userId)
            ->where('device_uid', $validated['device_uid'])
            ->first();

        if (! $deviceKey) {
            return response()->json([
                'code' => 'DEVICE_NOT_REGISTERED',
                'message' => 'Thiết bị chưa đăng ký khóa E2EE.',
            ], 404);
        }

        $remaining = DB::transaction(function () use ($deviceKey, $validated): int {
            return $this->insertOneTimePreKeysIdempotently(
                (int) $deviceKey->id,
                $validated['one_time_prekeys']
            );
        });

        return response()->json([
            'e2ee_device_id' => (int) $deviceKey->e2ee_device_id,
            'one_time_prekeys_remaining' => $remaining,
        ], 200);
    }

    /**
     * Trả về số lượng one-time prekeys chưa dùng của thiết bị hiện tại.
     */
    public function preKeyCount(Request $request): JsonResponse
    {
        if ($unverified = $this->ensureEmailVerified()) {
            return $unverified;
        }

        $validated = $request->validate([
            'device_uid' => 'required|string|max:128',
        ]);

        $deviceKey = E2eeDeviceKey::where('user_id', (int) auth()->id())
            ->where('device_uid', $validated['device_uid'])
            ->first();

        if (! $deviceKey) {
            return response()->json([
                'code' => 'DEVICE_NOT_REGISTERED',
                'message' => 'Thiết bị chưa đăng ký khóa E2EE.',
            ], 404);
        }

        $remaining = E2eeOneTimePreKey::where('device_key_id', $deviceKey->id)
            ->whereNull('used_at')
            ->count();

        return response()->json([
            'e2ee_device_id' => (int) $deviceKey->e2ee_device_id,
            'one_time_prekeys_remaining' => $remaining,
        ], 200);
    }

    /**
     * Lấy prekey bundle đang hoạt động của một người dùng và cấp phát tối đa 1 OPK.
     */
    public function fetchPreKeyBundle(Request $request, $userId): JsonResponse
    {
        if ($unverified = $this->ensureEmailVerified()) {
            return $unverified;
        }

        validator(['userId' => $userId], [
            'userId' => 'required|integer|exists:users,id',
        ])->validate();

        $targetUserId = (int) $userId;

        $bundle = DB::transaction(function () use ($targetUserId): ?array {
            $deviceKey = E2eeDeviceKey::where('user_id', $targetUserId)
                ->where('is_active', true)
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->first();

            if (! $deviceKey) {
                return null;
            }

            $oneTimePreKey = E2eeOneTimePreKey::where('device_key_id', $deviceKey->id)
                ->whereNull('used_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if ($oneTimePreKey) {
                $oneTimePreKey->used_at = now();
                $oneTimePreKey->save();
            }

            return [
                'user_id' => (int) $deviceKey->user_id,
                'e2ee_device_id' => (int) $deviceKey->e2ee_device_id,
                'registration_id' => (int) $deviceKey->registration_id,
                'identity_key' => $deviceKey->identity_key,
                'signed_prekey_id' => (int) $deviceKey->signed_prekey_id,
                'signed_prekey' => $deviceKey->signed_prekey,
                'signed_prekey_signature' => $deviceKey->signed_prekey_signature,
                'kyber_prekey_id' => $deviceKey->kyber_prekey_id !== null ? (int) $deviceKey->kyber_prekey_id : null,
                'kyber_prekey' => $deviceKey->kyber_prekey,
                'kyber_prekey_signature' => $deviceKey->kyber_prekey_signature,
                'one_time_prekey' => $oneTimePreKey ? [
                    'key_id' => (int) $oneTimePreKey->key_id,
                    'public_key' => $oneTimePreKey->public_key,
                ] : null,
            ];
        });

        if ($bundle === null) {
            return response()->json([
                'code' => 'E2EE_NOT_ENABLED',
                'message' => 'Người dùng chưa kích hoạt mã hóa đầu cuối.',
            ], 404);
        }

        return response()->json($bundle, 200);
    }

    /**
     * Đảm bảo tài khoản hiện tại đã xác thực email trước khi thao tác E2EE.
     */
    protected function ensureEmailVerified(): ?JsonResponse
    {
        $user = auth()->user();

        if (! $user || $user->email_verified_at == null) {
            return response()->json([
                'code' => 'EMAIL_NOT_VERIFIED',
                'message' => 'Email chưa được xác thực. Vui lòng xác thực email để sử dụng chức năng chat.',
            ], 403);
        }

        return null;
    }

    /**
     * Thêm one-time prekeys idempotent (bỏ qua key_id trùng) và trả về số key chưa dùng còn lại.
     *
     * @param  array<int, array<string, mixed>>  $oneTimePreKeys
     */
    protected function insertOneTimePreKeysIdempotently(int $deviceKeyId, array $oneTimePreKeys): int
    {
        if ($oneTimePreKeys !== []) {
            $now = now();
            $rowsByKeyId = [];

            foreach ($oneTimePreKeys as $preKey) {
                $keyId = (int) $preKey['key_id'];
                if (! isset($rowsByKeyId[$keyId])) {
                    $rowsByKeyId[$keyId] = [
                        'device_key_id' => $deviceKeyId,
                        'key_id' => $keyId,
                        'public_key' => $preKey['public_key'],
                        'used_at' => null,
                        'created_at' => $now,
                    ];
                }
            }

            E2eeOneTimePreKey::query()->insertOrIgnore(array_values($rowsByKeyId));
        }

        return E2eeOneTimePreKey::where('device_key_id', $deviceKeyId)
            ->whereNull('used_at')
            ->count();
    }
}
