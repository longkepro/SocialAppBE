<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class E2eeDeviceKey extends Model
{
    use HasFactory;

    protected $table = 'e2ee_device_keys';

    protected $fillable = [
        'user_id',
        'device_uid',
        'e2ee_device_id',
        'registration_id',
        'identity_key',
        'signed_prekey_id',
        'signed_prekey',
        'signed_prekey_signature',
        'kyber_prekey_id',
        'kyber_prekey',
        'kyber_prekey_signature',
        'is_active',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'e2ee_device_id' => 'integer',
        'registration_id' => 'integer',
        'signed_prekey_id' => 'integer',
        'kyber_prekey_id' => 'integer',
        'is_active' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function oneTimePreKeys(): HasMany
    {
        return $this->hasMany(E2eeOneTimePreKey::class, 'device_key_id');
    }
}
