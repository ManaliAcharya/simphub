<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery;
use Modules\Audit\Models\AuditLog;
use Modules\Audit\Services\AuditLogger;
use Modules\Billing\Models\Invoice;
use Modules\Billing\Models\PaymentSession;
use Modules\Inbound\Models\Client;
use Modules\Inbound\Models\ClioConnection;
use Modules\Inbound\Models\EmailConfiguration;
use Modules\Inbound\Services\ClioBillRules;
use Modules\Inbound\Services\ClioInvoiceIngestionService;
use Modules\Inbound\Services\ClioRecipientRefreshService;
use Modules\Inbound\Services\MissingRecipientAlertService;
use Modules\Payment\Services\InvoiceListStatus;
use Modules\Payment\Services\PaymentLinkService;
use Tests\TestCase;

/** Clio: the payment email goes to the client and every bill recipient on the bill's matters. */
class ClioBillRecipientsTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://app.clio.com';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.clio.api_base_url' => self::API, 'services.clio.approved_bill_states' => ['AWAITING_PAYMENT']]);
    }

    // --- Rule -----------------------------------------------------------------------------

    public function test_client_then_bill_recipients_each_once(): void
    {
        $bill = ['client' => ['id' => 1, 'name' => 'Acme LLC', 'primary_email_address' => 'ap@acme.test']];
        $matters = [
            ['matter_bill_recipients' => [
                $this->recipient(2, 'Sarah', 'sarah@acme.test'),
                $this->recipient(1, 'Acme LLC', 'ap@acme.test'),      // the client again
                $this->recipient(3, 'Tom', 'TOM@acme.test'),
                $this->recipient(4, 'Dana', null),                    // no email
            ]],
            ['matter_bill_recipients' => [
                $this->recipient(3, 'Tom', 'tom@acme.test'),          // on both matters
                $this->recipient(5, 'Lee', 'lee@acme.test'),          // second matter only
            ]],
        ];

        $result = ClioBillRules::billRecipients($bill, $matters);

        $this->assertSame(['ap@acme.test', 'sarah@acme.test', 'TOM@acme.test', 'lee@acme.test'], array_column($result['recipients'], 'email'));
        $this->assertSame(['Acme LLC', 'Sarah', 'Tom', 'Lee'], array_column($result['recipients'], 'name'));
        $this->assertSame(['Dana'], $result['without_email']);
    }

    public function test_company_client_without_email_still_reaches_its_bill_recipients(): void
    {
        $result = ClioBillRules::billRecipients(
            ['client' => ['id' => 1, 'name' => 'Acme LLC']],
            [['matter_bill_recipients' => [$this->recipient(2, 'Sarah', 'sarah@acme.test')]]],
        );

        $this->assertSame(['sarah@acme.test'], array_column($result['recipients'], 'email'));
        $this->assertSame([], $result['without_email'], 'the client without an email is not a "not sent to" name');
    }

    // --- Ingestion ------------------------------------------------------------------------

    public function test_approved_bill_for_a_company_is_sent_to_its_bill_recipients_without_an_alert(): void
    {
        $client = $this->firm();
        $this->fakeClio(clientEmail: null, recipients: [
            $this->recipient(2, 'Sarah', 'sarah@acme.test'),
            $this->recipient(3, 'Tom', 'tom@acme.test'),
            $this->recipient(4, 'Dana', null),
        ]);

        $links = Mockery::mock(PaymentLinkService::class);
        $links->shouldReceive('sendInvoiceLinkOnce')->once()
            ->withArgs(fn ($invoice, $session, array $emails) => $emails === ['sarah@acme.test', 'tom@acme.test'])
            ->andReturn(2);
        $this->app->instance(PaymentLinkService::class, $links);
        Queue::fake();

        $result = app(ClioInvoiceIngestionService::class)->ingest('123', ['pms_client_id' => $client->pms_client_id]);

        $this->assertSame(['sarah@acme.test', 'tom@acme.test'], $result['invoice']->recipient_emails);
        $this->assertSame(['Dana'], data_get($result['invoice']->raw_payload, 'recipients_without_email'));
        $this->assertSame(0, AuditLog::query()->where('event_type', MissingRecipientAlertService::EVENT)->count());
    }

    public function test_no_client_or_recipient_email_alerts_once(): void
    {
        $client = $this->firm();
        EmailConfiguration::query()->forceCreate(['client_id' => $client->id, 'reply_to_email' => 'billing@firm.test']);
        $this->fakeClio(clientEmail: null, recipients: [$this->recipient(4, 'Dana', null)]);

        $service = app(ClioInvoiceIngestionService::class);
        $result  = $service->ingest('123', ['pms_client_id' => $client->pms_client_id]);
        $service->ingest('123', ['pms_client_id' => $client->pms_client_id]);

        $alerts = AuditLog::query()->where('event_type', MissingRecipientAlertService::EVENT)->get();
        $this->assertCount(1, $alerts);
        $this->assertSame(MissingRecipientAlertService::NO_EMAIL, $alerts[0]->payload['reason']);

        $status = app(InvoiceListStatus::class)->emailStatus($result['invoice'], $result['payment_session'], null);
        $this->assertSame('Not sent', $status['label']);
        $this->assertSame('No bill recipient or client has an email on file. Not sent to Dana: no email on file', $status['detail']);
    }

    // --- Alert when every send failed -----------------------------------------------------

    public function test_alerts_only_when_every_send_failed(): void
    {
        $client = $this->firm();
        [$invoice, $session] = $this->bill($client);

        // Reached one of two: no alert.
        $session->forceFill(['payment_link_sent_at' => now(), 'payment_link_last_sent_to' => ['sarah@acme.test']])->save();
        AuditLogger::log('payment_link.initial_send_failed', 'payment_session', $session->id, ['sent_emails' => ['sarah@acme.test'], 'failed_emails' => ['tom@acme.test']]);
        app(MissingRecipientAlertService::class)->alertIfNobodyReached($invoice, $session);
        $this->assertSame(0, AuditLog::query()->where('event_type', MissingRecipientAlertService::EVENT)->count());

        // Reached nobody: alert.
        $session->forceFill(['payment_link_last_sent_to' => []])->save();
        app(MissingRecipientAlertService::class)->alertIfNobodyReached($invoice, $session);
        $alert = AuditLog::query()->where('event_type', MissingRecipientAlertService::EVENT)->sole();
        $this->assertSame(MissingRecipientAlertService::ALL_FAILED, $alert->payload['reason']);
    }

    // --- Invoice list ---------------------------------------------------------------------

    public function test_invoice_list_names_who_got_it_and_who_did_not(): void
    {
        $client = $this->firm();
        [$invoice, $session] = $this->bill($client);
        $session->forceFill(['payment_link_sent_at' => now()->subMinute(), 'payment_link_last_sent_to' => ['sarah@acme.test', 'tom@acme.test']])->save();

        $status = app(InvoiceListStatus::class)->emailStatus($invoice, $session, null);

        $this->assertSame('Sent', $status['label']);
        $this->assertSame('success', $status['tone']);
        $this->assertSame('Sent to Sarah, Tom. Not sent to Dana: no email on file', $status['detail']);
    }

    public function test_invoice_list_softens_a_partial_failure(): void
    {
        $client = $this->firm();
        [$invoice, $session] = $this->bill($client);
        $session->forceFill(['payment_link_sent_at' => now()->subMinute(), 'payment_link_last_sent_to' => ['sarah@acme.test']])->save();
        AuditLogger::log('payment_link.initial_send_failed', 'payment_session', $session->id, [
            'attempted_emails' => ['sarah@acme.test', 'tom@acme.test'],
            'sent_emails'      => ['sarah@acme.test'],
            'failed_emails'    => ['tom@acme.test'],
        ]);

        $status = app(InvoiceListStatus::class)->forInvoices(collect([$invoice]))[$invoice->id]['email'];

        $this->assertSame('Sent', $status['label']);
        $this->assertSame('warning', $status['tone']);
        $this->assertStringContainsString('Sent to Sarah. Not sent to Tom: delivery failed', $status['detail']);
    }

    // --- Resend ---------------------------------------------------------------------------

    public function test_resend_rereads_the_client_and_bill_recipients(): void
    {
        $client = $this->firm();
        [$invoice] = $this->bill($client);
        $this->fakeClio(clientEmail: null, recipients: [
            $this->recipient(2, 'Sarah', 'sarah@acme.test'),
            $this->recipient(6, 'Jo', 'jo@acme.test'),   // added in Clio after the bill arrived
        ]);

        $invoice = app(ClioRecipientRefreshService::class)->refresh($invoice);

        $this->assertSame(['sarah@acme.test', 'jo@acme.test'], $invoice->fresh()->recipient_emails);
        $this->assertSame(['Sarah', 'Jo'], array_column(data_get($invoice->fresh()->raw_payload, 'recipients'), 'name'));
    }

    // --- Helpers --------------------------------------------------------------------------

    private function recipient(int $id, string $name, ?string $email): array
    {
        return ['id' => 900 + $id, 'recipient' => array_filter(['id' => $id, 'name' => $name, 'primary_email_address' => $email])];
    }

    private function firm(): Client
    {
        Mail::fake();

        $client = Client::query()->forceCreate([
            'id'            => (string) Str::uuid(),
            'pms_client_id' => (string) Str::uuid(),
            'client_name'   => 'Korkin Law',
            'client_pms'    => 'CLIO',
        ]);

        ClioConnection::query()->create([
            'provider'         => 'clio',
            'pms_client_id'    => $client->pms_client_id,
            'access_token'     => 'access-token',
            'refresh_token'    => 'refresh-token',
            'token_expires_at' => now()->addHour(),
        ]);

        return $client;
    }

    private function fakeClio(?string $clientEmail, array $recipients): void
    {
        Http::fake([
            self::API.'/api/v4/bills/123.json*' => Http::response(['data' => [
                'id' => 123, 'number' => '1001', 'kind' => 'revenue_kind', 'state' => 'awaiting_payment',
                'total' => '500.00', 'balance' => '500.00', 'currency' => 'usd',
                'client'  => array_filter(['id' => 1, 'name' => 'Acme LLC', 'primary_email_address' => $clientEmail]),
                'matters' => [['id' => 77]],
            ]]),
            self::API.'/api/v4/matters/*' => Http::response(['data' => [
                'id' => 77, 'custom_field_values' => [], 'matter_bill_recipients' => $recipients,
            ]]),
            self::API.'/api/v4/contacts/*' => Http::response(['data' => array_filter([
                'id' => 1, 'name' => 'Acme LLC', 'primary_email_address' => $clientEmail, 'custom_field_values' => [],
            ])]),
        ]);
    }

    /** @return array{0: Invoice, 1: PaymentSession} */
    private function bill(Client $client): array
    {
        $invoice = Invoice::query()->forceCreate([
            'pms_source'          => 'clio',
            'pms_client_id'       => $client->pms_client_id,
            'external_invoice_id' => '123',
            'external_client_id'  => '1',
            'invoice_number'      => '1001',
            'amount_cents'        => 50000,
            'currency'            => 'USD',
            'fund_type'           => 'OPERATING',
            'status'              => 'AWAITING_PAYMENT',
            'recipient_emails'    => ['sarah@acme.test', 'tom@acme.test'],
            'raw_payload'         => [
                'invoice'                  => ['data' => ['id' => 123, 'client' => ['id' => 1, 'name' => 'Acme LLC'], 'matters' => [['id' => 77]]]],
                'recipients'               => [
                    ['name' => 'Sarah', 'email' => 'sarah@acme.test', 'source' => 'bill_recipient'],
                    ['name' => 'Tom', 'email' => 'tom@acme.test', 'source' => 'bill_recipient'],
                ],
                'recipients_without_email' => ['Dana'],
            ],
        ]);

        $session = PaymentSession::query()->forceCreate([
            'invoice_id'       => $invoice->id,
            'hosted_url_token' => Str::random(40),
            'status'           => 'AWAITING_PAYMENT',
            'fund_type'        => 'OPERATING',
            'idempotency_key'  => 'idem-'.Str::random(8),
            'link_status'      => 'active',
            'expires_at'       => now()->addDays(30),
        ]);

        return [$invoice, $session];
    }
}
