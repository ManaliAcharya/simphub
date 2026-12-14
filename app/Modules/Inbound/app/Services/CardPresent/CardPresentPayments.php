<?php

namespace Modules\Inbound\Services\CardPresent;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Audit\Services\AuditLogger;
use Modules\Billing\Models\Invoice;
use Modules\Billing\Models\PaymentSession;
use Modules\Billing\Models\Transaction;
use Modules\Inbound\Models\Client;
use Modules\Inbound\Models\TerminalHubMerchant;
use Modules\Inbound\Models\TerminalHubPayment;
use Modules\Inbound\Models\TerminalHubRequest;
use Modules\Payment\Events\PaymentApproved;
use Modules\Payment\Services\PaymentCheckoutService;
use Modules\Payment\Services\PaymentLinkClosure;

/**
 * Card-present payments through TerminalHub (developer guide v2026.12.10.1, sections 4, 6-8):
 * turning a merchant on and off, terminals, "Pay on terminal" for an invoice, withdraw, void,
 * refund (two people), resolve and acknowledge, and recording approved payments in SimpHub
 * (and from there in the PMS, exactly like an online card payment).
 *
 * Rules kept here (section 7):
 *  - the fee is worked out only in SimpHub; amount + fee = total is sent;
 *  - every create has an Idempotency-Key, and an unconfirmed one is retried with the same key
 *    and the same body;
 *  - every sale, void and refund carries a fresh instruction equal to the request;
 *  - one open payment per invoice;
 *  - a payment is recorded only when approved and not needing review, at the amount actually
 *    charged, once per payment id;
 *  - a refund needs two different people.
 *
 * Every method returns ['ok' => bool, 'message' => string] for the screen; nothing throws on a
 * TerminalHub refusal.
 */
class CardPresentPayments
{
    /** Gateway name on SimpHub transactions for payments taken on a TerminalHub terminal. */
    public const GATEWAY = 'terminalhub';

    /** Sale statuses that keep an invoice from getting another terminal payment. */
    public const OPEN_STATUSES = ['pending', 'in_progress', 'pending_review'];

    /** Invoice statuses that mean nothing is left to pay. */
    private const CLOSED_INVOICE_STATUSES = ['PAID', 'REFUNDED', 'PARTIALLY_REFUNDED', 'CANCELLED', 'VOID', 'VOIDED'];

    private const TERMINALS_CACHE_SECONDS = 30;

    public function __construct(
        private readonly CardPresentClient $client,
    ) {}

    public function api(): CardPresentClient
    {
        return $this->client;
    }

    // ---- Merchant -------------------------------------------------------------------------

    /** PUT {m}: turn card payments on for the client under this MID. Safe to repeat. */
    public function enable(Client $client, string $mid, string $actor): array
    {
        $smid   = CardPresentConfig::merchantIdFor($client);
        $name   = mb_substr(trim((string) $client->client_name) ?: 'Merchant', 0, 100);
        $result = $this->client->forClient($client->id)->enableMerchant($smid, $mid, $name);

        if (! $result['ok']) {
            return $this->fail($result, [
                'mid_not_found'          => 'TerminalHub has no terminals set up for MID '.$mid.'. Ask ITL to set up the N96 for this MID first.',
                'mid_in_use'             => 'MID '.$mid.' is already used by another merchant in TerminalHub.',
                'mid_change_not_allowed' => 'Card payments are on with a different MID. Turn them off first to change the MID.',
            ]);
        }

        $merchant = $this->storeMerchant($client, $smid, $mid, (array) $result['json'], $actor);
        AuditLogger::log('TERMINALHUB_CARD_PAYMENTS_ON', 'client', (string) $client->id, ['smid' => $smid, 'mid_last4' => $merchant->mid_last4, 'by' => $actor]);

        return ['ok' => true, 'message' => 'Card payments are on. Terminals registered: '.(int) ($result['json']['terminals_registered'] ?? 0).'.'];
    }

    /** DELETE {m}: turn card payments off. TerminalHub revokes the terminals; history stays. */
    public function disable(Client $client, string $actor): array
    {
        $smid   = CardPresentConfig::merchantIdFor($client);
        $result = $this->client->forClient($client->id)->disableMerchant($smid);

        if (! $result['ok']) {
            $counts = (array) ($result['details'] ?? []);

            return $this->fail($result, [
                'merchant_has_open_payments' => 'Card payments can’t be turned off while payments are open (pending '.(int) ($counts['pending'] ?? 0)
                    .', paying '.(int) ($counts['in_progress'] ?? 0).', needs checking '.(int) ($counts['pending_review'] ?? 0)
                    .', flagged '.(int) ($counts['flagged'] ?? 0).'). Withdraw pending ones and clear the rest first.',
                'merchant_not_enabled' => 'Card payments were not on in TerminalHub.',
            ]);
        }

        TerminalHubMerchant::query()->where('client_id', $client->id)->update([
            'status' => TerminalHubMerchant::STATUS_DISABLED, 'disabled_at' => now(),
        ]);
        $this->forgetTerminals($smid);
        AuditLogger::log('TERMINALHUB_CARD_PAYMENTS_OFF', 'client', (string) $client->id, ['smid' => $smid, 'by' => $actor, 'terminals_revoked' => $result['json']['terminals_revoked'] ?? null]);

        return ['ok' => true, 'message' => 'Card payments are off. TerminalHub revoked '.(int) ($result['json']['terminals_revoked'] ?? 0).' terminal(s).'];
    }

