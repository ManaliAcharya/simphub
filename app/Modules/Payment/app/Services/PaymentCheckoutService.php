<?php

namespace Modules\Payment\Services;

use Illuminate\Support\Facades\DB;
use Modules\Audit\Services\AuditLogger;
use Modules\Billing\Models\Invoice;
use Modules\Billing\Models\PaymentSession;
use Modules\Billing\Models\Transaction;
use Modules\Billing\States\SessionStateMachine;
use Modules\Inbound\Models\Client;
use Modules\Inbound\Models\ClientMidRoute;
use Modules\Outbound\DTOs\ChargeRequest;
use Modules\Outbound\Factory\GatewayAdapterFactory;
use Modules\Payment\Events\PaymentApproved;
use Modules\Inbound\Services\ClioCustomerRefreshService;
use Modules\Inbound\Services\LawcusCustomerRefreshService;
use Modules\Inbound\Services\LawcusOutstandingInvoices;
use Modules\Inbound\Services\QuickBooksCustomerRefreshService;
use Modules\Inbound\Services\ZohoCustomerRefreshService;
use Modules\Inbound\Jobs\DispatchCustomWebhookJob;
use Modules\Outbound\Services\PayaTokenizerService;
use Modules\Routing\DTOs\RoutingContext;
use Modules\Routing\Services\RoutingEngine;
use RuntimeException;

class PaymentCheckoutService
{
    /**
     * What the payer sees when our gateway set-up is at fault. The real reason is
     * recorded as GATEWAY_MISCONFIGURED / GATEWAY_CALL_ERROR in the audit log.
     */
    public const UNAVAILABLE_MESSAGE = 'Online payment is not available for this invoice right now. Please contact the firm.';

    /** The payer chose to pay this invoice plus the client's other outstanding invoices. */
    public const SCOPE_OUTSTANDING = 'outstanding';

    public function __construct(
        private readonly IdempotencyService $idempotency,
        private readonly GatewayAdapterFactory $gateways,
        private readonly RoutingEngine $routing,
        private readonly SessionStateMachine $stateMachine,
        private readonly ZohoCustomerRefreshService $zohoCustomerRefresh,
        private readonly ClioCustomerRefreshService $clioCustomerRefresh,
        private readonly QuickBooksCustomerRefreshService $quickBooksCustomerRefresh,
        private readonly LawcusCustomerRefreshService $lawcusCustomerRefresh,
        private readonly PayaTokenizerService $payaTokenizer,
        private readonly LawcusOutstandingInvoices $lawcusOutstanding,
        private readonly \Modules\Inbound\Services\ClioLiveBalanceService $clioLiveBalance,
    ) {}

    public const BALANCE_CHANGED_MESSAGE = 'The balance on this invoice has changed. Please reload the page to see the current amount.';

    /**
     * Clio bills are read live on every page load and at submit: the amount follows Clio's
     * balance (trust funds applied, other payments) and a paid, covered, voided or deleted
     * bill closes its link. On page load an unreachable Clio falls back to the stored amount
     * (kept current by Clio's webhooks); at submit it refuses rather than guess.
     */
    private function syncLiveBalance(PaymentSession $session, bool $atSubmit): void
    {
        $invoice = $session->invoice()->first();

        if ($invoice && (string) $invoice->pms_source === 'jobtread') {
            $this->syncJobTreadBalance($invoice, $session, $atSubmit);

            return;
        }

        // QuickBooks: only at submit, so the page never waits on QuickBooks.
        if ($invoice && (string) $invoice->pms_source === 'quickbooks') {
            if ($atSubmit) {
                $this->syncQuickBooksBalance($invoice, $session);
            }

            return;
        }

        if (! $invoice || (string) $invoice->pms_source !== 'clio') {
            return;
        }

        $result = $this->clioLiveBalance->sync($invoice, $session);

        if ($result === \Modules\Inbound\Services\ClioLiveBalanceService::CLOSED) {
            $session->refresh();
        }

        if ($atSubmit && $result === \Modules\Inbound\Services\ClioLiveBalanceService::UNKNOWN) {
            throw new RuntimeException('We could not confirm the current balance on this invoice. Please try again in a moment.');
        }
    }

    /**
     * JobTread invoices follow the same rules as Clio bills (live amount, closed when paid or
     * denied), and a Draft one, being edited with Make Changes, can't be paid until it's
     * pushed to pending again.
     */
    private function syncJobTreadBalance(\Modules\Billing\Models\Invoice $invoice, PaymentSession $session, bool $atSubmit): void
    {
        $result = app(\Modules\Inbound\Services\JobTreadLiveBalanceService::class)->sync($invoice, $session);

        if ($result === \Modules\Inbound\Services\JobTreadLiveBalanceService::CLOSED) {
            $session->refresh();
        }

        if ($result === \Modules\Inbound\Services\JobTreadLiveBalanceService::EDITING) {
            throw new RuntimeException(\Modules\Inbound\Services\JobTreadLiveBalanceService::EDITING_MESSAGE);
        }

        if ($atSubmit && $result === \Modules\Inbound\Services\JobTreadLiveBalanceService::UNKNOWN) {
            throw new RuntimeException('We could not confirm the current balance on this invoice. Please try again in a moment.');
        }
    }

    /**
     * QuickBooks invoices are read live when the customer pays: the amount follows QuickBooks'
     * balance, a $0 balance closes the link, and a QuickBooks that can't confirm the balance
     * refuses the payment (agreed with the merchant, 2026-11-30).
     */
    private function syncQuickBooksBalance(\Modules\Billing\Models\Invoice $invoice, PaymentSession $session): void
    {
        $result = app(\Modules\Inbound\Services\QuickBooksLiveBalanceService::class)->sync($invoice, $session);

        if ($result === \Modules\Inbound\Services\QuickBooksLiveBalanceService::CLOSED) {
            $session->refresh();
        }

        if ($result === \Modules\Inbound\Services\QuickBooksLiveBalanceService::UNKNOWN) {
            throw new RuntimeException('We could not confirm the current balance on this invoice. Please try again in a moment.');
        }
    }

