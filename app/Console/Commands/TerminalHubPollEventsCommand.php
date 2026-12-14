<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Modules\Inbound\Jobs\ProcessTerminalHubEventJob;
use Modules\Inbound\Models\TerminalHubEvent;
use Modules\Inbound\Services\CardPresent\CardPresentClient;
use Modules\Inbound\Services\CardPresent\CardPresentEvents;

/**
 * Safety net for TerminalHub webhooks (developer guide 5a): reads GET /v1/cp/events after
 * the last event seen here, stores each new one exactly like a webhook (deduped by id), and
 * retries events whose handling failed. Runs every few minutes from the scheduler.
 */
class TerminalHubPollEventsCommand extends Command
{
    protected $signature = 'terminalhub:poll-events {--pages=20 : Most pages of 100 events to read in one run}';

    protected $description = 'Catch up on TerminalHub card-present events and retry failed ones';

    public const CURSOR_KEY = 'terminalhub:cp:events-after';

    public function handle(CardPresentClient $client, CardPresentEvents $events): int
    {
        if (! $client->config()->isConfigured()) {
            $this->line('TerminalHub card payments are not set up; nothing to do.');

            return self::SUCCESS;
        }

        $after = Cache::get(self::CURSOR_KEY);
        $new   = 0;

        for ($page = 0; $page < max(1, (int) $this->option('pages')); $page++) {
            $result = $client->events(is_string($after) ? $after : null);

            // Our saved cursor is not one TerminalHub knows (new client, reset sandbox):
            // start again from the oldest event it keeps; duplicates are skipped.
            if (($result['details']['reason'] ?? null) === 'after_unknown') {
                Cache::forget(self::CURSOR_KEY);
                $after = null;
                $result = $client->events();
            }

            if (! $result['ok'] || ! is_array($result['json']['items'] ?? null)) {
                $this->error('Could not read TerminalHub events: '.($result['error'] ?? 'unknown error'));

                return self::FAILURE;
            }

            foreach ($result['json']['items'] as $item) {
                if (is_array($item) && ($row = $events->record($item, TerminalHubEvent::SOURCE_POLL))) {
                    $events->dispatch($row, afterResponse: false);
                    $new++;
                }
            }

            $next = $result['json']['next_after'] ?? null;
            if (is_string($next) && $next !== '') {
                $after = $next;
                Cache::forever(self::CURSOR_KEY, $after);
            }
            if (($result['json']['has_more'] ?? false) !== true) {
                break;
            }
        }

        // Retry events whose read-back failed (TerminalHub was down, an answer didn't verify…).
        $retried = 0;
        TerminalHubEvent::query()
            ->where('status', TerminalHubEvent::STATUS_FAILED)
            ->where('attempts', '<', ProcessTerminalHubEventJob::MAX_ATTEMPTS)
            ->where('created_at', '>=', now()->subDays(3))
            ->orderBy('id')
            ->limit(100)
            ->get()
            ->each(function (TerminalHubEvent $event) use ($events, &$retried) {
                $events->dispatch($event, afterResponse: false);
                $retried++;
            });

        $this->info("TerminalHub events: {$new} new, {$retried} retried.");

        return self::SUCCESS;
    }
}
