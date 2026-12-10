<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * already_have: things a list's owners already have, so guests do not buy them again. Written
 * by owners; everyone on the list reads it. Nothing here can be claimed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('already_have', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('list_id')->constrained('wish_lists')->cascadeOnDelete();
            $table->string('name', 200);
            $table->string('url', 2048)->nullable();
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            $table->index(['list_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('already_have');
    }
};
