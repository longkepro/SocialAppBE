<?php

namespace App\Http\Controllers\Realtime;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\User;
use App\Models\Message;
use App\Events\MessageSent;
use App\Events\MessagesRead;
use App\Events\ConversationChange;
use App\Models\Conversation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class ChatController extends Controller
{
    /**
     * Lấy danh sách user có thể chat (ngoại trừ bản thân)
     */
    public function conversationList()
    {
        $userId = auth()->id();

        if (auth()->user()->email_verified_at == null) {
            return response()->json([
                'code' => 'EMAIL_NOT_VERIFIED',
                'message' => 'Email chưa được xác thực. Vui lòng xác thực email để sử dụng chức năng chat.',
            ], 403);
        }

        // PHÂN TRANG
        $perPage = max(1, min(100, (int) request('per_page', 20)));
        $page    = max(1, (int) request('page', 1));

        // Query cơ bản (giữ logic cũ)
        $baseQuery = Conversation::with(['userOne', 'userTwo', 'lastMessage'])
            ->where(function ($q) use ($userId) {
                $q->where('user_one_id', $userId)
                  ->orWhere('user_two_id', $userId);
            });

        // Tổng số conversation
        $total = (clone $baseQuery)->count();

        // Lấy page hiện tại: conv mới nhất trước
        $conversations = $baseQuery
            ->orderByDesc('last_message_id')
            ->skip(($page - 1) * $perPage)
            ->take($perPage)
            ->get();

        $conversationList = $conversations->map(function ($conv) use ($userId) {
            $otherUser = (int) $conv->user_one_id === (int) $userId ? $conv->userTwo : $conv->userOne;

            return [
                'conversation_id' => $conv->id,
                'user' => [
                    'id'     => $otherUser->id,
                    'name'   => $otherUser->name,
                    'avatar' => $otherUser->avatar
                ],
                'last_message' => $conv->lastMessage ? [
                    'id'                  => $conv->lastMessage->id,
                    'sender_id'           => $conv->lastMessage->sender_id,
                    'receiver_id'         => $conv->lastMessage->receiver_id,
                    'content'             => $conv->lastMessage->content,
                    'image_url'           => $conv->lastMessage->image_url,
                    'e2ee_version'        => (int) ($conv->lastMessage->e2ee_version ?? 0),
                    'sender_device_id'    => $conv->lastMessage->sender_device_id !== null ? (int) $conv->lastMessage->sender_device_id : null,
                    'receiver_device_id'  => $conv->lastMessage->receiver_device_id !== null ? (int) $conv->lastMessage->receiver_device_id : null,
                    'signal_message_type' => $conv->lastMessage->signal_message_type !== null ? (int) $conv->lastMessage->signal_message_type : null,
                    'e2ee_aad'            => $conv->lastMessage->e2ee_aad,
                    'created_at'          => $conv->lastMessage->created_at,
                ] : null,
                'last_read_message_id' => (int) $conv->user_one_id === (int) $userId
                    ? $conv->last_read_message_id_one
                    : $conv->last_read_message_id_two,
                'peer_last_read_message_id' => (int) $conv->user_one_id === (int) $userId
                    ? $conv->last_read_message_id_two
                    : $conv->last_read_message_id_one,
            ];
        });

        $lastPage = (int) ceil($total / $perPage);

        return response()->json([
            'data' => $conversationList,
            'meta' => [
                'current_page' => $page,
                'per_page'     => $perPage,
                'total'        => $total,
                'last_page'    => $lastPage,
                'has_more'     => $page < $lastPage,
            ],
        ]);
    }

    /**
     * Lấy lịch sử tin nhắn giữa user hiện tại và 1 người cụ thể
     */
    public function fetchMessages($receiverId)
    {
        validator(['receiverId' => $receiverId], [
            'receiverId' => 'required|integer|exists:users,id|not_in:' . auth()->id(),
        ])->validate();

        $userId = auth()->id();

        if (auth()->user()->email_verified_at == null) {
            return response()->json([
                'code' => 'EMAIL_NOT_VERIFIED',
                'message' => 'Email chưa được xác thực. Vui lòng xác thực email để sử dụng chức năng chat.',
            ], 403);
        }

        // PHÂN TRANG
        $perPage = max(1, min(100, (int) request('per_page', 20)));
        $page    = max(1, (int) request('page', 1));

        // Query chung cho 2 chiều
        $baseQuery = Message::where(function ($query) use ($userId, $receiverId) {
                                $query->where('sender_id', $userId)
                                      ->where('receiver_id', $receiverId);
                            })
                            ->orWhere(function ($query) use ($userId, $receiverId) {
                                $query->where('sender_id', $receiverId)
                                      ->where('receiver_id', $userId);
                            });

        // Tổng số tin nhắn giữa 2 người
        $total = (clone $baseQuery)->count();
        $lastPage = $total > 0 ? (int) ceil($total / $perPage) : 1;

        // Lấy theo thứ tự mới nhất trước để phân trang chính xác rồi đảo ngược lại thành tăng dần
        $messages = (clone $baseQuery)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->skip(($page - 1) * $perPage)
            ->take($perPage)
            ->get()
            ->reverse()
            ->values();

        // Chỉ cập nhật trạng thái đã đọc khi xem trang mới nhất (page 1)
        $lastMessage = $messages->last();
        $conversation = null;
        if ($page === 1 && $lastMessage) {
            $conversation = $this->markConversationAsRead((int) $receiverId, (int) $lastMessage->id);
        } elseif ($page === 1) {
            [$userOne, $userTwo] = (int) $userId < (int) $receiverId
                ? [(int) $userId, (int) $receiverId]
                : [(int) $receiverId, (int) $userId];
            $conversation = Conversation::where('user_one_id', $userOne)
                ->where('user_two_id', $userTwo)
                ->first();
        }

        $peerLastReadId = null;
        if ($conversation) {
            $peerLastReadId = (int) $conversation->user_one_id === (int) $userId
                ? $conversation->last_read_message_id_two
                : $conversation->last_read_message_id_one;
        }

        return response()->json([
            'data' => $messages,
            'meta' => [
                'current_page' => $page,
                'per_page'     => $perPage,
                'total'        => $total,
                'last_page'    => $lastPage,
                'has_more'     => $page < $lastPage,
                'peer_last_read_message_id' => $peerLastReadId,
            ],
        ]);
    }

    /**
     * Gửi tin nhắn (văn bản hoặc ảnh)
     */
    public function sendMessage(Request $request)
    {
        $request->validate([
            'receiver_id' => 'required|integer|exists:users,id|not_in:' . auth()->id(),
            'content' => 'required_without:image_url|required_if:e2ee_version,1|nullable|string',
            'image_url' => 'required_without:content|nullable|string',
            'e2ee_version' => 'nullable|integer|in:0,1',
            'sender_device_id' => 'required_if:e2ee_version,1|nullable|integer|min:1',
            'receiver_device_id' => 'required_if:e2ee_version,1|nullable|integer|min:1',
            'signal_message_type' => 'required_if:e2ee_version,1|nullable|integer|in:2,3',
            'e2ee_aad' => 'required_if:e2ee_version,1|nullable|string|max:255',
        ]);

        if (auth()->user()->email_verified_at == null) {
            return response()->json([
                'code' => 'EMAIL_NOT_VERIFIED',
                'message' => 'Email chưa được xác thực. Vui lòng xác thực email để sử dụng chức năng chat.',
            ], 403);
        }

        try {
            $sender = auth()->user();
            $receiver = User::findOrFail($request->receiver_id);
            $e2eeVersion = (int) $request->input('e2ee_version', 0);
            $isE2ee = $e2eeVersion === 1;

            [$message, $conversation] = DB::transaction(function () use ($request, $sender, $e2eeVersion, $isE2ee) {
                $attributes = [
                    'sender_id' => $sender->id,
                    'receiver_id' => $request->receiver_id,
                    'content' => $request->input('content'),
                    'image_url' => $request->input('image_url'),
                    'created_at' => now(),
                ];

                if ($isE2ee || Schema::hasColumn('messages', 'e2ee_version')) {
                    $attributes['e2ee_version'] = $e2eeVersion;
                    $attributes['sender_device_id'] = $isE2ee ? (int) $request->input('sender_device_id') : null;
                    $attributes['receiver_device_id'] = $isE2ee ? (int) $request->input('receiver_device_id') : null;
                    $attributes['signal_message_type'] = $isE2ee ? (int) $request->input('signal_message_type') : null;
                    $attributes['e2ee_aad'] = $isE2ee ? (string) $request->input('e2ee_aad') : null;
                }

                $message = Message::create($attributes);

                $conversation = $this->updateOrCreateConversation(
                    (int) $request->receiver_id,
                    (int) $message->id
                );

                return [$message, $conversation];
            });

            if ((int) $sender->id < (int) $receiver->id) {
                $senderLastReadId = $conversation->last_read_message_id_one;
                $receiverLastReadId = $conversation->last_read_message_id_two;
            } else {
                $senderLastReadId = $conversation->last_read_message_id_two;
                $receiverLastReadId = $conversation->last_read_message_id_one;
            }

            $fetchRequired = $isE2ee && strlen((string) $message->content) > 7500;
            $broadcastContent = $fetchRequired ? null : $message->content;
            $broadcastE2eeVersion = (int) ($message->e2ee_version ?? 0);
            $broadcastSenderDeviceId = $message->sender_device_id;
            $broadcastReceiverDeviceId = $message->receiver_device_id;
            $broadcastSignalMessageType = $message->signal_message_type;
            $broadcastE2eeAad = $message->e2ee_aad;

            try {
                broadcast(new MessageSent(
                    $sender->id,
                    $sender->name,
                    $message->receiver_id,
                    $broadcastContent,
                    $message->id,
                    $message->image_url,
                    $message->created_at,
                    $broadcastE2eeVersion,
                    $broadcastSenderDeviceId,
                    $broadcastReceiverDeviceId,
                    $broadcastSignalMessageType,
                    $broadcastE2eeAad,
                    $fetchRequired
                ));

                broadcast(new ConversationChange(
                    $conversation->id,
                    $sender->id,
                    $sender->name,
                    $sender->avatar,
                    $receiver->id,
                    $receiver->id,
                    $message->id,
                    $broadcastContent,
                    $receiverLastReadId,
                    $broadcastE2eeVersion,
                    $broadcastSenderDeviceId,
                    $broadcastReceiverDeviceId,
                    $broadcastSignalMessageType,
                    $broadcastE2eeAad,
                    $fetchRequired
                ));

                broadcast(new ConversationChange(
                    $conversation->id,
                    $sender->id,
                    $sender->name,
                    $sender->avatar,
                    $receiver->id,
                    $sender->id,
                    $message->id,
                    $broadcastContent,
                    $senderLastReadId,
                    $broadcastE2eeVersion,
                    $broadcastSenderDeviceId,
                    $broadcastReceiverDeviceId,
                    $broadcastSignalMessageType,
                    $broadcastE2eeAad,
                    $fetchRequired
                ));
            } catch (\Throwable $broadcastException) {
                Log::error('Chat broadcast failed', [
                    'message_id' => $message->id,
                    'error' => $broadcastException->getMessage(),
                ]);
            }

            return response()->json($message);
        } catch (\Throwable $e) {
            Log::error('Chat sendMessage failed', ['exception' => $e]);

            return response()->json([
                'error' => config('app.debug')
                    ? $e->getMessage()
                    : 'Không thể gửi tin nhắn. Vui lòng thử lại.',
            ], 500);
        }
    }

    public function updateReadMessageForReceiver(Request $request)
    {
        if (auth()->user()->email_verified_at == null) {
            return response()->json([
                'code' => 'EMAIL_NOT_VERIFIED',
                'message' => 'Email chưa được xác thực. Vui lòng xác thực email để sử dụng chức năng chat.',
            ], 403);
        }

        $validated = $request->validate([
            'senderId' => 'required|integer|exists:users,id|not_in:' . auth()->id(),
            'lastMessageId' => 'required|integer|exists:messages,id',
        ]);

        $userId = (int) auth()->id();
        $otherUserId = (int) $validated['senderId'];
        $lastMessageId = (int) $validated['lastMessageId'];

        $belongsToConversation = Message::where('id', $lastMessageId)
            ->where(function ($query) use ($userId, $otherUserId) {
                $query->where(function ($q) use ($userId, $otherUserId) {
                    $q->where('sender_id', $userId)
                      ->where('receiver_id', $otherUserId);
                })->orWhere(function ($q) use ($userId, $otherUserId) {
                    $q->where('sender_id', $otherUserId)
                      ->where('receiver_id', $userId);
                });
            })
            ->exists();

        if (!$belongsToConversation) {
            return response()->json([
                'error' => 'Tin nhắn không thuộc cuộc trò chuyện này.'
            ], 403);
        }

        $conversation = $this->markConversationAsRead($otherUserId, $lastMessageId);

        $updatedLastReadId = null;
        if ($conversation) {
            $updatedLastReadId = (int) $conversation->user_one_id === $userId
                ? $conversation->last_read_message_id_one
                : $conversation->last_read_message_id_two;
        }

        return response()->json([
            'message' => 'Đã cập nhật trạng thái đã đọc.',
            'conversation_id' => $conversation?->id,
            'last_read_message_id' => $updatedLastReadId,
        ]);
    }

    protected function markConversationAsRead(int $otherUserId, int $lastReadMessageId): ?Conversation
    {
        $userId = (int) auth()->id();
        [$userOne, $userTwo] = $userId < $otherUserId ? [$userId, $otherUserId] : [$otherUserId, $userId];

        $conversation = Conversation::where('user_one_id', $userOne)
            ->where('user_two_id', $userTwo)
            ->first();

        if (!$conversation) {
            return null;
        }

        $column = $userOne === $userId ? 'last_read_message_id_one' : 'last_read_message_id_two';
        $currentLastReadId = $conversation->{$column};

        if ($currentLastReadId === null || $lastReadMessageId > (int) $currentLastReadId) {
            $conversation->{$column} = $lastReadMessageId;
            $conversation->save();

            try {
                broadcast(new MessagesRead(
                    (int) $conversation->id,
                    $userId,
                    $otherUserId,
                    $lastReadMessageId
                ));
            } catch (\Throwable $broadcastException) {
                Log::warning('MessagesRead broadcast failed', [
                    'conversation_id' => $conversation->id,
                    'reader_id' => $userId,
                    'error' => $broadcastException->getMessage(),
                ]);
            }
        }

        return $conversation;
    }

    public function updateOrCreateConversation($receiverId, $lastMessageId = null)
    {
        $senderId = auth()->id();

        // sắp xếp ID, id nhỏ hơn luôn ở vị trí user_one_id
        [$userOne, $userTwo] = $senderId < $receiverId ? [$senderId, $receiverId] : [$receiverId, $senderId];

        $valuesToUpdate = [
            'updated_at' => now(), // Luôn cập nhật thời gian hoạt động mới nhất
        ];

        // Chỉ cập nhật last_message_id nếu có giá trị
        if (!empty($lastMessageId)) {
            $valuesToUpdate['last_message_id'] = $lastMessageId;
            if ($userOne == $senderId) {
                $valuesToUpdate['last_read_message_id_one'] = $lastMessageId;
            } else {
                $valuesToUpdate['last_read_message_id_two'] = $lastMessageId;
            }
        }

        return Conversation::updateOrCreate(
            [
                'user_one_id' => $userOne,
                'user_two_id' => $userTwo,
            ],
            $valuesToUpdate // Dữ liệu để cập nhật hoặc tạo mới
        ); // vì mỗi conversation chỉ có 1 cặp user_one_id và user_two_id, nên không cần conversation_id để cập nhật
    }
}