    public function details(PaymentSession $session): array
    {
        $this->syncLiveBalance($session, false);
        $this->assertLinkActive($session);

        $invoice = $session->invoice()->firstOrFail();

        // Load client credentials once — needed to enrich hostedFieldsConfig
        // (e.g. FluidPay public_key for tokenizer iframe)
        $feeClient = $invoice->pms_client_id
            ? Client::query()->where('pms_client_id', $invoice->pms_client_id)->first()
            : null;

        $candidates = $this->routingCandidates($session);
        $allowed    = $this->filterAllowedGateways($candidates, $invoice->pms_client_id);
        $options    = $allowed
            ->filter(fn ($decision) => $this->hasIoltaMidFor($invoice, $feeClient, $decision->gateway))
            ->values();

        if ($options->isEmpty()) {
            // Record which filter emptied the list, so support can tell a missing routing
            // rule from a paused gateway or a missing IOLTA MID without reproducing it.
            AuditLogger::log('GATEWAY_MISCONFIGURED', 'payment_session', $session->id, [
                'reason'             => 'no_payment_options',
                'invoice_id'         => $invoice->id,
                'pms_client_id'      => $invoice->pms_client_id,
                'fund_type'          => $invoice->fund_type,
                'amount_cents'       => $invoice->amount_cents,
                'routing_candidates' => $candidates->pluck('gateway')->all(),
                'allowed_gateways'   => $allowed->pluck('gateway')->all(),
                'client_allowed'     => $feeClient?->allowed_payment_gateways,
                'client_paused'      => $feeClient?->paused_payment_gateways,
            ]);

            // Trust payments need a TRUST (IOLTA) routing rule, and the client's own IOLTA MID
            // where they configure one; tell the payer plainly instead of exposing routing internals.
            throw new RuntimeException($invoice->fund_type === 'TRUST'
                ? 'This trust payment cannot be taken online yet. Please contact the firm.'
                : self::UNAVAILABLE_MESSAGE);
        }

        // Lawcus "show outstanding invoices": the payer may also pay the client's other
        // unpaid invoices. Each payment option then carries its fee for that total too.
        $outstanding = $this->lawcusOutstanding->for($invoice);

        return [
            'outstanding' => $outstanding,
            'session' => [
                'id' => $session->id,
                'token' => $session->hosted_url_token,
                'status' => $session->status,
                'expires_at' => optional($session->expires_at)->toIso8601String(),
            ],
            'invoice' => [
                'id'                   => $invoice->id,
                'external_invoice_id'  => $invoice->external_invoice_id,
                'invoice_number'       => $invoice->invoice_number ?: null,
                'amount_cents'         => $invoice->amount_cents,
                'currency'             => $invoice->currency,
                'fund_type'            => $invoice->fund_type,
                'status'               => $invoice->status,
                'client_emails'        => array_values(array_filter((array) $invoice->recipient_emails)),
                'success_redirect_url' => $invoice->success_redirect_url ?: null,
                'cancel_redirect_url'  => $invoice->cancel_redirect_url ?: null,
                'billing_address'      => $this->resolveBillingAddressPrefill($invoice),
            ],
            'payment_options' => $options->map(function ($decision) use ($invoice, $feeClient, $outstanding) {
                $availability = strtolower((string) $decision->gateway) === 'paya'
                    ? $this->payaAvailability($invoice)
                    : ['available' => true, 'reason' => null];

                // If a QB Multi-MID route matches this gateway, its own credentials/MID entirely
                // replace the routing-rule + client-shared defaults — mirrors submit()'s override
                // exactly, so the tokenizer widget shown here uses the same public_key/environment
                // that will actually be used to charge, instead of the wrong (client-default) one.
                $qbMidRoute = null;
                if ($invoice->pms_client_id && QbFeeOverride::supports($invoice)) {
                    $qbMidRoute = $this->resolveQbMidRoute($invoice, $feeClient, $decision->gateway);
                }

                if ($qbMidRoute) {
                    $mid = $qbMidRoute->mid_identifier;
                    $resolvedCreds = array_merge(
                        $decision->midCredentials,
                        array_filter((array) ($qbMidRoute->credentials ?? []), fn ($v) => $v !== null && $v !== ''),
                        ['environment' => $qbMidRoute->environment ?? 'sandbox'],
                        $qbMidRoute->processor_id ? ['processor_id' => $qbMidRoute->processor_id] : [],
                    );
                } else {
                    // Merge client-specific credentials (the IOLTA set for trust money) so
                    // hostedFieldsConfig gets the correct public_key / environment for the tokenizer
                    $gwCreds = $this->clientGatewayCredentials($feeClient, $invoice, $decision->gateway);
                    $mid     = ($gwCreds['mid_identifier'] ?? '') ?: $decision->mid;
                    $resolvedCreds = ! empty($gwCreds)
                        ? array_merge($decision->midCredentials, $gwCreds)
                        : $decision->midCredentials;
                }

                $hostedFields = $this->gateways->make($decision->gateway)->hostedFieldsConfig(
                    $mid,
                    $resolvedCreds,
                );

                $paymentMethod = $decision->ruleMatches['payment_method'] ?? 'CARD';
                $feeCents      = $this->previewFeeCents($invoice, $feeClient, $qbMidRoute, $paymentMethod, (int) $invoice->amount_cents);
                $outstandingFeeCents = $outstanding
                    ? $this->previewFeeCents($invoice, $feeClient, $qbMidRoute, $paymentMethod, $outstanding['total_cents'])
                    : null;

                return [
                    'routing_rule_id' => $decision->routingRuleId,
                    'gateway' => $decision->gateway,
                    'display_name' => $feeClient
                        ? $feeClient->gatewayDisplayName($decision->gateway)
                        : strtoupper($decision->gateway),
                    'mid' => $mid,
                    'payment_method' => $paymentMethod,
                    'rule_matches' => $decision->ruleMatches,
                    'hosted_fields' => [
                        'gateway' => $hostedFields->gateway,
                        'fields' => $hostedFields->fields,
                        'metadata' => $hostedFields->metadata,
                    ],
                    'is_available' => $availability['available'],
                    'unavailable_reason' => $availability['reason'],
                    // The amount that will actually be charged if this option is selected —
                    // the page must display this, not recompute its own estimate from a flat
                    // percentage (that recompute is what caused the display mismatch bug).
                    'fee_cents'   => $feeCents,
                    'total_cents' => (int) $invoice->amount_cents + $feeCents,
                    // The same, when paying all outstanding invoices.
                    'outstanding_fee_cents'   => $outstandingFeeCents,
                    'outstanding_total_cents' => $outstanding ? $outstanding['total_cents'] + $outstandingFeeCents : null,
                ];
            })->values()->all(),
        ];
    }

    /**
     * Prefill for the checkout page's (editable) billing address fields — reuses
     * the same Invoice.BillAddr already stored in raw_payload for the PDF
     * (InvoicePdfService::resolveBillingAddress). Only QuickBooks invoices have
     * this shape in raw_payload; every other PMS falls through to blanks, same
     * as the PDF does. Falls back field-by-field to ShipAddr for whichever of
     * address1/city/state/zip BillAddr doesn't have — better a mostly-filled
     * prefill than an empty one, since the customer can still edit any of it.
     */
    /**
     * Exact-decimal surcharge/cash-discount fee calculation for IOLTA-compliant clients: the
     * invoice amount must deposit to the exact cent, so this cannot use float math (binary
     * floating point can't represent most decimal fractions exactly) or round the fee itself
     * (the client's rate is deliberately a few thousandths off the processor's flat rate so
     * that, after rounding the TOTAL up to the next cent, the processor's cut lands the
     * remainder back to precisely the invoice amount). Deliberately plain PHP integer math, not
     * bcmath — bcmath is an optional extension and isn't guaranteed to be installed on every
     * server, and scaled-integer arithmetic is exact for a fixed, known decimal precision (up to
     * 5 places, matching the DB column) without needing an external extension at all.
     *
     *   rate_fraction   = feePercent / 100
     *   fee_cents_exact = invoiceCents * rate_fraction
     *   total_exact     = invoiceCents + fee_cents_exact
     *   total_cents     = ceil(total_exact)        // always rounds up, never nearest/down
     */
    private function calculateExactFeeCents(int $invoiceCents, string $feePercent): int
    {
        $scale            = 5; // feePercent carries up to 5 decimal places (decimal(8,5) column)
        $percentScale     = 10 ** $scale;             // 100000
        $percentScaledInt = $this->decimalStringToScaledInt($feePercent, $scale);

        // total_exact = invoiceCents * (1 + feePercent/100), scaled up by (percentScale * 100)
        // so everything stays an exact integer until the final ceiling division.
        $divisor     = $percentScale * 100; // 10,000,000
        $totalScaled = $invoiceCents * ($divisor + $percentScaledInt);
        $totalCents  = $this->ceilIntDivision($totalScaled, $divisor);

        return $totalCents - $invoiceCents;
    }