    /** GET {m}: refresh the stored merchant (status, MID last 4, settings). */
    public function refreshMerchant(Client $client): ?TerminalHubMerchant
    {
        $merchant = TerminalHubMerchant::query()->where('client_id', $client->id)->first();
        if (! $merchant) {
            return null;
        }

        $result = $this->client->forClient($client->id)->merchant($merchant->simphub_merchant_id);
        if ($result['ok'] && is_array($result['json'])) {
            $merchant->forceFill([
                'status'    => ($result['json']['status'] ?? '') === 'active' ? TerminalHubMerchant::STATUS_ACTIVE : TerminalHubMerchant::STATUS_DISABLED,
                'mid_last4' => $result['json']['mid_last4'] ?? $merchant->mid_last4,
                'settings'  => $result['json']['settings'] ?? $merchant->settings,
            ])->save();
        } elseif ($result['code'] === 'merchant_not_enabled') {
            $merchant->forceFill(['status' => TerminalHubMerchant::STATUS_DISABLED])->save();
        }

        return $merchant;
    }

    /** Settings TerminalHub takes (PATCH {m}/settings), with what each is. */
    public const SETTINGS = [
        'adhoc_enabled'          => 'Sales typed on the terminal',
        'adhoc_max_cents'        => 'Largest typed sale (total, fee included)',
        'payment_expiry_minutes' => 'Minutes a payment waits on the terminal',
        'max_attempts'           => 'Card tries per payment',
        'daily_refund_cap_cents' => 'Refunds allowed per day',
    ];

    /** PATCH {m}/settings with only the values that changed. */
    public function updateSettings(Client $client, TerminalHubMerchant $merchant, array $wanted, string $actor): array
    {
        $current = (array) $merchant->settings;
        $changes = [];
        foreach (array_keys(self::SETTINGS) as $key) {
            if (! array_key_exists($key, $wanted)) {
                continue;
            }
            $value = $key === 'adhoc_enabled' ? (bool) $wanted[$key] : (int) $wanted[$key];
            if (! array_key_exists($key, $current) || $current[$key] !== $value) {
                $changes[$key] = $value;
            }
        }

        if ($changes === []) {
            return ['ok' => true, 'message' => 'Nothing changed.'];
        }

        $result = $this->client->forClient($client->id)->updateSettings($merchant->simphub_merchant_id, $changes);
        if (! $result['ok']) {
            return $this->fail($result);
        }

        $merchant->forceFill(['settings' => $result['json']])->save();
        AuditLogger::log('TERMINALHUB_SETTINGS_CHANGED', 'client', (string) $client->id, ['changes' => $changes, 'by' => $actor]);

        return ['ok' => true, 'message' => 'Settings saved. Terminals get the change at once.'];
    }

    // ---- Terminals ------------------------------------------------------------------------

    /**
     * The merchant's terminals (GET {m}/terminals), cached briefly; terminal webhooks clear it.
     *
     * @return array{ok: bool, items: list<array>, error: ?string}
     */
    public function terminals(TerminalHubMerchant $merchant, bool $fresh = false): array
    {
        $key = self::terminalsCacheKey($merchant->simphub_merchant_id);
        if (! $fresh && is_array($cached = Cache::get($key))) {
            return $cached;
        }

        $result = $this->client->forClient($merchant->client_id)->terminals($merchant->simphub_merchant_id);
        $list   = [
            'ok'    => $result['ok'],
            'items' => $result['ok'] ? array_values(array_filter((array) ($result['json']['items'] ?? []), 'is_array')) : [],
            'error' => $result['ok'] ? null : $result['error'],
        ];
        if ($result['ok']) {
            Cache::put($key, $list, self::TERMINALS_CACHE_SECONDS);
        }

        return $list;
    }

    /** Active terminals, online ones first (the "Pay on terminal" list). */
    public static function activeTerminals(array $items): array
    {
        $active = array_values(array_filter($items, static fn ($t) => ($t['status'] ?? '') === 'active'));
        usort($active, static fn ($a, $b) => [! ($a['online'] ?? false), (string) ($a['label'] ?? '')] <=> [! ($b['online'] ?? false), (string) ($b['label'] ?? '')]);

        return $active;
    }

    /** Terminals waiting for approval, the newest per serial (any of them works for approve). */
    public static function waitingTerminals(array $items): array
    {
        $bySerial = [];
        foreach ($items as $t) {
            if (($t['status'] ?? '') !== 'pending_approval') {
                continue;
            }
            $serial = (string) ($t['serial'] ?? $t['pos_terminal_id'] ?? '');
            $seen   = $bySerial[$serial] ?? null;
            if ($seen === null || strcmp((string) ($t['last_seen_at'] ?? ''), (string) ($seen['last_seen_at'] ?? '')) >= 0) {
                $bySerial[$serial] = $t;
            }
        }

        return array_values($bySerial);
    }

    public function forgetTerminals(string $smid): void
    {
        Cache::forget(self::terminalsCacheKey($smid));
    }

    private static function terminalsCacheKey(string $smid): string
    {
        return 'terminalhub:cp:terminals:'.$smid;
    }

    public function approveTerminal(TerminalHubMerchant $merchant, string $pos, string $code, string $label, string $actor): array
    {
        $result = $this->client->forClient($merchant->client_id)->approveTerminal($merchant->simphub_merchant_id, $pos, $code, $label, $actor);
        $this->forgetTerminals($merchant->simphub_merchant_id);

        if (! $result['ok']) {
            return $this->fail($result, [
                'confirmation_code_mismatch' => 'That code doesn’t match the one on the terminal. After 5 wrong tries the terminal has to start pairing again.',
                'device_already_enrolled'    => 'This terminal is already active with another code.',
                'terminal_not_active'        => 'This pairing was cancelled (for example after 5 wrong codes) or the terminal was revoked. Wait for the terminal to show a new code.',
            ]);
        }

        AuditLogger::log('TERMINALHUB_TERMINAL_APPROVED', 'client', (string) $merchant->client_id, [
            'pos_terminal_id' => $result['json']['pos_terminal_id'] ?? $pos, 'label' => $label, 'by' => $actor,
        ]);

        return ['ok' => true, 'message' => 'Terminal “'.($result['json']['label'] ?? $label).'” is approved.'];
    }

