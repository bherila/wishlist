<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The conversation on an item. `audience` is `guests` (owners never see it) or `everyone`.
 * `author_id` is null for system notices. Messages are immutable: there is no updated_at.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('item_messages', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('item_id')->constrained('items')->cascadeOnDelete();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('audience', 16);
            $table->text('body');
            $table->string('source', 16);
            $table->string('email_message_id', 255)->nullable()->unique();
            $table->timestamp('created_at')->nullable();

            $table->index(['item_id', 'audience', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('item_messages');
    }
};
