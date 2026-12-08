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

    public function succeeded(): bool
    {
        return $this->status === self::STATUS_SUCCESS;
    }
}
