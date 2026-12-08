<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Inbound\Models\Client;
use Modules\Inbound\Models\TerminalProvisioning;
use Tests\TestCase;

/** Admin panel > Clients > Manage Terminals: provisions terminals in TerminalHub. */
class TerminalHubProvisioningTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://terminalhub.test';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.terminalhub' => ['base_url' => self::BASE, 'client_id' => 'simphub-id', 'client_secret' => 'simphub-secret', 'timeout' => 5]]);
        Cache::flush();
    }

    /** TerminalHub's token endpoint, plus the given provisioning response(s). */
    private function fakeTerminalHub($provisioning, string $token = 'test-token'): void
    {
        Http::fake([
            self::BASE.'/oauth/token'     => Http::response(['access_token' => $token, 'token_type' => 'Bearer', 'expires_in' => 3600]),
            self::BASE.'/v1/provisioning' => $provisioning,
        ]);
    }

    private function provisioningRequests(): array
    {
        return Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/v1/provisioning'))->values()->all();
    }

    public function test_token_comes_from_client_credentials_and_is_reused(): void
    {
        $this->fakeTerminalHub(Http::response(['ok' => true], 201));
        $client = $this->client();
        $admin  = $this->user(UserRole::Admin);

        $this->actingAs($admin)->post(route('inbound.clients.terminals.provision', $client->id), $this->validForm('k1'))->assertSessionHas('success');
        $this->actingAs($admin)->post(route('inbound.clients.terminals.provision', $client->id), $this->validForm('k2'))->assertSessionHas('success');

        $tokenRequests = Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/oauth/token'));
        $this->assertCount(1, $tokenRequests, 'The token is cached between calls.');

        [$request] = $tokenRequests->first();
        $this->assertSame('POST', $request->method());
        $this->assertTrue($request->hasHeader('Authorization', 'Basic '.base64_encode('simphub-id:simphub-secret')));
        $this->assertSame('client_credentials', $request['grant_type']);
        $this->assertCount(2, $this->provisioningRequests());
    }

    public function test_an_expired_token_is_renewed_and_the_same_request_sent_again(): void
    {
        Http::fake([
            self::BASE.'/oauth/token'     => Http::sequence()
                ->push(['access_token' => 'old-token', 'expires_in' => 3600])
                ->push(['access_token' => 'new-token', 'expires_in' => 3600]),
            self::BASE.'/v1/provisioning' => Http::sequence()
                ->push(['message' => 'Token expired'], 401)
                ->push(['ok' => true], 201),
        ]);
        $client = $this->client();

        $this->actingAs($this->user(UserRole::Admin))
            ->post(route('inbound.clients.terminals.provision', $client->id), $this->validForm('key-renew'))
            ->assertSessionHas('success');

        $sent = $this->provisioningRequests();
        $this->assertCount(2, $sent);
        $this->assertTrue($sent[0][0]->hasHeader('Authorization', 'Bearer old-token'));
        $this->assertTrue($sent[1][0]->hasHeader('Authorization', 'Bearer new-token'));
        $this->assertTrue($sent[1][0]->hasHeader('Idempotency-Key', 'key-renew'));
        $this->assertTrue(TerminalProvisioning::query()->sole()->succeeded());
    }

    public function test_wrong_client_credentials_explain_and_send_nothing(): void
    {
        Http::fake([self::BASE.'/oauth/token' => Http::response(['error' => 'invalid_client'], 401)]);
        $client = $this->client();

        $this->actingAs($this->user(UserRole::Admin))
            ->from(route('inbound.clients.terminals', $client->id))
            ->post(route('inbound.clients.terminals.provision', $client->id), $this->validForm('key-auth'))
            ->assertSessionHas('error', "TerminalHub did not accept SimpHub's client ID and secret. Check TERMINALHUB_CLIENT_ID and TERMINALHUB_CLIENT_SECRET.");

        $this->assertSame([], $this->provisioningRequests());
        $this->assertSame(TerminalProvisioning::STATUS_FAILED, TerminalProvisioning::query()->sole()->status);
    }

    public function test_client_list_links_to_manage_terminals(): void
    {
        $client = $this->client();

        $this->actingAs($this->user(UserRole::Admin))
            ->get(route('inbound.clients.index'))
            ->assertOk()
            ->assertSee(route('inbound.clients.terminals', $client->id), false)
            ->assertSee('Manage Terminals');
    }

    public function test_page_prefills_merchant_from_the_client(): void
    {
        $client = $this->client(['cash_discount_details' => ['phone' => '+15550100', 'city' => 'Austin', 'zip' => '73301', 'address' => '1 Main St']]);

        $this->actingAs($this->user(UserRole::Admin))
            ->get(route('inbound.clients.terminals', $client->id))
            ->assertOk()
            ->assertSee('value="Corner Cafe"', false)
            ->assertSee('value="+15550100"', false)
            ->assertSee('value="Austin"', false)
            ->assertSee('value="73301"', false);
    }

    public function test_provision_posts_the_client_merchant_and_terminals(): void
    {
        $this->fakeTerminalHub(Http::response(['id' => 'prov_1', 'status' => 'created'], 201));
        $client = $this->client();

        $this->actingAs($this->user(UserRole::Admin))
            ->post(route('inbound.clients.terminals.provision', $client->id), [
                'idempotency_key' => 'key-123',
                'merchant'        => ['merchantNo' => '844696990190', 'name' => 'Corner Cafe', 'email' => 'pat@example.com', 'address' => '1 Main St', 'city' => ' Austin '],
                'terminals'       => [['terminalNo' => 'T0001', 'sn' => 'FAKEN96000001'], ['terminalNo' => 'T0002', 'sn' => '']],
            ])
            ->assertRedirect(route('inbound.clients.terminals', $client->id))
            ->assertSessionHas('success', '2 terminals provisioned in TerminalHub.');

        Http::assertSent(function (HttpRequest $request) use ($client) {
            return $request->url() === self::BASE.'/v1/provisioning'
                && $request->method() === 'POST'
                && $request->hasHeader('Authorization', 'Bearer test-token')
                && $request->hasHeader('Idempotency-Key', 'key-123')
                && $request['externalRef'] === $client->pms_client_id
                && $request['merchant'] === [
                    'merchantNo' => '844696990190', 'name' => 'Corner Cafe', 'email' => 'pat@example.com',
                    'city' => 'Austin', 'address' => '1 Main St', 'registerAddress' => '1 Main St',
                ]
                && $request['terminals'] === [['terminalNo' => 'T0001', 'sn' => 'FAKEN96000001'], ['terminalNo' => 'T0002']];
        });

        $row = TerminalProvisioning::query()->sole();
        $this->assertTrue($row->succeeded());
        $this->assertSame($client->id, $row->client_id);
        $this->assertSame(201, $row->http_status);
    }

    public function test_rejected_request_shows_the_reason_and_needs_a_new_key(): void
    {
        $this->fakeTerminalHub(Http::response(['message' => 'Invalid merchant', 'errors' => ['merchant.merchantNo' => ['Unknown MID']]], 422));
        $client = $this->client();

        $response = $this->actingAs($this->user(UserRole::Admin))
            ->from(route('inbound.clients.terminals', $client->id))
            ->post(route('inbound.clients.terminals.provision', $client->id), $this->validForm('key-422'));

        $response->assertRedirect(route('inbound.clients.terminals', $client->id))
            ->assertSessionHas('error', 'TerminalHub returned 422: Invalid merchant merchant.merchantNo: Unknown MID')
            ->assertSessionMissing('_old_input.idempotency_key');

        $this->assertSame(TerminalProvisioning::STATUS_FAILED, TerminalProvisioning::query()->sole()->status);
    }

    public function test_server_error_keeps_the_key_so_a_retry_cannot_provision_twice(): void
    {
        $this->fakeTerminalHub(Http::sequence()->push('down', 503)->push(['ok' => true], 200));
        $client = $this->client();
        $admin  = $this->user(UserRole::Admin);

        $this->actingAs($admin)->from(route('inbound.clients.terminals', $client->id))
            ->post(route('inbound.clients.terminals.provision', $client->id), $this->validForm('key-retry'))
            ->assertSessionHasInput('idempotency_key', 'key-retry');

        $this->actingAs($admin)
            ->post(route('inbound.clients.terminals.provision', $client->id), $this->validForm('key-retry'))
            ->assertSessionHas('success');

        // Same key both times, and one row that ends up provisioned.
        $this->assertCount(2, $this->provisioningRequests());
        $this->assertTrue(TerminalProvisioning::query()->sole()->succeeded());
    }

    public function test_validation_requires_mid_name_and_a_terminal_number(): void
    {
        Http::fake();
        $client = $this->client();

        $this->actingAs($this->user(UserRole::Admin))
            ->post(route('inbound.clients.terminals.provision', $client->id), [
                'idempotency_key' => 'k',
                'merchant'        => ['merchantNo' => '', 'name' => ''],
                'terminals'       => [['terminalNo' => '', 'sn' => 'SN1'], ['terminalNo' => 'T1', 'sn' => 'sn1']],
            ])
            ->assertSessionHasErrors(['merchant.merchantNo', 'merchant.name', 'terminals.0.terminalNo', 'terminals.1.sn']);

        Http::assertNothingSent();
    }

    public function test_not_configured_sends_nothing(): void
    {
        config(['services.terminalhub.client_secret' => null]);
        Http::fake();
        $client = $this->client();

        $this->actingAs($this->user(UserRole::Admin))
            ->post(route('inbound.clients.terminals.provision', $client->id), $this->validForm('k'))
            ->assertSessionHas('error');

        Http::assertNothingSent();
    }

    public function test_agent_can_only_manage_their_own_clients(): void
    {
        $agent = $this->user(UserRole::Agent);
        $mine  = $this->client(['agent_id' => $agent->id]);
        $other = $this->client();

        $this->actingAs($agent)->get(route('inbound.clients.terminals', $mine->id))->assertOk();
        $this->actingAs($agent)->get(route('inbound.clients.terminals', $other->id))->assertNotFound();
        $this->actingAs($agent)->post(route('inbound.clients.terminals.provision', $other->id), $this->validForm('k'))->assertNotFound();
    }

    public function test_guest_is_sent_to_login(): void
    {
        $this->get(route('inbound.clients.terminals', $this->client()->id))->assertRedirect();
    }

    // --- Helpers --------------------------------------------------------------------------

    private function validForm(string $key): array
    {
        return [
            'idempotency_key' => $key,
            'merchant'        => ['merchantNo' => '844696990190', 'name' => 'Corner Cafe'],
            'terminals'       => [['terminalNo' => 'T0001', 'sn' => 'FAKEN96000001']],
        ];
    }

    private function user(UserRole $role): User
    {
        return User::query()->forceCreate([
            'name'     => ucfirst($role->value).' '.Str::random(4),
            'email'    => Str::random(8).'@example.com',
            'password' => 'password',
            'role'     => $role,
        ]);
    }

    private function client(array $attributes = []): Client
    {
        return Client::query()->forceCreate(array_merge([
            'id'            => (string) Str::uuid(),
            'pms_client_id' => (string) Str::uuid(),
            'client_name'   => 'Corner Cafe',
            'client_pms'    => 'CLIO',
        ], $attributes));
    }
}
