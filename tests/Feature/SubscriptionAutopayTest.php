<?php

namespace Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use Modules\Billing\Models\Invoice;
use Modules\Billing\Models\Transaction;
use Modules\Inbound\Exceptions\SubscriptionException;
use Modules\Inbound\Jobs\BillSubscriptionJob;
use Modules\Inbound\Jobs\SyncSubscriptionAutopayJob;
use Modules\Inbound\Jobs\SyncZohoBooksPaymentJob;
use Modules\Inbound\Mail\SubscriptionSetupMail;
use Modules\Inbound\Models\Client;
use Modules\Inbound\Models\PmsConnection;
use Modules\Inbound\Models\Subscription;
use Modules\Inbound\Services\SubscriptionAutopayService;
use Modules\Inbound\Services\SubscriptionService;
use Modules\Inbound\Services\ZohoCrmPaymentSyncService;
use Modules\Routing\Models\RoutingRule;
use Tests\TestCase;

/**
 * FluidPay card auto-pay for Zoho CRM subscriptions: card setup link (Terms and
 * Conditions + I Agree + $1.00 check), then FluidPay charges on each billing day.
 * FluidPay's API is faked with the response shapes seen in its sandbox (2026-12-31).
 */
class SubscriptionAutopayTest extends TestCase
{
    use RefreshDatabase;

    private const FP = 'https://fp.test';

    private Client $client;

    private RoutingRule $rule;

    /** @var list<array<string, mixed>> queued /api/transaction responses */
    private array $transactionReplies = [];

    /** @var list<array<string, mixed>> what transaction search returns */
    private array $searchRows = [];

    private string $remoteStatus = 'active';

    private bool $fluidPayDown = false;

    private bool $failRecurringCreate = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-01-10 12:00:00'));

        config(['services.fluidpay.base_url' => self::FP]);
        Mail::fake();
        Storage::fake('local');

        $this->client = Client::query()->forceCreate([
            'id'                           => (string) Str::uuid(),
            'pms_client_id'                => (string) Str::uuid(),
            'client_name'                  => 'Acme Gym',
            'client_pms'                   => 'ZOHOCRM',
            'subscription_billing_day'     => 5,
            'subscription_autopay_enabled' => true,
            'fee_surcharge_enabled'        => true,
            'cc_fee_percent'               => '3.00',
        ]);

        $this->rule = RoutingRule::query()->forceCreate([
            'merchant_id'     => 'default',
            'gateway'         => 'fluidpay',
            'mid'             => 'MID-FP',
            'payment_method'  => 'CARD',
            'fund_type'       => 'ANY',
            'mid_credentials' => ['api_key' => 'api_test_key', 'public_key' => 'pub_test_key', 'environment' => 'sandbox'],
        ]);

