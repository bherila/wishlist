<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * gift_matches: "this item the owner added may be the gift Sam already got". Proposed by the
 * duplicate check or by a guest's agent; the giver links it (it becomes their done claim) or
 * dismisses it. Guests only, like the gifts themselves.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gift_matches', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('gift_id')->constrained('gifts')->cascadeOnDelete();
            $table->foreignUlid('item_id')->constrained('items')->cascadeOnDelete();
            $table->string('source', 16);
            $table->string('reason', 500)->nullable();
            $table->foreignId('proposed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('dismissed_at')->nullable();
            $table->timestamps();

            $table->unique(['gift_id', 'item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gift_matches');
    }
};
