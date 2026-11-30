<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a new Trust Request's link is due to go out (2 minutes after it's picked up), so the
 * delay holds with any queue setup: the trust-links:send-due schedule sends what's due.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_sessions', function (Blueprint $table) {
            $table->timestamp('trust_link_due_at')->nullable();
            $table->unsignedTinyInteger('trust_link_attempts')->default(0);
            $table->index('trust_link_due_at', 'payment_sessions_trust_link_due_index');
        });
    }

    public function down(): void
    {
        Schema::table('payment_sessions', function (Blueprint $table) {
            $table->dropIndex('payment_sessions_trust_link_due_index');
            $table->dropColumn(['trust_link_due_at', 'trust_link_attempts']);
        });
    }
};