        $this->fakeFluidPay();
    }

    // ---- Subscribe → setup link ------------------------------------------------------------------

    public function test_subscribe_emails_a_card_setup_link_instead_of_a_payment_link(): void
    {
        $result = app(SubscriptionService::class)->subscribe($this->client, [
            'customer_email' => 'member@example.com', 'customer_name' => 'Pat Member', 'subscription_amount' => '50.00',
        ]);

        $subscription = $result['subscription']->fresh();
        $this->assertSame('card_setup', $result['link_type']);
        $this->assertStringContainsString('/subscription-setup/'.$subscription->setup_token, $result['payment_url']);
        $this->assertTrue($subscription->isAwaitingCardSetup());
        $this->assertNull($subscription->next_billing_on);
        $this->assertSame(0, Invoice::query()->count(), 'No invoice until FluidPay charges.');

        Mail::assertSent(SubscriptionSetupMail::class, fn ($mail) => $mail->hasTo('member@example.com')
            && $mail->setupUrl === $result['payment_url']
            && $mail->terms['monthly_amount_cents'] === 5150
            && $mail->terms['first_charge_on'] === '2027-02-05');
        Http::assertNothingSent();
    }

    public function test_setup_page_shows_terms_document_and_authorization(): void
    {
        $this->attachTerms();
        $subscription = $this->pendingSetup();

        $this->get('/subscription-setup/'.$subscription->setup_token)
            ->assertOk()
            ->assertSee('Set up your monthly payments')
            ->assertSee('Terms and Conditions')
            ->assertSee('Acme-Terms.pdf')
            ->assertSee('$51.50 on the 5th of each month, starting February 5, 2027', false)
            ->assertSee('I Agree to the Terms and Conditions and the authorization above.')
            ->assertSee('pub_test_key');

        $this->get('/subscription-setup/'.$subscription->setup_token.'/terms')
            ->assertOk()
            ->assertHeader('Content-Disposition', 'inline; filename="Acme-Terms.pdf"');
    }

    public function test_setup_page_without_a_terms_document_asks_to_agree_to_the_authorization(): void
    {
        $subscription = $this->pendingSetup();

        $this->get('/subscription-setup/'.$subscription->setup_token)
            ->assertOk()
            ->assertSee('I Agree to the authorization above.')
            ->assertDontSee('Please read');
        $this->get('/subscription-setup/'.$subscription->setup_token.'/terms')->assertNotFound();
        $this->get('/subscription-setup/not-a-real-token-at-all-123456')->assertNotFound();
    }

    public function test_setup_requires_i_agree_before_any_fluidpay_call(): void
    {
        $subscription = $this->pendingSetup();

        $this->submitSetup($subscription, agree: false)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['agree' => 'Please agree to the Terms and Conditions to continue.']);

        Http::assertNothingSent();
    }

    public function test_setup_saves_card_runs_only_the_one_dollar_check_and_starts_fluidpay_on_next_billing_day(): void
    {
        $this->attachTerms();
        $subscription = $this->pendingSetup();
        $this->transactionReplies = [$this->txn('auth_1', 'authorize', 100)];

        $this->submitSetup($subscription)
            ->assertOk()
            ->assertJsonPath('status', 'set_up')
            ->assertJsonPath('message', 'Visa •••• 1111 is saved. Your first monthly payment of $51.50 will be charged on February 5, 2027.');

        $subscription->refresh();
        $this->assertTrue($subscription->isAutopayActive());
        $this->assertSame(Subscription::STATUS_ACTIVE, $subscription->status);
        $this->assertSame('cus_1', $subscription->gateway_customer_id);
        $this->assertSame('sub_1', $subscription->gateway_subscription_id);
        $this->assertSame('2027-02-05', $subscription->next_billing_on->toDateString());
        $this->assertSame(5150, $subscription->autopay_amount_cents);
        $this->assertNotNull($subscription->setup_completed_at);
        $this->assertNotNull($subscription->terms_agreed_at);
        $this->assertSame('Acme-Terms.pdf', $subscription->terms_document_name);
        $this->assertSame(hash('sha256', '%PDF-1.4 terms v1'), $subscription->terms_document_sha256);
        $this->assertSame('127.0.0.1', $subscription->autopay_consent_ip);

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/api/vault/customer')
            && $r['default_payment'] === ['token' => 'tok_card'] && $r['default_billing_address']['country'] === 'US');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/api/transaction') && $r['type'] === 'authorize' && $r['amount'] === 100);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/api/transaction/auth_1/void'));
        Http::assertNotSent(fn (Request $r) => ($r->data()['type'] ?? '') === 'sale');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/api/recurring/subscription')
            && $r['amount'] === 5150 && $r['billing_frequency'] === 'monthly'
            && $r['billing_days'] === '5' && $r['next_bill_date'] === '2027-02-05');

        $this->assertSame(0, Transaction::query()->count(), 'Nothing is charged at setup.');

        // The link now only confirms.
        $this->get('/subscription-setup/'.$subscription->setup_token)->assertOk()->assertSee('Your card is set up');
        $this->submitSetup($subscription)->assertStatus(422);
    }

    public function test_first_charge_is_this_month_when_the_billing_day_is_still_ahead(): void
    {
        $this->client->forceFill(['subscription_billing_day' => 15])->save();
        $subscription = $this->pendingSetup();
        $this->transactionReplies = [$this->txn('auth_1', 'authorize', 100)];

        $this->submitSetup($subscription)->assertOk();

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/api/recurring/subscription')
            && $r['next_bill_date'] === '2027-01-15' && $r['billing_days'] === '15');
    }

    public function test_declined_card_check_removes_the_saved_card(): void
    {
        $subscription = $this->pendingSetup();
        $this->transactionReplies = [$this->txn('auth_x', 'authorize', 100, approved: false)];

        $this->submitSetup($subscription)
            ->assertStatus(422)
            ->assertJsonPath('message', 'Your card could not be verified: declined. Please use another card.');

        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/api/vault/cus_1'));
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/api/recurring/subscription'));
        $this->assertTrue($subscription->fresh()->isAwaitingCardSetup());
        $this->assertNull($subscription->fresh()->gateway_customer_id);
    }

    public function test_setup_is_all_or_nothing_when_fluidpay_refuses_the_schedule(): void
    {
        $subscription = $this->pendingSetup();
        $this->transactionReplies = [$this->txn('auth_1', 'authorize', 100)];
        $this->failRecurringCreate = true;

        $this->submitSetup($subscription)
            ->assertStatus(422)
            ->assertJsonPath('message', 'Your card was verified but monthly payments could not be set up. Nothing was charged. Please try again later.');

        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/api/vault/cus_1'));
        $this->assertTrue($subscription->fresh()->isAwaitingCardSetup());
        $this->assertFalse($subscription->fresh()->isAutopayActive());
    }

    public function test_cancelled_subscription_link_does_not_take_a_card(): void
    {
        $subscription = $this->pendingSetup();
        app(SubscriptionService::class)->unsubscribe($this->client, ['simphub_reference_id' => $subscription->reference_id]);

        $this->get('/subscription-setup/'.$subscription->setup_token)->assertOk()->assertSee('This subscription has been cancelled');
        $this->submitSetup($subscription)->assertStatus(422)->assertJsonPath('message', 'This subscription has been cancelled.');
        Http::assertNothingSent();
    }

    // ---- Per-client on / off -----------------------------------------------------------------

    public function test_with_autopay_off_subscribe_keeps_the_monthly_payment_link_flow(): void
    {
        $this->client->forceFill(['subscription_autopay_enabled' => false])->save();

        $result = app(SubscriptionService::class)->subscribe($this->client, [
            'customer_email' => 'member@example.com', 'customer_name' => 'Pat Member', 'subscription_amount' => '50.00',
        ]);

        $subscription = $result['subscription']->fresh();
        $this->assertSame('payment', $result['link_type']);
        $this->assertNull($subscription->setup_token);
        $this->assertSame('2027-02-05', $subscription->next_billing_on->toDateString());
        $this->assertTrue(Invoice::query()->where('external_invoice_id', $subscription->reference_id.'-2027-01')->exists());
        Mail::assertNotSent(SubscriptionSetupMail::class);
        Http::assertNothingSent();
    }

    public function test_switching_autopay_off_moves_customers_awaiting_card_setup_to_payment_links(): void
    {
        $waiting = $this->pendingSetup();
        $onAutopay = $this->autopaySubscription();
        $this->client->forceFill(['subscription_autopay_enabled' => false])->save();

        $moved = app(SubscriptionService::class)->moveAwaitingSetupToPaymentLinks($this->client);

        $this->assertSame(1, $moved);
        $waiting->refresh();
        $this->assertNull($waiting->setup_token);
        $this->assertSame('2027-02-05', $waiting->next_billing_on->toDateString());
        $this->assertTrue(Invoice::query()->where('external_invoice_id', $waiting->reference_id.'-2027-01')->exists());

        // Customers already on auto-pay are untouched.
        $this->assertTrue($onAutopay->fresh()->isAutopayActive());
        $this->assertSame(0, app(SubscriptionService::class)->moveAwaitingSetupToPaymentLinks($this->client));
        Http::assertNothingSent();
    }

    public function test_open_setup_page_cannot_finish_after_autopay_is_switched_off(): void
    {
        $subscription = $this->pendingSetup();
        $this->client->forceFill(['subscription_autopay_enabled' => false])->save();

        $this->get('/subscription-setup/'.$subscription->setup_token)->assertOk()->assertSee('Card setup is no longer needed');
        $this->submitSetup($subscription)->assertStatus(422)
            ->assertJsonPath('message', SubscriptionAutopayService::NO_LONGER_OFFERED);
        Http::assertNothingSent();
    }

    // ---- Monthly charges ---------------------------------------------------------------------

    public function test_reconcile_records_paid_and_declined_months_once(): void
    {
        $subscription = $this->autopaySubscription();
        $this->searchRows = [
            $this->charge('chg_feb', 5150, '2027-02-05T08:00:00Z'),
            $this->charge('chg_mar', 5150, '2027-03-05T08:00:00Z', approved: false),
            $this->charge('other', 999, '2027-02-07T08:00:00Z', subscriptionId: ''), // not this subscription
        ];

        $service = app(SubscriptionAutopayService::class);
        $this->assertSame(['approved' => 1, 'declined' => 1], $service->reconcile($subscription));
        $this->assertSame(['approved' => 0, 'declined' => 0], $service->reconcile($subscription->fresh()));

        $feb = Invoice::query()->where('external_invoice_id', $subscription->reference_id.'-2027-02')->firstOrFail();
        $this->assertSame('PAID', $feb->status);
        $txn = Transaction::query()->where('gateway_txn_id', 'chg_feb')->firstOrFail();
        $this->assertSame(5150, (int) $txn->amount_cents);
        $this->assertSame(150, (int) $txn->fee_cents);
        $this->assertSame($feb->id, $txn->invoice_id);

        $mar = Invoice::query()->where('external_invoice_id', $subscription->reference_id.'-2027-03')->firstOrFail();
        $this->assertNotSame('PAID', $mar->status);
        $this->assertSame('chg_mar', data_get($mar->metadata, 'autopay_declines.0.id'));
        $this->assertSame(1, Transaction::query()->count());

        // Mirrors FluidPay's next date.
        $this->assertSame('2027-04-05', $subscription->fresh()->next_billing_on->toDateString());
    }

    public function test_monthly_charge_updates_zoho_crm_and_queues_zoho_books(): void
    {
        // Client with both Zoho CRM and Zoho Books sync on.
        $this->client->forceFill(['call_api_to_pms' => true])->save();
        PmsConnection::query()->create([
            'provider'         => 'zohocrm',
            'pms_client_id'    => $this->client->pms_client_id,
            'access_token'     => 'test-access-token',
            'refresh_token'    => 'test-refresh-token',
            'token_expires_at' => now()->addHour(),
            'meta'             => ['api_domain' => 'https://www.zohoapis.com', 'books' => [
                'enabled' => true, 'organization_id' => '777', 'account_id' => 'acc-1',
            ]],
        ]);

        $crm = Mockery::mock(ZohoCrmPaymentSyncService::class);
        $crm->shouldReceive('sync')->once()->andReturn(true);
        $this->app->instance(ZohoCrmPaymentSyncService::class, $crm);
        Queue::fake([SyncZohoBooksPaymentJob::class]);

        $subscription = $this->autopaySubscription();
        $this->searchRows = [$this->charge('chg_feb', 5150, '2027-02-05T08:00:00Z')];

        app(SubscriptionAutopayService::class)->reconcile($subscription);

        $invoice = Invoice::query()->where('external_invoice_id', $subscription->reference_id.'-2027-02')->firstOrFail();
        $txn     = Transaction::query()->where('gateway_txn_id', 'chg_feb')->firstOrFail();

        Queue::assertPushed(SyncZohoBooksPaymentJob::class, fn ($job) => $job->invoiceId === $invoice->id && $job->transactionId === $txn->id);
        $this->assertSame('queued', data_get($invoice->fresh()->metadata, 'zoho_books.status'));
        // Books gets the subscription amount; the card fee stays out (as for link payments).
        $this->assertSame(5000, (int) $invoice->amount_cents);
    }

    public function test_fluidpay_stopping_the_subscription_resumes_monthly_links(): void
    {
        $subscription = $this->autopaySubscription();
        $this->remoteStatus = 'failed';

        app(SubscriptionAutopayService::class)->reconcile($subscription);

        $subscription->refresh();
        $this->assertSame(Subscription::AUTOPAY_FAILED, $subscription->autopay_status);
        $this->assertFalse($subscription->isAutopayActive());
        $this->assertStringContainsString('Monthly payment links resume', $subscription->autopay_last_error);
    }

    public function test_link_billing_skips_subscriptions_on_autopay_and_awaiting_setup(): void
    {
        $autopay = $this->autopaySubscription(['next_billing_on' => '2027-01-05']);
        $plain   = $this->autopaySubscription(['next_billing_on' => '2027-01-05', 'autopay_status' => null, 'gateway_subscription_id' => null, 'gateway_customer_id' => null]);
        $setup   = $this->pendingSetup();

        Bus::fake([BillSubscriptionJob::class]);
        $this->artisan('subscriptions:bill')->assertSuccessful();

        Bus::assertDispatched(BillSubscriptionJob::class, fn ($job) => $job->subscriptionId === $plain->id);
        Bus::assertNotDispatched(BillSubscriptionJob::class, fn ($job) => in_array($job->subscriptionId, [$autopay->id, $setup->id], true));
    }

    // ---- CRM changes --------------------------------------------------------------------------

    public function test_unsubscribe_cancels_at_fluidpay_first(): void
    {
        $subscription = $this->autopaySubscription();

        app(SubscriptionService::class)->unsubscribe($this->client, ['simphub_reference_id' => $subscription->reference_id]);

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/api/recurring/subscription/sub_1/status/cancelled'));
        $this->assertSame(Subscription::STATUS_CANCELLED, $subscription->fresh()->status);
        $this->assertSame(Subscription::AUTOPAY_CANCELLED, $subscription->fresh()->autopay_status);
    }

    public function test_unsubscribe_is_refused_while_fluidpay_cannot_be_told(): void
    {
        $subscription = $this->autopaySubscription();
        $this->fluidPayDown = true;

        try {
            app(SubscriptionService::class)->unsubscribe($this->client, ['simphub_reference_id' => $subscription->reference_id]);
            $this->fail('Expected the cancel to be refused.');
        } catch (SubscriptionException $e) {
            $this->assertSame(502, $e->status());
        }

        $this->assertSame(Subscription::STATUS_ACTIVE, $subscription->fresh()->status);
        $this->assertTrue($subscription->fresh()->isAutopayActive());
    }

    public function test_amount_change_sends_new_amount_plus_fee_to_fluidpay(): void
    {
        $subscription = $this->autopaySubscription();

        app(SubscriptionService::class)->updateAmount($this->client, [
            'simphub_reference_id' => $subscription->reference_id,
            'subscription_amount'  => '80.00',
        ]);

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/api/recurring/subscription/sub_1')
            && $r->method() === 'POST' && $r['amount'] === 8240 && $r['billing_days'] === '5');
        $this->assertSame(8000, $subscription->fresh()->amount_cents);
        $this->assertSame(8240, $subscription->fresh()->autopay_amount_cents);
    }

    public function test_amount_change_is_refused_when_fluidpay_fails(): void
    {
        $subscription = $this->autopaySubscription();
        $this->fluidPayDown = true;

        $this->expectException(SubscriptionException::class);

        try {
            app(SubscriptionService::class)->updateAmount($this->client, [
                'simphub_reference_id' => $subscription->reference_id,
                'subscription_amount'  => '80.00',
            ]);
        } finally {
            $this->assertSame(5000, $subscription->fresh()->amount_cents);
        }
    }

    // ---- Webhook ----------------------------------------------------------------------------

    public function test_signed_webhook_queues_a_sync_and_unsigned_is_rejected(): void
    {
        $subscription = $this->autopaySubscription();
        $this->client->forceFill(['fluidpay_webhook_secret' => 'whsec_test'])->save();
        Bus::fake([SyncSubscriptionAutopayJob::class]);

        $body = json_encode(['type' => 'transaction_create', 'data' => ['id' => 'chg_feb', 'subscription_id' => 'sub_1']]);
        $sig  = rtrim(strtr(base64_encode(hash_hmac('sha256', $body, 'whsec_test', true)), '+/', '-_'), '=');

        $this->call('POST', '/api/v1/inbound/webhooks/fluidpay', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_SIGNATURE' => $sig], $body)
            ->assertOk()->assertJsonPath('status', 'queued');
        Bus::assertDispatched(SyncSubscriptionAutopayJob::class, fn ($job) => $job->subscriptionId === $subscription->id);

        $this->call('POST', '/api/v1/inbound/webhooks/fluidpay', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_SIGNATURE' => 'forged'], $body)
            ->assertStatus(401);

        $other = json_encode(['type' => 'transaction_create', 'data' => ['id' => 'x', 'subscription_id' => 'someone_else']]);
        $this->call('POST', '/api/v1/inbound/webhooks/fluidpay', [], [], [], ['CONTENT_TYPE' => 'application/json'], $other)
            ->assertOk()->assertJsonPath('status', 'ignored');
    }

    // ---- Helpers ----------------------------------------------------------------------------

    private function attachTerms(): void
    {
        Storage::disk('local')->put('subscription-terms/'.$this->client->id.'/terms.pdf', '%PDF-1.4 terms v1');
        $this->client->forceFill([
            'subscription_terms_path'        => 'subscription-terms/'.$this->client->id.'/terms.pdf',
            'subscription_terms_name'        => 'Acme-Terms.pdf',
            'subscription_terms_uploaded_at' => now(),
        ])->save();
    }

    /** A subscription created with card auto-pay on, setup link not yet used. */
    private function pendingSetup(): Subscription
    {
        $result = app(SubscriptionService::class)->subscribe($this->client, [
            'customer_email'      => 'member'.Str::random(4).'@example.com',
            'customer_name'       => 'Pat Member',
            'subscription_amount' => '50.00',
        ]);

        return $result['subscription']->fresh();
    }

    private function autopaySubscription(array $overrides = []): Subscription
    {
        $subscription = Subscription::query()->create(array_merge([
            'pms_client_id'             => $this->client->pms_client_id,
            'customer_email'            => 'member'.Str::random(4).'@example.com',
            'customer_name'             => 'Pat Member',
            'amount_cents'              => 5000,
            'currency'                  => 'USD',
            'billing_cycle'             => Subscription::CYCLE_MONTHLY,
            'status'                    => Subscription::STATUS_ACTIVE,
            'next_billing_on'           => '2027-02-05',
            'autopay_gateway'           => 'fluidpay',
            'autopay_status'            => Subscription::AUTOPAY_ACTIVE,
            'autopay_routing_rule_id'   => $this->rule->id,
            'gateway_customer_id'       => 'cus_1',
            'gateway_payment_method_id' => 'pm_1',
            'gateway_subscription_id'   => 'sub_1',
            'autopay_amount_cents'      => 5150,
            'autopay_fee_cents'         => 150,
            'autopay_started_at'        => '2027-01-01 00:00:00',
        ], $overrides));
        $subscription->forceFill(['reference_id' => sprintf('SH-SUB-%06d', $subscription->id)])->save();

        return $subscription->fresh();
    }

    private function submitSetup(Subscription $subscription, bool $agree = true): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/subscription-setup/'.$subscription->setup_token, array_filter([
            'card_token'      => 'tok_card',
            'agree'           => $agree ?: null,
            'first_name'      => 'Pat',
            'last_name'       => 'Member',
            'billing_address' => ['address1' => '1 Main St', 'city' => 'Austin', 'state' => 'TX', 'zip' => '78701'],
        ], fn ($v) => $v !== null));
    }

    private function txn(string $id, string $type, int $amount, bool $approved = true): array
    {
        return ['id' => $id, 'type' => $type, 'amount' => $amount, 'status' => $approved ? 'pending_settlement' : 'declined',
            'response' => $approved ? 'approved' : 'declined', 'response_code' => $approved ? 100 : 200];
    }

    private function charge(string $id, int $amount, string $at, bool $approved = true, string $subscriptionId = 'sub_1'): array
    {
        return $this->txn($id, 'sale', $amount, $approved) + [
            'subscription_id' => $subscriptionId, 'customer_id' => 'cus_1', 'transaction_source' => 'recurring',
            'created_at' => $at, 'currency' => 'usd',
            'response_body' => ['card' => ['card_type' => 'visa', 'last_four' => '1111', 'auth_code' => 'TAS000']],
        ];
    }

    private function fakeFluidPay(): void
    {
        Http::fake(function (Request $request) {
            if (! str_starts_with($request->url(), self::FP)) {
                return Http::response([], 404);
            }

            if ($this->fluidPayDown) {
                return Http::response(['status' => 'failed', 'msg' => 'service unavailable'], 503);
            }

            $path   = parse_url($request->url(), PHP_URL_PATH);
            $method = $request->method();
            $ok     = fn (array $data = []) => Http::response(['status' => 'success', 'msg' => 'success', 'data' => $data]);

            return match (true) {
                $path === '/api/vault/customer' => $ok([
                    'id'   => 'cus_1',
                    'data' => ['customer' => [
                        'defaults' => ['payment_method_id' => 'pm_1', 'payment_method_type' => 'card'],
                        'payments' => ['cards' => [['id' => 'pm_1', 'card_type' => 'visa', 'masked_number' => '411111******1111']]],
                    ]],
                ]),
                $method === 'DELETE' && str_starts_with($path, '/api/vault/') => $ok(),
                $path === '/api/transaction' => $ok(array_shift($this->transactionReplies) ?? $this->txn('txn_x', 'sale', 0, false)),
                (bool) preg_match('#^/api/transaction/[^/]+/void$#', $path) => $ok(['type' => 'void']),
                $path === '/api/transaction/search' => Http::response(['status' => 'success', 'msg' => 'success', 'data' => $this->searchRows, 'total_count' => count($this->searchRows)]),
                $path === '/api/recurring/subscription' && $this->failRecurringCreate => Http::response(['status' => 'failed', 'msg' => 'processor not found'], 400),
                $path === '/api/recurring/subscription' => $ok(['id' => 'sub_1', 'status' => 'active', 'next_bill_date' => $request['next_bill_date']]),
                (bool) preg_match('#^/api/recurring/subscription/sub_1/status/(\w+)$#', $path, $m) => $ok(['id' => 'sub_1', 'status' => $m[1]]),
                $path === '/api/recurring/subscription/sub_1' && $method === 'GET' => $ok(['id' => 'sub_1', 'status' => $this->remoteStatus, 'next_bill_date' => '2027-04-05']),
                $path === '/api/recurring/subscription/sub_1' => $ok(['id' => 'sub_1', 'status' => 'active']),
                default => Http::response(['status' => 'failed', 'msg' => 'not faked: '.$method.' '.$path], 404),
            };
        });
    }
}
