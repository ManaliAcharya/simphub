<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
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

        config(['services.terminalhub' => ['base_url' => self::BASE, 'token' => 'test-token', 'timeout' => 5]]);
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
        Http::fake([self::BASE.'/v1/provisioning' => Http::response(['id' => 'prov_1', 'status' => 'created'], 201)]);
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
        Http::fake([self::BASE.'/v1/provisioning' => Http::response(['message' => 'Invalid merchant', 'errors' => ['merchant.merchantNo' => ['Unknown MID']]], 422)]);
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
        Http::fake([self::BASE.'/v1/provisioning' => Http::sequence()->push('down', 503)->push(['ok' => true], 200)]);
        $client = $this->client();
        $admin  = $this->user(UserRole::Admin);

        $this->actingAs($admin)->from(route('inbound.clients.terminals', $client->id))
            ->post(route('inbound.clients.terminals.provision', $client->id), $this->validForm('key-retry'))
            ->assertSessionHasInput('idempotency_key', 'key-retry');

        $this->actingAs($admin)
            ->post(route('inbound.clients.terminals.provision', $client->id), $this->validForm('key-retry'))
            ->assertSessionHas('success');

        // Same key both times, and one row that ends up provisioned.
        Http::assertSentCount(2);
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
        config(['services.terminalhub.token' => null]);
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
