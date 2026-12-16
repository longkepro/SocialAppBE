<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class E2eeOneTimePreKey extends Model
{
    use HasFactory;

    protected $table = 'e2ee_one_time_prekeys';

    public $timestamps = false;

    protected $fillable = [
        'device_key_id',
        'key_id',
        'public_key',
        'used_at',
        'created_at',
    ];

    protected $casts = [
        'device_key_id' => 'integer',
        'key_id' => 'integer',
        'used_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    public function deviceKey(): BelongsTo
    {
        return $this->belongsTo(E2eeDeviceKey::class, 'device_key_id');
    }
}
