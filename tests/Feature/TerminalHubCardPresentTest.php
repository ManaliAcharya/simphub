<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Inbound\Models\Client;
use Modules\Inbound\Models\TerminalHubEvent;
use Modules\Inbound\Models\TerminalHubPayment;
use Modules\Inbound\Services\CardPresent\CardPresentClient;
use Modules\Inbound\Services\CardPresent\CardPresentConfig;
use Modules\Inbound\Services\CardPresent\CardPresentSigner as Signer;
use Tests\TestCase;
use Tests\Unit\CardPresentSignerTest;

/** TerminalHub card-present: signed calls, checked answers, webhooks, price calls, read-back. */
class TerminalHubCardPresentTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://terminalhub.test';

    private const CLIENT_ID = 'thc_test';

    /** SimpHub's key pair and TerminalHub's key pair, fresh for the run. */
    private static array $simphub;

    private static array $terminalhub;

    protected function setUp(): void
    {
        parent::setUp();

        self::$simphub ??= CardPresentSignerTest::keyPair();
        self::$terminalhub ??= CardPresentSignerTest::keyPair();

        config(['services.terminalhub' => [
            'base_url'            => self::BASE,
            'client_id'           => self::CLIENT_ID,
            'client_secret'       => 'secret',
            'timeout'             => 5,
            'signing_key_id'      => 'shk_test',
            'signing_private_key' => base64_encode(self::$simphub[0]),
            'public_keys'         => json_encode(['thk_test' => self::$terminalhub[1]]),
            'cp_timeout'          => 5,
        ]]);
        Cache::flush();
        Http::preventStrayRequests();
    }

    /**
     * A TerminalHub answer signed for the request it answers (3b). $sign=false leaves the
     * signature off; $tamper changes the body after signing.
     */
    private function answer(int $status, array $body, bool $sign = true, bool $tamper = false): \Closure
    {
        return function (HttpRequest $request) use ($status, $body, $sign, $tamper) {
            $raw  = json_encode($body, JSON_UNESCAPED_SLASHES);
            $ts   = (string) time();
            $path = parse_url($request->url(), PHP_URL_PATH);
            $sig  = Signer::sign(Signer::responseText($status, $request->method(), $path, $request->header('X-TH-Nonce')[0], self::CLIENT_ID, $ts, $raw), self::$terminalhub[0]);

            return Http::response($tamper ? str_replace('approved', 'APPROVED', $raw) : $raw, $status, $sign
                ? ['X-TH-Key-Id' => 'thk_test', 'X-TH-Timestamp' => $ts, 'X-TH-Signature' => $sig, 'Content-Type' => 'application/json']
                : ['Content-Type' => 'application/json']);
        };
    }

    private function token(): array
    {
        return [self::BASE.'/oauth/token' => Http::response(['access_token' => 'tha_x', 'token_type' => 'Bearer', 'expires_in' => 3600])];
    }

    private function client(): Client
    {
        return Client::query()->forceCreate([
            'id' => (string) Str::uuid(), 'pms_client_id' => (string) Str::uuid(), 'client_name' => 'Corner Cafe LLC', 'client_pms' => 'QUICKBOOKS',
        ]);
    }

    private function payment(string $smid, array $overrides = []): array
    {
        return array_merge([
            'payment_id' => 'pay_1', 'type' => 'sale', 'origin' => 'simphub', 'status' => 'approved', 'status_reason' => null,
            'simphub_merchant_id' => $smid, 'amount_cents' => 150000, 'fee_cents' => 5250, 'total_cents' => 155250, 'currency' => 'USD',
            'external_ref' => ['invoice_id' => '142'], 'original_payment_id' => null,
            'approved' => ['amount_charged_cents' => 155250, 'card_brand' => 'visa', 'card_last4' => '4242'],
            'refunded_cents' => 0, 'voided' => false, 'needs_review' => false, 'review_flags' => [], 'sequence' => 4,
        ], $overrides);
    }

    // ---- Calls to TerminalHub -------------------------------------------------------------

    public function test_every_call_is_signed_and_the_signed_answer_is_accepted(): void
    {
        Http::fake($this->token() + [self::BASE.'/v1/cp/events*' => $this->answer(200, ['items' => [], 'next_after' => null, 'has_more' => false])]);

        $result = app(CardPresentClient::class)->events(null, 50);
        $this->assertTrue($result['ok']);
        $this->assertTrue($result['verified']);

        $sent = Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), '/v1/cp/events'))->first()[0];
        $this->assertSame('Bearer tha_x', $sent->header('Authorization')[0]);
        $this->assertSame('shk_test', $sent->header('X-TH-Key-Id')[0]);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $sent->header('X-TH-Nonce')[0]);
        $text = Signer::requestText('GET', '/v1/cp/events', 'limit=50', self::CLIENT_ID, $sent->header('X-TH-Timestamp')[0], $sent->header('X-TH-Nonce')[0], null, '');
        $this->assertTrue(Signer::verify($text, $sent->header('X-TH-Signature')[0], self::$simphub[1]));
    }

    public function test_an_answer_without_a_valid_terminalhub_signature_is_not_trusted(): void
    {
        $smid = 'sm_abc';
        foreach ([[false, false], [true, true]] as [$sign, $tamper]) {
            Http::fake($this->token() + [self::BASE.'/v1/cp/merchants/*' => $this->answer(200, $this->payment($smid), $sign, $tamper)]);

            $result = app(CardPresentClient::class)->payment($smid, 'pay_1');

            $this->assertFalse($result['ok']);
            $this->assertFalse($result['verified']);
            $this->assertStringContainsString('did not carry a valid TerminalHub signature', $result['error']);
        }
    }

    public function test_creates_send_the_idempotency_key_and_sign_it(): void
    {
        Http::fake($this->token() + [self::BASE.'/v1/cp/merchants/*' => $this->answer(503, ['error' => ['code' => 'busy', 'message' => 'Busy'], 'requestId' => 'r'])]);

        $body   = ['type' => 'sale', 'amount_cents' => 100, 'fee_cents' => 4, 'total_cents' => 104, 'currency' => 'USD'];
        $result = app(CardPresentClient::class)->send('POST', '/v1/cp/merchants/sm_1/payments', $body, [], 'sm_1-inv-142-pay-1');

        $this->assertSame(CardPresentClient::OUTCOME_UNKNOWN, $result['outcome']);
        $this->assertTrue($result['retryable']);
        $this->assertSame('busy', $result['code']);

        $sent = Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), '/payments'))->first()[0];
        $this->assertSame('sm_1-inv-142-pay-1', $sent->header('Idempotency-Key')[0]);
        $text = Signer::requestText('POST', '/v1/cp/merchants/sm_1/payments', '', self::CLIENT_ID, $sent->header('X-TH-Timestamp')[0], $sent->header('X-TH-Nonce')[0], 'sm_1-inv-142-pay-1', $sent->body());
        $this->assertTrue(Signer::verify($text, $sent->header('X-TH-Signature')[0], self::$simphub[1]));
    }

    public function test_instruction_carries_the_request_values_and_verifies_with_our_key(): void
    {
        $token  = app(CardPresentClient::class)->instruction([
            'type' => 'sale', 'smid' => 'sm_1', 'mid' => '999999000001', 'pos' => null,
            'amount_cents' => 150000, 'fee_cents' => 5250, 'total_cents' => 155250, 'currency' => 'USD', 'invoice_id' => '142', 'original_payment_id' => null,
        ], 600);
        $claims = Signer::verifyInstruction($token, self::$simphub[1]);

        $this->assertSame(['v', 'ins', 'type', 'smid', 'mid', 'pos', 'amount_cents', 'fee_cents', 'total_cents', 'currency', 'invoice_id', 'original_payment_id', 'iat', 'exp'], array_keys($claims));
        $this->assertStringStartsWith('ins_', $claims['ins']);
        $this->assertSame(600, $claims['exp'] - $claims['iat']);
        $this->assertSame('shk_test', json_decode(Signer::base64urlDecode(explode('.', $token)[0]), true)['kid']);
    }

    // ---- Webhook receiver -----------------------------------------------------------------

    private function postWebhook(array $event, ?string $signatureHeader = null)
    {
        $raw = json_encode($event, JSON_UNESCAPED_SLASHES);
        $t   = time();
        $sig = Signer::sign(Signer::webhookText($event['id'], $t, $raw), self::$terminalhub[0]);

        return $this->call('POST', route('api.terminalhub.cp.webhook'), [], [], [], [
            'CONTENT_TYPE'               => 'application/json',
            'HTTP_TERMINALHUB_EVENT_ID'  => $event['id'],
            'HTTP_TERMINALHUB_TIMESTAMP' => (string) $t,
            'HTTP_TERMINALHUB_SIGNATURE' => $signatureHeader ?? "t={$t},kid=thk_test,es256={$sig}",
        ], $raw);
    }

    public function test_a_signed_payment_webhook_is_stored_once_and_the_payment_is_read_back(): void
    {
        $client = $this->client();
        $smid   = CardPresentConfig::merchantIdFor($client);
        // The webhook body says $1; TerminalHub's read-back says the real values.
        $event = ['id' => 'evt_1', 'type' => 'payment.approved', 'created_at' => '2026-12-11T10:00:00Z', 'simphub_merchant_id' => $smid,
            'data' => ['payment' => $this->payment($smid, ['total_cents' => 100])]];
        Http::fake($this->token() + [self::BASE.'/v1/cp/merchants/*' => $this->answer(200, $this->payment($smid))]);

        $this->postWebhook($event)->assertOk();
        $this->postWebhook($event)->assertOk(); // a repeat is answered 200 and ignored

        $this->assertSame(1, TerminalHubEvent::query()->count());
        $row = TerminalHubEvent::query()->first();
        $this->assertSame('processed', $row->status);
        $this->assertSame($client->id, $row->client_id);

        $payment = TerminalHubPayment::query()->where('payment_id', 'pay_1')->first();
        $this->assertSame(155250, $payment->total_cents);
        $this->assertSame(155250, $payment->amount_charged_cents);
        $this->assertSame($client->id, $payment->client_id);
        $this->assertSame('142', $payment->invoice_id);
        Http::assertSentCount(2); // token + one read-back
    }

    public function test_an_older_payment_sequence_never_overwrites_a_newer_one(): void
    {
        TerminalHubPayment::remember($this->payment('sm_1', ['status' => 'approved', 'sequence' => 5]));
        $this->assertNull(TerminalHubPayment::remember($this->payment('sm_1', ['status' => 'in_progress', 'sequence' => 3])));
        $this->assertSame('approved', TerminalHubPayment::query()->first()->status);
    }

    public function test_a_failed_read_back_marks_the_event_failed_for_retry(): void
    {
        Http::fake($this->token() + [self::BASE.'/v1/cp/merchants/*' => $this->answer(200, $this->payment('sm_1'), sign: false)]);

        $this->postWebhook(['id' => 'evt_2', 'type' => 'payment.approved', 'simphub_merchant_id' => 'sm_1', 'data' => ['payment' => ['payment_id' => 'pay_1']]])->assertOk();

        $event = TerminalHubEvent::query()->first();
        $this->assertSame('failed', $event->status);
        $this->assertStringContainsString('did not carry a valid TerminalHub signature', $event->error);
        $this->assertSame(0, TerminalHubPayment::query()->count());
    }

    public function test_unsigned_forged_or_stale_webhooks_are_refused(): void
    {
        $event = ['id' => 'evt_3', 'type' => 'test.ping'];
        $t     = time();

        $this->postWebhook($event, '')->assertStatus(401);
        $this->postWebhook($event, "t={$t},kid=thk_test,es256=".Signer::sign('something else', self::$terminalhub[0]))->assertStatus(401);
        $this->postWebhook($event, "t={$t},kid=thk_test,es256=".Signer::sign(Signer::webhookText('evt_3', $t, '{}'), self::$simphub[0]))->assertStatus(401);
        $old = $t - 400;
        $this->postWebhook($event, "t={$old},kid=thk_test,es256=".Signer::sign(Signer::webhookText('evt_3', $old, json_encode($event)), self::$terminalhub[0]))->assertStatus(401);

        $this->assertSame(0, TerminalHubEvent::query()->count());

        $this->postWebhook($event)->assertOk();
        $this->assertSame('processed', TerminalHubEvent::query()->first()->status);
    }

    // ---- Price URL ------------------------------------------------------------------------

    public function test_price_call_is_checked_and_refused_with_a_signed_answer(): void
    {
        $raw  = json_encode(['quote_request_id' => 'q_1', 'simphub_merchant_id' => 'sm_1', 'amount_cents' => 10000]);
        $path = parse_url(route('api.terminalhub.cp.price'), PHP_URL_PATH);
        $t    = time();
        $sig  = Signer::sign(Signer::callbackText('q_1', 'POST', $path, $t, $raw), self::$terminalhub[0]);

        $response = $this->call('POST', route('api.terminalhub.cp.price'), [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_TERMINALHUB_REQUEST_ID' => 'q_1', 'HTTP_TERMINALHUB_SIGNATURE' => "t={$t},kid=thk_test,es256={$sig}",
        ], $raw);

        $response->assertOk();
        $this->assertSame(['accepted' => false, 'reason' => 'adhoc_disabled'], json_decode($response->getContent(), true));
        $ours = Signer::parseSignatureHeader($response->headers->get('SimpHub-Signature'));
        [$kid, $signature] = $ours['pairs'][0];
        $this->assertSame('shk_test', $kid);
        $this->assertTrue(Signer::verify(Signer::quoteText('q_1', $ours['t'], $response->getContent()), $signature, self::$simphub[1]));

        // Signed for another request id: refused.
        $this->call('POST', route('api.terminalhub.cp.price'), [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_TERMINALHUB_REQUEST_ID' => 'q_2', 'HTTP_TERMINALHUB_SIGNATURE' => "t={$t},kid=thk_test,es256={$sig}",
        ], $raw)->assertStatus(401);
    }

    // ---- Catch-up and admin page ----------------------------------------------------------

    public function test_poll_command_stores_new_events_and_saves_the_cursor(): void
    {
        $items = [['id' => 'evt_a', 'type' => 'test.ping'], ['id' => 'evt_b', 'type' => 'terminal.activated', 'simphub_merchant_id' => 'sm_1']];
        Http::fake($this->token() + [self::BASE.'/v1/cp/events*' => $this->answer(200, ['items' => $items, 'next_after' => 'evt_b', 'has_more' => false])]);

        $this->artisan('terminalhub:poll-events')->assertSuccessful();
        $this->artisan('terminalhub:poll-events')->assertSuccessful();

        $this->assertSame(2, TerminalHubEvent::query()->where('source', 'poll')->where('status', 'processed')->count());
        $this->assertSame('evt_b', Cache::get('terminalhub:cp:events-after'));
        $second = Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), '/v1/cp/events'))->last()[0];
        $this->assertStringContainsString('after=evt_b', $second->url());
    }

    public function test_card_payments_tab_is_for_admins_only(): void
    {
        $client = $this->client();
        $admin  = $this->user(UserRole::Admin);
        $agent  = $this->user(UserRole::Agent);

        $this->actingAs($admin)->get(route('inbound.clients.terminals.card', $client->id))
            ->assertOk()
            ->assertSee(CardPresentConfig::merchantIdFor($client))
            ->assertSee('Webhook URL');

        $this->actingAs($agent)->get(route('inbound.clients.terminals.card', $client->id))->assertStatus(403);
    }

    public function test_merchant_ids_map_back_to_the_client(): void
    {
        $id = (string) Str::uuid();
        $this->assertSame($id, CardPresentConfig::clientIdFor(CardPresentConfig::merchantIdFor($id)));
        $this->assertNull(CardPresentConfig::clientIdFor('sm_4821'));
        $this->assertTrue(CardPresentConfig::registrable('https://app.example.com/api/v1/terminalhub/webhook'));
        $this->assertFalse(CardPresentConfig::registrable('http://localhost/api/v1/terminalhub/webhook'));
        $this->assertFalse(CardPresentConfig::registrable('https://10.0.0.1/hook'));
    }

    private function user(UserRole $role): User
    {
        return User::query()->forceCreate([
            'name' => ucfirst($role->value), 'email' => Str::random(8).'@example.com', 'password' => 'password', 'role' => $role,
        ]);
    }
}
