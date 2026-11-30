<?php

namespace Modules\Inbound\Services;

use Illuminate\Support\Facades\Log;
use Modules\Audit\Services\AuditLogger;
use Modules\Billing\Models\Invoice;
use Modules\Billing\Models\PaymentSession;
use Modules\Inbound\Jobs\ProcessQBInvoiceLinkJob;
use Modules\Inbound\Models\QuickBooksConnection;
use Modules\Payment\Services\PaymentLinkClosure;
use Throwable;

/**
 * Reads a QuickBooks invoice's live balance when the customer pays (agreed with the merchant,
 * 2026-11-30): the page shows the balance from the last QuickBooks update, and a missed
 * update must not lead to charging the wrong amount. Only at submit, so a slow or down
 * QuickBooks never slows the page itself. If QuickBooks can't confirm the balance, the
 * payment is refused, the same as Clio.
 */
class QuickBooksLiveBalanceService
{
    public const PAYABLE = 'payable';

    public const CLOSED = 'closed';

    public const UNKNOWN = 'unknown';

    public function __construct(
        private readonly QuickBooksApiClient $client,
        private readonly QuickBooksOAuthService $oauth,
    ) {}

    /**
     * @return string PAYABLE (amount_cents now matches QuickBooks), CLOSED (nothing left to
     *                pay; link closed) or UNKNOWN (QuickBooks couldn't be read; nothing changed)
     */
    public function sync(Invoice $invoice, PaymentSession $session): string
    {
        if ((string) $invoice->pms_source !== 'quickbooks' || $session->status === 'COMPLETED') {
            return self::PAYABLE;
        }

        try {
            $connection = QuickBooksConnection::query()
                ->where('provider', 'quickbooks')
                ->where('pms_client_id', $invoice->pms_client_id)
                ->first();

            if (! $connection) {
                return self::UNKNOWN;
            }

            $balance = ProcessQBInvoiceLinkJob::liveBalance($this->client->fetchInvoice(
                $this->oauth->ensureValidAccessToken($connection),
                (string) $invoice->external_invoice_id,
            ));
        } catch (Throwable $e) {
            Log::warning('QuickBooks live balance check failed', [
                'invoice_id'          => $invoice->id,
                'external_invoice_id' => $invoice->external_invoice_id,
                'error'               => $e->getMessage(),
            ]);

            return self::UNKNOWN;
        }

        if ($balance <= 0) {
            if (($session->link_status ?? 'active') === 'active') {
                PaymentLinkClosure::close($session, PaymentLinkClosure::PAID_IN_PMS);

                AuditLogger::log('payment_link.marked_paid_via_qb_payment', 'payment_session', $session->id, [
                    'invoice_id'    => $invoice->id,
                    'qb_invoice_id' => $invoice->external_invoice_id,
                    'reason'        => PaymentLinkClosure::PAID_IN_PMS,
                    'source'        => 'live_balance_check',
                ]);
            }

            if ($invoice->status !== 'PAID') {
                $invoice->forceFill(['status' => 'PAID'])->save();
            }

            return self::CLOSED;
        }

        $liveCents = (int) round($balance * 100);

        if ($liveCents !== (int) $invoice->amount_cents) {
            AuditLogger::log('QB_BALANCE_CHANGED', 'invoice', $invoice->id, [
                'external_invoice_id' => $invoice->external_invoice_id,
                'previous_cents'      => (int) $invoice->amount_cents,
                'live_cents'          => $liveCents,
                'source'              => 'live_balance_check',
            ]);

            $invoice->forceFill(['amount_cents' => $liveCents])->save();
        }

        return self::PAYABLE;
    }
}
