<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ConversationChange implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public $conversationId;
    public $senderId;
    public $senderName;
    public $senderAvatar;
    public $receiverId;
    public $toId;
    public $lastMessageId;
    public $lastMessageContent;
    public $lastReadId;
    public $e2eeVersion;
    public $senderDeviceId;
    public $receiverDeviceId;
    public $signalMessageType;
    public $e2eeAad;
    public $fetchRequired;

    /**
     * Create a new event instance.
     *
     * @return void
     */
    public function __construct(
        $conversationId,
        $senderId,
        $senderName,
        $sendetAvatar,
        $receiverId,
        $toId,
        $lastMessageId,
        $lastMessageContent,
        $lastReadId,
        $e2eeVersion = 0,
        $senderDeviceId = null,
        $receiverDeviceId = null,
        $signalMessageType = null,
        $e2eeAad = null,
        $fetchRequired = false
    ) {
        $this->conversationId = $conversationId;
        $this->senderId = $senderId;
        $this->senderName = $senderName;
        $this->senderAvatar = $sendetAvatar;
        $this->receiverId = $receiverId;
        $this->toId = $toId;
        $this->lastMessageId = $lastMessageId;
        $this->lastMessageContent = $lastMessageContent;
        $this->lastReadId = $lastReadId;
        $this->e2eeVersion = (int) $e2eeVersion;
        $this->senderDeviceId = $senderDeviceId !== null ? (int) $senderDeviceId : null;
        $this->receiverDeviceId = $receiverDeviceId !== null ? (int) $receiverDeviceId : null;
        $this->signalMessageType = $signalMessageType !== null ? (int) $signalMessageType : null;
        $this->e2eeAad = $e2eeAad;
        $this->fetchRequired = (bool) $fetchRequired;
    }

    /**
     * Get the channels the event should broadcast on.
     *
     * @return \Illuminate\Broadcasting\Channel|array
     */
    public function broadcastOn()
    {
        return new PrivateChannel("conversation.change.{$this->toId}");
    }
    public function broadcastAs()
    {
        return 'ConversationChange';
    }
    public function broadcastWith()
    {
        return [
            'conversationId' => $this->conversationId,
            'senderId' => $this->senderId,
            'SenderName' => $this->senderName,
            'SenderAvatar' => $this->senderAvatar,
            'receiverId' => $this->receiverId,
            'lastMessageId' => $this->lastMessageId,
            'lastMessageContent' => $this->lastMessageContent,
            'lastReadId' => $this->lastReadId,
            'e2ee_version' => (int) $this->e2eeVersion,
            'sender_device_id' => $this->senderDeviceId !== null ? (int) $this->senderDeviceId : null,
            'receiver_device_id' => $this->receiverDeviceId !== null ? (int) $this->receiverDeviceId : null,
            'signal_message_type' => $this->signalMessageType !== null ? (int) $this->signalMessageType : null,
            'e2ee_aad' => $this->e2eeAad,
            'fetch_required' => (bool) $this->fetchRequired,
        ];
    }
}