    /**
     * Converts a decimal string (e.g. "3.48753") into an integer scaled by 10^$scale (e.g.
     * 348753 for scale 5), truncating/padding the fractional part to exactly $scale digits.
     * Pure string/integer parsing — no float conversion, so no precision loss.
     */
    private function decimalStringToScaledInt(string $decimal, int $scale): int
    {
        $decimal  = trim($decimal);
        $negative = str_starts_with($decimal, '-');
        if ($negative) {
            $decimal = substr($decimal, 1);
        }

        [$whole, $frac] = array_pad(explode('.', $decimal, 2), 2, '');
        $whole = $whole === '' ? '0' : (ltrim($whole, '0') ?: '0');
        $frac  = str_pad(substr($frac, 0, $scale), $scale, '0');

        $scaledInt = (int) ($whole . $frac);

        return $negative ? -$scaledInt : $scaledInt;
    }

    /**
     * Ceiling division for non-negative integers — always rounds up on any remainder.
     */
    private function ceilIntDivision(int $numerator, int $denominator): int
    {
        $quotient  = intdiv($numerator, $denominator);
        $remainder = $numerator % $denominator;

        return $remainder !== 0 ? $quotient + 1 : $quotient;
    }

    /**
     * Pre-existing float/round-nearest fee formula, kept as-is for any client that hasn't
     * opted into exact-cent rounding — behavior must stay identical to before that feature.
     */
    private function calculateRoundedFeeCents(int $invoiceCents, string $feePercent): int
    {
        return (int) round($invoiceCents * (float) $feePercent / 100);
    }

    private function resolveBillingAddressPrefill(Invoice $invoice): array
    {
        $customerName = trim((string) data_get($invoice->raw_payload, 'invoice.Invoice.CustomerRef.name', ''));

        $billAddr = $this->extractQboAddressFields(data_get($invoice->raw_payload, 'invoice.Invoice.BillAddr'), $customerName);
        $shipAddr = $this->extractQboAddressFields(data_get($invoice->raw_payload, 'invoice.Invoice.ShipAddr'), $customerName);

        return [
            'address1' => $billAddr['address1'] !== '' ? $billAddr['address1'] : $shipAddr['address1'],
            'city'     => $billAddr['city']     !== '' ? $billAddr['city']     : $shipAddr['city'],
            // As a 2-letter code, so the State dropdown can preselect it ("Fla." → "FL").
            'state'    => \App\Support\UsState::toCode($billAddr['state'] !== '' ? $billAddr['state'] : $shipAddr['state']),
            'zip'      => $billAddr['zip']      !== '' ? $billAddr['zip']      : $shipAddr['zip'],
        ];
    }

    /**
     * QuickBooks' PhysicalAddress shape into flat address1/city/state/zip.
     * Skips Line1 when it's just the customer's own name — QuickBooks defaults
     * it there when no street address is on file — falling back to Line2.
     */
    private function extractQboAddressFields(mixed $addr, string $customerName): array
    {
        if (! is_array($addr)) {
            return ['address1' => '', 'city' => '', 'state' => '', 'zip' => ''];
        }

        $line1 = trim((string) ($addr['Line1'] ?? ''));
        if ($line1 !== '' && $customerName !== '' && strcasecmp($line1, $customerName) === 0) {
            $line1 = trim((string) ($addr['Line2'] ?? ''));
        }

        return [
            'address1' => $line1,
            'city'     => (string) ($addr['City'] ?? ''),
            'state'    => (string) ($addr['CountrySubDivisionCode'] ?? ''),
            'zip'      => (string) ($addr['PostalCode'] ?? ''),
        ];
    }

