<?php

namespace Modules\Inbound\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A sale, void or refund SimpHub sent to TerminalHub (or, for a refund, is holding until a
 * second person approves it). body is the exact JSON sent, so an unconfirmed send goes out
 * again with the same Idempotency-Key and body.
 */
class TerminalHubRequest extends Model
{
    public const KIND_SALE = 'sale';

    public const KIND_VOID = 'void';

    public const KIND_REFUND = 'refund';

    public const STATUS_AWAITING_APPROVAL = 'awaiting_approval';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    /** TerminalHub's answer never arrived or couldn't be trusted: send again with the same key. */
    public const STATUS_UNKNOWN = 'unknown';

    public const STATUS_CANCELLED = 'cancelled';

    protected $table = 'terminalhub_requests';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'fee_cents'    => 'integer',
            'total_cents'  => 'integer',
        ];
    }

    /** @return array<string, mixed> */
    public function bodyArray(): array
    {
        $decoded = json_decode((string) $this->body, true);

        return is_array($decoded) ? $decoded : [];
    }
}