    public function renameTerminal(TerminalHubMerchant $merchant, string $pos, string $label, string $actor): array
    {
        $result = $this->client->forClient($merchant->client_id)->renameTerminal($merchant->simphub_merchant_id, $pos, $label);
        $this->forgetTerminals($merchant->simphub_merchant_id);
        if (! $result['ok']) {
            return $this->fail($result);
        }
        AuditLogger::log('TERMINALHUB_TERMINAL_RENAMED', 'client', (string) $merchant->client_id, ['pos_terminal_id' => $pos, 'label' => $label, 'by' => $actor]);

        return ['ok' => true, 'message' => 'Terminal renamed to “'.$label.'”.'];
    }

    public function revokeTerminal(TerminalHubMerchant $merchant, string $pos, string $reason, string $actor): array
    {
        $result = $this->client->forClient($merchant->client_id)->revokeTerminal($merchant->simphub_merchant_id, $pos, $reason, $actor);
        $this->forgetTerminals($merchant->simphub_merchant_id);
        if (! $result['ok']) {
            return $this->fail($result);
        }
        AuditLogger::log('TERMINALHUB_TERMINAL_REVOKED', 'client', (string) $merchant->client_id, ['pos_terminal_id' => $pos, 'reason' => $reason, 'by' => $actor]);

        return ['ok' => true, 'message' => 'Terminal revoked. To use it again it must be paired and approved again.'];
    }

    // ---- Pay on terminal ------------------------------------------------------------------

    /**
     * What "Pay on terminal" would send for this invoice, or why it can't. $checkOpen=false skips
     * the open-payment check (the invoice list already knows each invoice's terminal status).
     *
     * @return array{ok: bool, reason: ?string, amount_cents: int, fee_cents: int, total_cents: int}
     */
    public function quote(Client $client, Invoice $invoice, bool $checkOpen = true): array
    {
        $amount = (int) $invoice->amount_cents;
        $reason = match (true) {
            (string) $invoice->pms_client_id !== (string) $client->pms_client_id => 'This invoice belongs to another client.',
            in_array(strtoupper((string) $invoice->status), self::CLOSED_INVOICE_STATUSES, true) => 'This invoice has nothing left to pay.',
            $amount <= 0 => 'This invoice has nothing to pay.',
            strtoupper((string) ($invoice->currency ?: 'USD')) !== 'USD' => 'Terminal payments are in US dollars only.',
            // The terminal settles to the merchant's operating MID; trust money must never land there.
            $invoice->fund_type === 'TRUST' => 'Trust (IOLTA) payments can’t be taken on the terminal.',
            default => $checkOpen ? $this->openPaymentReason($invoice) : null,
        };

        $fee = $reason === null ? app(PaymentCheckoutService::class)->cardPresentFeeCents($invoice, $client, $amount) : 0;

        return ['ok' => $reason === null, 'reason' => $reason, 'amount_cents' => $amount, 'fee_cents' => $fee, 'total_cents' => $amount + $fee];
    }

    /** Why another terminal payment can't start for this invoice, or null. */
    private function openPaymentReason(Invoice $invoice): ?string
    {
        $sales = TerminalHubPayment::query()->where('type', 'sale')->where('invoice_id', $invoice->id)->get();

        if ($sales->contains(fn (TerminalHubPayment $p) => in_array($p->status, self::OPEN_STATUSES, true))) {
            return 'A terminal payment for this invoice is already open.';
        }
        if ($sales->contains(fn (TerminalHubPayment $p) => $p->status === 'approved' && ! $p->voided)) {
            return 'This invoice was already paid on the terminal.';
        }
        if (TerminalHubRequest::query()->where('invoice_id', $invoice->id)->where('kind', TerminalHubRequest::KIND_SALE)->where('status', TerminalHubRequest::STATUS_UNKNOWN)->exists()) {
            return 'The last send was not confirmed. Use “Check again” first.';
        }

        return null;
    }

    /** POST {m}/payments: send this invoice's sale to a terminal (or every terminal when $pos is null). */
    public function sendSale(Client $client, Invoice $invoice, ?string $pos, string $actor): array
    {
        $merchant = TerminalHubMerchant::activeFor($client->id);
        if (! $merchant) {
            return ['ok' => false, 'message' => 'Card payments are not on for this merchant.'];
        }

        $sent = Cache::lock('terminalhub:cp:invoice:'.$invoice->id, 30)->get(function () use ($client, $invoice, $pos, $actor, $merchant) {
            $quote = $this->quote($client, $invoice);
            if (! $quote['ok']) {
                return ['ok' => false, 'message' => $quote['reason']];
            }

            if ($pos !== null) {
                $terminal = collect(self::activeTerminals($this->terminals($merchant, fresh: true)['items']))->firstWhere('pos_terminal_id', $pos);
                if (! $terminal) {
                    return ['ok' => false, 'message' => 'That terminal is not active any more. Pick another one.'];
                }
            }

            $number = trim((string) $invoice->invoice_number);
            $claims = [
                'type' => 'sale', 'smid' => $merchant->simphub_merchant_id, 'mid' => $merchant->mid, 'pos' => $pos,
                'amount_cents' => $quote['amount_cents'], 'fee_cents' => $quote['fee_cents'], 'total_cents' => $quote['total_cents'],
                'currency' => 'USD', 'invoice_id' => (string) $invoice->id, 'original_payment_id' => null,
            ];

            $body = array_filter([
                'type'                   => 'sale',
                'amount_cents'           => $quote['amount_cents'],
                'fee_cents'              => $quote['fee_cents'],
                'total_cents'            => $quote['total_cents'],
                'currency'               => 'USD',
                'target_pos_terminal_id' => $pos,
                'description'            => self::limit($number !== '' ? 'Invoice '.$number : 'Invoice', 60),
                'customer_display_name'  => self::customerName($invoice),
                'external_ref'           => array_filter([
                    'invoice_id'     => (string) $invoice->id,
                    'invoice_number' => $number !== '' ? self::limit($number, 64) : null,
                ], static fn ($v) => $v !== null),
                'instruction'            => $this->client->instruction($claims),
            ], static fn ($v) => $v !== null && $v !== '');

            $request = TerminalHubRequest::query()->create([
                'client_id'              => $client->id,
                'simphub_merchant_id'    => $merchant->simphub_merchant_id,
                'kind'                   => TerminalHubRequest::KIND_SALE,
                'invoice_id'             => $invoice->id,
                'idempotency_key'        => $merchant->simphub_merchant_id.'-sale-'.Str::ulid(),
                'amount_cents'           => $quote['amount_cents'],
                'fee_cents'              => $quote['fee_cents'],
                'total_cents'            => $quote['total_cents'],
                'target_pos_terminal_id' => $pos,
                'status'                 => TerminalHubRequest::STATUS_UNKNOWN, // until TerminalHub answers
                'requested_by'           => $actor,
            ]);

            $outcome = $this->transmit($request, $body);
            AuditLogger::log('TERMINALHUB_SALE_SENT', 'invoice', (string) $invoice->id, [
                'request_id' => $request->id, 'status' => $request->status, 'payment_id' => $request->payment_id,
                'total_cents' => $quote['total_cents'], 'pos' => $pos, 'by' => $actor,
            ]);

            if ($outcome['ok']) {
                $where = $pos !== null ? 'the terminal' : 'every active terminal';

                return ['ok' => true, 'message' => 'Sent '.self::money($quote['total_cents']).' to '.$where.'. The customer can tap their card now.'];
            }

            return $outcome;
        });

        return is_array($sent) ? $sent : ['ok' => false, 'message' => 'This invoice is being sent to a terminal right now.'];
    }

