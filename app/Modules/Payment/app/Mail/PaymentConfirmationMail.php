<?php

namespace Modules\Payment\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Modules\Billing\Models\Invoice;
use Modules\Billing\Models\Transaction;
use Modules\Inbound\Models\Client;
use Modules\Inbound\Models\EmailConfiguration;

class PaymentConfirmationMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    /** ACH wording shared by this email and the checkout confirmation screen, so they match. */
    public const ACH_SUBTITLE = 'Your bank transfer was submitted successfully.';

    public const ACH_NOTICE = 'The payment will be withdrawn from your bank account within 1–3 business days. No further action is needed. Please keep this receipt for your records.';

    public function __construct(
        public Transaction $transaction,
        public Invoice $invoice,
        public ?Client $client = null,
        public ?EmailConfiguration $emailConfig = null,
        public ?string $fromName = null,
    ) {}

    public function envelope(): Envelope
    {
        $invoiceRef = $this->invoice->invoice_number ?? $this->invoice->external_invoice_id;
        $subject    = "Invoice #{$invoiceRef} has been paid!";

        $from = $this->fromName
            ? new Address((string) config('mail.from.address'), $this->fromName)
            : null;

        $replyTo = [];
        if ($this->emailConfig?->reply_to_email) {
            $replyTo = [new Address($this->emailConfig->reply_to_email, $this->emailConfig->reply_to_name ?? '')];
        }

        return new Envelope(from: $from, subject: $subject, replyTo: $replyTo);
    }

    public function content(): Content
    {
        $invoice     = $this->invoice;
        $transaction = $this->transaction;

        $logoUrl = null;
        if ($this->client?->logo_path && Storage::disk('public')->exists($this->client->logo_path)) {
            $logoUrl = rtrim(config('app.url'), '/') . '/storage/' . $this->client->logo_path;
        }

        $currency     = $invoice->currency ?? 'USD';
        $invoiceRef   = $invoice->invoice_number ?? $invoice->external_invoice_id ?? '';
        $merchantName = $this->client?->client_name ?? '';
        $merchantEmail = $this->emailConfig?->reply_to_email ?? '';
        $primaryColor = $this->emailConfig?->primary_color ?? '#2196F3';
        $customerName = (string) ($invoice->customer['name'] ?? '');

        $invoiceAmount = number_format($invoice->amount_cents / 100, 2);
        // Other invoices paid with this one ("all outstanding" on a Lawcus invoice).
        $coveredInvoices = self::coveredInvoiceRows($transaction);
        $paidAmount    = number_format(($invoice->amount_cents + $transaction->coveredInvoicesCents()) / 100, 2);
        $feeCents      = (int) $transaction->fee_cents;
        $feeAmount     = $feeCents > 0 ? number_format($feeCents / 100, 2) : null;
        $totalAmount   = number_format($transaction->amount_cents / 100, 2);
        $paymentMethod = $this->gatewayLabel((string) $transaction->gateway);
        $authorizationId = (string) ($transaction->gateway_txn_id ?? '');
        $paidDate      = $transaction->created_at
            ? $transaction->created_at->format('m/d/Y')
            : now()->format('m/d/Y');
        $isAch         = strtolower((string) $transaction->gateway) === 'paya'
            || strtoupper((string) $transaction->paymentSession?->payment_method) === 'ACH';
        $achSubtitle   = $isAch ? self::ACH_SUBTITLE : null;
        $achNotice     = $isAch ? self::ACH_NOTICE : null;

        return new Content(
            view: 'payment::emails.payment-confirmation',
            with: compact(
                'logoUrl', 'merchantName', 'merchantEmail', 'primaryColor',
                'customerName', 'invoiceRef', 'currency',
                'invoiceAmount', 'feeAmount', 'feeCents', 'totalAmount',
                'paymentMethod', 'authorizationId', 'paidDate',
                'coveredInvoices', 'paidAmount', 'achSubtitle', 'achNotice',
            ),
        );
    }

    /** @return list<array{ref: string, amount: string}> */
    public static function coveredInvoiceRows(Transaction $transaction): array
    {
        return array_map(fn (array $covered) => [
            'ref'    => (string) ($covered['invoice_number'] ?? $covered['external_invoice_id'] ?? ''),
            'amount' => number_format((int) ($covered['amount_cents'] ?? 0) / 100, 2),
        ], array_values((array) $transaction->covered_invoices));
    }

    private function gatewayLabel(string $gateway): string
    {
        return match (strtolower($gateway)) {
            'paya'     => 'ACH / Bank Transfer',
            'fluidpay' => 'Credit / Debit Card',
            'nmi'      => 'Credit / Debit Card',
            default    => ucfirst($gateway),
        };
    }
}
