<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Billing\Models\Invoice;
use Modules\Billing\Models\Transaction;
use Modules\Inbound\Models\Client;
use Modules\Inbound\Models\TerminalHubMerchant;
use Modules\Inbound\Models\TerminalHubPayment;
use Modules\Inbound\Models\TerminalHubRequest;
use Modules\Inbound\Services\CardPresent\CardPresentConfig;
use Modules\Inbound\Services\CardPresent\CardPresentInvoiceStatus;
use Modules\Inbound\Services\CardPresent\CardPresentPayments;
use Modules\Inbound\Services\CardPresent\CardPresentSigner as Signer;
use Modules\Payment\Events\PaymentApproved;
use Tests\TestCase;
use Tests\Unit\CardPresentSignerTest;

/** TerminalHub card-present, phase 2: merchant on, Pay on terminal, recording, void/refund, needs checking, ad-hoc price. */
class TerminalHubPayOnTerminalTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://terminalhub.test';

    private const CLIENT_ID = 'thc_test';

    private static array $simphub;

    private static array $terminalhub;

    protected function setUp(): void
    {
        parent::setUp();

        self::$simphub ??= CardPresentSignerTest::keyPair();
        self::$terminalhub ??= CardPresentSignerTest::keyPair();

        config(['services.terminalhub' => [
            'base_url' => self::BASE, 'client_id' => self::CLIENT_ID, 'client_secret' => 'secret', 'timeout' => 5,
            'signing_key_id' => 'shk_test', 'signing_private_key' => base64_encode(self::$simphub[0]),
            'public_keys' => json_encode(['thk_test' => self::$terminalhub[1]]), 'cp_timeout' => 5,
        ]]);
        Cache::flush();
        Http::preventStrayRequests();
    }

    // ---- helpers --------------------------------------------------------------------------

    /** A TerminalHub answer signed for the request it answers; $body may be a closure of the request. */
    private function answer(int $status, array|\Closure $body): \Closure
    {
        return function (HttpRequest $request) use ($status, $body) {
            $raw  = json_encode($body instanceof \Closure ? $body($request) : $body, JSON_UNESCAPED_SLASHES);
            $ts   = (string) time();
            $path = parse_url($request->url(), PHP_URL_PATH);
            $sig  = Signer::sign(Signer::responseText($status, $request->method(), $path, $request->header('X-TH-Nonce')[0], self::CLIENT_ID, $ts, $raw), self::$terminalhub[0]);

            return Http::response($raw, $status, ['X-TH-Key-Id' => 'thk_test', 'X-TH-Timestamp' => $ts, 'X-TH-Signature' => $sig, 'Content-Type' => 'application/json']);
        };
    }

    private function token(): array
    {
        return [self::BASE.'/oauth/token' => Http::response(['access_token' => 'tha_x', 'token_type' => 'Bearer', 'expires_in' => 3600])];
    }

    private function client(array $overrides = []): Client
    {
        return Client::query()->forceCreate(array_merge([
            'id' => (string) Str::uuid(), 'pms_client_id' => (string) Str::uuid(), 'client_name' => 'Corner Cafe LLC', 'client_pms' => 'CUSTOM',
            'fee_surcharge_enabled' => true, 'cc_fee_percent' => '3.5',
        ], $overrides));
    }

    private function merchant(Client $client): TerminalHubMerchant
    {
        return TerminalHubMerchant::query()->create([
            'client_id' => $client->id, 'simphub_merchant_id' => CardPresentConfig::merchantIdFor($client), 'mid' => '999999000001',
            'status' => 'active', 'mid_last4' => '0001', 'settings' => ['adhoc_enabled' => false, 'adhoc_max_cents' => 500000, 'payment_expiry_minutes' => 30, 'max_attempts' => 5, 'daily_refund_cap_cents' => 500000],
        ]);
    }

    private function invoice(Client $client, array $overrides = []): Invoice
    {
        return Invoice::query()->forceCreate(array_merge([
            'id' => (string) Str::uuid(), 'pms_source' => 'custom', 'external_invoice_id' => (string) Str::uuid(), 'external_client_id' => 'c1',
            'pms_client_id' => $client->pms_client_id, 'invoice_number' => '142', 'status' => 'SENT', 'fund_type' => 'OPERATING',
            'amount_cents' => 150000, 'currency' => 'USD', 'customer' => ['name' => 'Jane Doe'],
        ], $overrides));
    }

    private function terminal(): array
    {
        return ['pos_terminal_id' => 'pos_1', 'label' => 'Front desk 1', 'status' => 'active', 'tid' => 'T0001', 'serial' => 'N96DEMO00001', 'online' => true];
    }

    /** TerminalHub's payment object for a sale built from the request SimpHub sent. */
    private function paymentFrom(array $body, string $smid, array $overrides = []): array
    {
        return array_merge([
            'payment_id' => 'pay_1', 'type' => 'sale', 'origin' => 'simphub', 'status' => 'pending', 'status_reason' => null, 'simphub_merchant_id' => $smid,
            'amount_cents' => $body['amount_cents'], 'fee_cents' => $body['fee_cents'], 'total_cents' => $body['total_cents'], 'currency' => 'USD',
            'description' => $body['description'] ?? null, 'external_ref' => $body['external_ref'] ?? null,
            'target_pos_terminal_id' => $body['target_pos_terminal_id'] ?? null, 'terminal_label' => 'Front desk 1', 'original_payment_id' => null,
            'approved' => null, 'refunded_cents' => 0, 'voided' => false, 'needs_review' => false, 'review_flags' => [], 'sequence' => 1,
        ], $overrides);
    }

    private function approvedSale(Client $client, Invoice $invoice, array $overrides = []): array
    {
        return array_merge($this->paymentFrom([
            'amount_cents' => 150000, 'fee_cents' => 5250, 'total_cents' => 155250, 'description' => 'Invoice 142',
            'external_ref' => ['invoice_id' => $invoice->id], 'target_pos_terminal_id' => 'pos_1',
        ], CardPresentConfig::merchantIdFor($client)), [
            'status' => 'approved', 'sequence' => 4,
            'approved' => ['amount_charged_cents' => 155250, 'card_brand' => 'visa', 'card_last4' => '4242', 'processor_transaction_id' => '185903785776385', 'completed_at' => '2026-12-14T15:01:12Z'],
        ], $overrides);
    }

    private function postWebhook(array $event)
    {
        $raw = json_encode($event, JSON_UNESCAPED_SLASHES);
        $t   = time();
        $sig = Signer::sign(Signer::webhookText($event['id'], $t, $raw), self::$terminalhub[0]);

        return $this->call('POST', route('api.terminalhub.cp.webhook'), [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_TERMINALHUB_EVENT_ID' => $event['id'],
            'HTTP_TERMINALHUB_TIMESTAMP' => (string) $t, 'HTTP_TERMINALHUB_SIGNATURE' => "t={$t},kid=thk_test,es256={$sig}",
        ], $raw);
    }

    private function user(UserRole $role = UserRole::Admin): User
    {
        return User::query()->forceCreate(['name' => 'User '.Str::random(4), 'email' => Str::random(8).'@example.com', 'password' => 'password', 'role' => $role]);
    }

    // ---- Merchant on ----------------------------------------------------------------------

    public function test_admin_turns_card_payments_on_with_the_mid(): void
    {
        $client = $this->client();
        $smid   = CardPresentConfig::merchantIdFor($client);
        Http::fake($this->token() + [self::BASE.'/v1/cp/merchants/*' => $this->answer(200, [
            'simphub_merchant_id' => $smid, 'status' => 'active', 'mid_last4' => '0001', 'terminals_registered' => 1,
            'settings' => ['adhoc_enabled' => false, 'adhoc_max_cents' => 500000, 'payment_expiry_minutes' => 30, 'max_attempts' => 5, 'daily_refund_cap_cents' => 500000],
        ])]);

        $this->actingAs($this->user())
            ->post(route('inbound.clients.terminals.card.action', [$client->id, 'merchant-on']), ['mid' => '999999000001'])
            ->assertRedirect()->assertSessionHas('success');

        $sent = Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), '/v1/cp/merchants/'))->first()[0];
        $this->assertSame('PUT', $sent->method());
        $this->assertSame(['mid' => '999999000001', 'name' => 'Corner Cafe LLC'], json_decode($sent->body(), true));
        $this->assertTrue(TerminalHubMerchant::activeFor($client->id)->isActive());
    }

    public function test_agents_cannot_use_card_payment_actions(): void
    {
        $client = $this->client();
        $this->actingAs($this->user(UserRole::Agent))
            ->post(route('inbound.clients.terminals.card.action', [$client->id, 'merchant-off']))
            ->assertStatus(403);
    }

    // ---- Pay on terminal ------------------------------------------------------------------

    public function test_sale_sends_fee_from_simphub_and_an_instruction_equal_to_the_request(): void
    {
        $client  = $this->client();
        $smid    = $this->merchant($client)->simphub_merchant_id;
        $invoice = $this->invoice($client);
        Http::fake($this->token() + [
            self::BASE.'/v1/cp/merchants/*/terminals' => $this->answer(200, ['items' => [$this->terminal()]]),
            self::BASE.'/v1/cp/merchants/*/payments'  => $this->answer(201, fn (HttpRequest $r) => $this->paymentFrom(json_decode($r->body(), true), $smid)),
        ]);

        $result = app(CardPresentPayments::class)->sendSale($client, $invoice, 'pos_1', 'simphub_user_1');
        $this->assertTrue($result['ok'], $result['message']);

        $sent = Http::recorded(fn (HttpRequest $r) => str_ends_with(parse_url($r->url(), PHP_URL_PATH), '/payments'))->first()[0];
        $body = json_decode($sent->body(), true);
        $this->assertSame([150000, 5250, 155250], [$body['amount_cents'], $body['fee_cents'], $body['total_cents']]); // 3.5% of $1,500
        $this->assertSame('pos_1', $body['target_pos_terminal_id']);
        $this->assertSame(['invoice_id' => $invoice->id, 'invoice_number' => '142'], $body['external_ref']);
        $this->assertMatchesRegularExpression('/^'.$smid.'-sale-[0-9A-Z]{26}$/', $sent->header('Idempotency-Key')[0]);

        $claims = Signer::verifyInstruction($body['instruction'], self::$simphub[1]);
        $this->assertSame(['sale', $smid, '999999000001', 'pos_1', 150000, 5250, 155250, 'USD', $invoice->id, null],
            [$claims['type'], $claims['smid'], $claims['mid'], $claims['pos'], $claims['amount_cents'], $claims['fee_cents'], $claims['total_cents'], $claims['currency'], $claims['invoice_id'], $claims['original_payment_id']]);

        $this->assertSame('sent', TerminalHubRequest::query()->first()->status);
        $this->assertSame('Sent to terminal', CardPresentInvoiceStatus::for([$invoice->id])[$invoice->id]['label']);

        // One open payment per invoice.
        $again = app(CardPresentPayments::class)->sendSale($client, $invoice, 'pos_1', 'simphub_user_1');
        $this->assertFalse($again['ok']);
        $this->assertStringContainsString('already open', $again['message']);
    }

    public function test_trust_invoices_never_go_to_the_terminal(): void
    {
        $client = $this->client();
        $quote  = app(CardPresentPayments::class)->quote($client, $this->invoice($client, ['fund_type' => 'TRUST']));

        $this->assertFalse($quote['ok']);
        $this->assertStringContainsString('Trust', $quote['reason']);
    }

    public function test_an_unconfirmed_send_is_retried_with_the_same_key_and_body(): void
    {
        $client  = $this->client();
        $smid    = $this->merchant($client)->simphub_merchant_id;
        $invoice = $this->invoice($client);
        $calls = 0;
        Http::fake($this->token() + [self::BASE.'/v1/cp/merchants/*/payments' => function (HttpRequest $r) use (&$calls, $smid) {
            $calls++;

            return $calls === 1
                ? $this->answer(503, ['error' => ['code' => 'busy', 'message' => 'Busy']])($r)
                : $this->answer(201, $this->paymentFrom(json_decode($r->body(), true), $smid))($r);
        }]);

        $first = app(CardPresentPayments::class)->sendSale($client, $invoice, null, 'simphub_user_1');
        $this->assertFalse($first['ok']);
        $request = TerminalHubRequest::query()->first();
        $this->assertSame('unknown', $request->status);
        $this->assertSame('Not confirmed', CardPresentInvoiceStatus::for([$invoice->id])[$invoice->id]['label']);

        $retry = app(CardPresentPayments::class)->retry($request);
        $this->assertTrue($retry['ok'], $retry['message']);

        $sent = Http::recorded(fn (HttpRequest $r) => str_ends_with(parse_url($r->url(), PHP_URL_PATH), '/payments'))->values();
        $this->assertCount(2, $sent);
        $this->assertSame($sent[0][0]->body(), $sent[1][0]->body());
        $this->assertSame($sent[0][0]->header('Idempotency-Key'), $sent[1][0]->header('Idempotency-Key'));
        $this->assertSame('sent', $request->refresh()->status);
    }

    // ---- Recording ------------------------------------------------------------------------

    public function test_approved_webhook_records_the_charged_amount_once_and_pays_the_invoice(): void
    {
        Event::fake([PaymentApproved::class]);
        $client  = $this->client();
        $smid    = $this->merchant($client)->simphub_merchant_id;
        $invoice = $this->invoice($client);
        Http::fake($this->token() + [self::BASE.'/v1/cp/merchants/*/payments/*' => $this->answer(200, $this->approvedSale($client, $invoice))]);

        $event = ['id' => 'evt_1', 'type' => 'payment.approved', 'simphub_merchant_id' => $smid, 'data' => ['payment' => ['payment_id' => 'pay_1']]];
        $this->postWebhook($event)->assertOk();
        $this->postWebhook(['id' => 'evt_2'] + $event)->assertOk(); // another event for the same payment

        $this->assertSame(1, Transaction::query()->count());
        $txn = Transaction::query()->first();
        $this->assertSame(['terminalhub', 'CAPTURED', 155250, 5250, '185903785776385', 'pay_1', null],
            [$txn->gateway, $txn->status, (int) $txn->amount_cents, (int) $txn->fee_cents, $txn->gateway_txn_id, $txn->gateway_token, $txn->routing_rule_id]);
        $this->assertSame('PAID', $invoice->refresh()->status);
        $this->assertSame($txn->id, TerminalHubPayment::query()->where('payment_id', 'pay_1')->value('transaction_id'));
        Event::assertDispatchedTimes(PaymentApproved::class, 1);
        $this->assertSame('Paid on terminal, recorded', CardPresentInvoiceStatus::for([$invoice->id])[$invoice->id]['label']);
    }

    public function test_a_flagged_payment_is_held_until_acknowledged(): void
    {
        Event::fake([PaymentApproved::class]);
        $client  = $this->client();
        $smid    = $this->merchant($client)->simphub_merchant_id;
        $invoice = $this->invoice($client);
        $flagged = $this->approvedSale($client, $invoice, ['needs_review' => true, 'review_flags' => ['amount_mismatch'],
            'approved' => ['amount_charged_cents' => 150000, 'card_brand' => 'visa', 'card_last4' => '4242', 'processor_transaction_id' => 'P1']]);
        Http::fake($this->token() + [
            self::BASE.'/v1/cp/merchants/*/payments/pay_1/acknowledge' => $this->answer(200, array_merge($flagged, ['needs_review' => false, 'sequence' => 6])),
            self::BASE.'/v1/cp/merchants/*/payments/*' => $this->answer(200, $flagged),
        ]);

        $this->postWebhook(['id' => 'evt_f', 'type' => 'payment.flagged', 'simphub_merchant_id' => $smid, 'data' => ['payment' => ['payment_id' => 'pay_1']]])->assertOk();
        $this->assertSame(0, Transaction::query()->count());
        $this->assertSame('Paid on terminal, held', CardPresentInvoiceStatus::for([$invoice->id])[$invoice->id]['label']);

        $payment = TerminalHubPayment::query()->where('payment_id', 'pay_1')->first();
        $result  = app(CardPresentPayments::class)->acknowledge($client, $payment, 'Checked with customer', 'simphub_user_2');
        $this->assertTrue($result['ok'], $result['message']);

        $ack = Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/acknowledge'))->first()[0];
        $this->assertSame(['flags' => ['amount_mismatch'], 'note' => 'Checked with customer', 'acknowledged_by' => 'simphub_user_2'], json_decode($ack->body(), true));
        $this->assertSame(150000, (int) Transaction::query()->first()->amount_cents); // what was charged, not the total asked
        Event::assertDispatchedTimes(PaymentApproved::class, 1);
    }

    // ---- Refund ---------------------------------------------------------------------------

    public function test_refund_needs_a_second_person_and_is_recorded_against_the_sale(): void
    {
        Event::fake([PaymentApproved::class]);
        $client  = $this->client();
        $smid    = $this->merchant($client)->simphub_merchant_id;
        $invoice = $this->invoice($client);
        // Later Http::fake() calls add stubs after earlier ones, so route by path from one map.
        $routes = ['/payments/pay_1' => $this->answer(200, $this->approvedSale($client, $invoice))];
        Http::fake($this->token() + [self::BASE.'/v1/cp/*' => function (HttpRequest $r) use (&$routes) {
            foreach ($routes as $suffix => $answer) {
                if (str_ends_with(parse_url($r->url(), PHP_URL_PATH), $suffix)) {
                    return $answer($r);
                }
            }

            return Http::response('', 404);
        }]);
        $this->postWebhook(['id' => 'evt_s', 'type' => 'payment.approved', 'simphub_merchant_id' => $smid, 'data' => ['payment' => ['payment_id' => 'pay_1']]])->assertOk();
        $sale = TerminalHubPayment::query()->where('payment_id', 'pay_1')->first();

        $payments = app(CardPresentPayments::class);
        $this->assertTrue($payments->requestRefund($client, $sale, 51750, null, 'Damaged item', 'simphub_user_1')['ok']);
        $request = TerminalHubRequest::query()->where('kind', 'refund')->first();
        $this->assertSame([50000, 1750, 51750], [$request->amount_cents, $request->fee_cents, $request->total_cents]); // fee share 3.5%

        $same = $payments->approveRefund($client, $request, 'simphub_user_1');
        $this->assertFalse($same['ok']);
        $this->assertStringContainsString('two different people', $same['message']);

        $refund = array_merge($this->approvedSale($client, $invoice), [
            'payment_id' => 'pay_r', 'type' => 'refund', 'original_payment_id' => 'pay_1', 'amount_cents' => 50000, 'fee_cents' => 1750, 'total_cents' => 51750,
            'approved' => ['amount_charged_cents' => 51750, 'processor_transaction_id' => 'R1'], 'sequence' => 2,
        ]);
        $routes = [
            '/payments/pay_1/refunds' => $this->answer(201, array_merge($refund, ['status' => 'pending', 'approved' => null, 'sequence' => 1])),
            '/payments/pay_r' => $this->answer(200, $refund),
            '/payments/pay_1' => $this->answer(200, array_merge($this->approvedSale($client, $invoice), ['refunded_cents' => 51750, 'sequence' => 7])),
        ];

        $sent = $payments->approveRefund($client, $request, 'simphub_user_2');
        $this->assertTrue($sent['ok'], $sent['message']);
        $body   = json_decode(Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/refunds'))->first()[0]->body(), true);
        $claims = Signer::verifyInstruction($body['instruction'], self::$simphub[1]);
        $this->assertSame(['simphub_user_1', 'simphub_user_2'], [$body['requested_by'], $body['approved_by']]);
        $this->assertSame(['refund', 'pos_1', 51750, 'pay_1', $invoice->id], [$claims['type'], $claims['pos'], $claims['total_cents'], $claims['original_payment_id'], $claims['invoice_id']]);

        $this->postWebhook(['id' => 'evt_r', 'type' => 'payment.approved', 'simphub_merchant_id' => $smid,
            'data' => ['payment' => ['payment_id' => 'pay_r', 'original_payment_id' => 'pay_1']]])->assertOk();

        $credit = Transaction::query()->where('transaction_type', 'credit')->first();
        $this->assertSame(51750, (int) $credit->amount_cents);
        $this->assertSame(Transaction::query()->where('transaction_type', 'debit')->value('id'), $credit->parent_transaction_id);
        $this->assertSame(51750, TerminalHubPayment::query()->where('payment_id', 'pay_1')->value('refunded_cents'));
        Event::assertDispatchedTimes(PaymentApproved::class, 1); // a refund is not a new payment
    }

    public function test_card_payments_tab_shows_terminals_waiting_and_paid_sales(): void
    {
        $client  = $this->client();
        $this->merchant($client);
        $invoice = $this->invoice($client);
        TerminalHubPayment::remember($this->approvedSale($client, $invoice));
        Http::fake($this->token() + [self::BASE.'/v1/cp/merchants/*/terminals' => $this->answer(200, ['items' => [
            $this->terminal(),
            ['pos_terminal_id' => 'pos_2', 'label' => null, 'status' => 'pending_approval', 'serial' => 'N96NEW', 'online' => true, 'last_seen_at' => '2026-12-14T10:00:00Z'],
        ]])]);

        $this->actingAs($this->user())->get(route('inbound.clients.terminals.card', $client->id))
            ->assertOk()
            ->assertSee('New terminal waiting: enter the code shown on it')
            ->assertSee('Front desk 1')
            ->assertSee('Void (same day)')
            ->assertSee('Ask for refund')
            ->assertSee('Turn card payments off');
    }

    public function test_invoice_list_offers_pay_on_terminal_and_sends_it(): void
    {
        $client  = $this->client(['client_pms' => 'CLIO']);
        $smid    = $this->merchant($client)->simphub_merchant_id;
        $invoice = $this->invoice($client, ['pms_source' => 'clio']);
        $admin   = User::query()->forceCreate(['name' => 'Super', 'email' => Str::random(8).'@example.com', 'password' => 'password', 'role' => UserRole::Admin, 'is_super_admin' => true]);
        $email   = Str::random(8).'@client.test';
        $account = \Modules\Auth\Models\ClientAccount::query()->forceCreate([
            'owner_type' => Client::class, 'owner_id' => $client->id, 'email' => $email, 'email_lower' => $email, 'is_active' => true,
        ]);
        Http::fake($this->token() + [
            self::BASE.'/v1/cp/merchants/*/terminals' => $this->answer(200, ['items' => [$this->terminal()]]),
            self::BASE.'/v1/cp/merchants/*/payments'  => $this->answer(201, fn (HttpRequest $r) => $this->paymentFrom(json_decode($r->body(), true), $smid)),
        ]);

        // View as client gives the merchant session the invoice list needs.
        $cookie = $this->actingAs($admin)->post(route('admin.impersonate.start', $account->id))->getCookie('merchant_session');
        $page   = $this->withCookie('merchant_session', $cookie->getValue())
            ->get(route('inbound.clio.page', ['pms_client_id' => $client->pms_client_id]));
        $page->assertOk()->assertSee('Pay on terminal')->assertSee('Send $1,552.50 to terminal');

        $this->withCookie('merchant_session', $cookie->getValue())
            ->post(route('inbound.clients.terminal-pay', ['pms_client_id' => $client->pms_client_id, 'invoice' => $invoice->id]), ['pos' => 'pos_1'])
            ->assertRedirect()->assertSessionHas('success');

        $this->assertSame('simphub_user_'.$admin->id, TerminalHubRequest::query()->first()->requested_by);
        $this->withCookie('merchant_session', $cookie->getValue())
            ->withCredentials()->getJson(route('inbound.clients.terminal-status', ['pms_client_id' => $client->pms_client_id, 'ids' => [$invoice->id]]))
            ->assertOk()->assertJsonPath("statuses.{$invoice->id}.label", 'Sent to terminal')->assertJsonPath("statuses.{$invoice->id}.can_withdraw", true);
    }

    // ---- Ad-hoc price ---------------------------------------------------------------------

    public function test_typed_sale_is_priced_only_for_one_unpaid_invoice_at_its_full_amount(): void
    {
        $client   = $this->client();
        $merchant = $this->merchant($client);
        $invoice  = $this->invoice($client);
        $payments = app(CardPresentPayments::class);
        $call     = ['quote_request_id' => 'q_1', 'simphub_merchant_id' => $merchant->simphub_merchant_id, 'pos_terminal_id' => 'pos_1', 'amount_cents' => 150000, 'invoice_number' => '142'];

        $this->assertSame(['accepted' => false, 'reason' => 'adhoc_disabled'], $payments->adhocQuote($call));

        $merchant->forceFill(['settings' => array_merge($merchant->settings, ['adhoc_enabled' => true])])->save();
        $answer = $payments->adhocQuote($call);
        $this->assertTrue($answer['accepted']);
        $this->assertSame([150000, 5250, 155250, 'matched', $invoice->id], [$answer['amount_cents'], $answer['fee_cents'], $answer['total_cents'], $answer['invoice_match'], $answer['external_ref']['invoice_id']]);
        $claims = Signer::verifyInstruction($answer['instruction'], self::$simphub[1]);
        $this->assertSame(['adhoc_sale', 'pos_1', 155250, $invoice->id], [$claims['type'], $claims['pos'], $claims['total_cents'], $claims['invoice_id']]);

        $this->assertSame('amount_mismatch', $payments->adhocQuote(['amount_cents' => 1000] + $call)['reason']);
        $this->assertSame('invoice_not_found', $payments->adhocQuote(['invoice_number' => '999'] + $call)['reason']);
    }
}
