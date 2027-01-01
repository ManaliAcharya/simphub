<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FluidPay card auto-pay for Zoho CRM subscriptions: the card is saved in FluidPay's
 * customer vault at the first payment and FluidPay's recurring billing charges it
 * every month. Only FluidPay's ids are kept here — never card data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->string('autopay_gateway', 20)->nullable();
            // active | failed (FluidPay stopped charging; monthly links resume) | cancelled
            $table->string('autopay_status', 20)->nullable();
            $table->string('autopay_routing_rule_id', 36)->nullable();
            $table->string('gateway_customer_id', 64)->nullable()->index();
            $table->string('gateway_payment_method_id', 64)->nullable();
            $table->string('gateway_subscription_id', 64)->nullable()->unique();
            // What FluidPay charges each month: amount + card fee at the time it was set.
            $table->unsignedInteger('autopay_amount_cents')->nullable();
            $table->unsignedInteger('autopay_fee_cents')->nullable();
            $table->string('card_brand', 20)->nullable();
            $table->string('card_last4', 4)->nullable();
            $table->timestamp('autopay_consented_at')->nullable();
            $table->string('autopay_consent_ip', 45)->nullable();
            $table->timestamp('autopay_started_at')->nullable();
            $table->timestamp('autopay_synced_at')->nullable();
            $table->text('autopay_last_error')->nullable();

            // Card setup link: the customer agrees to the terms and passes the $1 check there.
            $table->string('setup_token', 64)->nullable()->unique();
            $table->timestamp('setup_sent_at')->nullable();
            $table->timestamp('setup_completed_at')->nullable();
            // Which Terms and Conditions document the customer agreed to (name + SHA-256).
            $table->timestamp('terms_agreed_at')->nullable();
            $table->string('terms_document_name')->nullable();
            $table->string('terms_document_sha256', 64)->nullable();
        });

        Schema::table('clients', function (Blueprint $table): void {
            $table->boolean('subscription_autopay_enabled')->default(false);
            // Signing secret of the FluidPay webhook that points at SimpHub (encrypted).
            $table->text('fluidpay_webhook_secret')->nullable();
            // The client's own Terms and Conditions document shown on the card setup page.
            $table->string('subscription_terms_path')->nullable();
            $table->string('subscription_terms_name')->nullable();
            $table->timestamp('subscription_terms_uploaded_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->dropUnique(['gateway_subscription_id']);
            $table->dropUnique(['setup_token']);
            $table->dropIndex(['gateway_customer_id']);
            $table->dropColumn([
                'autopay_gateway', 'autopay_status', 'autopay_routing_rule_id', 'gateway_customer_id',
                'gateway_payment_method_id', 'gateway_subscription_id', 'autopay_amount_cents',
                'autopay_fee_cents', 'card_brand', 'card_last4', 'autopay_consented_at',
                'autopay_consent_ip', 'autopay_started_at', 'autopay_synced_at', 'autopay_last_error',
                'setup_token', 'setup_sent_at', 'setup_completed_at', 'terms_agreed_at',
                'terms_document_name', 'terms_document_sha256',
            ]);
        });

        Schema::table('clients', function (Blueprint $table): void {
            $table->dropColumn([
                'subscription_autopay_enabled', 'fluidpay_webhook_secret',
                'subscription_terms_path', 'subscription_terms_name', 'subscription_terms_uploaded_at',
            ]);
        });
    }
};
