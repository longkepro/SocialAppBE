<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class MessageSent implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public $SenderId;
    public $SenderName;
    public $RecieverId;
    public $MessageText;
    public $MessageId;
    public $imageUrl;
    public $createAt;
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
        $SenderId,
        $SenderName,
        $RecieverId,
        $MessageText,
        $MessageId,
        $imageUrl = null,
        $createAt = null,
        $e2eeVersion = 0,
        $senderDeviceId = null,
        $receiverDeviceId = null,
        $signalMessageType = null,
        $e2eeAad = null,
        $fetchRequired = false
    ) {
        $this->SenderId = $SenderId;
        $this->SenderName = $SenderName;
        $this->RecieverId = $RecieverId;
        $this->MessageText = $MessageText;
        $this->MessageId = $MessageId;
        $this->imageUrl = $imageUrl;
        $this->createAt = $createAt;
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
        return new PrivateChannel("App.Models.User.{$this->RecieverId}");
    }
    public function broadcastAs()
    {
        return 'MessageSent';
    }
    public function broadcastWith()
    {
        return [
            'SenderId' => $this->SenderId,
            'SenderName' => $this->SenderName,
            'RecieverId' => $this->RecieverId,
            'MessageText' => $this->MessageText,
            'MessageId' => $this->MessageId,
            'imageUrl' => $this->imageUrl,
            'createAt' => $this->createAt,
            'e2ee_version' => (int) $this->e2eeVersion,
            'sender_device_id' => $this->senderDeviceId !== null ? (int) $this->senderDeviceId : null,
            'receiver_device_id' => $this->receiverDeviceId !== null ? (int) $this->receiverDeviceId : null,
            'signal_message_type' => $this->signalMessageType !== null ? (int) $this->signalMessageType : null,
            'e2ee_aad' => $this->e2eeAad,
            'fetch_required' => (bool) $this->fetchRequired,
        ];
    }
}
