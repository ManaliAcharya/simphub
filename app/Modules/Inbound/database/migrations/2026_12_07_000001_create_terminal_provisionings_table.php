<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per TerminalHub provisioning request (POST /v1/provisioning) sent from the
        // admin panel's Manage Terminals page: what was sent, and what TerminalHub replied.
        Schema::create('terminal_provisionings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('client_id')->index();
            // Sent as the Idempotency-Key header; a retry of the same request reuses it.
            $table->string('idempotency_key', 100)->unique();
            $table->string('external_ref', 100)->nullable();
            $table->json('merchant');
            $table->json('terminals');
            $table->string('status', 20); // success | failed | unknown (not confirmed: resend the same key)
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->json('response')->nullable();
            $table->text('error')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('terminal_provisionings');
    }
};
