<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Structured details on an item ("Size: M", "Colour: navy"): an ordered JSON list of
 * {name, value} pairs, null when the item has none. See ItemRules for the bounds.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('items', function (Blueprint $table): void {
            $table->json('specs')->nullable()->after('notes');
        });
    }

    public function down(): void
    {
        Schema::table('items', function (Blueprint $table): void {
            $table->dropColumn('specs');
        });
    }
};