    public function submit(
        PaymentSession $session,
        string $token,
        string $paymentMethod = 'CARD',
        ?string $routingRuleId = null,
        string $transactionType = 'debit',
        array $extraBilling = [],
        ?string $payScope = null,
        ?int $expectedBaseCents = null,
    ): Transaction {
        // A retry of a payment that already went through returns it (below), never re-checks.
        if ($session->status !== 'COMPLETED') {
            $this->syncLiveBalance($session, true);
        }

        $this->assertLinkActive($session);

        $invoice = $session->invoice()->firstOrFail();

        // The payer agreed to the amount on the page; if the live Clio or QuickBooks balance
        // moved since, show the new amount instead of charging a different one.
        if ($payScope !== self::SCOPE_OUTSTANDING && $expectedBaseCents !== null
            && in_array((string) $invoice->pms_source, ['clio', 'quickbooks'], true) && $session->status !== 'COMPLETED'
            && $expectedBaseCents !== (int) $invoice->amount_cents) {
            throw new RuntimeException(self::BALANCE_CHANGED_MESSAGE);
        }

        // ── What's being paid: this invoice, or all the client's outstanding ones ──
        // Recomputed here, never taken from the page: the payer must be charged for what
        // Lawcus shows as owed now, and only if that's still what they agreed to pay.
        $baseCents = (int) $invoice->amount_cents;
        $covered   = [];

        if ($payScope === self::SCOPE_OUTSTANDING) {
            $outstanding = $this->lawcusOutstanding->for($invoice);

            if (! $outstanding) {
                throw new RuntimeException('Paying all outstanding invoices is no longer available. Please reload the page.');
            }

            if ($expectedBaseCents !== null && $expectedBaseCents !== $outstanding['total_cents']) {
                throw new RuntimeException('The outstanding balance has changed. Please reload the page to see the current amount.');
            }

            $baseCents = $outstanding['total_cents'];
            $covered   = $outstanding['invoices'];
        }

        // ── Fee surcharge ──────────────────────────────────────────────────
        $feeCents  = 0;
        $feeClient = $invoice->pms_client_id
            ? Client::query()->where('pms_client_id', $invoice->pms_client_id)->first()
            : null;

        $applyFee = $feeClient && $feeClient->fee_surcharge_enabled;

        $usesFeeOverride = QbFeeOverride::supports($invoice);

        if ($feeClient && $usesFeeOverride) {
            if (! $feeClient->qb_fee_override_enabled) {
                // Per-Invoice Fee Override is off → Processing Fee Configuration applies to every
                // QuickBooks/Clio invoice, as for any other PMS.
                $applyFee = (bool) $feeClient->fee_surcharge_enabled;
            } else {
                // Override is ON → the per-invoice field decides directly, via the standard
                // cc/ach percentages below: "Yes" passes the fee, "No" or a typo absorbs it, and a
                // blank field follows the merchant's default (see QbFeeOverride). Multi-MID Routing
                // (if also enabled) can still replace this with a per-gateway rate further down —
                // see resolveQbMidRoute().
                $applyFee = QbFeeOverride::passesFee($feeClient, $invoice);
            }
        }

        if ($applyFee) {
            // The IOLTA tab's rate for trust money, the operating one otherwise.
            $feePercent = $feeClient->feePercentFor($paymentMethod, $invoice->fund_type) ?? '0';
            if ((float) $feePercent > 0) {
                $feeCents = $feeClient->exact_cent_fee_rounding_enabled
                    ? $this->calculateExactFeeCents($baseCents, $feePercent)
                    : $this->calculateRoundedFeeCents($baseCents, $feePercent);
            }
        }
        $totalAmountCents = $baseCents + $feeCents;
        // ──────────────────────────────────────────────────────────────────

        if ($token === '') {
            throw new RuntimeException('Payment token is required.');
        }

        if (! $routingRuleId) {
            throw new RuntimeException('Payment option selection is required.');
        }

        if ($session->status === 'COMPLETED') {
            $existing = Transaction::query()
                ->where('payment_session_id', $session->id)
                ->latest('created_at')
                ->first();

            if ($existing) {
                return $existing;
            }
        }

        $routingContext = $this->makeRoutingContext($session, $paymentMethod);
        $decision = $this->routing->findCandidate($routingContext, $routingRuleId);

        // Never charge trust money without the client's IOLTA MID — it would land in the
        // operating account. The payment page already hides such a gateway; this backs it up.
        // Checked before taking the lock, so the payer can retry once the firm sets it up.
        if (! $this->hasIoltaMidFor($invoice, $feeClient, $decision->gateway)) {
            $this->auditMisconfiguration($session, $decision, 'iolta_mid_missing');
            throw new RuntimeException('This trust payment cannot be taken online yet. Please contact the firm.');
        }

        // ── Client-specific gateway credentials override ───────────────────────
        // If the client has their own credentials for this gateway, merge them
        // on top of the routing rule defaults (only non-empty values are stored).
        // Trust money uses the client's IOLTA MID, everything else the operating MID.
        if ($feeClient) {
            try {
                $gwCreds = $feeClient->gatewayCredentialsFor($decision->gateway, $invoice->fund_type);
            } catch (\Illuminate\Contracts\Encryption\DecryptException $e) {
                \Log::error('Gateway credentials decryption failed', [
                    'pms_client_id' => $feeClient->pms_client_id,
                    'gateway'       => $decision->gateway,
                ]);
                $this->auditMisconfiguration($session, $decision, 'credentials_unreadable', [
                    'pms_client_id' => $feeClient->pms_client_id,
                ]);
                throw new RuntimeException(self::UNAVAILABLE_MESSAGE);
            }
            if (! empty($gwCreds)) {
                $decision = new \Modules\Routing\DTOs\RoutingDecision(
                    gateway:        $decision->gateway,
                    mid:            ($gwCreds['mid_identifier'] ?? '') ?: $decision->mid,
                    routingRuleId:  $decision->routingRuleId,
                    midCredentials: array_merge($decision->midCredentials, $gwCreds),
                    ruleMatches:    $decision->ruleMatches,
                );
            }
        }
        // ── Credential validation ──────────────────────────────────────────────
        // Verify that the resolved credentials (client-specific OR static defaults)
        // are sufficient for the selected gateway. Fails early with a clear message
        // rather than a cryptic gateway API error.
        $this->validateGatewayCredentials($session, $decision);
        // ──────────────────────────────────────────────────────────────────────

        AuditLogger::log('ROUTING_DECISION_MADE', 'payment_session', $session->id, [
            'gateway' => $decision->gateway,
            'mid' => $decision->mid,
            'routing_rule_id' => $decision->routingRuleId,
        ]);

        // Payer's first/last name is required to fully process a sale on every gateway
        // (card or ACH); billing address is optional. Captured on the checkout page and
        // persisted onto the transaction/sale record below.
        $cardholderFirstName = trim((string) ($extraBilling['first_name'] ?? '')) ?: null;
        $cardholderLastName  = trim((string) ($extraBilling['last_name'] ?? '')) ?: null;
        $billingAddress      = ! empty($extraBilling['billing_address']) ? $extraBilling['billing_address'] : null;

        if (! $cardholderFirstName || ! $cardholderLastName) {
            throw new RuntimeException('Payer first and last name are required to process this payment.');
        }

        $billing = [];
        if (strtolower((string) $decision->gateway) === 'paya') {
            if (! empty($extraBilling) && isset($extraBilling['paya_bank_token'])) {
                $payaBankToken = (string) $extraBilling['paya_bank_token'];
                // Custom bank-entry form: token is Laravel-encrypted JSON with routing/account.
                // Paya iframe AccountForm: token is an actual Paya vault ID (cannot decrypt).
                // Try to decrypt — if it succeeds, use direct ACH; otherwise treat as vault token.
                try {
                    $bankDetails = $this->payaTokenizer->detokenize($payaBankToken);
                    $billing = [
                        'routing_number' => (string) ($bankDetails['routing_number'] ?? ''),
                        'account_number' => (string) ($bankDetails['account_number'] ?? ''),
                    ];
                } catch (\Throwable) {
                    $billing = ['paya_token' => $payaBankToken];
                }
            } elseif (! empty($extraBilling)) {
                // Caller already resolved billing (e.g. a Paya vault token from tokenizeViaPaya()).
                $billing = $extraBilling;
            } elseif (in_array((string) $invoice->pms_source, ['custom', 'wave'], true)) {
                // Custom and Wave PMS: always tokenize from static env ACH credentials.
                // Direct ACH path is unreliable; tokenize first, then charge with the vault token.
                \Log::debug('Paya: tokenizing static env credentials', [
                    'invoice_id' => $invoice->id,
                    'pms_source' => $invoice->pms_source,
                    'routing'    => config('services.paya.routing_number', env('PAYA_ROUTING_NUMBER')),
                    'account'    => config('services.paya.account_number', env('PAYA_ACCOUNT_NUMBER')),
                ]);

                $payaToken = $this->payaTokenizer->tokenizeViaPaya([
                    'routing_number' => env('PAYA_ROUTING_NUMBER', '490000018'),
                    'account_number' => env('PAYA_ACCOUNT_NUMBER', '123456789'),
                    'account_type'   => 'checking',
                ], $decision->midCredentials);

                \Log::debug('Paya: token acquired', ['token' => substr($payaToken, 0, 8).'...']);

                $billing = ['paya_token' => $payaToken];
            } else {
                $bankDetails = $this->resolvePayaBankDetails($invoice);

                if ($bankDetails['missing'] !== []) {
                    // One last chance: re-fetch the customer from the invoice's PMS
                    // in case bank details were added after the invoice was ingested.
                    $refreshed = $this->refreshCustomerPayload($invoice);

                    if ($refreshed !== null) {
                        $refreshed->save();
                        $invoice     = $refreshed->fresh();
                        $bankDetails = $this->resolvePayaBankDetails($invoice);
                    }
                }

                if ($bankDetails['missing'] !== []) {
                    // Fall back to the system-configured default ACH credentials.
                    $defaultRouting = env('PAYA_ROUTING_NUMBER', '');
                    $defaultAccount = env('PAYA_ACCOUNT_NUMBER', '');

                    if ($defaultRouting === '' || $defaultAccount === '') {
                        $this->auditMisconfiguration($session, $decision, 'paya_bank_details_missing', [
                            'detail' => 'Account and routing number are missing from the invoice custom fields and no default PAYA_ROUTING_NUMBER / PAYA_ACCOUNT_NUMBER is configured.',
                        ]);
                        throw new RuntimeException(self::UNAVAILABLE_MESSAGE);
                    }

                    $payaToken = $this->payaTokenizer->tokenizeViaPaya([
                        'routing_number' => $defaultRouting,
                        'account_number' => $defaultAccount,
                        'account_type'   => 'checking',
                    ], $decision->midCredentials);

                    $billing = ['paya_token' => $payaToken];
                } else {
                    $billing = [
                        'account_number' => $bankDetails['account_number'],
                        'routing_number' => $bankDetails['routing_number'],
                    ];
                }
            }
        } elseif ($cardholderFirstName && $cardholderLastName) {
            // Card gateways (FluidPay/NMI): pass the cardholder name (+ optional billing
            // address) through to the processor so the sale is fully processed.
            $billing = array_filter([
                'first_name' => $cardholderFirstName,
                'last_name'  => $cardholderLastName,
                'address'    => $billingAddress,
            ]);
        }

        // ── QB Multi-MID override ──────────────────────────────────────────
        $qbMidRoute = null;
        if ($invoice->pms_client_id && QbFeeOverride::supports($invoice)) {
            $qbMidRoute = $this->resolveQbMidRoute($invoice, $feeClient, $decision->gateway);
        }
        if ($qbMidRoute) {
            // RoutingDecision is readonly — replace with new instance using overridden MID.
            // Base = original routing rule credentials (keeps namespace, wsdl, method names etc.)
            // Override only the fields stored in the MID route (api_key, username/password etc.)
            $overrideCredentials = array_merge(
                $decision->midCredentials,                       // base: routing rule defaults
                array_filter((array) ($qbMidRoute->credentials ?? []), fn($v) => $v !== null && $v !== ''),
                ['environment' => $qbMidRoute->environment ?? 'sandbox'],
                // processor_id lives on the MID route itself (plain column, not the encrypted
                // credentials blob) — required by FluidPay to pick the right processor when the
                // account has more than one MID; omitted when the MID doesn't have one set.
                $qbMidRoute->processor_id ? ['processor_id' => $qbMidRoute->processor_id] : [],
            );
            $decision = new \Modules\Routing\DTOs\RoutingDecision(
                gateway:        $decision->gateway,
                mid:            $qbMidRoute->mid_identifier,
                routingRuleId:  $decision->routingRuleId,
                midCredentials: $overrideCredentials,
                ruleMatches:    $decision->ruleMatches,
            );

            // Only the fees_on route can ever add a fee. fees_off means the custom field
            // said "No" — the merchant absorbs it, full stop — so the customer is never
            // charged from that route, even if rate_percent happens to be set on that row
            // (a misconfiguration we must not let leak through as a real charge).
            if ($qbMidRoute->route_type === 'fees_on'
                && $qbMidRoute->rate_percent !== null
                && (float) $qbMidRoute->rate_percent > 0) {
                $overridePercent  = (float) $qbMidRoute->rate_percent;
                $feeCents         = (int) round($baseCents * $overridePercent / 100);
                $totalAmountCents = $baseCents + $feeCents;
            } else {
                $feeCents         = 0;
                $totalAmountCents = $baseCents;
            }
        }
        // ──────────────────────────────────────────────────────────────────

        \Log::debug('PaymentCheckoutService: dispatching charge', [
            'gateway'      => $decision->gateway,
            'mid'          => $decision->mid,
            'environment'  => $decision->midCredentials['environment'] ?? 'sandbox',
            'routing_rule_id' => $decision->routingRuleId,
            'payment_session_id' => $session->id,
            'invoice_id'   => $invoice->id,
            'pms_source'   => $invoice->pms_source,
            'amount'       => $invoice->amount_cents,
            'fee_cents'    => $feeCents,
            'total'        => $totalAmountCents,
            'qb_mid_route' => $qbMidRoute?->id,
            'billing_keys' => array_keys($billing),
        ]);

        // Locked only once everything above has passed: a configuration problem found
        // before this point used to leave the session PROCESSING and the key IN_FLIGHT,
        // so every retry was refused with "already being processed".
        $existing = $this->idempotency->acquireLock((string) $session->idempotency_key);

        if ($existing) {
            return $existing;
        }

        $session->forceFill([
            'status' => 'PROCESSING',
            'payment_method' => $paymentMethod,
        ])->save();

        AuditLogger::log('GATEWAY_CALL_STARTED', 'payment_session', $session->id, [
            'invoice_id'      => $invoice->id,
            'gateway'         => $decision->gateway,
            'mid'             => $decision->mid,
            'environment'     => $decision->midCredentials['environment'] ?? 'sandbox',
            'routing_rule_id' => $decision->routingRuleId,
            'payment_method'  => $paymentMethod,
            'amount_cents'    => $baseCents,
            'fee_cents'       => $feeCents,
            'total_cents'     => $totalAmountCents,
            'qb_mid_route_id' => $qbMidRoute?->id,
            'covered_invoices' => array_column($covered, 'invoice_number'),
        ]);

        try {
            $response = $this->gateways->make($decision->gateway)->charge(new ChargeRequest(
                token: $token,
                amountInCents: $totalAmountCents,
                currency: (string) $invoice->currency,
                idempotencyKey: (string) $session->idempotency_key,
                midCredentials: $decision->midCredentials,
                billing: $billing,
                metadata: [
                    'invoice_id' => $invoice->id,
                    'payment_session_id' => $session->id,
                    'routing_rule_id' => $routingRuleId,
                ],
                transactionType: $transactionType,
            ));
        } catch (\Throwable $e) {
            $session->forceFill(['status' => 'FAILED'])->save();
            $invoice->forceFill(['status' => 'FAILED', 'pms_sync_status' => 'FAILED'])->save();
            $this->idempotency->fail((string) $session->idempotency_key);
            \Log::error('PaymentCheckoutService: charge threw exception', [
                'gateway'      => $decision->gateway,
                'mid'          => $decision->mid,
                'environment'  => $decision->midCredentials['environment'] ?? 'sandbox',
                'routing_rule_id' => $decision->routingRuleId,
                'payment_session_id' => $session->id,
                'invoice_id'   => $invoice->id,
                'exception'    => get_class($e),
                'error'        => $e->getMessage(),
            ]);
            AuditLogger::log('GATEWAY_CALL_ERROR', 'payment_session', $session->id, [
                'invoice_id'  => $invoice->id,
                'gateway'     => $decision->gateway,
                'mid'         => $decision->mid,
                'environment' => $decision->midCredentials['environment'] ?? 'sandbox',
                'exception'   => get_class($e),
                'message'     => $e->getMessage(),
            ]);
            // The gateway's own error can name keys or endpoints — it is in GATEWAY_CALL_ERROR.
            throw new RuntimeException('Payment could not be processed. Please try again or contact the firm.', 0, $e);
        }

        \Log::debug('PaymentCheckoutService: charge response', [
            'gateway'      => $decision->gateway,
            'mid'          => $decision->mid,
            'payment_session_id' => $session->id,
            'approved' => $response->approved,
            'message'  => $response->message,
            'txn_ref'  => $response->transactionReference,
            'raw'      => $response->raw,
        ]);

        if (! $response->approved) {
            $session->forceFill(['status' => 'FAILED'])->save();
            $invoice->forceFill([
                'status' => 'FAILED',
                'pms_sync_status' => 'FAILED',
            ])->save();
            $this->idempotency->fail((string) $session->idempotency_key);
            AuditLogger::log('PAYMENT_DECLINED', 'payment_session', $session->id, [
                'invoice_id'  => $invoice->id,
                'message'     => $response->message,
                'gateway'     => $decision->gateway,
                'mid'         => $decision->mid,
                'environment' => $decision->midCredentials['environment'] ?? 'sandbox',
            ]);

            if ((string) $invoice->pms_source === 'custom') {
                $webhookClient = Client::query()->where('pms_client_id', $invoice->pms_client_id)->first();
                if (! empty($webhookClient?->webhook_url)) {
                    DispatchCustomWebhookJob::dispatch($invoice->id, 'invoice.failed');
                }
            }

            throw new RuntimeException($response->message ?? 'Payment was declined.');
        }

        $transaction = DB::transaction(function () use (
            $session, $invoice, $decision, $response, $feeCents, $totalAmountCents,
            $cardholderFirstName, $cardholderLastName, $billingAddress, $feeClient, $covered,
        ) {
            $transaction = Transaction::query()->create([
                'payment_session_id'    => $session->id,
                'invoice_id'            => $invoice->id,
                'routing_rule_id'       => $decision->routingRuleId,
                'gateway'               => $decision->gateway,
                'mid'                   => $decision->mid,
                'processor_id'          => $decision->midCredentials['processor_id'] ?? null,
                'gateway_txn_id'        => $response->transactionReference,
                'gateway_token'         => (string) $response->gatewayToken,
                'status'                => 'CAPTURED',
                // Lawcus ACH settles days later or comes back returned — when the client has
                // settlement notifications on, PollAchSettlementsJob follows it.
                'settlement_status'     => $feeClient?->tracksAchSettlement((string) $decision->gateway) ? 'PENDING' : null,
                'transaction_type'      => 'debit',
                'fund_type'             => $session->fund_type,
                'amount_cents'          => $totalAmountCents,
                'fee_cents'             => $feeCents,
                'currency'              => $invoice->currency,
                'gateway_response'      => $response->raw,
                'cardholder_first_name' => $cardholderFirstName,
                'cardholder_last_name'  => $cardholderLastName,
                'billing_address'       => $billingAddress,
                'covered_invoices'      => $covered ?: null,
            ]);

            $this->markCoveredInvoicesPaid($invoice, $transaction);

            $this->stateMachine->transition($session, 'COMPLETED');
            $session->forceFill([
                'status' => 'COMPLETED',
                'completed_at' => now(),
            ])->save();

            $invoice->forceFill([
                'status' => 'PAID',
                'pms_sync_status' => 'SYNCED',
            ])->save();

            $this->idempotency->complete((string) $session->idempotency_key, $transaction);

            AuditLogger::log('PAYMENT_APPROVED', 'transaction', $transaction->id, [
                'payment_session_id' => $session->id,
                'gateway' => $decision->gateway,
                'gateway_txn_id' => $response->transactionReference,
            ]);

            return $transaction;
        });

        event(new PaymentApproved((string) $transaction->id, [
            'invoice_id' => $invoice->id,
            'payment_session_id' => $session->id,
        ]));

        if ((string) $invoice->pms_source === 'custom') {
            $webhookClient = Client::query()->where('pms_client_id', $invoice->pms_client_id)->first();
            if (! empty($webhookClient?->webhook_url)) {
                DispatchCustomWebhookJob::dispatch($invoice->id, 'invoice.paid');
            }
        }

        return $transaction;
    }

