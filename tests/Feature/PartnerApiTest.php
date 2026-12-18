<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Audit\Models\AuditLog;
use Modules\Billing\Models\Invoice;
use Modules\Billing\Models\PaymentSession;
use Modules\Billing\Models\Transaction;
use Modules\Inbound\Models\ApiPartner;
use Modules\Inbound\Models\ApiPartnerLog;
use Modules\Inbound\Models\ApiPartnerSecret;
use Modules\Inbound\Models\Client;
use Modules\Inbound\Services\PartnerApi\PartnerApiCredentials;
use Modules\Inbound\Services\PartnerApi\PartnerApiSigner as Signer;
use Tests\TestCase;
use Tests\Unit\CardPresentSignerTest;

/** SimpHub Public API: client-credentials tokens, signed requests and answers, transactions by period. */
class PartnerApiTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'sps_test_secret_0123456789abcdefghijklmnopqrstuv';

    private static array $simphubKeys;

    private static array $partnerKeys;

    private ApiPartner $partner;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();

        self::$simphubKeys ??= CardPresentSignerTest::keyPair();
        self::$partnerKeys ??= CardPresentSignerTest::keyPair();

        config(['services.partner_api' => [
            'signing_key_id' => 'smk_test', 'signing_private_key' => base64_encode(self::$simphubKeys[0]),
            'require_https' => false, 'default_timezone' => 'America/New_York', 'token_ttl' => 3600, 'rate_per_minute' => 60,
        ]]);
        Cache::flush();

        $this->client  = $this->makeClient('Example Law Firm');
        $this->partner = $this->makePartner([$this->client]);
    }

    // ---- helpers --------------------------------------------------------------------------

    private function makeClient(string $name, array $overrides = []): Client
    {
        return Client::query()->forceCreate(array_merge([
            'id' => (string) Str::uuid(), 'pms_client_id' => (string) Str::uuid(), 'client_name' => $name, 'client_pms' => 'CUSTOM',
        ], $overrides));
    }

    private function makePartner(array $clients, array $overrides = []): ApiPartner
    {
        $partner = ApiPartner::query()->create(array_merge([
            'name' => 'Reporting Co', 'client_id' => 'spc_test'.Str::lower(Str::random(6)), 'status' => 'active',
            'scopes' => ['clients:read', 'transactions:read'],
        ], $overrides));
        $partner->secrets()->create(['secret_hash' => PartnerApiCredentials::hash(self::SECRET), 'hint' => substr(self::SECRET, -4)]);
        $partner->keys()->create(['key_id' => 'ptk_test', 'public_key' => self::$partnerKeys[1]]);
        $partner->clients()->sync(collect($clients)->pluck('id')->all());

        return $partner;
    }

    private function tokenRequest(string $clientId, string $secret, array $body = ['grant_type' => 'client_credentials']): TestResponse
    {
        return $this->withHeaders(['Authorization' => 'Basic '.base64_encode($clientId.':'.$secret)])
            ->post('/api/oauth/token', $body);
    }

    private function token(array $body = ['grant_type' => 'client_credentials']): string
    {
        return $this->tokenRequest($this->partner->client_id, self::SECRET, $body)->assertOk()->json('access_token');
    }

    /** A request signed by the partner, as the guide tells partners to sign it. */
    private function signedGet(string $path, array $query = [], ?string $token = null, array $tweak = []): TestResponse
    {
        $token ??= $this->token();
        $ts    = (string) ($tweak['timestamp'] ?? time());
        $nonce = $tweak['nonce'] ?? Signer::nonce();
        $text  = Signer::requestText('GET', $path, Signer::canonicalQuery($query), $this->partner->client_id, $ts, $nonce, null, '');
        $sig   = $tweak['signature'] ?? Signer::sign($text, self::$partnerKeys[0]);

        $headers = array_filter([
            'Authorization' => 'Bearer '.$token, 'X-SH-Key-Id' => $tweak['key_id'] ?? 'ptk_test',
            'X-SH-Timestamp' => $ts, 'X-SH-Nonce' => $nonce, 'X-SH-Signature' => $sig,
        ], fn ($v) => $v !== null);
        foreach ($tweak['drop'] ?? [] as $name) {
            unset($headers[$name]);
        }
        $this->flushHeaders();

        return $this->withHeaders($headers)->get($path.($query ? '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986) : ''));
    }

    /** SimpHub's signature on the answer checks with SimpHub's public key. */
    private function assertSignedAnswer(TestResponse $response, string $path, string $nonce = ''): void
    {
        $text = Signer::responseText($response->status(), 'GET', $path, $nonce, $this->partner->client_id, (string) $response->headers->get('X-SH-Timestamp'), (string) $response->getContent());
        $this->assertSame('smk_test', $response->headers->get('X-SH-Key-Id'));
        $this->assertTrue(Signer::verify($text, (string) $response->headers->get('X-SH-Signature'), self::$simphubKeys[1]), 'SimpHub answer signature');
    }

    private function txn(Client $client, array $overrides = [], ?string $paymentMethod = 'CARD'): Transaction
    {
        $invoice = Invoice::query()->forceCreate([
            'id' => (string) Str::uuid(), 'pms_source' => 'custom', 'external_invoice_id' => (string) Str::uuid(), 'external_client_id' => 'c1',
            'pms_client_id' => $client->pms_client_id, 'invoice_number' => 'INV-'.random_int(1000, 9999), 'status' => 'PAID', 'fund_type' => 'OPERATING',
            'amount_cents' => 10000, 'currency' => 'USD',
        ]);
        $session = $paymentMethod ? PaymentSession::query()->forceCreate([
            'id' => (string) Str::uuid(), 'invoice_id' => $invoice->id, 'status' => 'COMPLETED', 'payment_method' => $paymentMethod,
            'fund_type' => 'OPERATING', 'idempotency_key' => (string) Str::uuid(), 'hosted_url_token' => (string) Str::uuid(), 'expires_at' => now()->addDay(),
        ]) : null;

        $created = $overrides['created_at'] ?? now();
        unset($overrides['created_at']);
        $txn = Transaction::query()->forceCreate(array_merge([
            'id' => (string) Str::uuid(), 'payment_session_id' => $session?->id, 'invoice_id' => $invoice->id, 'routing_rule_id' => null,
            'gateway' => 'fluidpay', 'mid' => '999999000001', 'gateway_txn_id' => 'TXN-'.random_int(1000, 9999), 'gateway_token' => 'tok_secret_value',
            'status' => 'CAPTURED', 'transaction_type' => 'debit', 'fund_type' => 'OPERATING', 'amount_cents' => 10000, 'fee_cents' => 300,
            'currency' => 'USD', 'cardholder_first_name' => 'Jane', 'cardholder_last_name' => 'Doe', 'billing_address' => ['line1' => '1 Main St'],
            'gateway_response' => ['raw' => 'secret'],
        ], $overrides));
        $txn->forceFill(['created_at' => $created])->saveQuietly();

        return $txn;
    }

    // ---- token ----------------------------------------------------------------------------

    public function test_token_is_issued_for_the_right_secret_and_stored_only_as_a_hash(): void
    {
        $response = $this->tokenRequest($this->partner->client_id, self::SECRET)->assertOk()
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('expires_in', 3600)
            ->assertJsonPath('scope', 'clients:read transactions:read');

        $token = $response->json('access_token');
        $this->assertStringStartsWith('spa_', $token);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertDatabaseHas('api_partner_tokens', ['token_hash' => hash('sha256', $token)]);
        $this->assertDatabaseMissing('api_partner_tokens', ['token_hash' => $token]);
    }

    public function test_token_refuses_a_wrong_secret_an_unknown_id_and_a_suspended_partner(): void
    {
        $this->tokenRequest($this->partner->client_id, 'sps_wrong')->assertStatus(401)->assertJsonPath('error', 'invalid_client');
        $this->tokenRequest('spc_nobody', self::SECRET)->assertStatus(401)->assertJsonPath('error', 'invalid_client');

        $this->partner->update(['status' => 'suspended']);
        $this->tokenRequest($this->partner->client_id, self::SECRET)->assertStatus(401)->assertJsonPath('error', 'invalid_client');
    }

    public function test_token_checks_grant_type_and_scope(): void
    {
        $this->tokenRequest($this->partner->client_id, self::SECRET, ['grant_type' => 'password'])
            ->assertStatus(400)->assertJsonPath('error', 'unsupported_grant_type');
        $this->tokenRequest($this->partner->client_id, self::SECRET, ['grant_type' => 'client_credentials', 'scope' => 'refunds:write'])
            ->assertStatus(400)->assertJsonPath('error', 'invalid_scope');
        $this->tokenRequest($this->partner->client_id, self::SECRET, ['grant_type' => 'client_credentials', 'scope' => 'clients:read'])
            ->assertOk()->assertJsonPath('scope', 'clients:read');
    }

    public function test_token_slows_down_after_ten_failures_from_one_address(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->tokenRequest($this->partner->client_id, 'sps_wrong')->assertStatus(401);
        }
        $this->tokenRequest($this->partner->client_id, self::SECRET)->assertStatus(429)
            ->assertJsonPath('error', 'slow_down')->assertHeader('Retry-After');
    }

    public function test_https_is_required_when_switched_on(): void
    {
        config(['services.partner_api.require_https' => true]);

        // Plain http on purpose; the app URL may be https.
        $this->withHeaders(['Authorization' => 'Basic '.base64_encode($this->partner->client_id.':'.self::SECRET)])
            ->post('http://localhost/api/oauth/token', ['grant_type' => 'client_credentials'])
            ->assertStatus(400)->assertJsonPath('error', 'invalid_request');
    }

    // ---- signed calls ---------------------------------------------------------------------

    public function test_signed_call_lists_only_granted_clients_with_a_signed_answer(): void
    {
        $this->makeClient('Someone Else');
        $nonce = Signer::nonce();

        $response = $this->signedGet('/api/v1/clients', [], null, ['nonce' => $nonce])->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.client_id', $this->client->id)
            ->assertJsonPath('items.0.timezone', 'America/New_York');
        $this->assertStringStartsWith('req_', $response->json('requestId'));
        $this->assertSignedAnswer($response, '/api/v1/clients', $nonce);

        $log = ApiPartnerLog::query()->where('path', '/api/v1/clients')->firstOrFail();
        $this->assertSame($this->partner->id, $log->api_partner_id);
        $this->assertSame(200, $log->status);
    }

    public function test_unsigned_and_badly_signed_calls_are_refused_with_signed_errors(): void
    {
        $token = $this->token();

        $nonce = Signer::nonce();
        $r     = $this->signedGet('/api/v1/clients', [], $token, ['drop' => ['X-SH-Signature'], 'nonce' => $nonce])->assertStatus(401)->assertJsonPath('error.code', 'signature_invalid');
        $this->assertSignedAnswer($r, '/api/v1/clients', $nonce);

        $this->signedGet('/api/v1/clients', [], $token, ['signature' => base64_encode('not a signature')])
            ->assertStatus(401)->assertJsonPath('error.code', 'signature_invalid');
        $this->signedGet('/api/v1/clients', [], $token, ['key_id' => 'ptk_other'])
            ->assertStatus(401)->assertJsonPath('error.code', 'key_unknown');
        $this->signedGet('/api/v1/clients', [], $token, ['timestamp' => time() - 400])
            ->assertStatus(401)->assertJsonPath('error.code', 'clock_skew')->assertJsonStructure(['error' => ['details' => ['server_time']]]);
    }

    public function test_a_signed_query_cannot_be_changed_in_transit(): void
    {
        $token = $this->token();
        $ts    = (string) time();
        $nonce = Signer::nonce();
        $text  = Signer::requestText('GET', '/api/v1/clients', Signer::canonicalQuery(['page' => '1']), $this->partner->client_id, $ts, $nonce, null, '');

        $this->withHeaders([
            'Authorization' => 'Bearer '.$token, 'X-SH-Key-Id' => 'ptk_test', 'X-SH-Timestamp' => $ts,
            'X-SH-Nonce' => $nonce, 'X-SH-Signature' => Signer::sign($text, self::$partnerKeys[0]),
        ])->get('/api/v1/clients?page=2')->assertStatus(401)->assertJsonPath('error.code', 'signature_invalid');
    }

    public function test_a_nonce_cannot_be_used_twice(): void
    {
        $token = $this->token();
        $nonce = Signer::nonce();

        $this->signedGet('/api/v1/clients', [], $token, ['nonce' => $nonce])->assertOk();
        $this->signedGet('/api/v1/clients', [], $token, ['nonce' => $nonce])->assertStatus(401)->assertJsonPath('error.code', 'nonce_reused');
    }

    public function test_expired_revoked_and_suspended_tokens_are_refused(): void
    {
        $token = $this->token();
        $this->partner->update(['status' => 'suspended']);
        $this->signedGet('/api/v1/clients', [], $token)->assertStatus(401)->assertJsonPath('error.code', 'invalid_token');

        $this->partner->update(['status' => 'active']);
        $this->partner->tokens()->update(['expires_at' => now()->subSecond()]);
        $this->signedGet('/api/v1/clients', [], $token)->assertStatus(401)->assertJsonPath('error.code', 'invalid_token');

        $this->signedGet('/api/v1/clients', [], 'spa_made_up')->assertStatus(401)->assertJsonPath('error.code', 'invalid_token');
    }

    public function test_a_token_without_the_scope_gets_403(): void
    {
        $token = $this->token(['grant_type' => 'client_credentials', 'scope' => 'clients:read']);

        $this->signedGet("/api/v1/clients/{$this->client->id}/transactions", ['month' => '2026-11'], $token)
            ->assertStatus(403)->assertJsonPath('error.code', 'insufficient_scope');
    }

    public function test_ip_allowlist_and_rate_limit(): void
    {
        $token = $this->token();
        $this->partner->update(['ip_allowlist' => ['203.0.113.0/24']]);
        $this->signedGet('/api/v1/clients', [], $token)->assertStatus(403)->assertJsonPath('error.code', 'ip_not_allowed');

        $this->partner->update(['ip_allowlist' => ['127.0.0.1']]);
        config(['services.partner_api.rate_per_minute' => 2]);
        $this->signedGet('/api/v1/clients', [], $token)->assertOk();
        $this->signedGet('/api/v1/clients', [], $token)->assertOk();
        $this->signedGet('/api/v1/clients', [], $token)->assertStatus(429)->assertJsonPath('error.code', 'rate_limited')->assertHeader('Retry-After');
    }

    // ---- transactions ---------------------------------------------------------------------

    public function test_transactions_for_a_month_use_the_client_time_zone_and_total_the_period(): void
    {
        // 2026-12-01 03:00 UTC is still 30 November in New York.
        $lateNov = $this->txn($this->client, ['created_at' => '2026-12-01 03:00:00', 'amount_cents' => 100000, 'fee_cents' => 2000]);
        // 2026-11-01 03:00 UTC is still 31 October in New York: not in November.
        $this->txn($this->client, ['created_at' => '2026-11-01 03:00:00']);
        $mid = $this->txn($this->client, ['created_at' => '2026-11-15 12:00:00', 'amount_cents' => 50000, 'fee_cents' => 1000]);
        $this->txn($this->client, ['created_at' => '2026-11-16 12:00:00', 'transaction_type' => 'credit', 'status' => 'REFUNDED', 'amount_cents' => 20000, 'fee_cents' => 0, 'parent_transaction_id' => $mid->id]);
        $this->txn($this->client, ['created_at' => '2026-11-17 12:00:00', 'status' => 'DECLINED', 'amount_cents' => 7000]);
        $this->txn($this->makeClient('Not granted'), ['created_at' => '2026-11-15 12:00:00']);

        $path     = "/api/v1/clients/{$this->client->id}/transactions";
        $response = $this->signedGet($path, ['month' => '2026-11'])->assertOk()
            ->assertJsonPath('period', ['from' => '2026-11-01', 'to' => '2026-11-30', 'timezone' => 'America/New_York'])
            ->assertJsonPath('summary.count', 4)
            ->assertJsonPath('summary.payments_cents', 150000)
            ->assertJsonPath('summary.fees_cents', 3000)
            ->assertJsonPath('summary.refunds_cents', 20000)
            ->assertJsonPath('summary.net_cents', 127000)
            ->assertJsonPath('summary.currency', 'USD')
            ->assertJsonPath('items.0.transaction_id', $lateNov->id)
            ->assertJsonPath('items.0.created_at', '2026-11-30T22:00:00-05:00')
            ->assertJsonPath('items.0.type', 'payment')
            ->assertJsonPath('items.0.method', 'card')
            ->assertJsonPath('items.0.channel', 'online')
            ->assertJsonPath('items.1.type', 'payment')
            ->assertJsonPath('items.2.type', 'refund')
            ->assertJsonPath('items.2.parent_transaction_id', $mid->id);

        $raw = (string) $response->getContent();
        foreach (['tok_secret_value', 'Jane', '1 Main St', 'gateway_token', 'gateway_response', 'billing_address', 'cardholder', '999999000001'] as $secret) {
            $this->assertStringNotContainsString($secret, $raw, "answer must not contain {$secret}");
        }
    }

    public function test_terminal_card_details_ach_and_filters(): void
    {
        $this->txn($this->client, [
            'created_at' => '2026-11-10 15:00:00', 'gateway' => 'terminalhub',
            'gateway_response' => ['approved' => ['card_brand' => 'visa', 'card_last4' => '1111', 'auth_code' => 'A1']],
        ], null);
        $this->txn($this->client, [
            'created_at' => '2026-11-11 15:00:00', 'settlement_status' => 'SETTLED', 'settled_at' => '2026-11-14 15:00:00',
        ], 'ACH');

        $path = "/api/v1/clients/{$this->client->id}/transactions";
        $this->signedGet($path, ['from' => '2026-11-01', 'to' => '2026-11-30', 'channel' => 'terminal'])->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.channel', 'terminal')
            ->assertJsonPath('items.0.method', 'card')
            ->assertJsonPath('items.0.card_brand', 'visa')
            ->assertJsonPath('items.0.card_last4', '1111')
            ->assertJsonPath('items.0.ach', null);

        $this->signedGet($path, ['year' => '2026', 'method' => 'ach'])->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.method', 'ach')
            ->assertJsonPath('items.0.card_last4', null)
            ->assertJsonPath('items.0.ach.settlement_status', 'SETTLED')
            ->assertJsonPath('items.0.settled_at', '2026-11-14T10:00:00-05:00');
    }

    public function test_period_and_query_validation(): void
    {
        $path = "/api/v1/clients/{$this->client->id}/transactions";

        $this->signedGet($path)->assertStatus(422)->assertJsonPath('error.code', 'invalid_period');
        $this->signedGet($path, ['month' => '2026-11', 'year' => '2026'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_period');
        $this->signedGet($path, ['from' => '2026-11-01'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_period');
        $this->signedGet($path, ['month' => '2026-13'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_period');
        $this->signedGet($path, ['from' => '2026-02-30', 'to' => '2026-03-01'])->assertStatus(422);
        $this->signedGet($path, ['from' => '2026-12-01', 'to' => '2026-11-01'])->assertStatus(422);
        $this->signedGet($path, ['from' => '2025-01-01', 'to' => '2026-01-02'])->assertStatus(422)->assertJsonPath('error.details.max_days', 366);
        $this->signedGet($path, ['from' => '2024-01-01', 'to' => '2024-12-31'])->assertOk(); // 366 days, leap year

        $this->signedGet($path, ['month' => '2026-11', 'status' => ''])->assertStatus(400)->assertJsonPath('error.code', 'invalid_request')
            ->assertJsonPath('error.details.issues.0.field', 'status');
        $this->signedGet($path, ['month' => '2026-11', 'months' => '1'])->assertStatus(400)->assertJsonPath('error.details.issues.0.field', 'months');
        $this->signedGet($path, ['month' => '2026-11', 'pageSize' => '101'])->assertStatus(400);
        $this->signedGet($path, ['month' => '2026-11', 'type' => 'charge'])->assertStatus(400);
    }

    public function test_clients_not_granted_or_unknown_get_the_same_404(): void
    {
        $other = $this->makeClient('Not granted');

        $this->signedGet("/api/v1/clients/{$other->id}/transactions", ['month' => '2026-11'])
            ->assertStatus(404)->assertJsonPath('error.code', 'client_not_found');
        $this->signedGet('/api/v1/clients/'.Str::uuid().'/transactions', ['month' => '2026-11'])
            ->assertStatus(404)->assertJsonPath('error.code', 'client_not_found');
        $this->signedGet('/api/v1/clients/not-a-uuid/transactions', ['month' => '2026-11'])
            ->assertStatus(404)->assertJsonPath('error.code', 'client_not_found');
    }

    public function test_pages(): void
    {
        foreach (range(1, 3) as $day) {
            $this->txn($this->client, ['created_at' => "2026-11-0{$day} 15:00:00"]);
        }
        $path = "/api/v1/clients/{$this->client->id}/transactions";

        $this->signedGet($path, ['month' => '2026-11', 'pageSize' => '2', 'page' => '2'])->assertOk()
            ->assertJsonPath('total', 3)->assertJsonPath('totalPages', 2)->assertJsonPath('page', 2)
            ->assertJsonCount(1, 'items')->assertJsonPath('summary.count', 3);
    }

    public function test_openapi_contract_is_public(): void
    {
        $this->get('/api/v1/openapi.json')->assertOk()
            ->assertJsonPath('openapi', '3.0.3')
            ->assertJsonPath('info.x-simphub-signing-keys.0.kid', 'smk_test')
            ->assertJsonStructure(['paths' => ['/oauth/token', '/v1/clients', '/v1/clients/{client_id}/transactions']]);
    }

    // ---- admin ----------------------------------------------------------------------------

    private function admin(bool $superAdmin = true, UserRole $role = UserRole::Admin): User
    {
        return User::query()->forceCreate([
            'name' => 'Admin '.Str::random(4), 'email' => Str::random(8).'@example.com', 'password' => 'password',
            'role' => $role, 'is_super_admin' => $superAdmin,
        ]);
    }

    public function test_only_super_admins_open_api_partners(): void
    {
        $this->actingAs($this->admin(false))->get(route('inbound.api-partners.index'))->assertForbidden();
        $this->actingAs($this->admin(true, UserRole::Agent))->get(route('inbound.api-partners.index'))->assertForbidden();
        $this->actingAs($this->admin())->get(route('inbound.api-partners.index'))->assertOk()->assertSee('Reporting Co');
    }

    public function test_super_admin_creates_a_partner_and_sees_the_secret_once(): void
    {
        $admin = $this->admin();

        $response = $this->actingAs($admin)->post(route('inbound.api-partners.store'), [
            'name' => 'Ledger Partner', 'contact_email' => 'dev@example.com', 'scopes' => ['transactions:read'],
            'clients' => [$this->client->id], 'ip_allowlist' => "127.0.0.1\n198.51.100.0/24", 'sandbox_key' => '1',
        ]);

        $partner = ApiPartner::query()->where('name', 'Ledger Partner')->firstOrFail();
        $response->assertRedirect(route('inbound.api-partners.show', $partner));
        $creds = session('partner_credentials');
        $this->assertSame($partner->client_id, $creds['client_id']);
        $this->assertStringStartsWith('sps_', $creds['client_secret']);
        $this->assertStringContainsString('PRIVATE KEY', $creds['private_key']);
        $this->assertSame(['transactions:read'], $partner->scopeList());
        $this->assertSame(['127.0.0.1', '198.51.100.0/24'], $partner->ip_allowlist);
        $this->assertSame([$this->client->id], $partner->clients()->pluck('clients.id')->all());

        // Only the hash is kept, and the private key is not kept at all.
        $this->assertSame(hash('sha256', $creds['client_secret']), ApiPartnerSecret::query()->where('api_partner_id', $partner->id)->value('secret_hash'));
        $this->assertStringNotContainsString('PRIVATE', (string) $partner->keys()->value('public_key'));
        $this->assertTrue(AuditLog::query()->where('event_type', 'API_PARTNER_CREATED')->where('entity_id', $partner->id)->exists());

        // Shown on the page the admin lands on, then never again.
        $this->actingAs($admin)->get(route('inbound.api-partners.show', $partner))->assertOk()->assertSee($creds['client_secret'])->assertSee('Download credentials file');
        $this->actingAs($admin)->get(route('inbound.api-partners.show', $partner))->assertOk()->assertDontSee($creds['client_secret']);

        // The secret works.
        $this->tokenRequest($partner->client_id, $creds['client_secret'])->assertOk();
    }

    public function test_revoking_a_partner_stops_its_live_tokens(): void
    {
        $token = $this->token();

        $this->actingAs($this->admin())->post(route('inbound.api-partners.status', $this->partner), ['status' => 'revoked'])->assertRedirect();

        $this->signedGet('/api/v1/clients', [], $token)->assertStatus(401)->assertJsonPath('error.code', 'invalid_token');
        $this->tokenRequest($this->partner->client_id, self::SECRET)->assertStatus(401);
    }

    public function test_admin_refuses_a_public_key_that_is_not_p256(): void
    {
        $this->actingAs($this->admin())->post(route('inbound.api-partners.keys.add', $this->partner), [
            'key_id' => 'ptk_bad', 'public_key' => "-----BEGIN PUBLIC KEY-----\nnot a key\n-----END PUBLIC KEY-----",
        ])->assertSessionHasErrors('public_key');

        $this->actingAs($this->admin())->post(route('inbound.api-partners.keys.add', $this->partner), [
            'key_id' => 'smk_reserved', 'public_key' => self::$partnerKeys[1],
        ])->assertSessionHasErrors('key_id');
    }
}
