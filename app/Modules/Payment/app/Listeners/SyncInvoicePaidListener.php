<?php

namespace Modules\Payment\Listeners;

use Illuminate\Support\Arr;
use Modules\Audit\Services\AuditLogger;
use Modules\Billing\Models\Transaction;
use Modules\Inbound\Models\Client;
use Modules\Inbound\Models\ClioConnection;
use Modules\Inbound\Models\PmsConnection;
use Modules\Inbound\Models\QuickBooksConnection;
use Modules\Inbound\Models\WaveConnection;
use Modules\Inbound\Models\AdvancedMdPractice;
use Modules\Inbound\Services\ClioApiClient;
use Modules\Inbound\Services\ClioOAuthService;
use Modules\Inbound\Services\ClioTrustPaymentSyncService;
use Modules\Inbound\Services\LawcusPaymentSyncService;
use Modules\Inbound\Services\QuickBooksApiClient;
use Modules\Inbound\Services\QuickBooksOAuthService;
use Modules\Inbound\Services\WaveApiClient;
use Modules\Inbound\Services\WaveOAuthService;
use Modules\Inbound\Jobs\SyncZohoBooksPaymentJob;
use Modules\Inbound\Services\ZohoApiClient;
use Modules\Inbound\Services\ZohoBooksSubscriptionSyncService;
use Modules\Inbound\Services\ZohoCrmPaymentSyncService;
use Modules\Inbound\Services\ZohoOAuthService;
use Modules\Inbound\Services\AdvancedMdApiClient;
use Modules\Inbound\Services\AdvancedMdSessionService;
use Modules\Payment\Events\PaymentApproved;

use Illuminate\Support\Facades\Log;
class SyncInvoicePaidListener
{
    public function __construct(
        private readonly ZohoOAuthService $zohoOAuth,
        private readonly ZohoApiClient $zohoApi,
        private readonly ClioOAuthService $clioOAuth,
        private readonly ClioApiClient $clioApi,
        private readonly QuickBooksOAuthService $qbOAuth,
        private readonly QuickBooksApiClient $qbApi,
        private readonly WaveOAuthService $waveOAuth,
        private readonly WaveApiClient $waveApi,
        private readonly AdvancedMdSessionService $advancedMdSession,
        private readonly AdvancedMdApiClient $advancedMdApi,
        private readonly LawcusPaymentSyncService $lawcusPaymentSync,
        private readonly ZohoCrmPaymentSyncService $zohoCrmPaymentSync,
        private readonly ClioTrustPaymentSyncService $clioTrustPaymentSync,
        private readonly ZohoBooksSubscriptionSyncService $zohoBooksSync,
    ) {}

    public function handle(PaymentApproved $event): void
    {
        $transaction = Transaction::query()
            ->with('invoice')
            ->find($event->transactionReference);

        if (! $transaction || ! $transaction->invoice) {
            return;
        }

        $invoice = $transaction->invoice;

        $client = Client::query()
            ->where('pms_client_id', $invoice->pms_client_id)
            ->first();

        if (! $client?->call_api_to_pms) {
            return;
        }

        match (strtolower((string) $invoice->pms_source)) {
            'zoho'       => $this->syncToZoho($transaction, $invoice, $client),
            'zohocrm'    => $this->syncToZohoCrm($transaction, $invoice),
            'clio'       => $this->syncToClio($transaction, $invoice, $client),
            'quickbooks' => $this->syncToQuickBooks($transaction, $invoice, $client),
            'lawcus'     => $this->syncToLawcus($transaction, $invoice, $client),
            'jobtread'   => app(\Modules\Inbound\Services\JobTreadPaymentSyncService::class)->sync($transaction, $invoice),
            'wave'       => $this->syncToWave($transaction, $invoice, $client),
            'advancedmd' => $this->syncToAdvancedMd($transaction, $invoice, $client),
            default      => null,
        };

        $this->recordFeeSyncWithoutSplitSupport($transaction, $invoice);
    }

