<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Links an owner shares themselves, each to bring one guest onto a list. The identity
        // provider decides whether one still works; BWH\Auth\Invitations\HasInviteLink keeps the copy.
        Schema::create('list_links', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('list_id')->constrained('wish_lists')->cascadeOnDelete();
            $table->string('label', 80)->nullable();
            $table->foreignId('created_by_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('member_id')->nullable()->constrained('list_members')->nullOnDelete();
            $table->unsignedBigInteger('provider_link_id')->unique();
            $table->char('code_hash', 64)->unique();
            $table->text('code')->nullable();
            $table->text('provider_url')->nullable();
            $table->string('status', 16)->default('active');
            $table->dateTime('expires_at');
            $table->dateTime('status_checked_at')->nullable();
            $table->dateTime('joined_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('list_links');
    }
};
