<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * user_ai_keys: a person's own model key for the duplicate check, encrypted at rest, used when
 * the deployment's key is blank or over its budget. ai_spend: what the deployment's key cost
 * each month, in micro-dollars, against duplicate_check.monthly_budget_usd.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_ai_keys', function (Blueprint $table): void {
            $table->foreignId('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->string('provider', 16);
            $table->text('api_key');
            $table->string('model', 100)->nullable();
            $table->string('region', 32)->nullable();
            $table->timestamps();
        });

        Schema::create('ai_spend', function (Blueprint $table): void {
            $table->char('month', 7)->primary();
            $table->unsignedBigInteger('cost_micros')->default(0);
            $table->unsignedInteger('requests')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_spend');
        Schema::dropIfExists('user_ai_keys');
    }
};
