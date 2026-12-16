<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\User;
class Message extends Model
{
    use HasFactory;

    protected $fillable = [
        'sender_id',
        'receiver_id',
        'content',
        'image_url',
        'e2ee_version',
        'sender_device_id',
        'receiver_device_id',
        'signal_message_type',
        'e2ee_aad',
        'created_at'
    ];

    protected $casts = [
        'e2ee_version' => 'integer',
        'sender_device_id' => 'integer',
        'receiver_device_id' => 'integer',
        'signal_message_type' => 'integer',
        'e2ee_aad' => 'string',
    ];

    public $timestamps = false;

    public function Sender()
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    public function Receiver()
    {
        return $this->belongsTo(User::class, 'receiver_id');
    }
}
