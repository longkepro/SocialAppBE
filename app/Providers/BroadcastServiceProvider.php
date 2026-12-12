<?php

namespace App\Providers;

use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\ServiceProvider;

class BroadcastServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        // Thêm middleware hmac.verify + auth:sanctum để xác thực chữ ký và Bearer token
        Broadcast::routes(['middleware' => ['hmac.verify', 'auth:sanctum']]);
        require base_path('routes/channels.php');
    }
}