    /** Send an unconfirmed request again: same Idempotency-Key, same body, so it can't run twice. */
    public function retry(TerminalHubRequest $request): array
    {
        if ($request->status !== TerminalHubRequest::STATUS_UNKNOWN || $request->body === null) {
            return ['ok' => false, 'message' => 'Only an unconfirmed send can be checked again.'];
        }

        return $this->transmit($request, $request->bodyArray());
    }

    /** POST {m}/payments/{id}/withdraw: cancel before the customer pays. */
    public function withdraw(Client $client, TerminalHubPayment $payment, string $reason, string $actor): array
    {
        $this->assertOwns($client, $payment);
        $result = $this->client->forClient($client->id)->withdraw($payment->simphub_merchant_id, $payment->payment_id, self::limit($reason, 200), $actor);

        if (! $result['ok']) {
            return $this->fail($result, [
                'not_withdrawable' => 'It can’t be withdrawn any more: the customer is already paying, or it has finished.',
            ]);
        }

        TerminalHubPayment::remember((array) $result['json']);
        AuditLogger::log('TERMINALHUB_PAYMENT_WITHDRAWN', 'invoice', (string) $payment->invoice_id, ['payment_id' => $payment->payment_id, 'by' => $actor]);

        return ['ok' => true, 'message' => 'Payment withdrawn. The terminal dropped it.'];
    }

    /**
     * 5b. The answer to TerminalHub's price call for a sale typed on the terminal. Only a sale
     * for one SimpHub invoice, at that invoice's full amount, is accepted: the fee is worked
     * out here exactly as for "Pay on terminal", and the instruction names this terminal.
     * Anything else is refused, so a typed sale can never pay an invoice in part or land
     * without an invoice to record it against.
     */
    public function adhocQuote(array $call): array
    {
        $refuse = static fn (string $reason) => ['accepted' => false, 'reason' => $reason];

        $smid     = (string) ($call['simphub_merchant_id'] ?? '');
        $merchant = TerminalHubMerchant::query()->where('simphub_merchant_id', $smid)->where('status', TerminalHubMerchant::STATUS_ACTIVE)->first();
        $client   = $merchant ? Client::query()->find($merchant->client_id) : null;
        if (! $merchant || ! $client || ! (($merchant->settings['adhoc_enabled'] ?? false) === true)) {
            return $refuse('adhoc_disabled');
        }

        $amount = $call['amount_cents'] ?? null;
        $number = ltrim(trim((string) ($call['invoice_number'] ?? '')), '#');
        $pos    = is_string($call['pos_terminal_id'] ?? null) ? $call['pos_terminal_id'] : null;
        if (! is_int($amount) || $amount < 1 || $number === '' || $pos === null) {
            return $refuse('invoice_not_found');
        }

        $invoices = Invoice::query()->where('pms_client_id', $client->pms_client_id)->where('invoice_number', $number)
            ->whereNotIn('status', self::CLOSED_INVOICE_STATUSES)->get();
        if ($invoices->count() !== 1) {
            return $refuse('invoice_not_found'); // none, or the same number twice: never guess
        }

        $invoice = $invoices->first();
        $quote   = $this->quote($client, $invoice);
        if (! $quote['ok']) {
            return $refuse('invoice_not_payable');
        }
        if ($amount !== $quote['amount_cents']) {
            return $refuse('amount_mismatch');
        }

        $ref = ['invoice_id' => (string) $invoice->id, 'invoice_number' => self::limit($number, 60)];

        return [
            'accepted'      => true,
            'amount_cents'  => $amount,
            'fee_cents'     => $quote['fee_cents'],
            'total_cents'   => $quote['total_cents'],
            'invoice_match' => 'matched',
            'external_ref'  => $ref,
            'description'   => self::limit('Invoice '.$number.' (typed on terminal)', 60),
            'instruction'   => $this->client->instruction([
                'type' => 'adhoc_sale', 'smid' => $smid, 'mid' => $merchant->mid, 'pos' => $pos,
                'amount_cents' => $amount, 'fee_cents' => $quote['fee_cents'], 'total_cents' => $quote['total_cents'],
                'currency' => 'USD', 'invoice_id' => (string) $invoice->id, 'original_payment_id' => null,
            ]),
        ];
    }

