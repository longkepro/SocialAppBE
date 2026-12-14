<?php

namespace App\Events;

use App\Models\Post;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class PendingPostQueued implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public Post $post,
        public string $action = 'CREATE',
        public ?string $reason = null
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
        $this->post->loadMissing(['user:id,name,avatar', 'category:id,name']);

        return [
            'event_type' => 'queued',
            'action' => $this->action,
            'reason' => $this->reason,
            'queued_at' => now()->toIso8601String(),
            'post' => [
                'id' => $this->post->id,
                'title' => $this->post->title,
                'thumbnail_url' => $this->post->thumbnail_url,
                'source_url' => $this->post->source_url,
                'source_name' => $this->post->source_name,
                'status' => $this->post->status,
                'moderation_status' => $this->post->status,
                'created_at' => optional($this->post->created_at)->toIso8601String(),
                'updated_at' => optional($this->post->updated_at)->toIso8601String(),
                'author' => $this->post->user ? [
                    'id' => $this->post->user->id,
                    'name' => $this->post->user->name,
                    'avatar' => $this->post->user->avatar,
                ] : null,
                'category' => $this->post->category ? [
                    'id' => $this->post->category->id,
                    'name' => $this->post->category->name,
                ] : null,
            ],
        ];
    }
}
