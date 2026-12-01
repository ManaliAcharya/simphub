<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Billing\Models\Invoice;
use Modules\Billing\Services\PaymentSessionService;
use Modules\Billing\Models\Transaction;
use Modules\Inbound\Models\Client;
use Modules\Inbound\Models\LawcusConnection;
use Modules\Routing\Models\RoutingRule;
use Tests\TestCase;

/**
 * Trust payments recorded before the 2026-12-01 fix landed in Lawcus without their matter
 * (RR Law #01788). The command puts them on the matter with Lawcus's own "Update Payment"
 * request, only with --apply, and only for SimpHub's own payment in the trust account.
 */
class AssignLawcusTrustMatterCommandTest extends TestCase
{
    use RefreshDatabase;

    private const MATTER_UUID = '34b58a90-b8be-11f1-9433-6583f0484da9';

    private array $payments = [];

    /** @var list<array{url: string, body: array}> */
    private array $puts = [];

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.lawcus.rest_api_base_url', 'https://api.us.lawcus.com');

        $client = Client::query()->forceCreate([
            'id' => (string) Str::uuid(), 'pms_client_id' => (string) Str::uuid(), 'client_name' => 'RR Law',
            'client_pms' => 'LAWCUS', 'lawcus_trust_bank_account_id' => 'acct-trust',
        ]);
        LawcusConnection::query()->create(['provider' => 'lawcus', 'pms_client_id' => $client->pms_client_id, 'access_token' => 'api-token']);

        $this->invoice = Invoice::query()->forceCreate([
            'pms_source' => 'lawcus', 'pms_client_id' => $client->pms_client_id, 'external_invoice_id' => 'tr-1',
            'external_client_id' => '9', 'external_matter_id' => '2044263', 'invoice_number' => '01788',
            'status' => 'PAID', 'fund_type' => 'TRUST', 'amount_cents' => 100000, 'currency' => 'USD',
            'customer' => ['name' => 'Ann'], 'recipient_emails' => [], 'raw_payload' => [],
        ]);

        $session = app(PaymentSessionService::class)->create($this->invoice);
        $rule    = RoutingRule::query()->create(['merchant_id' => 'default', 'mid' => 'MID', 'gateway' => 'fluidpay',
            'payment_method' => 'ANY', 'fund_type' => 'ANY', 'mid_credentials' => []]);
        Transaction::query()->create([
            'payment_session_id' => $session->id, 'routing_rule_id' => $rule->id, 'invoice_id' => $this->invoice->id,
            'gateway' => 'fluidpay', 'mid' => 'MID', 'gateway_txn_id' => 'dc65qrn', 'gateway_token' => '',
            'status' => 'CAPTURED', 'transaction_type' => 'debit', 'fund_type' => 'TRUST', 'amount_cents' => 100000, 'currency' => 'USD',
        ]);

        $this->payments = [
            $this->payment('pay-ours', 'Payment Middleware FLUIDPAY txn dc65qrn'),
            // The firm's own deposit on the same request: never touched.
            $this->payment('pay-firm', 'Check 1042'),
        ];

        Http::fake(function (HttpRequest $request) {
            if ($request->method() === 'PUT') {
                $body = $request->data();
                $this->puts[] = ['url' => $request->url(), 'body' => $body];
                // Like Lawcus: the row is replaced by a new one carrying the matter.
                $this->payments = array_values(array_filter($this->payments, fn ($p) => $p['id'] !== $body['id']));
                $this->payments[] = array_merge($body, ['id' => 'pay-new', 'matter_id' => $body['matter_id']]);

                return Http::response(['id' => 'pay-new']);
            }

            return Http::response(['invoice' => [
                'id' => 'tr-1', 'number' => '01788', 'type' => 'TRUST', 'client_id' => 9,
                'matter_id' => 2044263, 'matter_uuid' => self::MATTER_UUID, 'matter_name' => 'Sasso',
            ], 'payments' => $this->payments]);
        });
    }

    public function test_the_preview_changes_nothing(): void
    {
        $this->artisan('lawcus:assign-trust-matter', ['invoice' => '01788'])->assertSuccessful();

        $this->assertSame([], $this->puts);
        $this->assertDatabaseMissing('audit_logs', ['event_type' => 'LAWCUS_TRUST_PAYMENT_MATTER_ASSIGNED']);
    }

    public function test_apply_puts_only_our_payment_on_the_matter_and_confirms_it(): void
    {
        $this->artisan('lawcus:assign-trust-matter', ['invoice' => '01788', '--apply' => true])->assertSuccessful();

        $this->assertCount(1, $this->puts);
        $this->assertStringEndsWith('/accounts/acct-trust/transactions/pay-ours', $this->puts[0]['url']);
        $body = $this->puts[0]['body'];
        $this->assertSame(self::MATTER_UUID, $body['destination_item_id']);
        $this->assertSame('MATTER', $body['destination_item_type']);
        $this->assertSame(2044263, $body['matter_id']);
        $this->assertSame('2026-11-29 17:14:23', $body['date'], 'the original date is kept');
        $this->assertSame('Payment Middleware FLUIDPAY txn dc65qrn', $body['note']);
        $this->assertEquals(1000.0, $body['amount']);

        $this->assertDatabaseHas('audit_logs', ['event_type' => 'LAWCUS_TRUST_PAYMENT_MATTER_ASSIGNED']);
    }

    public function test_a_payment_already_on_the_matter_is_left_alone(): void
    {
        $this->payments[0]['matter_id'] = 2044263;

        $this->artisan('lawcus:assign-trust-matter', ['invoice' => '01788', '--apply' => true])->assertSuccessful();

        $this->assertSame([], $this->puts);
    }

    public function test_an_operating_invoice_is_refused(): void
    {
        $this->invoice->forceFill(['fund_type' => 'OPERATING'])->save();

        $this->artisan('lawcus:assign-trust-matter', ['invoice' => '01788', '--apply' => true])->assertFailed();

        $this->assertSame([], $this->puts);
    }

    private function payment(string $id, string $note): array
    {
        return [
            'id' => $id, 'account_id' => 'acct-trust', 'credit' => '1000.00', 'date' => '2026-11-29 17:14:23',
            'note' => $note, 'matter_id' => null, 'destination_item_id' => null, 'destination_item_type' => null,
            'client_id' => 9, 'invoice_id' => 'tr-1', 'transaction_type' => 'INVOICE_PAYMENT', 'source_type' => 'CREDIT_CARD',
        ];
    }
}
