<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inbound_emails', function (Blueprint $table): void {
            $table->id();
            // Dedupe key one: the source driver and its own id for the message.
            $table->string('source', 32);
            $table->string('source_id', 191);
            // Dedupe key two: sha256 of the normalized Message-ID header, when present.
            $table->char('message_id_hash', 64)->nullable()->unique();
            $table->string('message_id', 255)->nullable();
            $table->string('from_address', 320)->nullable();
            $table->string('subject', 255)->nullable();
            $table->foreignId('reply_token_id')->nullable()->constrained('reply_tokens')->nullOnDelete();
            $table->string('status', 32);
            $table->string('status_reason', 255)->nullable();
            // The raw RFC 5322 message, base64 (raw mail is bytes, not always UTF-8), dropped
            // by inbound-mail:prune after the raw retention.
            $table->longText('raw_message')->nullable();
            $table->timestamp('received_at');
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['source', 'source_id']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inbound_emails');
    }
};
