<?php

namespace Modules\Inbound\Models;

use Illuminate\Database\Eloquent\Model;

/** A client whose TerminalHub card payments were turned on (PUT {m}) or off (DELETE {m}). */
class TerminalHubMerchant extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_DISABLED = 'disabled';

    protected $table = 'terminalhub_merchants';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'settings'    => 'array',
            'enabled_at'  => 'datetime',
            'disabled_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public static function activeFor(string $clientId): ?self
    {
        return self::query()->where('client_id', $clientId)->where('status', self::STATUS_ACTIVE)->first();
    }
}