    // ---- Void and refund ------------------------------------------------------------------

    /** POST {m}/payments/{id}/void: cancel an approved sale the same day, on the terminal that took it. */
    public function void(Client $client, TerminalHubPayment $sale, string $reason, string $actor): array
    {
        $this->assertOwns($client, $sale);
        if ($sale->type !== 'sale' || $sale->status !== 'approved' || $sale->voided || $sale->refunded_cents > 0) {
            return ['ok' => false, 'message' => 'Only an approved sale with nothing refunded can be voided.'];
        }
        if ($this->openFollowUp($sale)) {
            return ['ok' => false, 'message' => 'A void or refund for this sale is already in progress.'];
        }

        $merchant = TerminalHubMerchant::query()->where('client_id', $client->id)->first();
        $data     = $sale->payment();
        $claims   = [
            'type' => 'void', 'smid' => $sale->simphub_merchant_id, 'mid' => (string) $merchant?->mid,
            'pos' => $data['target_pos_terminal_id'] ?? null,
            'amount_cents' => $sale->amount_cents, 'fee_cents' => $sale->fee_cents, 'total_cents' => $sale->total_cents,
            'currency' => $sale->currency, 'invoice_id' => $data['external_ref']['invoice_id'] ?? null, 'original_payment_id' => $sale->payment_id,
        ];

        $request = TerminalHubRequest::query()->create([
            'client_id'              => $client->id,
            'simphub_merchant_id'    => $sale->simphub_merchant_id,
            'kind'                   => TerminalHubRequest::KIND_VOID,
            'invoice_id'             => self::invoiceUuid($sale->invoice_id),
            'original_payment_id'    => $sale->payment_id,
            'idempotency_key'        => $sale->simphub_merchant_id.'-void-'.Str::ulid(),
            'amount_cents'           => $sale->amount_cents,
            'fee_cents'              => $sale->fee_cents,
            'total_cents'            => $sale->total_cents,
            'target_pos_terminal_id' => $claims['pos'],
            'reason'                 => self::limit($reason, 200),
            'status'                 => TerminalHubRequest::STATUS_UNKNOWN,
            'requested_by'           => $actor,
        ]);

        $outcome = $this->transmit($request, [
            'reason' => self::limit($reason, 200), 'requested_by' => $actor, 'instruction' => $this->client->instruction($claims),
        ]);
        AuditLogger::log('TERMINALHUB_VOID_SENT', 'invoice', (string) $sale->invoice_id, ['sale' => $sale->payment_id, 'status' => $request->status, 'by' => $actor]);

        return $outcome['ok']
            ? ['ok' => true, 'message' => 'Void sent to the terminal that took the sale. If the processor refuses (batch closed), SimpHub will offer a refund.']
            : $outcome;
    }

    /**
     * Step 1 of a refund: one person asks for it. Nothing is sent until a different person
     * approves it. $totalCents is what goes back to the card; the fee part is proportional.
     */
    public function requestRefund(Client $client, TerminalHubPayment $sale, int $totalCents, ?string $pos, string $reason, string $actor): array
    {
        $this->assertOwns($client, $sale);
        if ($sale->type !== 'sale' || $sale->status !== 'approved' || $sale->voided) {
            return ['ok' => false, 'message' => 'Only an approved sale can be refunded.'];
        }
        if ($this->openFollowUp($sale)) {
            return ['ok' => false, 'message' => 'A void or refund for this sale is already waiting or in progress.'];
        }

        $refundable = $this->refundableCents($sale);
        if ($totalCents < 1 || $totalCents > $refundable) {
            return ['ok' => false, 'message' => 'The refund must be between $0.01 and '.self::money($refundable).' (what was charged, less earlier refunds).'];
        }

        $fee = $sale->total_cents > 0 ? intdiv($sale->fee_cents * $totalCents + intdiv($sale->total_cents, 2), $sale->total_cents) : 0;
        $fee = min($fee, $totalCents);

        TerminalHubRequest::query()->create([
            'client_id'              => $client->id,
            'simphub_merchant_id'    => $sale->simphub_merchant_id,
            'kind'                   => TerminalHubRequest::KIND_REFUND,
            'invoice_id'             => self::invoiceUuid($sale->invoice_id),
            'original_payment_id'    => $sale->payment_id,
            'idempotency_key'        => $sale->simphub_merchant_id.'-refund-'.Str::ulid(),
            'amount_cents'           => $totalCents - $fee,
            'fee_cents'              => $fee,
            'total_cents'            => $totalCents,
            'target_pos_terminal_id' => $pos,
            'reason'                 => self::limit($reason, 200),
            'status'                 => TerminalHubRequest::STATUS_AWAITING_APPROVAL,
            'requested_by'           => $actor,
        ]);
        AuditLogger::log('TERMINALHUB_REFUND_REQUESTED', 'invoice', (string) $sale->invoice_id, ['sale' => $sale->payment_id, 'total_cents' => $totalCents, 'by' => $actor]);

        return ['ok' => true, 'message' => 'Refund of '.self::money($totalCents).' is waiting for a second person to approve it.'];
    }

