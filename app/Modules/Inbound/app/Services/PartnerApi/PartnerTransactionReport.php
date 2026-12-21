<?php

namespace Modules\Inbound\Services\PartnerApi;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Modules\Billing\Models\Transaction;
use Modules\Inbound\Models\Client;
use Modules\Inbound\Services\CardPresent\CardPresentPayments;

/**
 * GET /api/v1/clients/{client_id}/transactions: one client's transactions for a period
 * (from+to, month or year, read in the client's time zone), newest first, with totals for
 * the whole period. Never returns tokens, raw gateway answers, card or bank numbers,
 * cardholder names or billing addresses.
 */
class PartnerTransactionReport
{
    public const PARAMETERS = ['from', 'to', 'month', 'year', 'status', 'type', 'method', 'channel', 'page', 'pageSize'];

    /** At most this many days in a from/to range (both ends included). */
    public const MAX_RANGE_DAYS = 366;

    public function __construct(private readonly PartnerApiConfig $config) {}

    /**
     * @param  array<string, mixed>  $rawQuery
     *
     * @throws PartnerApiException
     */
    public function run(Client $client, array $rawQuery): array
    {
        $query = PartnerApiQuery::strict($rawQuery, self::PARAMETERS);
        $tz    = $this->config->timezoneFor($client);

        [$from, $to]     = $this->period($query, $tz);
        $filters         = $this->filters($query);
        [$page, $size]   = PartnerApiQuery::paging($query);

        $base = $this->base($client, $from, $to, $filters);

        $total = (clone $base)->count();
        $rows  = (clone $base)
            ->with(['invoice:id,invoice_number,external_invoice_id', 'paymentSession:id,payment_method'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->forPage($page, $size)
            ->get();

        return [
            'client'  => ['client_id' => (string) $client->id, 'name' => (string) $client->client_name],
            'period'  => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'timezone' => $tz],
            'summary' => $this->summary($base, $total),
            'items'   => $rows->map(fn (Transaction $t) => $this->item($t, $tz))->all(),
        ] + PartnerApiQuery::pageBlock($page, $size, $total);
    }

    /**
     * Exactly one of from+to, month or year. Returns the first and last day, in $tz.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function period(array $query, string $tz): array
    {
        $given = array_values(array_intersect(['from', 'to', 'month', 'year'], array_keys($query)));
        $how   = 'Send exactly one of from+to (YYYY-MM-DD), month (YYYY-MM) or year (YYYY).';

        if ($given === ['from', 'to']) {
            $from = $this->day($query['from'], $tz);
            $to   = $this->day($query['to'], $tz);
            if (! $from || ! $to) {
                throw new PartnerApiException(422, 'invalid_period', 'from and to must be real dates as YYYY-MM-DD.', ['given' => $given]);
            }
            if ($from->gt($to)) {
                throw new PartnerApiException(422, 'invalid_period', 'from must not be after to.');
            }
            // Rounded: across a DST change two midnights are not a whole number of days apart.
            if ((int) round(abs($from->diffInDays($to))) + 1 > self::MAX_RANGE_DAYS) {
                throw new PartnerApiException(422, 'invalid_period', 'A from/to range may cover at most '.self::MAX_RANGE_DAYS.' days.', ['max_days' => self::MAX_RANGE_DAYS]);
            }

            return [$from, $to];
        }

        if ($given === ['month']) {
            if (! preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $query['month'], $m) || ! $this->sensibleYear((int) $m[1])) {
                throw new PartnerApiException(422, 'invalid_period', 'month must be YYYY-MM.');
            }
            $first = CarbonImmutable::create((int) $m[1], (int) $m[2], 1, 0, 0, 0, $tz);

            return [$first, $first->endOfMonth()->startOfDay()];
        }

        if ($given === ['year']) {
            if (! preg_match('/^\d{4}$/', $query['year']) || ! $this->sensibleYear((int) $query['year'])) {
                throw new PartnerApiException(422, 'invalid_period', 'year must be YYYY.');
            }
            $first = CarbonImmutable::create((int) $query['year'], 1, 1, 0, 0, 0, $tz);

            return [$first, $first->endOfYear()->startOfDay()];
        }

        throw new PartnerApiException(422, 'invalid_period', $how, ['given' => $given]);
    }

    private function day(string $value, string $tz): ?CarbonImmutable
    {
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || ! $this->sensibleYear((int) $m[1])) {
            return null;
        }

        return CarbonImmutable::create((int) $m[1], (int) $m[2], (int) $m[3], 0, 0, 0, $tz);
    }

    private function sensibleYear(int $year): bool
    {
        return $year >= 2000 && $year <= 2100;
    }

    /** @return array{status: ?string, type: ?string, method: ?string, channel: ?string} */
    private function filters(array $query): array
    {
        $issues = [];
        $status = isset($query['status']) ? strtoupper($query['status']) : null;
        if ($status !== null && ! preg_match('/^[A-Z_]{1,30}$/', $status)) {
            $issues[] = ['field' => 'status', 'problem' => 'must be a status such as CAPTURED'];
        }
        $choices = ['type' => ['payment', 'refund'], 'method' => ['card', 'ach'], 'channel' => ['online', 'terminal']];
        $out     = ['status' => $status];
        foreach ($choices as $field => $allowed) {
            $value = isset($query[$field]) ? strtolower($query[$field]) : null;
            if ($value !== null && ! in_array($value, $allowed, true)) {
                $issues[] = ['field' => $field, 'problem' => 'must be '.implode(' or ', $allowed)];
            }
            $out[$field] = $value;
        }
        if ($issues !== []) {
            throw new PartnerApiException(400, 'invalid_request', 'The query string is not valid.', ['issues' => $issues]);
        }

        return $out;
    }

    private function base(Client $client, CarbonImmutable $from, CarbonImmutable $to, array $filters): Builder
    {
        $appTz    = (string) config('app.timezone', 'UTC');
        $terminal = CardPresentPayments::GATEWAY;

        return Transaction::query()
            ->whereHas('invoice', fn (Builder $q) => $q->where('pms_client_id', $client->pms_client_id))
            ->whereBetween('created_at', [
                $from->startOfDay()->setTimezone($appTz)->toDateTimeString(),
                $to->endOfDay()->setTimezone($appTz)->toDateTimeString(),
            ])
            ->when($filters['status'], fn (Builder $q, string $s) => $q->where('status', $s))
            ->when($filters['type'], fn (Builder $q, string $t) => $q->where('transaction_type', $t === 'refund' ? 'credit' : 'debit'))
            ->when($filters['channel'] === 'terminal', fn (Builder $q) => $q->where('gateway', $terminal))
            ->when($filters['channel'] === 'online', fn (Builder $q) => $q->where('gateway', '!=', $terminal))
            ->when($filters['method'] === 'card', fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->where('gateway', $terminal)
                ->orWhereHas('paymentSession', fn (Builder $s) => $s->where('payment_method', 'CARD'))))
            ->when($filters['method'] === 'ach', fn (Builder $q) => $q
                ->where('gateway', '!=', $terminal)
                ->whereHas('paymentSession', fn (Builder $s) => $s->where('payment_method', 'ACH')));
    }

