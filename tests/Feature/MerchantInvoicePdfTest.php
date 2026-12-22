<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Mockery;
use Modules\Auth\Http\Middleware\MerchantSessionMiddleware;
use Modules\Billing\Models\Invoice;
use Modules\Billing\Models\PaymentSession;
use Modules\Billing\Models\Transaction;
use Modules\Inbound\Models\Client;
use Modules\Payment\Mail\MerchantPaymentNotificationMail;
use Modules\Payment\Mail\PaymentLinkAdminMail;
use Modules\Payment\Services\InvoicePdfService;
use Modules\Payment\Services\MerchantNotificationService;
use Tests\TestCase;

/**
 * The merchant's own copy of the invoice PDF: under "More" on the invoice list, and attached
 * to the "You Got Paid" and admin payment-link emails.
 */
class MerchantInvoicePdfTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT = 'e944ba76-0000-4000-8000-0000000000aa';

    private Invoice $invoice;

    private PaymentSession $session;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(MerchantSessionMiddleware::class);

        $this->invoice = Invoice::query()->forceCreate([
            'pms_source'          => 'quickbooks',
            'pms_client_id'       => self::CLIENT,
            'external_invoice_id' => '1300',
            'external_client_id'  => '77',
            'invoice_number'      => '1059',
            'amount_cents'        => 12500,
            'currency'            => 'USD',
            'fund_type'           => 'OPERATING',
            'status'              => 'SENT',
        ]);

        $this->session = PaymentSession::query()->forceCreate([
            'invoice_id'       => $this->invoice->id,
            'hosted_url_token' => Str::random(40),
            'status'           => 'PENDING',
            'fund_type'        => 'OPERATING',
            'idempotency_key'  => 'idem-'.Str::random(8),
            'link_status'      => 'active',
            'expires_at'       => now()->addDays(30),
        ]);
    }

    /** merchantCopy() returns $pdf; every call's payment URL is recorded in $urls. */
    private function fakePdf(?string $pdf, array &$urls = []): void
    {
        $mock = Mockery::mock(InvoicePdfService::class)->makePartial();
        $mock->shouldReceive('merchantCopy')->andReturnUsing(function ($invoice, $url = null) use ($pdf, &$urls) {
            $urls[] = $url;

            return $pdf;
        });

        $this->app->instance(InvoicePdfService::class, $mock);
    }

    private function pdfUrl(string $client = self::CLIENT, ?Invoice $invoice = null): string
    {
        return route('inbound.clients.invoice-pdf', ['pms_client_id' => $client, 'invoice' => ($invoice ?? $this->invoice)->id]);
    }

    public function test_the_invoice_list_shows_the_pdf_in_the_browser(): void
    {
        $urls = [];
        $this->fakePdf('%PDF-1.4 fake', $urls);

        $response = $this->get($this->pdfUrl())->assertOk();

        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertSame('inline; filename="Invoice-1059.pdf"', $response->headers->get('Content-Disposition'));
        $this->assertSame('%PDF-1.4 fake', $response->getContent());
        $this->assertStringContainsString($this->session->hosted_url_token, (string) $urls[0], 'An open invoice keeps the customer\'s pay link.');
    }

    public function test_download_saves_the_file(): void
    {
        $this->fakePdf('%PDF-1.4 fake');

        $this->get($this->pdfUrl().'?download=1')
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="Invoice-1059.pdf"');
    }

    public function test_a_paid_invoice_has_no_pay_link_in_the_pdf(): void
    {
        $urls = [];
        $this->fakePdf('%PDF-1.4 fake', $urls);
        $this->session->forceFill(['status' => 'COMPLETED'])->save();

        $this->get($this->pdfUrl())->assertOk();

        $this->assertSame([null], $urls);
    }

    public function test_another_clients_invoice_is_not_found(): void
    {
        $this->fakePdf('%PDF-1.4 fake');

        $this->get($this->pdfUrl('e944ba76-0000-4000-8000-0000000000bb'))->assertNotFound();
    }

    public function test_a_pdf_that_cannot_be_made_says_so(): void
    {
        $this->fakePdf(null);

        $this->get($this->pdfUrl())
            ->assertStatus(503)
            ->assertSee('could not be created right now');
    }

    public function test_the_file_name_is_safe_and_names_trust_requests(): void
    {
        $pdfs = app(InvoicePdfService::class);

        $this->assertSame('Invoice-INV-12-7.pdf', $pdfs->fileName((new Invoice)->forceFill(['invoice_number' => 'INV/12 7'])));
        $this->assertSame('Trust-Request-88.pdf', $pdfs->fileName((new Invoice)->forceFill(['invoice_number' => '88', 'fund_type' => 'TRUST'])));
    }

    public function test_you_got_paid_email_carries_the_invoice_pdf_without_a_pay_link(): void
    {
        Mail::fake();
        $urls = [];
        $this->fakePdf('%PDF-1.4 fake', $urls);

        Client::query()->forceCreate([
            'id'                       => (string) Str::uuid(),
            'pms_client_id'            => self::CLIENT,
            'client_name'              => 'NorthStar',
            'client_pms'               => 'QUICKBOOKS',
            'payment_link_admin_email' => 'firm@example.com',
        ]);

        $transaction = Transaction::query()->forceCreate([
            'id'                 => (string) Str::uuid(),
            'payment_session_id' => $this->session->id,
            'invoice_id'         => $this->invoice->id,
            'routing_rule_id'    => DB::table('routing_rules')->value('id'),
            'gateway'            => 'fluidpay',
            'mid'                => 'mid-1',
            'gateway_token'      => 'tok',
            'status'             => 'APPROVED',
            'fund_type'          => 'OPERATING',
            'amount_cents'       => 12500,
            'currency'           => 'USD',
        ]);

        $this->assertTrue(app(MerchantNotificationService::class)->sendPaymentNotification($transaction->load('invoice')));

        Mail::assertSent(MerchantPaymentNotificationMail::class, function (MerchantPaymentNotificationMail $mail) {
            $attachments = $mail->attachments();

            return $mail->hasTo('firm@example.com')
                && count($attachments) === 1
                && $attachments[0]->as === 'Invoice-1059.pdf';
        });
        $this->assertSame([null], $urls, 'A paid invoice\'s copy has no "Pay This Invoice" block.');
    }

    public function test_you_got_paid_email_still_goes_out_without_a_pdf(): void
    {
        $mail = new MerchantPaymentNotificationMail((new Transaction), $this->invoice, null, null);

        $this->assertSame([], $mail->attachments());
    }

    public function test_the_admin_copy_of_the_payment_link_carries_the_pdf(): void
    {
        $mail = new PaymentLinkAdminMail($this->invoice, $this->session, 'https://pay.example/x', '%PDF-1.4 fake', 'Invoice-1059.pdf');

        $this->assertCount(1, $mail->attachments());
        $this->assertSame([], (new PaymentLinkAdminMail($this->invoice, $this->session, 'https://pay.example/x'))->attachments());
    }
}