    /**
     * Preview the fee for a payment option BEFORE the customer submits — used by details()
     * so the checkout page can show the customer the amount they'll actually be charged,
     * instead of the page recomputing its own estimate. Mirrors the charge-time gating in
     * submit() (fee_surcharge_enabled, QB Per-Invoice Override + custom field, QB Multi-MID
     * per-gateway rate) exactly; the underlying arithmetic (calculateExactFeeCents /
     * calculateRoundedFeeCents) is the same code submit() calls, so only this gating logic
     * needs to stay in sync if submit()'s fee rules ever change.
     */
    /**
     * The fee for paying this invoice by card on a TerminalHub terminal: the client's card
     * fee settings exactly as checkout applies them (surcharge on/off, QB per-invoice
     * override, exact-cent rounding). A QB Multi-MID route belongs to an online gateway's
     * MID, so it plays no part here.
     */
    public function cardPresentFeeCents(Invoice $invoice, Client $client, int $invoiceCents): int
    {
        return $this->previewFeeCents($invoice, $client, null, 'CARD', $invoiceCents);
    }

    private function previewFeeCents(Invoice $invoice, ?Client $feeClient, ?ClientMidRoute $qbMidRoute, string $paymentMethod, int $invoiceCents): int
    {
        if (! $feeClient) {
            return 0;
        }

        $usesFeeOverride = QbFeeOverride::supports($invoice);
        $applyFee = (bool) $feeClient->fee_surcharge_enabled;

        if ($usesFeeOverride) {
            if (! $feeClient->qb_fee_override_enabled) {
                $applyFee = (bool) $feeClient->fee_surcharge_enabled;
            } else {
                $applyFee = QbFeeOverride::passesFee($feeClient, $invoice);
            }
        }

        $feeCents = 0;
        if ($applyFee) {
            // The IOLTA tab's rate for trust money, the operating one otherwise.
            $feePercent = $feeClient->feePercentFor($paymentMethod, $invoice->fund_type) ?? '0';
            if ((float) $feePercent > 0) {
                $feeCents = $feeClient->exact_cent_fee_rounding_enabled
                    ? $this->calculateExactFeeCents($invoiceCents, $feePercent)
                    : $this->calculateRoundedFeeCents($invoiceCents, $feePercent);
            }
        }

        if ($qbMidRoute) {
            if ($qbMidRoute->route_type === 'fees_on'
                && $qbMidRoute->rate_percent !== null
                && (float) $qbMidRoute->rate_percent > 0) {
                $feeCents = (int) round($invoiceCents * (float) $qbMidRoute->rate_percent / 100);
            } else {
                $feeCents = 0;
            }
        }

        return $feeCents;
    }

