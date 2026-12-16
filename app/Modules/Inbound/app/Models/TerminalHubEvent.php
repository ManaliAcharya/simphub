<?php

namespace Modules\Inbound\Models;

use Illuminate\Database\Eloquent\Model;

/** One TerminalHub card-present event (webhook or caught up from GET /v1/cp/events). */
class TerminalHubEvent extends Model
{
    public const SOURCE_WEBHOOK = 'webhook';

    public const SOURCE_POLL = 'poll';

    public const STATUS_RECEIVED = 'received';

    public const STATUS_PROCESSED = 'processed';

    public const STATUS_FAILED = 'failed';

    protected $table = 'terminalhub_events';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'event_created_at' => 'datetime',
            'processed_at'     => 'datetime',
            'attempts'         => 'integer',
        ];
    }

    /** The event as TerminalHub sent it. */
    public function body(): array
    {
        $decoded = json_decode((string) $this->payload, true);

        return is_array($decoded) ? $decoded : [];
    }
}