    /**
     * Totals over the whole period and filters, not just this page. Payments and fees count
     * captured charges; refunds count completed refunds; net = payments - refunds - fees.
     */
    private function summary(Builder $base, int $count): array
    {
        $payments   = (int) (clone $base)->where('transaction_type', 'debit')->where('status', 'CAPTURED')->sum('amount_cents');
        $fees       = (int) (clone $base)->where('transaction_type', 'debit')->where('status', 'CAPTURED')->sum('fee_cents');
        $refunds    = (int) (clone $base)->where('transaction_type', 'credit')->where('status', 'REFUNDED')->sum('amount_cents');
        $currencies = (clone $base)->distinct()->pluck('currency')->map(fn ($c) => strtoupper((string) $c))->unique()->values();

        return [
            'count'          => $count,
            'payments_cents' => $payments,
            'refunds_cents'  => $refunds,
            'fees_cents'     => $fees,
            'net_cents'      => $payments - $refunds - $fees,
            // One currency for every row, or null when the period mixes currencies.
            'currency'       => $currencies->count() > 1 ? null : ($currencies->first() ?: 'USD'),
        ];
    }

    private function item(Transaction $t, string $tz): array
    {
        $terminal = $t->gateway === CardPresentPayments::GATEWAY;
        $method   = $terminal ? 'card' : (match (strtoupper((string) $t->paymentSession?->payment_method)) {
            'CARD'  => 'card',
            'ACH'   => 'ach',
            default => null,
        });
        [$brand, $last4] = $terminal ? $this->card((array) $t->gateway_response) : [null, null];

        return [
            'transaction_id'        => (string) $t->id,
            'gateway_txn_id'        => $t->gateway_txn_id !== null ? (string) $t->gateway_txn_id : null,
            'type'                  => $t->transaction_type === 'credit' ? 'refund' : 'payment',
            'status'                => (string) $t->status,
            'method'                => $method,
            'channel'               => $terminal ? 'terminal' : 'online',
            'gateway'               => (string) $t->gateway,
            'amount_cents'          => (int) $t->amount_cents,
            'fee_cents'             => (int) $t->fee_cents,
            'currency'              => strtoupper((string) $t->currency),
            'card_brand'            => $brand,
            'card_last4'            => $last4,
            'invoice_number'        => $t->invoice?->invoice_number !== null ? (string) $t->invoice->invoice_number : null,
            'external_invoice_id'   => $t->invoice?->external_invoice_id !== null ? (string) $t->invoice->external_invoice_id : null,
            'parent_transaction_id' => $t->parent_transaction_id ? (string) $t->parent_transaction_id : null,
            'ach'                   => ($method === 'ach' || $t->settlement_status !== null) ? [
                'settlement_status' => $t->settlement_status,
                'settled_at'        => $this->time($t->settled_at, $tz),
                'returned_at'       => $this->time($t->returned_at, $tz),
                'return_code'       => $t->return_code,
                'return_reason'     => $t->return_reason,
            ] : null,
            'created_at'            => $this->time($t->created_at, $tz),
            'settled_at'            => $this->time($t->settled_at, $tz),
        ];
    }

    /** Brand and last 4 from a card-present payment, only when they look like what they claim. */
    private function card(array $payment): array
    {
        $approved = is_array($payment['approved'] ?? null) ? $payment['approved'] : [];
        $brand    = is_string($approved['card_brand'] ?? null) && preg_match('/^[A-Za-z_ ]{1,20}$/', $approved['card_brand']) ? strtolower($approved['card_brand']) : null;
        $last4    = is_string($approved['card_last4'] ?? null) && preg_match('/^\d{4}$/', $approved['card_last4']) ? $approved['card_last4'] : null;

        return [$brand, $last4];
    }

    private function time(mixed $value, string $tz): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return CarbonImmutable::parse($value, (string) config('app.timezone', 'UTC'))->setTimezone($tz)->toIso8601String();
    }
}
