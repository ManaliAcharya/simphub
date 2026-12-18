<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SimpHub Public API for third-party partners: client-credentials tokens plus ECDSA-signed
 * requests and answers. Secrets and tokens are stored only as SHA-256 hashes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_partners', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name', 120);
            $table->string('contact_email', 190)->nullable();
            // Public client id, "spc_" + 24 hex. Sent with every token request.
            $table->string('client_id', 40)->unique();
            // active | suspended | revoked. Only active partners get tokens or answers.
            $table->string('status', 20)->default('active')->index();
            $table->json('scopes');
            // Optional list of IPs / CIDR ranges; empty = any address.
            $table->json('ip_allowlist')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('api_partner_secrets', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('api_partner_id')->constrained('api_partners')->cascadeOnDelete();
            $table->char('secret_hash', 64)->unique();
            // Last 4 characters, so admins can tell two active secrets apart.
            $table->string('hint', 8);
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('api_partner_keys', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('api_partner_id')->constrained('api_partners')->cascadeOnDelete();
            $table->string('key_id', 64);
            $table->text('public_key');
            // True when SimpHub generated the pair for the sandbox (SimpHub saw its private key).
            $table->boolean('sandbox')->default(false);
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->unique(['api_partner_id', 'key_id']);
        });

        Schema::create('api_partner_clients', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('api_partner_id')->constrained('api_partners')->cascadeOnDelete();
            $table->foreignUuid('client_id')->constrained('clients')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['api_partner_id', 'client_id']);
        });

        Schema::create('api_partner_tokens', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('api_partner_id')->constrained('api_partners')->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->json('scopes');
            $table->timestamp('expires_at')->index();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('api_partner_logs', function (Blueprint $table): void {
            $table->id();
            $table->uuid('api_partner_id')->nullable()->index();
            $table->string('request_id', 40)->index();
            $table->string('method', 10);
            $table->string('path', 255);
            $table->uuid('client_id')->nullable();
            $table->unsignedSmallInteger('status');
            $table->string('error_code', 40)->nullable();
            $table->unsignedInteger('duration_ms');
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->index();
        });

        // Periods ("November") are read in the client's own time zone.
        Schema::table('clients', function (Blueprint $table): void {
            $table->string('timezone', 64)->nullable();
        });

        // The transactions report reads a client's transactions by created_at range.
        Schema::table('transactions', function (Blueprint $table): void {
            $table->index('created_at', 'transactions_created_at_index');
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table): void {
            $table->dropIndex('transactions_created_at_index');
        });
        Schema::table('clients', function (Blueprint $table): void {
            $table->dropColumn('timezone');
        });
        Schema::dropIfExists('api_partner_logs');
        Schema::dropIfExists('api_partner_tokens');
        Schema::dropIfExists('api_partner_clients');
        Schema::dropIfExists('api_partner_keys');
        Schema::dropIfExists('api_partner_secrets');
        Schema::dropIfExists('api_partners');
    }
};