    /**
     * False only for a trust payment from a client who must configure their IOLTA MID in
     * Gateway Credentials and has none for this gateway.
     */
    private function hasIoltaMidFor(Invoice $invoice, ?Client $client, string $gateway): bool
    {
        if ($invoice->fund_type !== 'TRUST' || ! $client || ! $client->requiresIoltaMid()) {
            return true;
        }

        try {
            return $client->hasIoltaMid($gateway);
        } catch (\Illuminate\Contracts\Encryption\DecryptException) {
            return false;
        }
    }

    /**
     * The client's Gateway Credentials for this invoice's fund type (IOLTA for trust),
     * for showing the payment page. Unreadable credentials count as none here; submit()
     * reports them instead of charging.
     */
    private function clientGatewayCredentials(?Client $client, Invoice $invoice, string $gateway): array
    {
        try {
            return $client ? $client->gatewayCredentialsFor($gateway, $invoice->fund_type) : [];
        } catch (\Illuminate\Contracts\Encryption\DecryptException) {
            return [];
        }
    }

    /**
     * Resolve the multi-MID route for this QuickBooks or Clio invoice, if configured.
     * Clio Trust Requests only ever match TRUST (IOLTA) routes, so trust money can never
     * land in an operating MID (or the reverse). Returns the matching ClientMidRoute or null if multi-MID is not enabled
     * or no matching route is configured.
     */
    private function resolveQbMidRoute(
        Invoice $invoice,
        ?Client $client,
        string  $gateway
    ): ?ClientMidRoute {
        if (! $client || ! $client->qb_fee_override_enabled || ! $client->qb_multi_mid_enabled) {
            return null;
        }

        // Multi-MID ON → the same fee-override decision picks the MID: passing the fee routes
        // to fees_on, absorbing it to fees_off (see QbFeeOverride for the Yes/No/blank rules).
        $routeType = QbFeeOverride::passesFee($client, $invoice) ? 'fees_on' : 'fees_off';

        return ClientMidRoute::query()
            ->where('client_id',  $client->id)
            ->where('fund_type',  QbFeeOverride::midRouteFundType($invoice))
            ->where('route_type', $routeType)
            ->where('gateway',    strtolower($gateway))
            ->where('is_active',  true)
            ->first();
    }

