<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Other ways to get an item ("DryGuy Force Dry at scheels.com, $49.99"): an ordered JSON
 * list of {name, url, price_estimate_cents, notes}, null when the item has none. Any one of
 * them fulfils the item, so claims stay on the item. See ItemRules for the bounds.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('items', function (Blueprint $table): void {
            $table->json('options')->nullable()->after('specs');
        });
    }

    public function down(): void
    {
        Schema::table('items', function (Blueprint $table): void {
            $table->dropColumn('options');
        });
    }
};
