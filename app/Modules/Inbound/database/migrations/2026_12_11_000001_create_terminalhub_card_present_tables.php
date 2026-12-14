<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Every TerminalHub card-present event SimpHub received (webhook) or caught up on
        // (GET /v1/cp/events). The event id is unique, so a repeated delivery is stored once.
        Schema::create('terminalhub_events', function (Blueprint $table) {
            $table->id();
            $table->string('event_id', 64)->unique();
            $table->string('type', 60);
            $table->string('simphub_merchant_id', 80)->nullable()->index();
            $table->uuid('client_id')->nullable()->index();
            $table->string('payment_id', 64)->nullable()->index();
            $table->string('source', 10);                 // webhook | poll
            $table->string('status', 12)->default('received'); // received | processed | failed
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->text('error')->nullable();
            $table->longText('payload');                  // the event as TerminalHub sent it
            $table->timestamp('event_created_at')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });

        // The latest state of each card-present payment, as read back from TerminalHub
        // (GET {m}/payments/{id}), never from a webhook body. Older sequences are ignored.
        Schema::create('terminalhub_payments', function (Blueprint $table) {
            $table->id();
            $table->string('payment_id', 64)->unique();
            $table->string('simphub_merchant_id', 80)->index();
            $table->uuid('client_id')->nullable()->index();
            $table->string('type', 10);                   // sale | void | refund
            $table->string('origin', 10)->nullable();     // simphub | terminal
            $table->string('status', 20)->index();
            $table->string('status_reason', 40)->nullable();
            $table->string('original_payment_id', 64)->nullable()->index();
            $table->string('invoice_id', 64)->nullable()->index(); // external_ref.invoice_id
            $table->unsignedBigInteger('amount_cents')->default(0);
            $table->unsignedBigInteger('fee_cents')->default(0);
            $table->unsignedBigInteger('total_cents')->default(0);
            $table->unsignedBigInteger('amount_charged_cents')->nullable();
            $table->unsignedBigInteger('refunded_cents')->default(0);
            $table->string('currency', 3)->default('USD');
            $table->boolean('voided')->default(false);
            $table->boolean('needs_review')->default(false);
            $table->json('review_flags')->nullable();
            $table->unsignedBigInteger('sequence')->default(0);
            $table->longText('data');                     // the full payment object
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('terminalhub_payments');
        Schema::dropIfExists('terminalhub_events');
    }
};
