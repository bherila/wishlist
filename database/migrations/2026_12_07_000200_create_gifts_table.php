<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * gifts: something a guest got the list's owner that is not on the list. Every guest of the
 * list sees it, so nobody buys it twice; the owners never do.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gifts', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('list_id')->constrained('wish_lists')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 200);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['list_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gifts');
    }
};
