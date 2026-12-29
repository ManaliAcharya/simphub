<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Inbound\Models\JobTreadConnection;
use Tests\TestCase;

/** jobtread:reset removes the grant keys here and SimpHub's webhooks in JobTread, nothing else. */
class JobTreadResetCommandTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array> */
    private array $queries = [];

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.jobtread.api_url', 'https://api.jobtread.test/pave');
        config()->set('services.jobtread.min_request_interval_ms', 0);

        Http::fake(function (HttpRequest $request) {
            $query = (array) ($request->data()['query'] ?? []);
            $this->queries[] = $query;

            if (isset($query['organization'])) {
                return Http::response(['organization' => ['id' => 'org-1', 'name' => 'HEP', 'webhooks' => ['nodes' => [
                    ['id' => 'wh-staging', 'url' => 'https://staging.simphub.test/api/v1/inbound/webhooks/jobtread?pms_client_id=a&token=secret'],
                    ['id' => 'wh-prod', 'url' => 'https://simphub.test/api/v1/inbound/webhooks/jobtread?pms_client_id=b&token=secret'],
                    ['id' => 'wh-other', 'url' => 'https://zapier.test/hooks/123'],
                ]]]]);
            }

            return Http::response(['deleteWebhook' => []]);
        });

        JobTreadConnection::query()->create([
            'provider'       => 'jobtread',
            'pms_client_id'  => (string) Str::uuid(),
            'access_token'   => 'grant-key',
            'webhook_secret' => Str::random(48),
            'meta'           => ['organization_id' => 'org-1', 'organization_name' => 'HEP', 'webhook_id' => 'wh-staging'],
        ]);
    }

    public function test_dry_run_changes_nothing(): void
    {
        $this->artisan('jobtread:reset')->assertSuccessful();

        $this->assertSame([], $this->deleted());
        $this->assertSame(1, JobTreadConnection::query()->count());
    }

    public function test_force_deletes_simphub_webhooks_and_the_grant_key_but_keeps_other_webhooks(): void
    {
        $this->artisan('jobtread:reset', ['--force' => true])
            ->doesntExpectOutputToContain('secret')
            ->assertSuccessful();

        $this->assertEqualsCanonicalizing(['wh-staging', 'wh-prod'], array_unique($this->deleted()));
        $this->assertNotContains('wh-other', $this->deleted());
        $this->assertSame(0, JobTreadConnection::query()->count());
    }

    /** @return list<string> */
    private function deleted(): array
    {
        return array_values(array_map(
            fn (array $q) => (string) $q['deleteWebhook']['$']['id'],
            array_filter($this->queries, fn (array $q) => isset($q['deleteWebhook'])),
        ));
    }
}
