<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['claims', 'gifts'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('recording_note', 500)->nullable();
                $table->timestamp('confirmed_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['claims', 'gifts'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropConstrainedForeignId('recorded_by');
                $table->dropColumn(['recording_note', 'confirmed_at']);
            });
        }
    }
};
