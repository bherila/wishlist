<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Append-only audit of what happened on a list (claims, releases, item edits and deletes,
 * invitations, removals). Never exposed to a list's owners.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('list_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('list_id')->constrained('wish_lists')->cascadeOnDelete();
            $table->foreignUlid('item_id')->nullable()->constrained('items')->nullOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('member_id')->nullable()->constrained('list_members')->nullOnDelete();
            $table->string('type', 32);
            $table->json('data')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['list_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('list_events');
    }
};
