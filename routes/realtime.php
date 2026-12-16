<?php

use App\Http\Controllers\Realtime\TypingController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Realtime\ChatController;
use App\Http\Controllers\Realtime\E2eeKeyController;
use App\Http\Controllers\Realtime\NotificationController;
use App\Models\Notification;

//route chat
Route::middleware(['hmac.verify', 'auth:sanctum', 'verified'])->group(function () {
    Route::put('/e2ee/keys', [E2eeKeyController::class, 'registerBundle']);
    Route::post('/e2ee/prekeys', [E2eeKeyController::class, 'replenishPreKeys']);
    Route::get('/e2ee/prekeys/count', [E2eeKeyController::class, 'preKeyCount']);
    Route::get('/e2ee/keys/{userId}', [E2eeKeyController::class, 'fetchPreKeyBundle']);

    Route::post('/sendmessage',[ChatController::class,'sendMessage'])
        ->middleware(['adaptive.captcha', 'tb.throttle:send_message,30,60'])
        ->name('sendmessage');

    Route::get('/conversations',[ChatController::class,'conversationList']);

    Route::get('/messages/{receiverId}',[ChatController::class,'fetchMessages']);

    Route::post('/updateReadMessageForReceiver',[ChatController::class,'updateReadMessageForReceiver']);

    Route::get('/test-realtime', function (Request $request) {
        return response()->json(['message' => 'Realtime route is working!']);
    });

    Route::post('/notifications/send', [NotificationController::class, 'send']);

    Route::post('/chat/typing', [TypingController::class, 'trigger']);
});

//route notification
Route::middleware(['hmac.verify', 'auth:sanctum'])->group(function () {
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::post('/notifications/mark-all-read', [NotificationController::class, 'markAllRead']);
});
