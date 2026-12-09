<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How much the owner wants an item (`high`, `normal`, `low`) and whether something similar
 * will do (`exact_only`, `similar_ok`, or null when the owner has not said). See ItemRules.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('items', function (Blueprint $table): void {
            $table->string('priority', 8)->default('normal')->after('specs');
            $table->string('substitutes', 12)->nullable()->after('priority');
        });
    }

    public function down(): void
    {
        Schema::table('items', function (Blueprint $table): void {
            $table->dropColumn(['priority', 'substitutes']);
        });
    }
};
