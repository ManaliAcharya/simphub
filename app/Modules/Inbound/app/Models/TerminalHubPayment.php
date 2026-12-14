<?php

namespace Modules\Inbound\Models;

use Illuminate\Database\Eloquent\Model;

/** A card-present payment as last read back from TerminalHub (never from a webhook body). */
class TerminalHubPayment extends Model
{
    protected $table = 'terminalhub_payments';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'amount_cents'         => 'integer',
            'fee_cents'            => 'integer',
            'total_cents'          => 'integer',
            'amount_charged_cents' => 'integer',
            'refunded_cents'       => 'integer',
            'voided'               => 'boolean',
            'needs_review'         => 'boolean',
            'review_flags'         => 'array',
            'sequence'             => 'integer',
        ];
    }

    /** The full payment object. */
    public function payment(): array
    {
        $decoded = json_decode((string) $this->data, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Stores TerminalHub's payment object unless we already hold a newer sequence.
     * Returns the row, or null when $payment was older than what we have.
     */
    public static function remember(array $payment): ?self
    {
        $id = (string) ($payment['payment_id'] ?? '');
        if ($id === '') {
            return null;
        }

        $sequence = (int) ($payment['sequence'] ?? 0);
        $existing = self::query()->where('payment_id', $id)->first();
        if ($existing && $existing->sequence > $sequence) {
            return null;
        }

        $smid = (string) ($payment['simphub_merchant_id'] ?? '');

        return self::query()->updateOrCreate(['payment_id' => $id], [
            'simphub_merchant_id'  => $smid,
            'client_id'            => \Modules\Inbound\Services\CardPresent\CardPresentConfig::clientIdFor($smid),
            'type'                 => (string) ($payment['type'] ?? ''),
            'origin'               => $payment['origin'] ?? null,
            'status'               => (string) ($payment['status'] ?? ''),
            'status_reason'        => $payment['status_reason'] ?? null,
            'original_payment_id'  => $payment['original_payment_id'] ?? null,
            'invoice_id'           => isset($payment['external_ref']['invoice_id']) ? (string) $payment['external_ref']['invoice_id'] : null,
            'amount_cents'         => (int) ($payment['amount_cents'] ?? 0),
            'fee_cents'            => (int) ($payment['fee_cents'] ?? 0),
            'total_cents'          => (int) ($payment['total_cents'] ?? 0),
            'amount_charged_cents' => isset($payment['approved']['amount_charged_cents']) ? (int) $payment['approved']['amount_charged_cents'] : null,
            'refunded_cents'       => (int) ($payment['refunded_cents'] ?? 0),
            'currency'             => (string) ($payment['currency'] ?? 'USD'),
            'voided'               => (bool) ($payment['voided'] ?? false),
            'needs_review'         => (bool) ($payment['needs_review'] ?? false),
            'review_flags'         => array_values((array) ($payment['review_flags'] ?? [])),
            'sequence'             => $sequence,
            'data'                 => json_encode($payment, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]);
    }
}
