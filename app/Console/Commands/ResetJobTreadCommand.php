<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Modules\Inbound\Models\JobTreadConnection;
use Modules\Inbound\Services\JobTreadApiClient;
use Modules\Inbound\Services\JobTreadConnectionService;
use Throwable;

/**
 * Clean slate before a client (HEP) connects their JobTread grant key again:
 *  1. lists every SimpHub webhook in the client's JobTread organization (any environment's,
 *     matched by the /api/v1/inbound/webhooks/jobtread path) and deletes them;
 *  2. disconnects every JobTread connection in THIS environment (grant key removed, the
 *     webhook it registered deleted). The client records and their invoices are kept.
 *
 * Dry run by default; --force does it. Run it on each environment (staging, production).
 * Only webhooks pointing at SimpHub are touched: other JobTread webhooks are listed, never deleted.
 */
class ResetJobTreadCommand extends Command
{
    private const WEBHOOK_PATH = '/api/v1/inbound/webhooks/jobtread';

    protected $signature = 'jobtread:reset
        {--force : Actually delete; without it, only shows what would be deleted}
        {--key : No connection here? Prompt (hidden) for the grant key to find and delete leftover webhooks}';

    protected $description = 'Remove every JobTread grant key in this environment and delete SimpHub webhooks in the client\'s JobTread.';

    public function handle(JobTreadApiClient $api, JobTreadConnectionService $connections): int
    {
        $force = (bool) $this->option('force');

        $this->line('Environment: '.app()->environment().' | '.config('app.url'));
        $this->line($force ? '<fg=red>FORCE: changes will be made.</>' : '<fg=yellow>DRY RUN: nothing is changed. Add --force to delete.</>');
        $this->newLine();

        $rows = JobTreadConnection::query()
            ->where('provider', JobTreadConnection::PROVIDER)
            ->orderBy('created_at')
            ->get();

        $this->table(
            ['Connection id', 'SimpHub client (pms_client_id)', 'JobTread organization', 'Webhook id (ours)', 'Connected'],
            $rows->map(fn (JobTreadConnection $c) => [
                $c->id,
                $c->pms_client_id,
                trim(($c->organizationId() ?? '-').' '.(Arr::get((array) $c->meta, 'organization_name', ''))),
                Arr::get((array) $c->meta, 'webhook_id') ?: '-',
                optional($c->created_at)->toDateTimeString(),
            ])->all()
        );

        if ($rows->isEmpty()) {
            $this->line('No JobTread grant key is saved in this environment.');
        }

        // 1. Webhooks in each JobTread organization, read with a saved key (or one typed in).
        $scanned = [];

        foreach ($rows as $connection) {
            $orgId = $connection->organizationId();

            if (! $orgId || isset($scanned[$orgId])) {
                continue;
            }

            $scanned[$orgId] = true;
            $this->cleanWebhooks(
                $orgId,
                fn (array $query) => $api->query($connection, $query),
                $force,
            );
        }

        if ($this->option('key')) {
            $key = trim((string) $this->secret('Grant key (hidden, not saved)'));

            if ($key !== '') {
                try {
                    foreach ($api->organizationsForKey($key) as $org) {
                        if (isset($scanned[$org['id']])) {
                            continue;
                        }

                        $scanned[$org['id']] = true;
                        $this->cleanWebhooks($org['id'], fn (array $query) => $api->queryWithKey($key, $query), $force);
                    }
                } catch (Throwable $e) {
                    $this->components->error('The grant key was rejected: '.$e->getMessage());
                }
            }
        } elseif ($rows->isEmpty()) {
            $this->line('To also check HEP\'s JobTread for leftover webhooks, run again with --key.');
        }

        // 2. Remove the grant keys (disconnect also deletes the webhook it registered).
        $this->newLine();

        foreach ($rows as $connection) {
            if (! $force) {
                $this->line("Would disconnect {$connection->pms_client_id} (grant key removed).");

                continue;
            }

            $connections->disconnect($connection);
            $this->components->info("Disconnected {$connection->pms_client_id}: grant key removed.");
        }

        $this->newLine();
        $this->line($force
            ? 'Done. Next: set the JOBTREAD_* flags in .env, run php artisan config:clear (or config:cache) and queue:restart, then connect the grant key.'
            : 'Dry run finished. Run again with --force to make these changes.');

        return self::SUCCESS;
    }

    /** @param callable(array): array $run */
    private function cleanWebhooks(string $orgId, callable $run, bool $force): void
    {
        $this->newLine();
        $this->components->info("JobTread organization {$orgId}: webhooks");

        try {
            $data = $run([
                'organization' => [
                    '$'        => ['id' => $orgId],
                    'id'       => [],
                    'name'     => [],
                    'webhooks' => [
                        '$'     => ['size' => 100],
                        'nodes' => ['id' => [], 'url' => []],
                    ],
                ],
            ]);
        } catch (Throwable $e) {
            $this->components->warn('Could not list webhooks: '.$e->getMessage());
            $this->line('Our own webhook ids above are still deleted when the connection is removed.');

            return;
        }

        $webhooks = (array) Arr::get($data, 'organization.webhooks.nodes', []);

        if ($webhooks === []) {
            $this->line('No webhooks in '.(Arr::get($data, 'organization.name') ?: $orgId).'.');

            return;
        }

        foreach ($webhooks as $webhook) {
            $id   = (string) ($webhook['id'] ?? '');
            $url  = (string) ($webhook['url'] ?? '');
            $ours = str_contains((string) parse_url($url, PHP_URL_PATH), self::WEBHOOK_PATH);
            // Never print the token in the URL.
            $shown = strtok($url, '?') ?: $url;

            if (! $ours) {
                $this->line("  keep    {$id}  {$shown}  (not SimpHub)");

                continue;
            }

            if (! $force) {
                $this->line("  delete  {$id}  {$shown}  (would delete)");

                continue;
            }

            try {
                $run(['deleteWebhook' => ['$' => ['id' => $id]]]);
                $this->line("  <fg=green>deleted</> {$id}  {$shown}");
            } catch (Throwable $e) {
                $this->line("  <fg=red>failed</>  {$id}  {$shown}: ".$e->getMessage());
            }
        }
    }
}
