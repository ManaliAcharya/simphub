<?php

namespace Modules\Inbound\Services\CardPresent;

use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Modules\Inbound\Jobs\ProcessTerminalHubEventJob;
use Modules\Inbound\Models\TerminalHubEvent;

/**
 * One way in for TerminalHub events, whether pushed (webhook) or caught up (GET /v1/cp/events):
 * stored once by event id, then handled by ProcessTerminalHubEventJob, which reads the
 * payment back from TerminalHub before anything is acted on.
 */
class CardPresentEvents
{
    /**
     * Stores the event unless its id was seen before. Returns the new row, or null for a
     * repeat (which must still be answered 200).
     */
    public function record(array $event, string $source): ?TerminalHubEvent
    {
        $id = (string) ($event['id'] ?? '');
        if ($id === '' || strlen($id) > 64) {
            return null;
        }
        if (TerminalHubEvent::query()->where('event_id', $id)->exists()) {
            return null;
        }

        $smid    = is_string($event['simphub_merchant_id'] ?? null) ? $event['simphub_merchant_id'] : null;
        $payment = $event['data']['payment']['payment_id'] ?? null;

        try {
            return TerminalHubEvent::query()->create([
                'event_id'            => $id,
                'type'                => mb_substr((string) ($event['type'] ?? ''), 0, 60),
                'simphub_merchant_id' => $smid !== null ? mb_substr($smid, 0, 80) : null,
                'client_id'           => $smid !== null ? CardPresentConfig::clientIdFor($smid) : null,
                'payment_id'          => is_string($payment) ? mb_substr($payment, 0, 64) : null,
                'source'              => $source,
                'status'              => TerminalHubEvent::STATUS_RECEIVED,
                'payload'             => json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'event_created_at'    => self::time($event['created_at'] ?? null),
            ]);
        } catch (QueryException $e) {
            // The same event arrived twice at once: the unique index kept one.
            if (TerminalHubEvent::query()->where('event_id', $id)->exists()) {
                return null;
            }

            throw $e;
        }
    }

    /**
     * Queues the event's handling. With a sync queue (production) it runs after the answer
     * is sent, so TerminalHub still gets its 200 within 10 seconds.
     */
    public function dispatch(TerminalHubEvent $event, bool $afterResponse = true): void
    {
        if ($afterResponse && config('queue.default') === 'sync') {
            ProcessTerminalHubEventJob::dispatchAfterResponse($event->id);

            return;
        }

        ProcessTerminalHubEventJob::dispatch($event->id);
    }

    private static function time(mixed $value): ?Carbon
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
