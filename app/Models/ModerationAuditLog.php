<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * [Kỹ thuật 2] Lưu vết kiểm duyệt bài viết (Audit Log — Non-repudiation).
 */
class ModerationAuditLog extends Model
{
    use HasFactory;

    protected $table = 'moderation_audit_logs';

    protected $fillable = [
        'user_id',
        'post_id',
        'action',
        'decision',
        'risk_score',
        'categories',
        'reason',
        'content_sha256',
        'client_ip',
    ];

    protected $casts = [
        'risk_score' => 'float',
        'categories' => 'array',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function post()
    {
        return $this->belongsTo(Post::class);
    }
}
