<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * TerminalHub card-present, phase 2: merchants turned on, the requests SimpHub sends
 * (sale, void, refund) and posting approved payments as SimpHub transactions.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A client whose card payments are on (PUT {m}) or were turned off (DELETE {m}).
        Schema::create('terminalhub_merchants', function (Blueprint $table) {
            $table->id();
            $table->uuid('client_id')->unique();
            $table->string('simphub_merchant_id', 80)->unique();
            $table->string('mid', 20);
            $table->string('status', 12);                 // active | disabled
            $table->string('mid_last4', 4)->nullable();
            $table->json('settings')->nullable();          // TerminalHub's settings object
            $table->string('enabled_by', 64)->nullable();
            $table->timestamp('enabled_at')->nullable();
            $table->timestamp('disabled_at')->nullable();
            $table->timestamps();
        });

        // Every create SimpHub sends (or, for a refund, is waiting to send once a second
        // person approves). The exact body is kept so an unconfirmed send is retried with
        // the same Idempotency-Key and the same body.
        Schema::create('terminalhub_requests', function (Blueprint $table) {
            $table->id();
            $table->uuid('client_id')->index();
            $table->string('simphub_merchant_id', 80);
            $table->string('kind', 10);                    // sale | void | refund
            $table->uuid('invoice_id')->nullable()->index();
            $table->string('original_payment_id', 64)->nullable()->index();
            $table->string('idempotency_key', 100)->unique();
            $table->unsignedBigInteger('amount_cents')->default(0);
            $table->unsignedBigInteger('fee_cents')->default(0);
            $table->unsignedBigInteger('total_cents')->default(0);
            $table->string('target_pos_terminal_id', 64)->nullable();
            $table->string('reason', 200)->nullable();
            $table->longText('body')->nullable();          // the JSON sent (instruction included)
            $table->string('status', 20)->index();         // awaiting_approval | sent | failed | unknown | cancelled
            $table->string('payment_id', 64)->nullable()->index();
            $table->string('requested_by', 64);
            $table->string('approved_by', 64)->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
        });

        Schema::table('terminalhub_payments', function (Blueprint $table) {
            // The last event seen for it (delivered, in_progress, attempt_failed...), for the
            // live status; read-back status alone can't tell "sent" from "on the terminal".
            $table->string('last_event', 40)->nullable()->after('sequence');
            $table->string('last_event_detail', 200)->nullable()->after('last_event');
            // The SimpHub transaction it was posted as (once, by payment id).
            $table->uuid('transaction_id')->nullable()->unique()->after('last_event_detail');
            $table->timestamp('recorded_at')->nullable()->after('transaction_id');
        });

        // A card-present payment has no online routing rule.
        Schema::table('transactions', function (Blueprint $table) {
            $table->foreignUuid('routing_rule_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('terminalhub_payments', function (Blueprint $table) {
            $table->dropUnique(['transaction_id']);
            $table->dropColumn(['last_event', 'last_event_detail', 'transaction_id', 'recorded_at']);
        });
        Schema::dropIfExists('terminalhub_requests');
        Schema::dropIfExists('terminalhub_merchants');
        // transactions.routing_rule_id stays nullable: card-present rows may exist.
    }
};
