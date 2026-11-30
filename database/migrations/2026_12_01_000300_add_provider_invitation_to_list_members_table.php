<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The identity provider's invitation for a pending member (no account yet, docs/IDENTITY.md):
 * its id for resend and revoke, the acceptance link (encrypted; shown only to the person whose
 * request produced it), and how the last attempt went, so a provider outage leaves a
 * retryable state on the row instead of a silent gap.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('list_members', function (Blueprint $table): void {
            $table->unsignedBigInteger('provider_invitation_id')->nullable();
            $table->text('provider_invitation_link')->nullable();
            $table->foreignId('provider_invitation_actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('provider_invitation_status', 16)->nullable();
            $table->string('provider_invitation_error', 64)->nullable();
            $table->timestamp('provider_invitation_attempted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('list_members', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('provider_invitation_actor_id');
            $table->dropColumn(['provider_invitation_id', 'provider_invitation_link', 'provider_invitation_status', 'provider_invitation_error', 'provider_invitation_attempted_at']);
        });
    }
};