    /** Step 2 of a refund: a different person approves, and it goes to the terminal. */
    public function approveRefund(Client $client, TerminalHubRequest $request, string $actor): array
    {
        abort_unless($request->client_id === $client->id && $request->kind === TerminalHubRequest::KIND_REFUND, 404);
        if ($request->status !== TerminalHubRequest::STATUS_AWAITING_APPROVAL) {
            return ['ok' => false, 'message' => 'This refund is not waiting for approval.'];
        }
        if ($request->requested_by === $actor) {
            return ['ok' => false, 'message' => 'A refund needs two different people: someone other than the person who asked for it must approve it.'];
        }

        $sale = TerminalHubPayment::query()->where('payment_id', $request->original_payment_id)->firstOrFail();
        if ($request->total_cents > $this->refundableCents($sale)) {
            return ['ok' => false, 'message' => 'The sale no longer has '.self::money($request->total_cents).' left to refund.'];
        }

        $merchant = TerminalHubMerchant::query()->where('client_id', $client->id)->first();
        $data     = $sale->payment();
        $pos      = $request->target_pos_terminal_id ?: ($data['target_pos_terminal_id'] ?? null);
        $claims   = [
            'type' => 'refund', 'smid' => $sale->simphub_merchant_id, 'mid' => (string) $merchant?->mid, 'pos' => $pos,
            'amount_cents' => $request->amount_cents, 'fee_cents' => $request->fee_cents, 'total_cents' => $request->total_cents,
            'currency' => $sale->currency, 'invoice_id' => $data['external_ref']['invoice_id'] ?? null, 'original_payment_id' => $sale->payment_id,
        ];

        $request->forceFill(['approved_by' => $actor, 'status' => TerminalHubRequest::STATUS_UNKNOWN])->save();
        $outcome = $this->transmit($request, array_filter([
            'amount_cents'           => $request->amount_cents,
            'fee_cents'              => $request->fee_cents,
            'total_cents'            => $request->total_cents,
            'target_pos_terminal_id' => $request->target_pos_terminal_id,
            'reason'                 => $request->reason ?: 'Refund',
            'requested_by'           => $request->requested_by,
            'approved_by'            => $actor,
            'instruction'            => $this->client->instruction($claims),
        ], static fn ($v) => $v !== null));
        AuditLogger::log('TERMINALHUB_REFUND_SENT', 'invoice', (string) $sale->invoice_id, ['sale' => $sale->payment_id, 'status' => $request->status, 'approved_by' => $actor]);

        return $outcome['ok']
            ? ['ok' => true, 'message' => 'Refund sent. The customer taps the same card on the terminal.']
            : $outcome;
    }

    public function cancelRefund(Client $client, TerminalHubRequest $request, string $actor): array
    {
        abort_unless($request->client_id === $client->id && $request->kind === TerminalHubRequest::KIND_REFUND, 404);
        if ($request->status !== TerminalHubRequest::STATUS_AWAITING_APPROVAL) {
            return ['ok' => false, 'message' => 'This refund is not waiting for approval.'];
        }
        $request->forceFill(['status' => TerminalHubRequest::STATUS_CANCELLED, 'error' => 'Cancelled by '.$actor])->save();

        return ['ok' => true, 'message' => 'Refund request cancelled.'];
    }

    public function refundableCents(TerminalHubPayment $sale): int
    {
        return max(0, (int) ($sale->amount_charged_cents ?? $sale->total_cents) - (int) $sale->refunded_cents);
    }

    /** A void or refund for this sale is waiting, unconfirmed, or still open in TerminalHub. */
    private function openFollowUp(TerminalHubPayment $sale): bool
    {
        return TerminalHubRequest::query()->where('original_payment_id', $sale->payment_id)
            ->whereIn('status', [TerminalHubRequest::STATUS_AWAITING_APPROVAL, TerminalHubRequest::STATUS_UNKNOWN])->exists()
            || TerminalHubPayment::query()->where('original_payment_id', $sale->payment_id)->whereIn('status', self::OPEN_STATUSES)->exists();
    }

    // ---- Needs checking -------------------------------------------------------------------

    /**
     * POST {m}/payments/{id}/resolve for a pending_review payment.
     * $charged: ['amount_charged_cents' => int, 'card_last4' => '4242', 'auth_code' => 'A12B3'] or null for "not charged".
     */
    public function resolve(Client $client, TerminalHubPayment $payment, ?array $charged, string $note, string $actor): array
    {
        $this->assertOwns($client, $payment);
        if ($payment->status !== 'pending_review') {
            return ['ok' => false, 'message' => 'Only a payment waiting for checking can be resolved.'];
        }

        $body = $charged === null
            ? ['outcome' => 'not_charged', 'note' => self::limit($note, 200), 'resolved_by' => $actor]
            : ['outcome' => 'approved', 'amount_charged_cents' => (int) $charged['amount_charged_cents'], 'card_last4' => (string) $charged['card_last4'],
                'auth_code' => (string) $charged['auth_code'], 'note' => self::limit($note, 200), 'resolved_by' => $actor];

        $result = $this->client->forClient($client->id)->resolvePayment($payment->simphub_merchant_id, $payment->payment_id, $body);
        if (! $result['ok']) {
            return $this->fail($result, ['not_in_review' => 'This payment is no longer waiting for checking.']);
        }

        $row = TerminalHubPayment::remember((array) $result['json']) ?? $payment->refresh();
        AuditLogger::log('TERMINALHUB_PAYMENT_RESOLVED', 'invoice', (string) $payment->invoice_id, ['payment_id' => $payment->payment_id, 'outcome' => $body['outcome'], 'by' => $actor]);
        $this->record($row);

        return ['ok' => true, 'message' => $charged === null ? 'Marked as not charged.' : 'Marked as charged.'];
    }

    /** POST {m}/payments/{id}/acknowledge: clear every flag on a payment that needs review. */
    public function acknowledge(Client $client, TerminalHubPayment $payment, string $note, string $actor): array
    {
        $this->assertOwns($client, $payment);
        if (! $payment->needs_review) {
            return ['ok' => false, 'message' => 'This payment has no flags to acknowledge.'];
        }

        $result = $this->client->forClient($client->id)->acknowledgePayment($payment->simphub_merchant_id, $payment->payment_id, [
            'flags' => array_values((array) $payment->review_flags), 'note' => self::limit($note, 200), 'acknowledged_by' => $actor,
        ]);
        if (! $result['ok']) {
            return $this->fail($result, ['not_flagged' => 'This payment is no longer flagged.']);
        }

        $row = TerminalHubPayment::remember((array) $result['json']) ?? $payment->refresh();
        AuditLogger::log('TERMINALHUB_PAYMENT_ACKNOWLEDGED', 'invoice', (string) $payment->invoice_id, ['payment_id' => $payment->payment_id, 'flags' => $payment->review_flags, 'by' => $actor]);
        $this->record($row);

        return ['ok' => true, 'message' => 'Flags acknowledged.'.($row->status === 'approved' ? ' The payment is recorded now.' : '')];
    }

