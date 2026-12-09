<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Sent-markers for scheduled notifications (App\Models\NotificationDelivery): one row per
        // (kind, subject, recipient, channel), written after the send succeeded, so a retry
        // skips whoever already got it.
        Schema::create('notification_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 32);
            $table->string('subject_id', 26);
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('channel', 8);
            $table->string('mark', 26);
            $table->timestamps();

            $table->unique(['kind', 'subject_id', 'user_id', 'channel'], 'notification_deliveries_unique');
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_deliveries');
    }
};
