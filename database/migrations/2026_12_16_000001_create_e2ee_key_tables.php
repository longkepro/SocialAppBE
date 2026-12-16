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
        Schema::create('e2ee_device_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->onDelete('cascade');
            $table->string('device_uid', 128);
            $table->unsignedInteger('e2ee_device_id');
            $table->unsignedInteger('registration_id');
            $table->text('identity_key');
            $table->unsignedInteger('signed_prekey_id');
            $table->text('signed_prekey');
            $table->text('signed_prekey_signature');
            $table->unsignedInteger('kyber_prekey_id')->nullable();
            $table->text('kyber_prekey')->nullable();
            $table->text('kyber_prekey_signature')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['user_id', 'device_uid']);
            $table->unique(['user_id', 'e2ee_device_id']);
        });

        Schema::create('e2ee_one_time_prekeys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_key_id')->constrained('e2ee_device_keys')->onDelete('cascade');
            $table->unsignedInteger('key_id');
            $table->text('public_key');
            $table->timestamp('used_at')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['device_key_id', 'key_id']);
            $table->index(['device_key_id', 'used_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('e2ee_one_time_prekeys');
        Schema::dropIfExists('e2ee_device_keys');
    }
};