    // ---- Recording in SimpHub (and from there in the PMS) ---------------------------------

    /**
     * Records an approved payment once (by payment id) as a SimpHub transaction, at the amount
     * actually charged. A sale pays its invoice and goes to the PMS through PaymentApproved,
     * like an online card payment; a void or refund is recorded against the sale's transaction,
     * like a refund made in SimpHub. Does nothing while the payment needs review.
     *
     * @return ?string what was recorded ('sale' | 'void' | 'refund'), or null
     */
    public function record(?TerminalHubPayment $payment): ?string
    {
        if (! $payment || $payment->status !== 'approved' || $payment->needs_review || $payment->transaction_id !== null) {
            return null;
        }

        $approvedTxnId = null;
        $kind = DB::transaction(function () use ($payment, &$approvedTxnId) {
            $row = TerminalHubPayment::query()->whereKey($payment->id)->lockForUpdate()->first();
            if (! $row || $row->status !== 'approved' || $row->needs_review || $row->transaction_id !== null) {
                return null;
            }

            $client = $row->client_id ? Client::query()->find($row->client_id) : null;
            if (! $client) {
                return null;
            }

            return $row->type === 'sale'
                ? $this->recordSale($row, $client, $approvedTxnId)
                : $this->recordReversal($row, $client);
        });

        // After commit, so the PMS sync and emails see the transaction.
        if ($approvedTxnId !== null) {
            $txn = Transaction::query()->find($approvedTxnId);
            event(new PaymentApproved((string) $approvedTxnId, ['invoice_id' => $txn?->invoice_id, 'payment_session_id' => $txn?->payment_session_id]));
        }

        return $kind;
    }

    private function recordSale(TerminalHubPayment $row, Client $client, ?string &$approvedTxnId): ?string
    {
        $invoice = self::invoiceUuid($row->invoice_id)
            ? Invoice::query()->whereKey($row->invoice_id)->where('pms_client_id', $client->pms_client_id)->first()
            : null;
        if (! $invoice) {
            // A sale typed on the terminal with no matching invoice: nothing to pay in SimpHub.
            return null;
        }

        $data     = $row->payment();
        $charged  = (int) ($row->amount_charged_cents ?? $row->total_cents);
        $merchant = TerminalHubMerchant::query()->where('client_id', $client->id)->first();
        $session  = PaymentSession::query()->where('invoice_id', $invoice->id)->latest('created_at')->first();

        $transaction = Transaction::query()->create([
            'payment_session_id' => $session?->id,
            'invoice_id'         => $invoice->id,
            'routing_rule_id'    => null,
            'gateway'            => self::GATEWAY,
            'mid'                => (string) ($merchant?->mid ?? ''),
            'processor_id'       => null,
            // QuickBooks' PaymentRefNum takes 21 characters: the processor's id fits, a payment id may not.
            'gateway_txn_id'     => self::reference($data['approved']['processor_transaction_id'] ?? null, $row->payment_id),
            'gateway_token'      => $row->payment_id,
            'status'             => 'CAPTURED',
            'transaction_type'   => 'debit',
            'fund_type'          => $invoice->fund_type ?: 'OPERATING',
            'amount_cents'       => $charged,
            'fee_cents'          => min((int) $row->fee_cents, $charged),
            'currency'           => $row->currency ?: 'USD',
            'gateway_response'   => self::cardSafe($data),
        ]);

        $row->forceFill(['transaction_id' => $transaction->id, 'recorded_at' => now()])->save();
        $invoice->forceFill(['status' => 'PAID', 'pms_sync_status' => 'SYNCED'])->save();
        if ($session) {
            PaymentLinkClosure::close($session, PaymentLinkClosure::PAID_VIA_SIMPHUB);
        }

        AuditLogger::log('PAYMENT_APPROVED', 'transaction', $transaction->id, [
            'source' => 'terminalhub', 'payment_id' => $row->payment_id, 'invoice_id' => $invoice->id,
            'amount_charged_cents' => $charged, 'card' => trim(($data['approved']['card_brand'] ?? '').' '.($data['approved']['card_last4'] ?? '')),
        ]);

        $approvedTxnId = $transaction->id;

        return 'sale';
    }

    private function recordReversal(TerminalHubPayment $row, Client $client): ?string
    {
        $sale    = TerminalHubPayment::query()->where('payment_id', $row->original_payment_id)->first();
        $saleTxn = $sale?->transaction_id ? Transaction::query()->find($sale->transaction_id) : null;
        if (! $saleTxn) {
            return null; // the sale was never recorded in SimpHub, so there is nothing to reverse
        }

        $amount = (int) ($row->amount_charged_cents ?? $row->total_cents);
        $credit = Transaction::query()->create([
            'payment_session_id'    => $saleTxn->payment_session_id,
            'invoice_id'            => $saleTxn->invoice_id,
            'routing_rule_id'       => null,
            'gateway'               => self::GATEWAY,
            'mid'                   => $saleTxn->mid,
            'gateway_txn_id'        => self::reference($row->payment()['approved']['processor_transaction_id'] ?? null, $row->payment_id),
            'gateway_token'         => $row->payment_id,
            'status'                => 'REFUNDED',
            'fund_type'             => $saleTxn->fund_type,
            'amount_cents'          => $amount,
            'currency'              => $saleTxn->currency,
            'transaction_type'      => 'credit',
            'parent_transaction_id' => $saleTxn->id,
            'gateway_response'      => self::cardSafe($row->payment()),
        ]);
        $row->forceFill(['transaction_id' => $credit->id, 'recorded_at' => now()])->save();

        $refundedSoFar = (int) Transaction::query()->where('parent_transaction_id', $saleTxn->id)->where('transaction_type', 'credit')->sum('amount_cents');
        if ($saleTxn->invoice_id && $refundedSoFar >= (int) $saleTxn->amount_cents) {
            Invoice::query()->whereKey($saleTxn->invoice_id)->update(['status' => 'REFUNDED']);
        }

        AuditLogger::log('REFUND_PROCESSED', 'transaction', $credit->id, [
            'source' => 'terminalhub', 'kind' => $row->type, 'payment_id' => $row->payment_id,
            'original_transaction_id' => $saleTxn->id, 'amount_cents' => $amount,
        ]);

        return $row->type;
    }

