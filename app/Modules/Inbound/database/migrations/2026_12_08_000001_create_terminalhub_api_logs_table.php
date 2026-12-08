<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Every call SimpHub makes to TerminalHub (token, provisioning, device lookup): what
        // SimpHub sent and what TerminalHub answered. Secrets (client secret, access tokens)
        // are never stored.
        Schema::create('terminalhub_api_logs', function (Blueprint $table) {
            $table->id();
            $table->uuid('client_id')->nullable()->index();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('kind', 30);              // token | provisioning | device
            $table->string('method', 10);
            $table->string('url', 500);
            $table->string('idempotency_key', 100)->nullable()->index();
            $table->json('request_headers')->nullable();
            $table->json('request_body')->nullable();
            $table->unsignedSmallInteger('response_status')->nullable(); // null: no answer
            $table->json('response_headers')->nullable();
            $table->longText('response_body')->nullable();
            $table->text('error')->nullable();       // connection error / timeout
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestamps();

            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('terminalhub_api_logs');
    }
};