    private function makeRoutingContext(PaymentSession $session, string $paymentMethod): RoutingContext
    {
        $invoice = $session->invoice()->firstOrFail();

        return new RoutingContext(
            'default',
            (int) $invoice->amount_cents,
            $paymentMethod,
            (string) $session->fund_type,
            (string) $session->id,
            (string) $invoice->currency,
            [],
        );
    }

    private function filterAllowedGateways($options, ?string $pmsClientId)
    {
        if (! $pmsClientId) {
            return $options;
        }

        $client = Client::query()
            ->where('pms_client_id', $pmsClientId)
            ->first();

        $allowedGateways = collect($client?->allowed_payment_gateways ?? [])
            ->map(fn ($gateway) => strtolower((string) $gateway))
            ->filter()
            ->values();

        $pausedGateways = collect($client?->paused_payment_gateways ?? [])
            ->map(fn ($gateway) => strtolower((string) $gateway))
            ->filter()
            ->values();

        if ($allowedGateways->isEmpty()) {
            return $options;
        }

        return $options
            ->filter(fn ($decision) =>
                $allowedGateways->contains(strtolower((string) $decision->gateway)) &&
                ! $pausedGateways->contains(strtolower((string) $decision->gateway))
            )
            ->values();
    }

    private function routingCandidates(PaymentSession $session)
    {
        return collect(['CARD', 'ACH'])
            ->flatMap(fn ($paymentMethod) => $this->routing->candidates($this->makeRoutingContext($session, $paymentMethod)))
            ->unique(fn ($decision) => $decision->routingRuleId)
            ->values();
    }

    private function payaAvailability(Invoice $invoice): array
    {
        // Customer always enters routing/account on the checkout form — no pre-fetched
        // bank details required regardless of PMS source.
        return ['available' => true, 'reason' => null];
    }

    /**
     * Route the customer-payload refresh to the correct PMS service based on
     * the invoice's pms_source. Returns the unsaved patched invoice on success,
     * or null when the PMS is unsupported / refresh fails / no data found.
     */
    private function refreshCustomerPayload(Invoice $invoice): ?Invoice
    {
        return match ((string) $invoice->pms_source) {
            'zoho'        => $this->zohoCustomerRefresh->refreshCustomerPayload($invoice),
            'clio'        => $this->clioCustomerRefresh->refreshCustomerPayload($invoice),
            'quickbooks'  => $this->quickBooksCustomerRefresh->refreshCustomerPayload($invoice),
            'lawcus'      => $this->lawcusCustomerRefresh->refreshCustomerPayload($invoice),
            default       => null,
        };
    }

    private function resolvePayaBankDetails(Invoice $invoice): array
    {
        $rawPayload = (array) ($invoice->raw_payload ?? []);

        // Scope extraction to the customer block only.
        // Both Zoho and Clio store the refreshed contact under this key.
        // Falling back to the full payload ensures backwards-compatibility
        // with invoices ingested before the customer block existed.
        $customerBlock = isset($rawPayload['customer']) && is_array($rawPayload['customer'])
            ? $rawPayload['customer']
            : $rawPayload;

        $flatPairs = [];
        $this->collectLabeledValuePairs($customerBlock, $flatPairs);
        $this->collectFlatPairs($customerBlock, $flatPairs);

        $account = '';
        $routing = '';

        foreach ($flatPairs as $pair) {
            $key   = strtolower((string) ($pair['key'] ?? ''));
            $value = trim((string) ($pair['value'] ?? ''));

            if ($value === '') {
                continue;
            }

            if ($account === '' && str_contains($key, 'account') && str_contains($key, 'number')) {
                $account = preg_replace('/\s+/', '', $value) ?? '';
            }

            if ($routing === '' && str_contains($key, 'routing') && str_contains($key, 'number')) {
                $routing = preg_replace('/\s+/', '', $value) ?? '';
            }
        }

        $missing = [];
        if ($account === '') {
            $missing[] = 'account_number';
        }
        if ($routing === '') {
            $missing[] = 'routing_number';
        }

        return [
            'account_number' => $account,
            'routing_number' => $routing,
            'missing'        => $missing,
        ];
    }

