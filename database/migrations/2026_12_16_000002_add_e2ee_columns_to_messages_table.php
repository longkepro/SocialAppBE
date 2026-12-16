<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            if (! Schema::hasColumn('messages', 'e2ee_version')) {
                $table->unsignedTinyInteger('e2ee_version')->default(0)->after('image_url');
            }
            if (! Schema::hasColumn('messages', 'sender_device_id')) {
                $table->unsignedInteger('sender_device_id')->nullable()->after('e2ee_version');
            }
            if (! Schema::hasColumn('messages', 'receiver_device_id')) {
                $table->unsignedInteger('receiver_device_id')->nullable()->after('sender_device_id');
            }
            if (! Schema::hasColumn('messages', 'signal_message_type')) {
                $table->unsignedTinyInteger('signal_message_type')->nullable()->after('receiver_device_id');
            }
            if (! Schema::hasColumn('messages', 'e2ee_aad')) {
                $table->string('e2ee_aad', 255)->nullable()->after('signal_message_type');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $columns = array_values(array_filter([
            'e2ee_version',
            'sender_device_id',
            'receiver_device_id',
            'signal_message_type',
            'e2ee_aad',
        ], fn (string $column): bool => Schema::hasColumn('messages', $column)));

        if ($columns !== []) {
            Schema::table('messages', function (Blueprint $table) use ($columns) {
                $table->dropColumn($columns);
            });
        }
    }
};
