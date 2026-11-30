<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A wish list. There is no owner column: ownership lives in list_members (role `owner`), so a
 * list can have two owners (a wedding registry) and visibility is decided in one place.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wish_lists', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('title', 120);
            $table->string('occasion', 32);
            $table->date('event_date')->nullable();
            $table->text('description')->nullable();
            $table->string('linked_url', 2048)->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wish_lists');
    }
};