    /**
     * Walk every node in $payload. When a node has a human-readable label key
     * paired with a value key, emit that as a { key, value } pair.
     *
     * Handles both PMS shapes:
     *
     *   Zoho custom_fields:
     *     { "label": "Account Number", "value": "123456789" }
     *
     *   Clio custom_field_values:
     *     { "field_name": "Account Number", "value": "123456789" }
     *
     * Label candidates are tried in priority order so the most descriptive
     * name wins. Value candidates cover every spelling either API uses.
     * Nodes whose value resolves to null/empty are skipped — the caller's
     * loop already guards on empty string, but skipping early avoids noise.
     */
    private function collectLabeledValuePairs(array $payload, array &$pairs): void
    {
        $label = $this->firstNonEmptyString([
            $payload['label']      ?? null,   // Zoho custom_fields
            $payload['field_name'] ?? null,   // Clio custom_field_values
            $payload['api_name']   ?? null,   // Zoho alt shape
            $payload['Name']       ?? null,   // QuickBooks custom fields
            $payload['name']       ?? null,
            $payload['title']      ?? null,
        ]);

        // Accept the value only when it is a non-null, non-empty scalar.
        // Clio sends null for unfilled fields — we must not emit those.
        $rawValue = $payload['value']       // Zoho + Clio primary key
            ?? $payload['field_value']      // Zoho alt
            ?? $payload['StringValue']      // QuickBooks custom field (string type)
            ?? $payload['content']
            ?? $payload['text']
            ?? null;

        $value = (is_scalar($rawValue) && $rawValue !== null)
            ? $this->firstNonEmptyString([(string) $rawValue])
            : null;

        if ($label !== null && $value !== null) {
            $pairs[] = [
                'key'   => $label,
                'value' => $value,
            ];
        }

        foreach ($payload as $node) {
            if (is_array($node)) {
                $this->collectLabeledValuePairs($node, $pairs);
            }
        }
    }

    /**
     * Recursively emit scalar leaf nodes as { key, value } pairs using their
     * array key as the label.
     *
     * This is the fallback for payloads that store values as flat key-value
     * maps (e.g. Zoho's custom_field_hash) rather than labeled-value objects.
     * Numeric keys (from sequential arrays) are skipped because they carry no
     * semantic meaning and would never match "account"+"number".
     * Null values are also skipped — an empty slot is not a found value.
     */
    private function collectFlatPairs(array $payload, array &$pairs): void
    {
        foreach ($payload as $key => $value) {
            if (is_array($value)) {
                $this->collectFlatPairs($value, $pairs);
                continue;
            }

            // Skip numeric keys — they come from sequential arrays and the
            // index number is never a meaningful field name.
            if (is_int($key)) {
                continue;
            }

            // Skip null and non-scalar values.
            if (! is_scalar($value) || $value === null) {
                continue;
            }

            $pairs[] = [
                'key'   => (string) $key,
                'value' => (string) $value,
            ];
        }
    }

    private function firstNonEmptyString(array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if (! is_string($candidate)) {
                continue;
            }

            $trimmed = trim($candidate);
            if ($trimmed !== '') {
                return $trimmed;
            }
        }

        return null;
    }

    /**
     * Verify that effective credentials (client-specific OR static defaults) are
     * sufficient for the gateway before attempting the charge.
     *
     * Priority: client gateway_credentials → routing rule mid_credentials → static env/config
     * The adapters apply the same fallback chain, so this mirrors their logic.
     */
    private function validateGatewayCredentials(PaymentSession $session, \Modules\Routing\DTOs\RoutingDecision $decision): void
    {
        $gateway = strtolower($decision->gateway);

        $required = match ($gateway) {
            'fluidpay' => ['api_key'],
            'paya'     => ['username', 'terminal_id'],
            'nmi'      => ['security_key'],
            default    => [],
        };

        $missing = array_values(array_filter(
            $required,
            fn (string $key) => trim((string) ($decision->midCredentials[$key] ?? '')) === '',
        ));

        if ($missing === []) {
            return;
        }

        $this->auditMisconfiguration($session, $decision, 'credentials_missing', [
            'missing_keys' => $missing,
        ]);

        throw new RuntimeException(self::UNAVAILABLE_MESSAGE);
    }

    /**
     * A payer was turned away because the gateway set-up is incomplete. Credential
     * key names are recorded so support can see what is missing; values never are.
     */
    private function auditMisconfiguration(
        PaymentSession $session,
        \Modules\Routing\DTOs\RoutingDecision $decision,
        string $reason,
        array $extra = [],
    ): void {
        AuditLogger::log('GATEWAY_MISCONFIGURED', 'payment_session', $session->id, array_merge([
            'reason'          => $reason,
            'invoice_id'      => $session->invoice_id,
            'gateway'         => $decision->gateway,
            'mid'             => $decision->mid,
            'routing_rule_id' => $decision->routingRuleId,
            'environment'     => $decision->midCredentials['environment'] ?? 'sandbox',
            'credential_keys' => array_keys($decision->midCredentials),
        ], $extra));
    }

    /**
     * Other invoices paid by an "all outstanding" charge that we hold too: marked paid, and
     * their own payment links closed and reminders stopped, so the client can't pay twice.
     * Recording them in Lawcus happens with this invoice's payment (LawcusPaymentSyncService).
     */
    private function markCoveredInvoicesPaid(Invoice $invoice, Transaction $transaction): void
    {
        $externalIds = array_column((array) $transaction->covered_invoices, 'external_invoice_id');

        if ($externalIds === []) {
            return;
        }

        $paid = Invoice::query()
            ->where('pms_source', $invoice->pms_source)
            ->where('pms_client_id', $invoice->pms_client_id)
            ->whereIn('external_invoice_id', $externalIds)
            ->get();

        foreach ($paid as $other) {
            $other->forceFill(['status' => 'PAID'])->save();

            PaymentSession::query()
                ->where('invoice_id', $other->id)
                ->where('link_status', 'active')
                ->update(PaymentLinkClosure::attributes(PaymentLinkClosure::PAID_VIA_SIMPHUB) + ['updated_at' => now()]);

            AuditLogger::log('INVOICE_PAID_WITH_OUTSTANDING', 'invoice', $other->id, [
                'transaction_id' => $transaction->id,
                'paid_from'      => $invoice->id,
            ]);
        }
    }

    private function assertLinkActive(PaymentSession $session): void
    {
        $status = (string) ($session->link_status ?? 'active');

        if ($status === 'active') {
            return;
        }

        throw new RuntimeException(match ($status) {
            'voided'   => 'This invoice has been voided. The payment link is no longer valid.',
            'disabled' => 'This payment link has been disabled.',
            'paid'     => 'This invoice has already been paid.',
            default    => 'This payment link is no longer available.',
        });
    }
}
