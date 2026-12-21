<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Email delivery tracking (Resend primary, ZeptoMail fallback). Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notification_logs', function (Blueprint $table) {
            $table->string('provider', 20)->nullable()->after('status'); // resend | zeptomail | …
            // Reported later by the provider's webhook: delayed | delivered | bounced | complained | failed | suppressed
            $table->string('delivery_status', 12)->nullable()->after('provider');
            $table->timestamp('delivery_updated_at')->nullable()->after('delivery_status');
            $table->index('provider_message_id');
        });

        // Addresses we no longer send notices to after a permanent bounce or a spam complaint.
        Schema::create('email_suppressions', function (Blueprint $table) {
            $table->id();
            $table->string('email', 191)->unique(); // lower-cased
            $table->string('reason', 12);           // bounced | complained | suppressed
            $table->string('provider', 20);
            $table->string('detail', 255)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_suppressions');

        Schema::table('notification_logs', function (Blueprint $table) {
            $table->dropIndex(['provider_message_id']);
            $table->dropColumn(['provider', 'delivery_status', 'delivery_updated_at']);
        });
    }
};
