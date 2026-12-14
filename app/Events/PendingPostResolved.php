<?php

namespace App\Events;

use App\Models\User;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class PendingPostResolved implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public int $postId,
        public string $title,
        public string $action,
        public string $newStatus,
        public ?User $actor = null
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('moderation.pending-posts');
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'event_type' => 'resolved',
            'post_id' => $this->postId,
            'title' => $this->title,
            'action' => $this->action,
            'new_status' => $this->newStatus,
            'actor' => $this->actor ? [
                'id' => $this->actor->id,
                'name' => $this->actor->name,
            ] : null,
            'resolved_at' => now()->toIso8601String(),
        ];
    }
}
