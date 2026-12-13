<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class MessagesRead implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public int $conversationId;
    public int $readerId;
    public int $receiverId;
    public int $lastReadMessageId;

    public function __construct(
        int $conversationId,
        int $readerId,
        int $receiverId,
        int $lastReadMessageId
    ) {
        $this->conversationId = $conversationId;
        $this->readerId = $readerId;
        $this->receiverId = $receiverId;
        $this->lastReadMessageId = $lastReadMessageId;
    }

    public function broadcastOn()
    {
        return new PrivateChannel("App.Models.User.{$this->receiverId}");
    }

    public function broadcastAs(): string
    {
        return 'MessagesRead';
    }

    public function broadcastWith(): array
    {
        return [
            'conversation_id' => $this->conversationId,
            'reader_id' => $this->readerId,
            'peer_id' => $this->receiverId,
            'last_read_message_id' => $this->lastReadMessageId,
        ];
    }
}
