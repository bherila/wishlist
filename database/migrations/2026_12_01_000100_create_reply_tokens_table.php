<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reply_tokens', function (Blueprint $table): void {
            $table->id();
            // sha256 of the 26-character token; the token itself is never stored.
            $table->char('token_hash', 64)->unique();
            // What a reply posts to, e.g. ('item', <item ulid>).
            $table->string('subject_type', 32);
            $table->string('subject_id', 64);
            $table->foreignId('recipient_user_id')->constrained('users')->cascadeOnDelete();
            // guests | everyone: the lane a reply through this token lands in.
            $table->string('audience', 16);
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->index(['subject_type', 'subject_id', 'recipient_user_id', 'audience'], 'reply_tokens_lane_index');
            $table->index('recipient_user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reply_tokens');
    }
};
