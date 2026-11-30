<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who is on a list and in which role. `user_id` stays null until a pending invitation is applied
 * at sign-in; `email` is the normalised (trimmed, lower-cased) address the invitation was for.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('list_members', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('list_id')->constrained('wish_lists')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('email', 254);
            $table->string('role', 16);
            $table->foreignId('invited_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('invited_at')->nullable();
            $table->timestamp('joined_at')->nullable();
            $table->timestamp('removed_at')->nullable();
            $table->timestamps();

            $table->unique(['list_id', 'email']);
            $table->index(['user_id', 'removed_at']);
            $table->index(['email', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('list_members');
    }
};
