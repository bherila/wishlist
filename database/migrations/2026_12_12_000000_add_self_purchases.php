<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('items', function (Blueprint $table): void {
            $table->unsignedInteger('amount_paid_cents')->nullable();
            $table->text('purchase_notes')->nullable();
        });
        Schema::table('claims', function (Blueprint $table): void {
            $table->boolean('reimbursed')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('claims', fn (Blueprint $table) => $table->dropColumn('reimbursed'));
        Schema::table('items', fn (Blueprint $table) => $table->dropColumn(['amount_paid_cents', 'purchase_notes']));
    }
};