    // ---- Shared ---------------------------------------------------------------------------

    /**
     * Sends a stored create and keeps what happened on the request row. A 2xx answer is the new
     * payment object; an unconfirmed one leaves the row "unknown" to be sent again unchanged.
     */
    private function transmit(TerminalHubRequest $request, array $body): array
    {
        $request->forceFill(['body' => json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)])->save();

        $result = $this->client->forClient($request->client_id)->resend(
            $request->kind, $request->simphub_merchant_id, $request->original_payment_id, $body, $request->idempotency_key,
        );

        if ($result['ok'] && is_array($result['json'])) {
            $payment = TerminalHubPayment::remember($result['json']);
            $request->forceFill([
                'status' => TerminalHubRequest::STATUS_SENT, 'payment_id' => $result['json']['payment_id'] ?? null, 'error' => null,
            ])->save();
            if ($payment && $payment->last_event === null) {
                $payment->forceFill(['last_event' => 'created'])->save();
            }

            return ['ok' => true, 'message' => 'Sent.'];
        }

        $request->forceFill([
            'status' => $result['outcome'] === CardPresentClient::OUTCOME_UNKNOWN ? TerminalHubRequest::STATUS_UNKNOWN : TerminalHubRequest::STATUS_FAILED,
            'error'  => mb_substr((string) $result['error'], 0, 2000),
        ])->save();

        return $this->fail($result, [
            'invoice_has_open_payment'      => 'TerminalHub already has an open payment for this invoice.',
            'terminal_not_active'           => 'That terminal is not active. Pick another one.',
            'no_active_terminal'            => 'This merchant has no active terminal. Approve a terminal first.',
            'original_not_eligible'         => 'This sale can’t be voided'.(($result['details']['reason'] ?? null) === 'amount_mismatch' ? ': it charged a different amount than its total, so use a refund.' : (($result['details']['reason'] ?? null) === 'mid_changed' ? ': the merchant’s MID changed since the sale.' : '.')),
            'original_terminal_unavailable' => 'The terminal that took the sale is not available.',
            'refund_exceeds_refundable'     => 'That is more than is left to refund on this sale.',
            'refund_cap_reached'            => 'The merchant’s daily refund limit is reached.',
            'totals_do_not_add_up'          => 'Amount and fee don’t add up to the total.',
        ]);
    }

    /** A screen result from a refused call, using our wording for known codes. */
    private function fail(array $result, array $messages = []): array
    {
        $message = ($result['code'] !== null && isset($messages[$result['code']]))
            ? $messages[$result['code']]
            : (string) ($result['error'] ?? 'TerminalHub did not accept the request.');

        if ($result['outcome'] === CardPresentClient::OUTCOME_UNKNOWN) {
            $message = 'Not confirmed: '.$result['error'];
        }

        return ['ok' => false, 'message' => $message, 'unknown' => $result['outcome'] === CardPresentClient::OUTCOME_UNKNOWN];
    }

    private function assertOwns(Client $client, TerminalHubPayment $payment): void
    {
        abort_unless($payment->client_id === $client->id, 404);
    }

    private function storeMerchant(Client $client, string $smid, string $mid, array $json, string $actor): TerminalHubMerchant
    {
        return TerminalHubMerchant::query()->updateOrCreate(['client_id' => $client->id], [
            'simphub_merchant_id' => $smid,
            'mid'                 => $mid,
            'status'              => ($json['status'] ?? 'active') === 'active' ? TerminalHubMerchant::STATUS_ACTIVE : TerminalHubMerchant::STATUS_DISABLED,
            'mid_last4'           => $json['mid_last4'] ?? substr($mid, -4),
            'settings'            => $json['settings'] ?? null,
            'enabled_by'          => $actor,
            'enabled_at'          => now(),
            'disabled_at'         => null,
        ]);
    }

    /** The customer's name for the terminal screen (40 characters), or null. */
    private static function customerName(Invoice $invoice): ?string
    {
        $customer = (array) $invoice->customer;
        $name     = trim((string) ($customer['name'] ?? $customer['display_name'] ?? $customer['DisplayName'] ?? ''));
        // Digits-only text could look like a card number to TerminalHub (pan_detected).
        $name = preg_replace('/\d{6,}/', '', $name) ?? '';

        return $name !== '' ? self::limit($name, 40) : null;
    }

    private static function reference(mixed $processorId, string $paymentId): string
    {
        $processorId = is_scalar($processorId) ? trim((string) $processorId) : '';

        return $processorId !== '' ? mb_substr($processorId, 0, 21) : mb_substr($paymentId, 0, 21);
    }

    /** The payment object without anything that isn't needed later (it never holds a card number). */
    private static function cardSafe(array $payment): array
    {
        unset($payment['instruction']);

        return $payment;
    }

    private static function invoiceUuid(?string $id): ?string
    {
        return $id !== null && Str::isUuid($id) ? $id : null;
    }

    public static function limit(string $text, int $max): string
    {
        return mb_substr(trim($text), 0, $max);
    }

    public static function money(int $cents): string
    {
        return '$'.number_format($cents / 100, 2);
    }
}
