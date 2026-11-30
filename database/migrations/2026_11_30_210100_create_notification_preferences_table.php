<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_preferences', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            // One email and one push flag per notification type (App\Push\NotificationType).
            $table->boolean('messages_email')->default(true);
            $table->boolean('messages_push')->default(true);
            $table->boolean('invitations_email')->default(true);
            $table->boolean('invitations_push')->default(true);
            $table->boolean('new_items_email')->default(false);
            $table->boolean('new_items_push')->default(false);
            $table->boolean('reminders_email')->default(true);
            $table->boolean('reminders_push')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_preferences');
    }
};
