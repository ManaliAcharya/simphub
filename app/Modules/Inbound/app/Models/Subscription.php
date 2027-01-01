<?php

namespace Modules\Inbound\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Subscription extends Model
{
    public const STATUS_PENDING_PAYMENT = 'pending_payment';
    public const STATUS_ACTIVE          = 'active';
    public const STATUS_CANCELLED       = 'cancelled';

    public const CYCLE_MONTHLY = 'monthly';

    /** FluidPay card auto-pay (autopay_status). */
    public const AUTOPAY_ACTIVE    = 'active';
    public const AUTOPAY_FAILED    = 'failed';
    public const AUTOPAY_CANCELLED = 'cancelled';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'amount_cents'    => 'integer',
            'next_billing_on' => 'date',
            'last_billed_at'  => 'datetime',
            'activated_at'    => 'datetime',
            'cancelled_at'    => 'datetime',
            'effective_date'  => 'date',
            'autopay_amount_cents' => 'integer',
            'autopay_fee_cents'    => 'integer',
            'autopay_consented_at' => 'datetime',
            'autopay_started_at'   => 'datetime',
            'autopay_synced_at'    => 'datetime',
            'setup_sent_at'        => 'datetime',
            'setup_completed_at'   => 'datetime',
            'terms_agreed_at'      => 'datetime',
        ];
    }

    /** Subscriptions that still bill: awaiting first payment or active. */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', [self::STATUS_PENDING_PAYMENT, self::STATUS_ACTIVE]);
    }

    public function isCancelled(): bool
    {
        return $this->status === self::STATUS_CANCELLED;
    }

    /** FluidPay charges this subscription's saved card every month; no monthly link is sent. */
    public function isAutopayActive(): bool
    {
        return $this->autopay_status === self::AUTOPAY_ACTIVE && (string) $this->gateway_subscription_id !== '';
    }

    /** A card setup link is out and the customer has not completed it yet. */
    public function isAwaitingCardSetup(): bool
    {
        return ! $this->isCancelled() && (string) $this->setup_token !== '' && ! $this->setup_completed_at;
    }

    /** E.g. "Visa •••• 1111", or null when no card is saved. */
    public function cardLabel(): ?string
    {
        if (! $this->card_last4) {
            return null;
        }

        return trim(ucfirst((string) $this->card_brand).' •••• '.$this->card_last4);
    }

    public function amountDecimal(): float
    {
        return round($this->amount_cents / 100, 2);
    }
}
