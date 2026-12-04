<?php

namespace Modules\Inbound\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\Audit\Services\AuditLogger;
use Modules\Billing\Models\Invoice;
use Modules\Billing\Models\PaymentSession;
use Modules\Inbound\Services\LawcusMatterActivityService;
use Modules\Payment\Services\InvoiceLiveStatusResolver;
use Modules\Payment\Services\PaymentLinkService;

/**
 * Emails a new Lawcus/Clio Trust Request's payment link a short while after it's created,
 * and only if it's still unpaid then. A firm that's already received the money by check or
 * wire creates the Trust Request and records the payment right away; the delay gives that
 * payment time to land, so the client isn't asked to pay twice.
 *
 * The wait is not a queue delay: a sync queue (production) runs delayed jobs at once, so
 * the link went out immediately. schedule() records when the link is due on the payment
 * session, and the trust-links:send-due command (every minute) sends what's due.
 */
class SendTrustRequestLinkJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /** Long enough for a firm to create a Trust Request and record the check it already has. */
    public const DELAY_SECONDS = 120;

    public const DONE = 'done';

    public const RETRY = 'retry';

    public int $tries = 3;

    public int $backoff = 30;

    /** A Clio "updated" event during the delay would otherwise queue a second check. */
    public int $uniqueFor = 600;

    public function __construct(
        public readonly string $invoiceId,
    ) {}

    /** Marks the invoice's link as due in DELAY_SECONDS; trust-links:send-due sends it then. */
    public static function schedule(Invoice $invoice): void
    {
        $session = PaymentSession::query()->where('invoice_id', $invoice->id)->latest('created_at')->first();

        // Already sent, or already waiting (a Clio "updated" event during the wait).
        if (! $session || $session->payment_link_sent_at !== null || $session->trust_link_due_at !== null) {
            return;
        }

        $session->forceFill([
            'trust_link_due_at'   => now()->addSeconds(self::DELAY_SECONDS),
            'trust_link_attempts' => 0,
        ])->save();
    }

    public function uniqueId(): string
    {
        return $this->invoiceId;
    }

    /** Only jobs queued before the switch to schedule() still arrive here. */
    public function handle(): void
    {
        if ($this->attempt($this->attempts() >= $this->tries) === self::RETRY) {
            $this->release($this->backoff);
        }
    }

    /**
     * Sends the link if it's still owed. RETRY when the trust balance couldn't be confirmed
     * and this isn't the last try; otherwise DONE (sent, or nothing to send).
     */
    public function attempt(bool $lastTry): string
    {
        $invoice = Invoice::query()->find($this->invoiceId);
        $session = $invoice
            ? PaymentSession::query()->where('invoice_id', $invoice->id)->latest('created_at')->first()
            : null;

        // Already sent (e.g. staff used Resend), paid, or the link was disabled meanwhile.
        if (! $session || $session->payment_link_sent_at !== null
            || $session->status === 'COMPLETED' || $session->link_status !== 'active') {
            return self::DONE;
        }

        // The matter turned out to be insurer-billed (LEDES) since this was queued.
        if (data_get($invoice->raw_payload, 'email_skipped')) {
            return self::DONE;
        }

        $status = app(InvoiceLiveStatusResolver::class)->resolve($invoice);

        if ($status === 'paid' || $status === 'gone') {
            if ($status === 'paid') {
                \Modules\Payment\Services\PaymentLinkClosure::close($session, \Modules\Payment\Services\PaymentLinkClosure::PAID_IN_PMS);
            }

            AuditLogger::log('PAYMENT_LINK_SKIPPED', 'payment_session', $session->id, [
                'invoice_id'    => $invoice->id,
                'pms_client_id' => $invoice->pms_client_id,
                'reason'        => $status === 'paid' ? 'nothing_due' : 'gone',
            ]);

            return self::DONE;
        }

        if ($status === 'unknown') {
            if (! $lastTry) {
                return self::RETRY;
            }

            // Never email a link we couldn't confirm is still owed; staff can still Resend.
            AuditLogger::log('PAYMENT_LINK_HELD', 'payment_session', $session->id, [
                'invoice_id'    => $invoice->id,
                'pms_client_id' => $invoice->pms_client_id,
                'reason'        => 'trust_balance_unconfirmed',
            ]);

            return self::DONE;
        }

        $recipientEmails = (array) ($invoice->recipient_emails ?? []);
        $emailsSent      = app(PaymentLinkService::class)->sendInvoiceLinkOnce($invoice, $session, $recipientEmails);

        if ($emailsSent > 0) {
            AuditLogger::log('PAYMENT_LINK_SENT', 'payment_session', $session->id, [
                'invoice_id'       => $invoice->id,
                'pms_client_id'    => $invoice->pms_client_id,
                'emails_sent'      => $emailsSent,
                'recipient_emails' => $recipientEmails,
            ]);

            if ($invoice->pms_source === 'lawcus') {
                app(LawcusMatterActivityService::class)->logInvoiceSent($invoice, $recipientEmails);
            }

            MarkClioBillSentJob::dispatchFor($invoice);
        }

        // Every send failed: the merchant hears about it once, as on a Clio bill.
        if ($emailsSent === 0 && $recipientEmails !== [] && $invoice->pms_source === 'clio') {
            app(\Modules\Inbound\Services\MissingRecipientAlertService::class)->alertIfNobodyReached($invoice, $session);
        }

        return self::DONE;
    }
}
