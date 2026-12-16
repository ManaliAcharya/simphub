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
        // No test may reach a real TerminalHub: every call must be faked.
        Http::preventStrayRequests();
    }

    /** TerminalHub's token endpoint, an empty device list, plus the given provisioning response(s). */
    private function fakeTerminalHub($provisioning, string $token = 'test-token', array $devices = []): void
    {
        Http::fake([
            self::BASE.'/oauth/token'     => Http::response(['access_token' => $token, 'token_type' => 'Bearer', 'expires_in' => 3600]),
            self::BASE.'/v1/provisioning' => $provisioning,
            self::BASE.'/v1/devices*'     => $this->devicePage($devices),
            self::BASE.'/v1/merchants/*'  => Http::response(['page' => 1, 'pageSize' => 100, 'total' => 0, 'totalPages' => 1, 'items' => []]),
        ]);
    }

    /** One page of GET /v1/devices, shaped like TerminalHub's spec. */
    private function devicePage(array $items, int $page = 1, int $totalPages = 1)
    {
        return Http::response([
            'page' => $page, 'pageSize' => 100, 'total' => count($items), 'totalPages' => $totalPages,
            'items' => array_map(fn ($d) => array_merge([
                'sn' => null, 'model' => 'N96', 'modelId' => 1, 'online' => true, 'lastHeartbeatAt' => null, 'activatedAt' => null,
                'merchantNo' => null, 'merchantName' => null, 'terminalNo' => null, 'otaVersion' => null,
            ], $d), $items),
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

        $this->actingAs($admin)->post(route('inbound.clients.terminals.provision', $client->id), $this->validForm('key-00001'))->assertSessionHas('success');
        $this->actingAs($admin)->post(route('inbound.clients.terminals.provision', $client->id), $this->validForm('key-00002'))->assertSessionHas('success');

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
        $this->fakeTerminalHub(Http::response([], 500));
        $client = $this->client(['cash_discount_details' => ['phone' => '+15550100', 'city' => 'Austin', 'zip' => '73301', 'address' => '1 Main St']]);

        $this->actingAs($this->user(UserRole::Admin))
            ->get(route('inbound.clients.terminals', $client->id))
            ->assertOk()
            ->assertSee('value="Corner Cafe"', false)
            ->assertSee('value="+15550100"', false)
            ->assertSee('value="Austin"', false)
            ->assertSee('value="73301"', false);
    }

    public function test_mid_is_entered_by_the_admin_and_never_prefilled(): void
    {
        $this->fakeTerminalHub(Http::response(['status' => 'completed'], 200));
        $client = $this->client();
        $admin  = $this->user(UserRole::Admin);

        $this->actingAs($admin)->get(route('inbound.clients.terminals', $client->id))
            ->assertOk()
            ->assertSee('name="merchant[merchantNo]" value=""', false)
            ->assertDontSee($client->pms_client_id.'" readonly', false);

        // Not even from the last provisioning: the admin types it from the VAR sheet each time.
        $this->actingAs($admin)->post(route('inbound.clients.terminals.provision', $client->id), $this->validForm('key-mid-0001'))->assertSessionHas('success');
        $this->actingAs($admin)->get(route('inbound.clients.terminals', $client->id))
            ->assertSee('name="merchant[merchantNo]" value=""', false)
            ->assertSee('value="Corner Cafe"', false);
    }

    public function test_provision_posts_the_client_merchant_and_terminals(): void
    {
        $this->fakeTerminalHub(Http::response(['id' => 'prov_1', 'status' => 'completed'], 201));
        $client = $this->client();

        $this->actingAs($this->user(UserRole::Admin))
            ->post(route('inbound.clients.terminals.provision', $client->id), [
                'idempotency_key' => 'key-00123',
                'merchant'        => ['merchantNo' => '844696990190', 'name' => 'Corner Cafe', 'email' => 'pat@example.com', 'address' => '1 Main St', 'city' => ' Austin '],
                'terminals'       => [['terminalNo' => 'T0001', 'sn' => 'FAKEN96000001'], ['terminalNo' => 'T0002', 'sn' => '']],
            ])
            ->assertRedirect(route('inbound.clients.terminals', $client->id))
            ->assertSessionHas('success', '2 terminals provisioned in TerminalHub.');

        Http::assertSent(function (HttpRequest $request) use ($client) {
            return $request->url() === self::BASE.'/v1/provisioning'
                && $request->method() === 'POST'
                && $request->hasHeader('Authorization', 'Bearer test-token')
                && $request->hasHeader('Idempotency-Key', 'key-00123')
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
            ->post(route('inbound.clients.terminals.provision', $client->id), $this->validForm('key-00422'));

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
                'idempotency_key' => 'key-0000k',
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
            ->post(route('inbound.clients.terminals.provision', $client->id), $this->validForm('key-0000k'))
            ->assertSessionHas('error');

        Http::assertNothingSent();
    }

    public function test_agent_can_only_manage_their_own_clients(): void
    {
        $this->fakeTerminalHub(Http::response([], 500));
        $agent = $this->user(UserRole::Agent);
        $mine  = $this->client(['agent_id' => $agent->id]);
        $other = $this->client();

        $this->actingAs($agent)->get(route('inbound.clients.terminals', $mine->id))->assertOk();
        $this->actingAs($agent)->get(route('inbound.clients.terminals', $other->id))->assertNotFound();
        $this->actingAs($agent)->post(route('inbound.clients.terminals.provision', $other->id), $this->validForm('key-0000k'))->assertNotFound();
    }

    public function test_guest_is_sent_to_login(): void
    {
        $this->get(route('inbound.clients.terminals', $this->client()->id))->assertRedirect();
    }

    // --- Link existing (GET /v1/devices/{sn}) ------------------------------------------------

    public function test_link_existing_looks_up_the_device_and_shows_it(): void
    {
        Http::fake([
            self::BASE.'/oauth/token'                => Http::response(['access_token' => 'test-token', 'expires_in' => 3600]),
            self::BASE.'/v1/devices/N96A2400001'     => Http::response(['sn' => 'N96A2400001', 'model' => 'N96', 'state' => 'unbound', 'apps' => [['name' => 'Pay']]]),
        ]);
        $client = $this->client();

        $response = $this->actingAs($this->user(UserRole::Admin))
            ->get(route('inbound.clients.terminals.device', [$client->id, 'sn' => ' N96A2400001 ']));

        $this->assertMatchesRegularExpression('/aria-current="page"\s*>Link existing/', $response->getContent());
        $response->assertOk()
            ->assertSee('N96')
            ->assertSee('unbound')
            ->assertSee('This device is not bound to a terminal yet.')
            ->assertSee(route('inbound.clients.terminals', ['client_id' => $client->id, 'sn' => 'N96A2400001']), false)
            ->assertSee('Everything TerminalHub returned');

        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'GET'
            && $r->url() === self::BASE.'/v1/devices/N96A2400001'
            && $r->hasHeader('Authorization', 'Bearer test-token'));
        $this->assertSame(0, TerminalProvisioning::query()->count(), 'A lookup changes nothing.');
    }

    public function test_link_existing_warns_when_the_device_is_already_bound(): void
    {
        Http::fake([
            self::BASE.'/oauth/token'         => Http::response(['access_token' => 't', 'expires_in' => 3600]),
            self::BASE.'/v1/devices/SNBOUND' => Http::response(['data' => ['sn' => 'SNBOUND', 'state' => 'bound', 'terminalNo' => '0010', 'merchantNo' => '844696990190']]),
        ]);
        $client = $this->client();

        $this->actingAs($this->user(UserRole::Admin))
            ->get(route('inbound.clients.terminals.device', [$client->id, 'sn' => 'SNBOUND']))
            ->assertOk()
            ->assertSee('0010')
            ->assertSee('844696990190')
            ->assertSee('This device is already bound to a terminal.')
            ->assertDontSee('Provision a terminal with this device');
    }

    public function test_link_existing_explains_an_unknown_serial_number(): void
    {
        Http::fake([
            self::BASE.'/oauth/token'        => Http::response(['access_token' => 't', 'expires_in' => 3600]),
            self::BASE.'/v1/devices/NOPE123' => Http::response(['error' => 'not_found'], 404),
        ]);
        $client = $this->client();

        $this->actingAs($this->user(UserRole::Admin))
            ->get(route('inbound.clients.terminals.device', [$client->id, 'sn' => 'NOPE123']))
            ->assertOk()
            ->assertSee("No device with serial number NOPE123 was found in the distributor&#039;s TerminalHub inventory.", false);
    }

    public function test_link_existing_refuses_a_bad_serial_number_without_calling(): void
    {
        Http::fake();
        $client = $this->client();
        $admin  = $this->user(UserRole::Admin);

        $this->actingAs($admin)->get(route('inbound.clients.terminals.device', [$client->id, 'sn' => '<script>']))
            ->assertOk()->assertSee('That is not a valid serial number.');
        $this->actingAs($admin)->get(route('inbound.clients.terminals.device', [$client->id, 'sn' => '']))
            ->assertOk()->assertSee('Enter the device serial number (SN).');
        // Opening the tab without a search just shows the form.
        $this->actingAs($admin)->get(route('inbound.clients.terminals.device', $client->id))
            ->assertOk()->assertDontSee('Enter the device serial number (SN).');

        Http::assertNothingSent();
    }

    public function test_provision_tab_prefills_the_serial_number_from_link_existing(): void
    {
        $this->fakeTerminalHub(Http::response([], 500), devices: [['sn' => 'N96A2400001'], ['sn' => 'N96A2400002']]);
        $client = $this->client();

        $this->actingAs($this->user(UserRole::Admin))
            ->get(route('inbound.clients.terminals', ['client_id' => $client->id, 'sn' => 'N96A2400001']))
            ->assertOk()
            ->assertSee('<option value="N96A2400001" selected>', false)
            ->assertSee('<option value="N96A2400002">', false);
    }

    public function test_agent_cannot_look_up_devices_for_another_agents_client(): void
    {
        Http::fake();
        $agent = $this->user(UserRole::Agent);

        $this->actingAs($agent)->get(route('inbound.clients.terminals.device', [$this->client()->id, 'sn' => 'SN1']))->assertNotFound();
        Http::assertNothingSent();
    }

    // --- Available devices (GET /v1/devices) -----------------------------------------------------

    public function test_serial_number_is_picked_from_free_devices_across_pages(): void
    {
        Http::fake([
            self::BASE.'/oauth/token'             => Http::response(['access_token' => 't', 'expires_in' => 3600]),
            self::BASE.'/v1/devices?page=1*'      => $this->devicePage([['sn' => 'N96B0002'], ['sn' => 'N96BOUND1', 'terminalNo' => '0010', 'merchantNo' => 'M1']], 1, 2),
            self::BASE.'/v1/devices?page=2*'      => $this->devicePage([['sn' => 'N96B0001', 'online' => false, 'model' => 'N86']], 2, 2),
        ]);
        $client = $this->client();
        $admin  = $this->user(UserRole::Admin);

        $html = $this->actingAs($admin)->get(route('inbound.clients.terminals', $client->id))
            ->assertOk()
            ->assertSee('2 free devices in your TerminalHub account.')
            ->assertSee('<option value="">— No device —</option>', false)
            ->assertSee('<option value="N96B0001">N96B0001 · N86 · offline</option>', false)
            ->assertSee('<option value="N96B0002">N96B0002 · N96 · online</option>', false)
            ->getContent();
        $this->assertStringNotContainsString('<option value="N96BOUND1"', $html, 'A device bound to a terminal is not offered.');
        $this->assertLessThan(strpos($html, 'N96B0002 ·'), strpos($html, 'N96B0001 ·'), 'Sorted by SN.');

        // Asked page by page with TerminalHub's maximum page size, then reused from the cache.
        $this->actingAs($admin)->get(route('inbound.clients.terminals', $client->id))->assertOk();
        $listCalls = Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), '/v1/devices?'));
        $this->assertCount(2, $listCalls);
        $this->assertStringContainsString('pageSize=100', $listCalls->first()[0]->url());

        // Refresh asks again.
        $this->actingAs($admin)->get(route('inbound.clients.terminals', ['client_id' => $client->id, 'refresh' => 1]))->assertOk();
        $this->assertCount(4, Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), '/v1/devices?')));
    }

    public function test_when_the_device_list_cannot_load_the_serial_number_can_still_be_typed(): void
    {
        Http::fake([
            self::BASE.'/oauth/token'  => Http::response(['access_token' => 't', 'expires_in' => 3600]),
            self::BASE.'/v1/devices*'  => Http::response(['error' => ['code' => 'forbidden', 'message' => 'Missing scope']], 403),
        ]);
        $client = $this->client();

        $this->actingAs($this->user(UserRole::Admin))->get(route('inbound.clients.terminals', $client->id))
            ->assertOk()
            ->assertSee('not allowed to list devices')
            ->assertSee('name="terminals[0][sn]" value=""', false);
    }

    // --- Provisioned terminals (live from TerminalHub) --------------------------------------------

    public function test_provisioned_terminals_are_listed_live_from_terminalhub(): void
    {
        Http::fake([
            self::BASE.'/oauth/token'                          => Http::response(['access_token' => 't', 'expires_in' => 3600]),
            self::BASE.'/v1/devices?*'                         => $this->devicePage([]),
            self::BASE.'/v1/merchants/844696990190/terminals*' => Http::response(['page' => 1, 'pageSize' => 100, 'total' => 3, 'totalPages' => 1, 'items' => [
                ['terminalNo' => '0012', 'merchantNo' => '844696990190', 'merchantName' => 'Corner Cafe', 'nexgoTerminalId' => 3, 'sn' => 'N96A2400044', 'state' => 'bound', 'boundOrUnboundAt' => '2026-12-05T10:00:00Z', 'createdAt' => '2026-12-01T10:00:00Z', 'customParameters' => []],
                ['terminalNo' => '0010', 'merchantNo' => '844696990190', 'merchantName' => 'Corner Cafe', 'nexgoTerminalId' => 1, 'sn' => 'N96A2400001', 'state' => 'bound', 'boundOrUnboundAt' => '2026-12-04T10:00:00Z', 'createdAt' => '2026-12-01T10:00:00Z', 'customParameters' => []],
                ['terminalNo' => '0011', 'merchantNo' => '844696990190', 'merchantName' => 'Corner Cafe', 'nexgoTerminalId' => 2, 'sn' => null, 'state' => 'unbound', 'boundOrUnboundAt' => null, 'createdAt' => '2026-12-01T10:00:00Z', 'customParameters' => []],
            ]]),
            self::BASE.'/v1/merchants/844696990190/devices*'   => Http::response(['page' => 1, 'pageSize' => 100, 'total' => 2, 'totalPages' => 1, 'items' => [
                ['sn' => 'N96A2400001', 'terminalNo' => '0010', 'model' => 'N96', 'online' => true, 'lastOnlineAt' => null, 'firmwareVersion' => null, 'installedApps' => []],
                ['sn' => 'N96A2400044', 'terminalNo' => '0012', 'model' => 'N86', 'online' => false, 'lastOnlineAt' => '2026-12-07T09:30:00Z', 'firmwareVersion' => null, 'installedApps' => []],
            ]]),
        ]);
        $client = $this->client();
        TerminalProvisioning::query()->forceCreate([
            'client_id' => $client->id, 'idempotency_key' => 'key-earlier1', 'external_ref' => $client->pms_client_id,
            'merchant' => ['merchantNo' => '844696990190', 'name' => 'Corner Cafe'], 'terminals' => [['terminalNo' => '0010']],
            'status' => TerminalProvisioning::STATUS_SUCCESS,
        ]);
        $admin = $this->user(UserRole::Admin);

        $html = $this->actingAs($admin)->get(route('inbound.clients.terminals', $client->id))
            ->assertOk()
            ->assertSee('Provisioned terminals')
            ->assertSee('for MID 844696990190')
            ->assertSeeInOrder(['0010', 'N96A2400001', 'N96', 'Online', 'Bound'])
            ->assertSeeInOrder(['0011', '— none —', 'No device'])
            ->assertSeeInOrder(['0012', 'N96A2400044', 'N86', 'Offline', 'Last seen Dec 7, 2026 9:30 AM UTC'])
            ->getContent();
        $this->assertLessThan(strpos($html, '>0011<'), strpos($html, '>0010<'), 'Sorted by TID.');

        // Cached between page loads; Refresh asks TerminalHub again.
        $count = fn () => Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), '/terminals?'))->count();
        $this->actingAs($admin)->get(route('inbound.clients.terminals', $client->id));
        $this->assertSame(1, $count());
        $this->actingAs($admin)->get(route('inbound.clients.terminals', ['client_id' => $client->id, 'refresh' => 1]));
        $this->assertSame(2, $count());
    }

    public function test_no_provisioned_terminals_needs_no_call(): void
    {
        $this->fakeTerminalHub(Http::response([], 500));
        $client = $this->client();

        $this->actingAs($this->user(UserRole::Admin))->get(route('inbound.clients.terminals', $client->id))
            ->assertOk()
            ->assertSee('No terminals have been provisioned for this client yet.');

        $this->assertSame(0, Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), '/v1/merchants/'))->count());
    }

    // --- TerminalHub's real answer shapes and formats ---------------------------------------------

    public function test_terminalhub_formats_are_checked_before_sending(): void
    {
        Http::fake();
        $client = $this->client();
        $form   = $this->validForm('key-formats1');
        $form['merchant']['merchantNo']       = (string) Str::uuid();   // 36 chars: TerminalHub allows 20
        $form['terminals'][0]['terminalNo']   = 'T000000000001';        // TerminalHub allows 10
        $form['terminals'][0]['sn']           = 'SN-WITH-DASH';         // letters and digits only

        $this->actingAs($this->user(UserRole::Admin))
            ->post(route('inbound.clients.terminals.provision', $client->id), $form)
            ->assertSessionHasErrors([
                'merchant.merchantNo'    => 'The MID can be up to 20 letters, digits, - or _ (no spaces).',
                'terminals.0.terminalNo' => 'A TID can be up to 10 letters, digits, - or _ (no spaces).',
                'terminals.0.sn'         => 'A serial number is up to 20 letters and digits.',
            ]);

        Http::assertNothingSent();
    }

    public function test_real_201_answer_is_read_from_provisioning_status(): void
    {
        $this->fakeTerminalHub(Http::sequence()
            ->push(['provisioning' => ['id' => 'prv_1', 'status' => 'running', 'steps' => [], 'error' => null], 'merchant' => null], 201)
            ->push(['provisioning' => ['id' => 'prv_1', 'status' => 'completed', 'steps' => [], 'error' => null], 'merchant' => ['merchantNo' => '844696990190', 'nexgoMerchantId' => 991]], 201));
        $client = $this->client();
        $admin  = $this->user(UserRole::Admin);

        $this->actingAs($admin)->from(route('inbound.clients.terminals', $client->id))
            ->post(route('inbound.clients.terminals.provision', $client->id), $this->validForm('key-real-201'))
            ->assertSessionHas('warning');
        $this->assertTrue(TerminalProvisioning::query()->sole()->unconfirmed());

        $this->actingAs($admin)->post(route('inbound.clients.terminals.provision', $client->id), $this->validForm('key-real-201'))
            ->assertSessionHas('success');
        $this->actingAs($admin)->get(route('inbound.clients.terminals', $client->id))->assertSee('NEXGO merchant 991');
    }

    public function test_device_not_found_and_device_taken_are_failures_not_unconfirmed(): void
    {
        $this->fakeTerminalHub(Http::sequence()
            ->push(['error' => ['code' => 'device_not_found', 'message' => 'No device with serial number Sr123456 in this distributor account.',
                'details' => ['provisioningId' => 'prv_x', 'failedStep' => 'check_device', 'target' => 'Sr123456']], 'requestId' => 'req_1'], 404)
            ->push(['error' => ['code' => 'device_bound_elsewhere', 'message' => 'Device is bound to another terminal.'], 'requestId' => 'req_2'], 409));
        $client = $this->client();
        $admin  = $this->user(UserRole::Admin);

        $this->actingAs($admin)->from(route('inbound.clients.terminals', $client->id))
            ->post(route('inbound.clients.terminals.provision', $client->id), $this->validForm('key-notfound'))
            ->assertSessionHas('error', 'TerminalHub returned 404: No device with serial number Sr123456 in this distributor account. provisioningId: prv_x; failedStep: check_device; target: Sr123456 [device_not_found]')
            ->assertSessionMissing('warning');

        $form = $this->validForm('key-taken01');
        $form['terminals'][0]['sn'] = 'FAKEN96000002';
        $this->actingAs($admin)->from(route('inbound.clients.terminals', $client->id))
            ->post(route('inbound.clients.terminals.provision', $client->id), $form)
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'TerminalHub returned 409') && str_contains($m, 'device_bound_elsewhere'))
            ->assertSessionMissing('warning');

        $this->assertSame(0, TerminalProvisioning::query()->where('status', TerminalProvisioning::STATUS_UNKNOWN)->count());
    }

    // --- API log -------------------------------------------------------------------------------

    public function test_every_call_is_logged_with_what_was_sent_and_answered_without_secrets(): void
    {
        Http::fake([
            self::BASE.'/oauth/token'     => Http::response(['access_token' => 'super-secret-token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
            self::BASE.'/v1/provisioning' => Http::response(['error' => 'invalid_request', 'message' => 'The request is not valid.', 'details' => [['field' => 'merchant.merchantNo', 'message' => 'must be numeric']]], 400),
            self::BASE.'/v1/devices*'     => $this->devicePage([]),
        ]);
        $client = $this->client();
        $admin  = $this->user(UserRole::Admin);

        $this->actingAs($admin)->from(route('inbound.clients.terminals', $client->id))
            ->post(route('inbound.clients.terminals.provision', $client->id), $this->validForm('key-logged1'))
            ->assertSessionHas('error', 'TerminalHub returned 400: The request is not valid. merchant.merchantNo: must be numeric [invalid_request]');

        $logs = \Modules\Inbound\Models\TerminalHubApiLog::query()->orderBy('id')->get();
        $this->assertSame(['token', 'provisioning'], $logs->pluck('kind')->all());
        $this->assertTrue($logs->every(fn ($l) => $l->client_id === $client->id && $l->user_id === $admin->id));

        [$token, $provisioning] = $logs->all();
        $this->assertStringNotContainsString('super-secret-token', (string) $token->response_body);
        $this->assertStringNotContainsString('simphub-secret', json_encode($token->request_headers));
        $this->assertSame(200, $token->response_status);

        $this->assertSame('POST', $provisioning->method);
        $this->assertSame(self::BASE.'/v1/provisioning', $provisioning->url);
        $this->assertSame('key-logged1', $provisioning->idempotency_key);
        $this->assertSame('key-logged1', $provisioning->request_headers['Idempotency-Key']);
        $this->assertSame('Bearer [token, not logged]', $provisioning->request_headers['Authorization']);
        $this->assertSame('844696990190', $provisioning->request_body['merchant']['merchantNo']);
        $this->assertSame(400, $provisioning->response_status);
        $this->assertStringContainsString('must be numeric', $provisioning->response_body);

        // The page shows the log, with both sides of the call.
        $this->actingAs($admin)->get(route('inbound.clients.terminals', $client->id))
            ->assertOk()
            ->assertSee('TerminalHub API log')
            ->assertSee('POST /v1/provisioning')
            ->assertSee('must be numeric')
            ->assertDontSee('super-secret-token');
    }

    public function test_a_call_with_no_answer_and_a_device_lookup_are_logged_too(): void
    {
        Http::fake([
            self::BASE.'/oauth/token'     => Http::response(['access_token' => 't', 'expires_in' => 3600]),
            self::BASE.'/v1/provisioning' => fn () => throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Operation timed out'),
            self::BASE.'/v1/devices/SN42' => Http::response(['sn' => 'SN42', 'state' => 'unbound']),
            self::BASE.'/v1/merchants/*'  => Http::response(['page' => 1, 'pageSize' => 100, 'total' => 0, 'totalPages' => 1, 'items' => []]),
        ]);
        $client = $this->client();
        $admin  = $this->user(UserRole::Admin);

        $this->actingAs($admin)->post(route('inbound.clients.terminals.provision', $client->id), $this->validForm('key-noanswer'));
        $this->actingAs($admin)->get(route('inbound.clients.terminals.device', [$client->id, 'sn' => 'SN42']))->assertOk();

        $provisioning = \Modules\Inbound\Models\TerminalHubApiLog::query()->where('kind', 'provisioning')->sole();
        $this->assertNull($provisioning->response_status);
        $this->assertStringContainsString('timed out', $provisioning->error);

        $device = \Modules\Inbound\Models\TerminalHubApiLog::query()->where('kind', 'device')->sole();
        $this->assertSame('GET', $device->method);
        $this->assertSame(200, $device->response_status);
        $this->assertSame($client->id, $device->client_id);
    }

    // --- TerminalHub integration rules ------------------------------------------------------

    public function test_nexgo_outcome_unknown_is_not_a_failure_and_a_later_resend_reuses_the_key(): void
    {
        $this->fakeTerminalHub(Http::sequence()
            ->push(['error' => 'nexgo_outcome_unknown', 'message' => 'Write not confirmed'], 502)
            ->push(['status' => 'completed', 'merchant' => ['nexgoMerchantId' => 'NX-77']], 200));
        $client = $this->client();
        $admin  = $this->user(UserRole::Admin);

        $this->actingAs($admin)->from(route('inbound.clients.terminals', $client->id))
            ->post(route('inbound.clients.terminals.provision', $client->id), $this->validForm('key-first-try'))
            ->assertSessionHas('warning')
            ->assertSessionMissing('error')
            ->assertSessionHasInput('idempotency_key', 'key-first-try');

        $this->assertTrue(TerminalProvisioning::query()->sole()->unconfirmed());
        $this->actingAs($admin)->get(route('inbound.clients.terminals', $client->id))->assertSee('Not confirmed');

        // The admin comes back later: the fresh form has a new key, but the same details.
        $this->actingAs($admin)
            ->post(route('inbound.clients.terminals.provision', $client->id), $this->validForm('key-fresh-form'))
            ->assertSessionHas('success');

        $sent = $this->provisioningRequests();
        $this->assertCount(2, $sent);
        $this->assertTrue($sent[1][0]->hasHeader('Idempotency-Key', 'key-first-try'));
        $this->assertTrue(TerminalProvisioning::query()->sole()->succeeded());
        $this->actingAs($admin)->get(route('inbound.clients.terminals', $client->id))->assertSee('NEXGO merchant NX-77');
    }

    public function test_in_progress_409_asks_to_wait_and_keeps_the_key(): void
    {
        $this->fakeTerminalHub(Http::response(['error' => 'idempotency_in_progress'], 409));
        $client = $this->client();

        $this->actingAs($this->user(UserRole::Admin))->from(route('inbound.clients.terminals', $client->id))
            ->post(route('inbound.clients.terminals.provision', $client->id), $this->validForm('key-running'))
            ->assertSessionHas('warning', fn ($m) => str_contains($m, 'still working'))
            ->assertSessionHasInput('idempotency_key', 'key-running');

        $this->assertSame(TerminalProvisioning::STATUS_UNKNOWN, TerminalProvisioning::query()->sole()->status);
    }

    public function test_a_timeout_is_not_confirmed_rather_than_failed(): void
    {
        Http::fake([
            self::BASE.'/oauth/token'     => Http::response(['access_token' => 't', 'expires_in' => 3600]),
            self::BASE.'/v1/provisioning' => fn () => throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Operation timed out after 90000 milliseconds'),
        ]);
        $client = $this->client();

        $this->actingAs($this->user(UserRole::Admin))->from(route('inbound.clients.terminals', $client->id))
            ->post(route('inbound.clients.terminals.provision', $client->id), $this->validForm('key-timeout'))
            ->assertSessionHas('warning')
            ->assertSessionHasInput('idempotency_key', 'key-timeout');

        $this->assertTrue(TerminalProvisioning::query()->sole()->unconfirmed());
    }

    public function test_an_edited_form_after_a_kept_key_goes_out_under_a_new_key(): void
    {
        $this->fakeTerminalHub(Http::sequence()->push('down', 503)->push(['ok' => true], 201));
        $client = $this->client();
        $admin  = $this->user(UserRole::Admin);

        $this->actingAs($admin)->post(route('inbound.clients.terminals.provision', $client->id), $this->validForm('key-original'));

        // Same key, different terminal: TerminalHub would refuse it (422), so SimpHub sends a new key.
        $edited = $this->validForm('key-original');
        $edited['terminals'][0]['terminalNo'] = 'T0009';
        $this->actingAs($admin)->post(route('inbound.clients.terminals.provision', $client->id), $edited)->assertSessionHas('success');

        $sent = $this->provisioningRequests();
        $this->assertTrue($sent[0][0]->hasHeader('Idempotency-Key', 'key-original'));
        $this->assertFalse($sent[1][0]->hasHeader('Idempotency-Key', 'key-original'));
        $this->assertSame(2, TerminalProvisioning::query()->count());
    }

    public function test_ampersand_is_sent_as_and_and_other_forbidden_text_is_refused(): void
    {
        $this->fakeTerminalHub(Http::response(['status' => 'completed'], 200));
        $client = $this->client(['client_name' => 'Smith & Jones']);
        $admin  = $this->user(UserRole::Admin);

        $this->actingAs($admin)->get(route('inbound.clients.terminals', $client->id))->assertSee('value="Smith and Jones"', false);

        $form = $this->validForm('key-ampersand');
        $form['merchant']['name'] = 'Smith & Jones';
        $this->actingAs($admin)->post(route('inbound.clients.terminals.provision', $client->id), $form)->assertSessionHas('success');
        $this->assertSame('Smith and Jones', $this->provisioningRequests()[0][0]['merchant']['name']);

        $bad = $this->validForm('key-badtext1');
        $bad['merchant']['name']   = 'Café <Main>';
        $bad['merchant']['address'] = "O'Hare Rd";
        $this->actingAs($admin)->post(route('inbound.clients.terminals.provision', $client->id), $bad)
            ->assertSessionHasErrors(['merchant.name', 'merchant.address']);

        $this->assertCount(1, $this->provisioningRequests());
    }

    public function test_at_most_twenty_terminals_per_request(): void
    {
        Http::fake();
        $client = $this->client();
        $form   = $this->validForm('key-too-many');
        $form['terminals'] = array_map(fn ($i) => ['terminalNo' => "T{$i}", 'sn' => ''], range(1, 21));

        $this->actingAs($this->user(UserRole::Admin))
            ->post(route('inbound.clients.terminals.provision', $client->id), $form)
            ->assertSessionHasErrors(['terminals' => 'TerminalHub takes at most 20 terminals at a time. Provision the rest in a second request.']);

        Http::assertNothingSent();
    }

    public function test_a_tid_already_provisioned_for_another_client_is_caught_before_sending(): void
    {
        $this->fakeTerminalHub(Http::response(['status' => 'completed'], 200));
        $admin = $this->user(UserRole::Admin);
        $first = $this->client(['client_name' => 'First Firm']);
        $other = $this->client(['client_name' => 'Other Firm']);

        $this->actingAs($admin)->post(route('inbound.clients.terminals.provision', $first->id), $this->validForm('key-first-01'))->assertSessionHas('success');

        $this->actingAs($admin)->post(route('inbound.clients.terminals.provision', $other->id), $this->validForm('key-other-01'))
            ->assertSessionHasErrors(['terminals.0.terminalNo' => 'Terminal T0001 is already provisioned for First Firm. A TID can belong to one merchant only.']);

        $this->assertCount(1, $this->provisioningRequests());
    }

    public function test_a_replayed_result_says_so(): void
    {
        Http::fake([
            self::BASE.'/oauth/token'     => Http::response(['access_token' => 't', 'expires_in' => 3600]),
            self::BASE.'/v1/provisioning' => Http::response(['status' => 'completed'], 200, ['Idempotent-Replayed' => 'true']),
        ]);
        $client = $this->client();

        $this->actingAs($this->user(UserRole::Admin))
            ->post(route('inbound.clients.terminals.provision', $client->id), $this->validForm('key-replayed'))
            ->assertSessionHas('success', 'Terminal provisioned in TerminalHub. (TerminalHub had already done this request and returned its earlier result.)');
    }

    public function test_a_short_idempotency_key_is_refused(): void
    {
        Http::fake();
        $client = $this->client();

        $this->actingAs($this->user(UserRole::Admin))
            ->post(route('inbound.clients.terminals.provision', $client->id), $this->validForm('short'))
            ->assertSessionHasErrors('idempotency_key');

        Http::assertNothingSent();
    }

    public function test_the_client_refuses_requests_that_break_terminalhub_rules(): void
    {
        Http::fake();
        $hub  = app(\Modules\Inbound\Services\TerminalHubClient::class);
        $body = ['merchant' => ['merchantNo' => '1', 'name' => 'A'], 'terminals' => [['terminalNo' => 'T1']]];

        foreach ([
            [$body, 'short'],                                                                  // key under 8
            [array_merge($body, ['extra' => 1]), 'key-12345'],                                 // unknown field
            [['merchant' => ['merchantNo' => '1', 'name' => 'A & B'], 'terminals' => [['terminalNo' => 'T1']]], 'key-12345'], // forbidden text
            [array_merge($body, ['terminals' => array_fill(0, 21, ['terminalNo' => 'T'])]), 'key-12345'],                    // over 20
        ] as [$request, $key]) {
            try {
                $hub->provision($request, $key);
                $this->fail('Expected the request to be refused.');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        Http::assertNothingSent();
    }

    // --- Helpers --------------------------------------------------------------------------

    // --- API test tab (read-only Parameters GETs) ----------------------------------------------

    public function test_api_test_tab_shows_the_four_parameter_calls_without_calling(): void
    {
        Http::fake();
        $client = $this->client();

        $response = $this->actingAs($this->user(UserRole::Admin))->get(route('inbound.clients.terminals.api-test', $client->id));

        $response->assertOk()
            ->assertSee('/v1/merchants/{merchantNo}/parameters')
            ->assertSee('/v1/merchants/{merchantNo}/terminals/{terminalNo}/parameters')
            ->assertSee('/v1/parameter-templates')
            ->assertSee('/v1/parameter-push/pushable-devices');
        $this->assertMatchesRegularExpression('/aria-current="page"\s*>API test/', $response->getContent());
        Http::assertNothingSent();
    }

    public function test_api_test_lists_parameter_templates_with_their_ids(): void
    {
        Http::fake([
            self::BASE.'/oauth/token'             => Http::response(['access_token' => 'test-token', 'expires_in' => 3600]),
            self::BASE.'/v1/parameter-templates*' => Http::response(['page' => 1, 'pageSize' => 20, 'total' => 1, 'totalPages' => 1, 'items' => [[
                'templateId' => 777, 'templateName' => 'Merchant Basic Parameters', 'scope' => 'merchant',
                'items' => [['templateItemId' => 7001, 'key' => 'merchantCategoryCode', 'name' => 'Merchant Category Code', 'valueType' => 'TEXT', 'minLength' => 4, 'maxLength' => 4, 'defaultValue' => '5411', 'options' => []]],
            ]]]),
        ]);
        $client = $this->client();

        $this->actingAs($this->user(UserRole::Admin))
            ->get(route('inbound.clients.terminals.api-test', [$client->id, 'call' => 'parameter-templates', 'scope' => 'merchant', 'pageSize' => '20', 'keyword' => '']))
            ->assertOk()
            ->assertSee('HTTP 200')
            ->assertSee('777')
            ->assertSee('7001')
            ->assertSee('merchantCategoryCode');

        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'GET'
            && $r->url() === self::BASE.'/v1/parameter-templates?scope=merchant&pageSize=20'
            && $r->hasHeader('Authorization', 'Bearer test-token'));
        $this->assertDatabaseHas('terminalhub_api_logs', ['client_id' => $client->id, 'kind' => 'test-parameter-templates', 'response_status' => 200]);
    }

    public function test_api_test_calls_terminal_parameters_and_shows_an_error_answer(): void
    {
        Http::fake([
            self::BASE.'/oauth/token'   => Http::response(['access_token' => 'test-token', 'expires_in' => 3600]),
            self::BASE.'/v1/merchants/*' => Http::response(['error' => ['code' => 'not_found', 'message' => 'Terminal not found']], 404),
        ]);
        $client = $this->client();

        $this->actingAs($this->user(UserRole::Admin))
            ->get(route('inbound.clients.terminals.api-test', [$client->id, 'call' => 'terminal-parameters', 'merchantNo' => '844696990190', 'terminalNo' => 'T0001']))
            ->assertOk()
            ->assertSee('HTTP 404')
            ->assertSee('Terminal not found');

        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::BASE.'/v1/merchants/844696990190/terminals/T0001/parameters');
    }

    public function test_api_test_checks_inputs_before_calling(): void
    {
        Http::fake();
        $client = $this->client();
        $admin  = $this->user(UserRole::Admin);

        $this->actingAs($admin)->get(route('inbound.clients.terminals.api-test', [$client->id, 'call' => 'merchant-parameters', 'merchantNo' => '']))
            ->assertOk()->assertSee('Fill in merchantNo.');
        $this->actingAs($admin)->get(route('inbound.clients.terminals.api-test', [$client->id, 'call' => 'pushable-devices', 'pageSize' => '500']))
            ->assertOk()->assertSee('Page size is a number from 1 to 100.');
        $this->actingAs($admin)->get(route('inbound.clients.terminals.api-test', [$client->id, 'call' => 'merchant-parameters', 'merchantNo' => '../oauth']))
            ->assertOk()->assertSee('The MID is up to 20 letters');

        Http::assertNothingSent();
    }

    public function test_agent_cannot_use_api_test_for_another_agents_client(): void
    {
        Http::fake();
        $agent = $this->user(UserRole::Agent);

        $this->actingAs($agent)->get(route('inbound.clients.terminals.api-test', [$this->client()->id, 'call' => 'parameter-templates', 'scope' => 'merchant']))
            ->assertNotFound();
        Http::assertNothingSent();
    }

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
