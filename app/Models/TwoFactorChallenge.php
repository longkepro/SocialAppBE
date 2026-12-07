<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TwoFactorChallenge extends Model
{
    /**
     * Mass-assignable attributes for short-lived 2FA login challenges.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'user_id',
        'token_hash',
        'provider',
        'attempts',
        'expires_at',
        'consumed_at',
        'ip_address',
    ];

    /**
     * Attribute casts.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'attempts' => 'integer',
        'expires_at' => 'datetime',
        'consumed_at' => 'datetime',
    ];

    /**
     * Owning user of this 2FA challenge.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