    private function syncToZoho(Transaction $transaction, mixed $invoice, mixed $client): void
    {
        try {
            $connection = PmsConnection::query()
                ->where('provider', 'zoho')
                ->where('pms_client_id', $invoice->pms_client_id)
                ->first();

            $connection = $this->zohoOAuth->ensureValidAccessToken($connection);
            $organizationId = $this->resolveOrganizationId($connection, (array) $invoice->raw_payload);

            $amount = self::invoicePortion($transaction, $invoice);

            $payload = [
                'customer_id' => (string) $invoice->external_client_id,
                'payment_mode' => $this->zohoPaymentMode((string) $transaction->gateway),
                'amount' => $amount,
                'date' => now()->toDateString(),
                'reference_number' => (string) $transaction->gateway_txn_id,
                'description' => 'Payment recorded from Payment Middleware checkout',
                'invoices' => [[
                    'invoice_id' => (string) $invoice->external_invoice_id,
                    'amount_applied' => $amount,
                ]],
            ];

            if (is_string($client->zoho_default_account_id) && trim($client->zoho_default_account_id) !== '') {
                $payload['account_id'] = $client->zoho_default_account_id;
            }

            $this->zohoApi->recordInvoicePayment($connection, $organizationId, $payload);

            $invoice->forceFill(['pms_sync_status' => 'SYNCED'])->save();

            AuditLogger::log('PMS_PAYMENT_RECORDED', 'invoice', $invoice->id, [
                'pms_source' => 'zoho',
                'transaction_id' => $transaction->id,
                'gateway' => $transaction->gateway,
                'gateway_txn_id' => $transaction->gateway_txn_id,
                'external_invoice_id' => $invoice->external_invoice_id,
                'organization_id' => $organizationId,
            ]);
        } catch (\Throwable $exception) {
            $invoice->forceFill(['pms_sync_status' => 'FAILED'])->save();

            AuditLogger::log('PMS_PAYMENT_RECORD_FAILED', 'invoice', $invoice->id, [
                'pms_source' => 'zoho',
                'transaction_id' => $transaction->id,
                'gateway' => $transaction->gateway,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * The Contact update and the Zoho Books sync are independent: a failure in one never
     * stops the other. Books runs queued (several API calls) and retries on its own.
     */
    private function syncToZohoCrm(Transaction $transaction, mixed $invoice): void
    {
        $this->zohoCrmPaymentSync->sync($transaction, $invoice);

        try {
            if ($this->zohoBooksSync->shouldSync($invoice)) {
                $this->zohoBooksSync->markQueued($invoice);
                SyncZohoBooksPaymentJob::dispatch($invoice->id, $transaction->id);
            }
        } catch (\Throwable $exception) {
            // With the sync queue driver the job runs inline; its failure is already
            // recorded on the invoice and must not break the payment flow.
            Log::warning('Zoho Books sync could not be queued or failed inline', [
                'invoice_id' => $invoice->id,
                'error'      => $exception->getMessage(),
            ]);
        }
    }

    private function syncToClio(Transaction $transaction, mixed $invoice, mixed $client): void
    {
        // Trust Requests are deposited into the firm's Clio trust account, never recorded as a
        // regular bill payment (which can't name the account).
        if ($invoice->fund_type === 'TRUST') {
            $this->clioTrustPaymentSync->sync($transaction, $invoice, self::invoicePortion($transaction, $invoice));

            return;
        }

        try {
            $connection = ClioConnection::query()
                ->where('provider', 'clio')
                ->where('pms_client_id', $invoice->pms_client_id)
                ->first();

            $connection = $this->clioOAuth->ensureValidAccessToken($connection);

            $amount        = self::invoicePortion($transaction, $invoice);
            $billId        = (string) $invoice->external_invoice_id;
            $date          = now()->toDateString();
            $paymentMethod = $this->clioPaymentType((string) $transaction->gateway);
            $note          = 'Externally processed via Third-Party Processor';

            $bill     = $this->clioApi->fetchBillForSync($connection, $billId);
            $billData = $bill['data'] ?? [];
            $state    = (string) ($billData['state'] ?? '');

            // Clio only allows setting state to awaiting_approval via API (approved requires UI workflow).
            if ($state === 'draft') {
                $this->clioApi->transitionBillState($connection, $billId, 'awaiting_approval');
                $state = 'awaiting_approval';
            }

            AuditLogger::log('CLIO_BILL_DEBUG', 'invoice', $invoice->id, [
                'bill_id'          => $billId,
                'bill_state_final' => $state,
                'bill_total'       => $billData['total'] ?? null,
                'bill_balance'     => $billData['balance'] ?? null,
            ]);

            $this->clioApi->recordPayment($connection, [
                'payment_method' => $paymentMethod,
                'date'           => $date,
                'received_at'    => now()->toIso8601String(),
                'description'    => $note,
                'bill_payments'  => [
                    [
                        'bill'   => ['id' => (int) $billId],
                        'amount' => $amount,
                    ],
                ],
            ]);

            $invoice->forceFill(['pms_sync_status' => 'SYNCED'])->save();

            AuditLogger::log('PMS_PAYMENT_RECORDED', 'invoice', $invoice->id, [
                'pms_source'          => 'clio',
                'transaction_id'      => $transaction->id,
                'gateway'             => $transaction->gateway,
                'gateway_txn_id'      => $transaction->gateway_txn_id,
                'external_invoice_id' => $invoice->external_invoice_id,
                'amount'              => $amount,
            ]);
        } catch (\Throwable $exception) {
            $invoice->forceFill(['pms_sync_status' => 'FAILED'])->save();

            AuditLogger::log('PMS_PAYMENT_RECORD_FAILED', 'invoice', $invoice->id, [
                'pms_source'     => 'clio',
                'transaction_id' => $transaction->id,
                'gateway'        => $transaction->gateway,
                'error'          => $exception->getMessage(),
            ]);
        }
    }

    private function syncToQuickBooks(Transaction $transaction, mixed $invoice, mixed $client): void
    {
        try {
            $connection = QuickBooksConnection::query()
                ->where('provider', 'quickbooks')
                ->where('pms_client_id', $invoice->pms_client_id)
                ->first();

            $connection = $this->qbOAuth->ensureValidAccessToken($connection);

            $feeCents = self::feeCents($transaction, $invoice);

            $hasSurchargeAccount = (bool) ($client->qb_surcharge_enabled ?? false)
                && is_string($client->qb_surcharge_account_id ?? null)
                && trim((string) $client->qb_surcharge_account_id) !== '';
            $hasDepositAccount   = is_string($client->qb_default_account_id ?? null)
                && trim((string) $client->qb_default_account_id) !== '';

            // ── Split mode: surcharge toggle ON + account configured + fee was charged ──
            // 1. QB Payment for invoice amount only → closes invoice via LinkedTxn
            // 2. QB Journal Entry: Debit bank / Credit Surcharge Income (no AR involvement)
            if ($feeCents > 0 && $hasSurchargeAccount) {
                $invoiceAmount = self::invoicePortion($transaction, $invoice);
                $feeAmount     = round($feeCents / 100, 2);
                $desc          = "Surcharge for invoice #{$invoice->external_invoice_id}";

                $paymentPayload = [
                    'TotalAmt'      => $invoiceAmount,
                    'CustomerRef'   => ['value' => (string) $invoice->external_client_id],
                    'TxnDate'       => now()->toDateString(),
                    'PaymentRefNum' => (string) $transaction->gateway_txn_id,
                    'Line'          => [[
                        'Amount'    => $invoiceAmount,
                        'LinkedTxn' => [[
                            'TxnId'   => (string) $invoice->external_invoice_id,
                            'TxnType' => 'Invoice',
                        ]],
                    ]],
                ];

                if ($hasDepositAccount) {
                    $paymentPayload['DepositToAccountRef'] = ['value' => $client->qb_default_account_id];
                }

                $paymentResponse = $this->qbApi->recordPayment($connection, $paymentPayload);
                $qbPaymentId     = (string) data_get($paymentResponse, 'Payment.Id', '');
                $qbJournalEntryId = null;

                if ($hasDepositAccount) {
                    $journalResponse = $this->qbApi->recordJournalEntry($connection, [
                        'TxnDate'     => now()->toDateString(),
                        'DocNumber'   => substr('SRCHG-'.(string) $transaction->gateway_txn_id, 0, 21),
                        'PrivateNote' => $desc,
                        'Line'        => [
                            [
                                'DetailType'            => 'JournalEntryLineDetail',
                                'Amount'                => $feeAmount,
                                'Description'           => $desc,
                                'JournalEntryLineDetail' => [
                                    'PostingType' => 'Debit',
                                    'AccountRef'  => ['value' => (string) $client->qb_default_account_id],
                                ],
                            ],
                            [
                                'DetailType'            => 'JournalEntryLineDetail',
                                'Amount'                => $feeAmount,
                                'Description'           => $desc,
                                'JournalEntryLineDetail' => [
                                    'PostingType' => 'Credit',
                                    'AccountRef'  => ['value' => (string) $client->qb_surcharge_account_id],
                                ],
                            ],
                        ],
                    ]);
                    $qbJournalEntryId = (string) data_get($journalResponse, 'JournalEntry.Id', '');
                }

                $invoice->forceFill(['pms_sync_status' => 'SYNCED'])->save();

                $transaction->forceFill([
                    'qb_payment_id'      => $qbPaymentId !== '' ? $qbPaymentId : null,
                    'qb_journalentry_id' => $qbJournalEntryId !== null && $qbJournalEntryId !== '' ? $qbJournalEntryId : null,
                ])->save();

                $hasDepositAccount
                    ? $this->recordFeeSync($transaction, $invoice, $feeCents, 'quickbooks', Transaction::FEE_SPLIT)
                    : $this->recordFeeSync($transaction, $invoice, $feeCents, 'quickbooks', Transaction::FEE_NOT_RECORDED, 'no deposit account: fee not recorded');

                AuditLogger::log('PMS_PAYMENT_RECORDED', 'invoice', $invoice->id, [
                    'pms_source'           => 'quickbooks',
                    'transaction_id'       => $transaction->id,
                    'gateway'              => $transaction->gateway,
                    'gateway_txn_id'       => $transaction->gateway_txn_id,
                    'external_invoice_id'  => $invoice->external_invoice_id,
                    'invoice_amount'       => $invoiceAmount,
                    'surcharge_amount'     => $feeAmount,
                    'deposit_account_id'   => $client->qb_default_account_id ?? null,
                    'surcharge_account_id' => $client->qb_surcharge_account_id,
                    'qb_payment_id'        => $qbPaymentId,
                    'qb_journalentry_id'   => $qbJournalEntryId,
                ]);

                return;
            }

            // ── Fee sync off: the invoice amount only; the fee isn't recorded ──
            $amount = self::invoicePortion($transaction, $invoice);

            $payload = [
                'TotalAmt'      => $amount,
                'CustomerRef'   => ['value' => (string) $invoice->external_client_id],
                'TxnDate'       => now()->toDateString(),
                'PaymentRefNum' => (string) $transaction->gateway_txn_id,
                'Line'          => [[
                    'Amount'    => $amount,
                    'LinkedTxn' => [[
                        'TxnId'   => (string) $invoice->external_invoice_id,
                        'TxnType' => 'Invoice',
                    ]],
                ]],
            ];

            if ($hasDepositAccount) {
                $payload['DepositToAccountRef'] = ['value' => $client->qb_default_account_id];
            }

            $paymentResponse = $this->qbApi->recordPayment($connection, $payload);
            $qbPaymentId     = (string) data_get($paymentResponse, 'Payment.Id', '');

            $invoice->forceFill(['pms_sync_status' => 'SYNCED'])->save();

            $transaction->forceFill([
                'qb_payment_id' => $qbPaymentId !== '' ? $qbPaymentId : null,
            ])->save();

            $client->qb_surcharge_enabled
                ? $this->recordFeeSync($transaction, $invoice, $feeCents, 'quickbooks', Transaction::FEE_NOT_RECORDED, 'surcharge sync on but no income account chosen: fee not recorded')
                : $this->recordFeeSync($transaction, $invoice, $feeCents, 'quickbooks', Transaction::FEE_OFF, 'surcharge sync off: fee not recorded');

            AuditLogger::log('PMS_PAYMENT_RECORDED', 'invoice', $invoice->id, [
                'pms_source'          => 'quickbooks',
                'transaction_id'      => $transaction->id,
                'gateway'             => $transaction->gateway,
                'gateway_txn_id'      => $transaction->gateway_txn_id,
                'external_invoice_id' => $invoice->external_invoice_id,
                'invoice_amount'      => $amount,
                'deposit_account_id'  => $client->qb_default_account_id ?? null,
                'qb_payment_id'       => $qbPaymentId,
            ]);
        } catch (\Throwable $exception) {
            $invoice->forceFill(['pms_sync_status' => 'FAILED'])->save();

            AuditLogger::log('PMS_PAYMENT_RECORD_FAILED', 'invoice', $invoice->id, [
                'pms_source'     => 'quickbooks',
                'transaction_id' => $transaction->id,
                'gateway'        => $transaction->gateway,
                'error'          => $exception->getMessage(),
            ]);
        }
    }

    private function syncToLawcus(Transaction $transaction, mixed $invoice, mixed $client): void
    {
        $this->lawcusPaymentSync->sync($transaction, $invoice);
    }

    private function syncToWave(Transaction $transaction, mixed $invoice, mixed $client): void
    {
        try {
            $connection = WaveConnection::query()
                ->where('provider', 'wave')
                ->where('pms_client_id', $invoice->pms_client_id)
                ->latest('created_at')
                ->first();

            if (! $connection) {
                throw new \RuntimeException('No Wave connection found for pms_client_id: ' . $invoice->pms_client_id);
            }

            $connection = $this->waveOAuth->ensureValidAccessToken($connection);

            // The invoices listing query stores the Relay global ID in raw_payload.invoice.id
            $invoiceRelayId = (string) Arr::get((array) $invoice->raw_payload, 'invoice.id', '');

            if ($invoiceRelayId === '') {
                $invoiceRelayId = base64_encode('Invoice:' . $invoice->external_invoice_id);
            }

            $clientAccountId = is_string($client->wave_default_account_id) && trim($client->wave_default_account_id) !== ''
                ? $client->wave_default_account_id
                : null;

            $feeCents = self::feeCents($transaction, $invoice);

            $hasSurchargeAccount = (bool) ($client->wave_surcharge_enabled ?? false)
                && is_string($client->wave_surcharge_account_id ?? null)
                && trim((string) $client->wave_surcharge_account_id) !== '';

            // ── Split mode: surcharge toggle ON + account configured + fee was charged ──
            // 1. Wave Payment for invoice amount only → closes invoice via invoicePaymentCreateManual
            // 2. Wave Money Transaction: deposit fee to bank account, categorize to Surcharge Income (no AR involvement)
            if ($feeCents > 0 && $hasSurchargeAccount) {
                $invoiceAmount = self::invoicePortion($transaction, $invoice);
                $feeAmount     = round($feeCents / 100, 2);
                $desc          = "Surcharge for invoice #{$invoice->invoice_number}";

                $this->waveApi->recordInvoicePayment(
                    $connection,
                    $invoiceRelayId,
                    $invoiceAmount,
                    (string) $transaction->gateway_txn_id,
                    now()->toDateString(),
                    clientAccountId: $clientAccountId,
                    paymentMethod: $this->wavePaymentMethod((string) $transaction->gateway),
                );

                $wtxnId = null;
                if ($clientAccountId !== null) {
                    $wtxnId = $this->waveApi->recordSurchargeIncome(
                        $connection,
                        depositAccountId: $clientAccountId,
                        incomeAccountId: (string) $client->wave_surcharge_account_id,
                        amount: $feeAmount,
                        date: now()->toDateString(),
                        description: $desc,
                        externalId: 'SRCHG-' . (string) $transaction->gateway_txn_id,
                    );
                }

                $invoice->forceFill(['pms_sync_status' => 'SYNCED'])->save();

                $clientAccountId !== null
                    ? $this->recordFeeSync($transaction, $invoice, $feeCents, 'wave', Transaction::FEE_SPLIT)
                    : $this->recordFeeSync($transaction, $invoice, $feeCents, 'wave', Transaction::FEE_NOT_RECORDED, 'no deposit account: fee not recorded');

                AuditLogger::log('PMS_PAYMENT_RECORDED', 'invoice', $invoice->id, [
                    'pms_source'           => 'wave',
                    'transaction_id'       => $transaction->id,
                    'gateway'              => $transaction->gateway,
                    'gateway_txn_id'       => $transaction->gateway_txn_id,
                    'external_invoice_id'  => $invoice->external_invoice_id,
                    'invoice_relay_id'     => $invoiceRelayId,
                    'invoice_amount'       => $invoiceAmount,
                    'surcharge_amount'     => $feeAmount,
                    'deposit_account_id'   => $clientAccountId,
                    'surcharge_account_id' => $client->wave_surcharge_account_id,
                    'wave_money_txn_id'    => $wtxnId,
                ]);

                return;
            }

            // ── Fee sync off: the invoice amount only; the fee isn't recorded ──
            $amount = self::invoicePortion($transaction, $invoice);

            $this->waveApi->recordInvoicePayment(
                $connection,
                $invoiceRelayId,
                $amount,
                (string) $transaction->gateway_txn_id,
                now()->toDateString(),
                clientAccountId: $clientAccountId,
                paymentMethod: $this->wavePaymentMethod((string) $transaction->gateway),
            );

            $invoice->forceFill(['pms_sync_status' => 'SYNCED'])->save();

            $client->wave_surcharge_enabled
                ? $this->recordFeeSync($transaction, $invoice, $feeCents, 'wave', Transaction::FEE_NOT_RECORDED, 'surcharge sync on but no income account chosen: fee not recorded')
                : $this->recordFeeSync($transaction, $invoice, $feeCents, 'wave', Transaction::FEE_OFF, 'surcharge sync off: fee not recorded');

            AuditLogger::log('PMS_PAYMENT_RECORDED', 'invoice', $invoice->id, [
                'pms_source'          => 'wave',
                'transaction_id'      => $transaction->id,
                'gateway'             => $transaction->gateway,
                'gateway_txn_id'      => $transaction->gateway_txn_id,
                'external_invoice_id' => $invoice->external_invoice_id,
                'invoice_relay_id'    => $invoiceRelayId,
                'invoice_amount'      => $amount,
            ]);
        } catch (\Throwable $exception) {
            $invoice->forceFill(['pms_sync_status' => 'FAILED'])->save();

            AuditLogger::log('PMS_PAYMENT_RECORD_FAILED', 'invoice', $invoice->id, [
                'pms_source'     => 'wave',
                'transaction_id' => $transaction->id,
                'gateway'        => $transaction->gateway,
                'error'          => $exception->getMessage(),
            ]);
        }
    }

    private function zohoPaymentMode(string $gateway): string
    {
        return match (strtolower($gateway)) {
            'paya' => 'Paya',
            'fluidpay' => 'Credit Card',
            default => 'Credit Card',
        };
    }

    private function clioPaymentType(string $gateway): string
    {
        return match (strtolower($gateway)) {
            'paya'     => 'Check',
            'fluidpay' => 'Credit Card',
            default    => 'Credit Card',
        };
    }

    /**
     * Records where the fee ended up in the PMS once the payment is recorded there, so
     * fees that weren't split out to a surcharge income account can be found and fixed
     * later (`php artisan fees:unsynced`). No-op when no fee was charged.
     */
    private function recordFeeSync(Transaction $transaction, mixed $invoice, int $feeCents, string $pmsSource, string $status, ?string $reason = null): void
    {
        if ($feeCents <= 0) {
            return;
        }

        $transaction->forceFill(['fee_sync_status' => $status])->save();

        if ($status === Transaction::FEE_SPLIT) {
            return;
        }

        AuditLogger::log('PMS_FEE_NOT_SPLIT', 'invoice', $invoice->id, [
            'pms_source'      => $pmsSource,
            'transaction_id'  => $transaction->id,
            'gateway_txn_id'  => $transaction->gateway_txn_id,
            'fee_amount'      => round($feeCents / 100, 2),
            'fee_sync_status' => $status,
            'reason'          => $reason,
        ]);
    }

    /**
     * PMSs with no fee sync setting (Zoho, Clio, AdvancedMD, Lawcus) record only the invoice
     * portion, so the fee is left out on purpose — tracked once the payment is in.
     */
    private function recordFeeSyncWithoutSplitSupport(Transaction $transaction, mixed $invoice): void
    {
        $invoice = $invoice->fresh();
        $pms     = strtolower((string) $invoice->pms_source);

        if (in_array($pms, ['quickbooks', 'wave'], true)
            || $invoice->pms_sync_status !== 'SYNCED'
            || $transaction->fresh()->fee_sync_status !== null) {
            return;
        }

        $this->recordFeeSync($transaction, $invoice, self::feeCents($transaction, $invoice), $pms, Transaction::FEE_OFF, 'no fee sync for this PMS: fee not recorded');
    }

    /**
     * The fee charged on top of the invoice. If fee_cents wasn't stored, it's derived from
     * the difference between what was actually charged and the invoice face value.
     */
    public static function feeCents(Transaction $transaction, mixed $invoice): int
    {
        $feeCents = (int) ($transaction->fee_cents ?? 0);
        // A Lawcus "all outstanding" charge also paid other invoices; that's not a fee.
        $charged  = (int) $transaction->amount_cents - $transaction->coveredInvoicesCents();

        if ($feeCents === 0 && $charged > (int) $invoice->amount_cents) {
            $feeCents = $charged - (int) $invoice->amount_cents;
        }

        return $feeCents;
    }

    /**
     * What's applied to the invoice in the PMS: the charge minus the fee, never more than
     * the invoice amount. The fee is never part of the invoice payment — on dual pricing the
     * processor keeps it, and booking it there leaves an overpayment / customer credit. It's
     * synced separately only when the client's surcharge (fee sync) setting is on.
     */
    public static function invoicePortion(Transaction $transaction, mixed $invoice): float
    {
        $cents        = (int) $transaction->amount_cents - self::feeCents($transaction, $invoice);
        $invoiceCents = (int) $invoice->amount_cents;

        if ($invoiceCents > 0) {
            $cents = min($cents, $invoiceCents);
        }

        return round(max($cents, 0) / 100, 2);
    }

    private function wavePaymentMethod(string $gateway): string
    {
        return match (strtolower($gateway)) {
            'fluidpay'    => 'CREDIT_CARD',
            'terminalhub' => 'CREDIT_CARD', // card tapped on a TerminalHub terminal
            'paya'        => 'BANK_TRANSFER',
            default    => 'OTHER',
        };
    }

    private function resolveOrganizationId(PmsConnection $connection, array $rawPayload): string
    {
        $organizationId = (string) (
            Arr::get($rawPayload, 'trigger.organization_id')
            ?? Arr::get($rawPayload, 'invoice.organization_id')
            ?? Arr::get($connection->meta, 'default_organization_id')
            ?? ''
        );

        if ($organizationId === '') {
            throw new \RuntimeException('Zoho organization id is required to record invoice payment.');
        }

        return $organizationId;
    }

    private function syncToAdvancedMd(Transaction $transaction, mixed $invoice, mixed $client): void
    {
        try {
            $connection = AdvancedMdPractice::query()
                ->where('pms_client_id', $invoice->pms_client_id)
                ->first();

            $connection = $this->advancedMdSession->ensureValidSession($connection);

            $totalCents = (int) round(self::invoicePortion($transaction, $invoice) * 100);
            if ($totalCents <= 0) {

                AuditLogger::log('AdvancedMD_DEBUG', 'invoice', $invoice->id, [
                    'connection_id' => $connection->id,
                    'charge_id'     => $transaction->id,
                ]);
                throw new \RuntimeException('Zero patient balance.');
            }

            // Look up the real per-patient/per-visit/per-charge billing IDs and the charge's
            // live balance snapshot from AMD instead of hardcoded test constants.
            $billing = $this->advancedMdApi->getChargeBillingContext(
                $connection,
                (string) $invoice->external_invoice_id,
            );

            // AMD's financial fields expect plain decimal dollars, not cents — sending 7500
            // instead of 75.00 tells AMD the patient paid $7,500.00, which is a very plausible
            // cause of a swallowed database-level 500.
            $totalDollars = round($totalCents / 100, 2);
            $amountString = number_format($totalDollars, 2, '.', '');

            // Posting via XML-RPC addpayments, not the REST /transaction/payments endpoint —
            // the REST endpoint consistently rejected valid, unpaid charges with "exceeds the
            // payee's balance" regardless of payload shape. This shape is confirmed working
            // against a real sandbox charge; every field below is required — omitting the
            // unappliedpaymentlist/unappliedwriteofflist/writeofflist sibling nodes (even blank)
            // or the nested paymentlist.payment block throws a null-argument error deep in
            // AMD's own PaymentEntryShared.CreateAddPaymentsCommands.
            $patientPayload = [
                'unappliedpaymentlist'  => '',
                'unappliedwriteofflist' => '',
                'chargelist' => [
                    'charge' => [
                        '@id'         => (string) $billing['charge_id'],
                        '@allowed'    => number_format($billing['allowed'], 2, '.', ''),
                        '@insportion' => number_format($billing['insurance_portion'], 2, '.', ''),
                        '@patportion' => number_format($billing['patient_portion'], 2, '.', ''),
                        '@insbalance' => number_format($billing['insurance_balance'], 2, '.', ''),
                        '@patbalance' => number_format($billing['patient_balance'], 2, '.', ''),
                        '@profile'    => (string) $billing['profile_id'],
                        'writeofflist' => '',
                        // The per-charge allocation — must sum to the patient-level @amount
                        // below. @id/@status are assigned by AMD; @status "A" is required as
                        // input regardless (confirmed empirically, meaning unconfirmed).
                        'paymentlist' => [
                            'payment' => [
                                '@amount' => $amountString,
                                '@id'     => '0',
                                '@status' => 'A',
                            ],
                        ],
                    ],
                ],
                '@patientid'     => (string) ($billing['patient_id'] ?: $invoice->external_client_id),
                // 1 = Patient. These are self-pay card/ACH collections, not insurance
                // remittances — posting as paysource=2 (Insurance) makes AMD validate the
                // amount against the charge's Insurance Balance instead of Patient Balance,
                // which fails with "attempting to over-apply" for any self-pay-only charge.
                '@paysource'     => '1',
                '@postingmethod' => 'payentry',
                '@amount'        => $amountString,
                '@paycode'       => 'PP',
                '@woamount'      => '0',
                // 2 = confirmed working for a card-collected self-pay payment in sandbox
                // testing. AMD's paymethod enum for this XML-RPC action isn't documented
                // anywhere we have access to, so this is applied uniformly for now rather
                // than guessing at codes for other gateways (e.g. Paya/ACH) we haven't
                // confirmed — revisit once AMD support can confirm the actual enum.
                '@paymethod'     => '2',
                '@carrierid'     => '',
                '@depositdate'   => now()->format('m/d/Y'),
                '@checknumber'   => '12345',
                '@postedby'      => 'API_USER',
                '@batch'         => 'AUTO',
            ];

            Log::info('AdvancedMD outgoing payment payload', ['payload' => $patientPayload]);

            $result = $this->advancedMdApi->postPayment($connection, $patientPayload);
            $amdPaymentId = $result['Results']['@paymentid'] ?? null;

            $invoice->forceFill(['pms_sync_status' => 'SYNCED'])->save();

            AuditLogger::log('PMS_PAYMENT_RECORDED', 'invoice', $invoice->id, [
                'pms_source'          => 'advancedmd',
                'transaction_id'      => $transaction->id,
                'gateway'             => $transaction->gateway,
                'gateway_txn_id'      => $transaction->gateway_txn_id,
                'external_invoice_id' => $invoice->external_invoice_id,
                'amd_payment_id'      => $amdPaymentId,
            ]);
        } catch (\Throwable $exception) {
            $invoice->forceFill(['pms_sync_status' => 'FAILED'])->save();

            AuditLogger::log('PMS_PAYMENT_RECORD_FAILED', 'invoice', $invoice->id, [
                'pms_source'     => 'advancedmd',
                'transaction_id' => $transaction->id,
                'gateway'        => $transaction->gateway,
                'error'          => $exception->getMessage(),
            ]);
        }
    }
}
