<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Billing\Models\Invoice;
use Modules\Billing\Models\PaymentSession;
use Modules\Inbound\Models\EmailConfiguration;
use Modules\Payment\Mail\PaymentLinkMail;
use Modules\Payment\Mail\PaymentReminderMail;
use Modules\Payment\Services\PaymentEmailTemplate;
use Tests\TestCase;

class PaymentLinkMailTemplateTest extends TestCase
{
    use RefreshDatabase;

    private function mail(string $fundType, ?EmailConfiguration $config): PaymentLinkMail
    {
        $invoice = (new Invoice)->forceFill([
            'pms_source'          => 'lawcus',
            'pms_client_id'       => 'firm-1',
            'external_invoice_id' => 'TR-7',
            'invoice_number'      => '1007',
            'amount_cents'        => 250000,
            'currency'            => 'USD',
            'fund_type'           => $fundType,
        ]);

        return new PaymentLinkMail($invoice, new PaymentSession, 'https://pay.example.test/s/abc', '%PDF-fake', false, $config);
    }

    public function test_trust_request_email_reads_as_a_retainer_deposit_request(): void
    {
        $config = new EmailConfiguration([
            'subject_template' => 'Invoice #{invoice_number}',
            'body_header'      => 'Invoice header',
            'attach_pdf'       => true,
            'templates'        => [PaymentEmailTemplate::RETAINER => [
                'subject'     => 'Retainer deposit for #{invoice_number}',
                'body_footer' => 'Pay by wire to the trust account, or by check.',
            ]],
        ]);

        $mail = $this->mail('TRUST', $config);

        $mail->assertHasSubject('Retainer deposit for #1007');
        $mail->assertSeeInHtml('Retainer deposit request');
        $mail->assertSeeInHtml('Deposit Amount');
        $mail->assertSeeInHtml('Pay by wire to the trust account, or by check.');
        $mail->assertDontSeeInHtml('Invoice ready for payment');
        $mail->assertDontSeeInHtml('Invoice header');
        $this->assertSame([], $mail->attachments());
    }

    public function test_trust_request_reminder_asks_for_the_deposit(): void
    {
        $invoice = (new Invoice)->forceFill([
            'pms_source' => 'clio', 'pms_client_id' => 'firm-1', 'external_invoice_id' => 'TR-8',
            'invoice_number' => '1008', 'amount_cents' => 100000, 'currency' => 'USD', 'fund_type' => 'TRUST',
        ]);

        $mail = new PaymentReminderMail($invoice, new PaymentSession, 'https://pay.example.test/s/abc',
            PaymentEmailTemplate::RETAINER_REMINDER_SUBJECT, '%PDF-fake', null);

        $mail->assertHasSubject('Reminder: Retainer Request 1008 is awaiting your deposit');
        // The body is the original retainer request email.
        $mail->assertSeeInHtml('Retainer deposit request');
        $mail->assertSeeInHtml('Deposit Amount');
        $mail->assertSeeInHtml('#1008');
        $mail->assertDontSeeInHtml('friendly reminder');
        $this->assertSame([], $mail->attachments());
    }

    /** Merchant standard (2026-11-30): a reminder is the trigger's original email; only the subject changes. */
    public function test_a_law_firm_reminder_uses_the_original_template_with_its_reminder_subject(): void
    {
        $config = new EmailConfiguration([
            'subject_template' => 'Invoice #{invoice_number}',
            'body_header'      => 'Base header',
            'attach_pdf'       => true,
            'templates'        => [PaymentEmailTemplate::FLAT_FEE => [
                'subject'          => 'Flat fee invoice #{invoice_number}',
                'reminder_subject' => 'Reminder: flat fee invoice #{invoice_number}',
                'body_header'      => 'Thank you for choosing us for your flat fee matter.',
                'body_footer'      => 'Flat fee footer',
            ]],
        ]);

        $invoice = (new Invoice)->forceFill([
            'pms_source' => 'clio', 'pms_client_id' => 'firm-1', 'external_invoice_id' => 'B-9',
            'invoice_number' => '1009', 'amount_cents' => 50000, 'currency' => 'USD', 'fund_type' => 'OPERATING',
            'raw_payload' => ['matter' => ['data' => ['billing_method' => 'flat']]],
        ]);

        $subject = PaymentEmailTemplate::resolve($invoice, $config, 'Reminder: Invoice {invoice_number} is awaiting payment')['reminder_subject'];
        $reminder = new PaymentReminderMail($invoice, new PaymentSession, 'https://pay.example.test/s/abc', $subject, '%PDF-fake', $config);
        $original = new PaymentLinkMail($invoice, new PaymentSession, 'https://pay.example.test/s/abc', '%PDF-fake', false, $config);

        $reminder->assertHasSubject('Reminder: flat fee invoice #1009');
        $reminder->assertSeeInHtml('Thank you for choosing us for your flat fee matter.');
        $reminder->assertSeeInHtml('Flat fee footer');
        $reminder->assertDontSeeInHtml('Base header');
        $this->assertSame($original->render(), $reminder->render(), 'Same body as the original email.');
        $this->assertCount(1, $reminder->attachments());
    }

    public function test_other_pms_reminders_are_unchanged(): void
    {
        $invoice = (new Invoice)->forceFill([
            'pms_source' => 'quickbooks', 'pms_client_id' => 'qb-1', 'external_invoice_id' => '55',
            'invoice_number' => '1010', 'amount_cents' => 50000, 'currency' => 'USD', 'fund_type' => 'OPERATING',
        ]);

        $mail = new PaymentReminderMail($invoice, new PaymentSession, 'https://pay.example.test/s/abc',
            'Reminder: Invoice {invoice_number} is awaiting payment', null, null);

        $mail->assertHasSubject('Reminder: Invoice 1010 is awaiting payment');
        $mail->assertSeeInHtml('friendly reminder');
    }

    public function test_regular_invoice_email_is_unchanged(): void
    {
        $config = new EmailConfiguration([
            'subject_template' => 'Invoice #{invoice_number}',
            'body_header'      => 'Invoice header',
            'attach_pdf'       => true,
        ]);

        $mail = $this->mail('OPERATING', $config);

        $mail->assertHasSubject('Invoice #1007');
        $mail->assertSeeInHtml('Invoice ready for payment');
        $mail->assertSeeInHtml('Invoice header');
        $this->assertCount(1, $mail->attachments());
    }
}
