<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('moderation_audit_logs')) {
            Schema::create('moderation_audit_logs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->unsignedBigInteger('post_id')->nullable()->index();
                $table->string('action', 20); // CREATE | UPDATE
                $table->string('decision', 30); // PUBLISHED | PENDING_REVIEW | REJECTED
                $table->decimal('risk_score', 4, 3)->nullable();
                $table->json('categories')->nullable();
                $table->text('reason')->nullable();
                $table->string('content_sha256', 64)->index();
                $table->string('client_ip', 45)->nullable();
                $table->timestamps();
            });
        }

        // Đảm bảo cột posts.status trên MySQL chấp nhận thêm giá trị 'pending_review' nếu đang dùng ENUM
        if (Schema::hasTable('posts') && DB::getDriverName() === 'mysql') {
            $column = DB::selectOne("SHOW COLUMNS FROM posts WHERE Field = 'status'");
            if ($column && isset($column->Type) && str_starts_with(strtolower($column->Type), 'enum(')) {
                if (! str_contains(strtolower($column->Type), "'pending_review'")) {
                    DB::statement(
                        "ALTER TABLE posts MODIFY COLUMN status ENUM('published','pending_review','removed_by_mod','removed_by_author') NOT NULL DEFAULT 'published'"
                    );
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('moderation_audit_logs');
    }
};
