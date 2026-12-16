<?php

namespace Modules\Inbound\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A TerminalHub provisioning request sent for a client from the admin panel. */
class TerminalProvisioning extends Model
{
    use HasUuids;

    public const STATUS_SUCCESS = 'success';

    public const STATUS_FAILED = 'failed';

    /** TerminalHub didn't confirm the result (timeout, 409 in progress, 502 NEXGO unknown): resend the same key. */
    public const STATUS_UNKNOWN = 'unknown';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'merchant'    => 'array',
            'terminals'   => 'array',
            'response'    => 'array',
            'http_status' => 'integer',
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function unconfirmed(): bool
    {
        return $this->status === self::STATUS_UNKNOWN;
    }

    /** The same request (merchant and terminals) as this one, so its key may be reused. */
    public function sameRequestAs(string $externalRef, array $merchant, array $terminals): bool
    {
        return (string) $this->external_ref === $externalRef
            && (array) $this->merchant == $merchant
            && (array) $this->terminals == $terminals;
    }

    public function succeeded(): bool
    {
        return $this->status === self::STATUS_SUCCESS;
    }
}
