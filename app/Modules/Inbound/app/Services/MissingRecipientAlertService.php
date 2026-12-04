<?php

namespace Modules\Inbound\Services;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Modules\Audit\Models\AuditLog;
use Modules\Audit\Services\AuditLogger;
use Modules\Billing\Models\Invoice;
use Modules\Billing\Models\PaymentSession;
use Modules\Inbound\Models\Client;
use Modules\Inbound\Models\EmailConfiguration;
use Throwable;

/**
 * A bill that's ready to send but reaches nobody would otherwise fail silently: no client
 * (or, for Clio, no bill recipient) has an email on file, or every send failed. Emails the
 * merchant once per bill — to the same address that gets their "you got paid" notices — so
 * they can fix it in their PMS and click Resend. A bill that reached at least one person
 * never alerts.
 */
class MissingRecipientAlertService
{
    public const EVENT = 'PAYMENT_LINK_NO_RECIPIENT';

    /** Nobody on the bill has an email on file. */
    public const NO_EMAIL = 'no_email';

    /** There were recipients, but every send to them failed. */
    public const ALL_FAILED = 'all_failed';

    public function alertOnce(Invoice $invoice, string $pmsLabel = 'Clio', string $reason = self::NO_EMAIL): void
    {
        $alreadyAlerted = AuditLog::query()
            ->where('event_type', self::EVENT)
            ->where('entity_type', 'invoice')
            ->where('entity_id', (string) $invoice->id)
            ->exists();

        if ($alreadyAlerted) {
            return;
        }

        $client = Client::query()->where('pms_client_id', $invoice->pms_client_id)->first();

        // A firm that routes every link to its own admin address doesn't need the client's.
        if ($client?->payment_link_override_enabled && ($client->payment_link_recipient ?? 'customer') === 'admin') {
            return;
        }

        $emailConfig  = $client ? EmailConfiguration::where('client_id', $client->id)->first() : null;
        $merchantMail = trim((string) ($emailConfig?->reply_to_email ?: $client?->payment_link_admin_email ?: ''));
        $isTrust      = strtoupper((string) $invoice->fund_type) === 'TRUST';
        $what         = $isTrust ? 'Trust Request' : 'Bill';
        $number       = (string) ($invoice->invoice_number ?: $invoice->external_invoice_id);
        $customer     = (string) (data_get($invoice->raw_payload, 'invoice.data.client.name') ?: 'this client');

        AuditLogger::log(self::EVENT, 'invoice', (string) $invoice->id, [
            'pms_source'     => $invoice->pms_source,
            'pms_client_id'  => $invoice->pms_client_id,
            'invoice_number' => $number,
            'reason'         => $reason,
            'merchant_email' => $merchantMail !== '' ? $merchantMail : null,
        ]);

        if ($merchantMail === '') {
            Log::warning('Bill reached nobody and the merchant has no notification email — no alert sent', [
                'invoice_id'    => $invoice->id,
                'pms_client_id' => $invoice->pms_client_id,
                'reason'        => $reason,
            ]);

            return;
        }

        [$subject, $body] = $this->message($invoice, $pmsLabel, $reason, $what, $number, $customer);

        try {
            Mail::raw($body, function ($mail) use ($merchantMail, $subject) {
                $mail->to($merchantMail)->subject($subject);
            });
        } catch (Throwable $e) {
            Log::error('Missing recipient alert email failed', [
                'invoice_id' => $invoice->id,
                'error'      => $e->getMessage(),
            ]);
        }
    }

    /**
     * After a first send: alert only when it reached nobody — the send was claimed, every
     * attempt failed, and so its recipient list was corrected to empty.
     */
    public function alertIfNobodyReached(Invoice $invoice, PaymentSession $session, string $pmsLabel = 'Clio'): void
    {
        $session = $session->fresh();

        if (! $session || $session->payment_link_sent_at === null || ! empty($session->payment_link_last_sent_to)) {
            return;
        }

        $failed = AuditLog::query()
            ->where('event_type', 'payment_link.initial_send_failed')
            ->where('entity_type', 'payment_session')
            ->where('entity_id', (string) $session->id)
            ->exists();

        if ($failed) {
            $this->alertOnce($invoice, $pmsLabel, self::ALL_FAILED);
        }
    }

    /** @return array{0: string, 1: string} subject and body */
    private function message(Invoice $invoice, string $pmsLabel, string $reason, string $what, string $number, string $customer): array
    {
        $resend = "open SimpHub's Invoice List and click Resend on {$what} #{$number}.";

        if ($reason === self::ALL_FAILED) {
            return [
                "Action needed: {$what} #{$number} was not emailed",
                "No email was sent for invoice #{$number}. Sending to every recipient failed.\n\n"
                ."To send it: check the recipients' email addresses in {$pmsLabel}, then {$resend}",
            ];
        }

        // Clio bills also go to the matter's bill recipients, so name both.
        if ($pmsLabel === 'Clio') {
            return [
                "Action needed: {$what} #{$number} was not emailed",
                "No email was sent for invoice #{$number}. No bill recipient or client has an email on file.\n\n"
                ."To send it: in Clio, add a primary email address to {$customer} or to a bill recipient on the matter, then {$resend}",
            ];
        }

        return [
            "Action needed: {$what} #{$number} has no client email",
            "{$what} #{$number} for {$customer} is ready to send, but {$customer} has no primary email address in {$pmsLabel}, "
            ."so SimpHub could not email the payment link.\n\n"
            ."To send it: add a primary email address to the contact in {$pmsLabel}, then {$resend}",
        ];
    }
}
