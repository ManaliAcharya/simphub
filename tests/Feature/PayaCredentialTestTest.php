<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use Modules\Inbound\Models\Client;
use Modules\Outbound\Services\PayaSandboxChargeService;
use Tests\TestCase;

/**
 * "Test credentials" for Paya on the Gateway Credentials card: a read-only terminal-settings
 * call to Paya with the typed credentials, falling back to the saved ones for blank fields.
 */
class PayaCredentialTestTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_rejected_login_is_explained(): void
    {
        $checks = app(PayaSandboxChargeService::class)->interpretTerminalSettings(
            "<TERMINAL_SETTINGS><EXCEPTION><MESSAGE>User 'info@firm.test' was not authenticated.</MESSAGE></EXCEPTION></TERMINAL_SETTINGS>",
            'Paya live',
        );

        $this->assertSame('fail', $checks[0]['status']);
        $this->assertStringContainsString("User 'info@firm.test' was not authenticated", $checks[0]['message']);
        $this->assertStringContainsString('gateway (web service) login', $checks[0]['message']);
    }

    public function test_accepted_credentials_pass_and_the_terminal_type_is_checked(): void
    {
        $svc = app(PayaSandboxChargeService::class);

        $ok = $svc->interpretTerminalSettings('<TERMINAL_SETTINGS><TERMINAL_ID>1886</TERMINAL_ID></TERMINAL_SETTINGS>', 'Paya live');
        $this->assertSame([['label' => 'Login', 'status' => 'pass']], array_map(fn ($c) => array_intersect_key($c, ['label' => 1, 'status' => 1]), $ok));

        $ppd = $svc->interpretTerminalSettings('<TERMINAL_SETTINGS><SEC_CODE>PPD</SEC_CODE></TERMINAL_SETTINGS>', 'Paya live');
        $this->assertSame('warn', $ppd[1]['status']);
        $this->assertStringContainsString('WEB', $ppd[1]['message']);

        $web = $svc->interpretTerminalSettings('<TERMINAL_SETTINGS><SEC_CODE>WEB</SEC_CODE></TERMINAL_SETTINGS>', 'Paya live');
        $this->assertSame('pass', $web[1]['status']);
    }

    public function test_missing_fields_fail_without_calling_paya(): void
    {
        $checks = app(PayaSandboxChargeService::class)->testCredentials(['username' => 'u', 'password' => '', 'terminal_id' => '']);

        $this->assertSame('fail', $checks[0]['status']);
        $this->assertStringContainsString('Password, Terminal ID', $checks[0]['message']);
    }

    public function test_the_button_tests_typed_values_over_the_saved_iolta_set(): void
    {
        $client = Client::query()->forceCreate([
            'id' => (string) Str::uuid(), 'pms_client_id' => (string) Str::uuid(), 'client_name' => 'Firm',
            'client_pms' => 'LAWCUS',
            'gateway_credentials' => ['environment' => 'production', 'paya' => ['username' => 'op-user', 'password' => 'op-pass', 'terminal_id' => '1886']],
            'trust_gateway_credentials' => ['paya' => ['username' => 'trust-user', 'password' => 'trust-pass', 'terminal_id' => '1892']],
        ]);

        $seen = null;
        $mock = Mockery::mock(PayaSandboxChargeService::class);
        $mock->shouldReceive('testCredentials')->once()->andReturnUsing(function (array $creds) use (&$seen) {
            $seen = $creds;

            return [['label' => 'Login', 'status' => 'pass', 'message' => 'ok']];
        });
        $this->app->instance(PayaSandboxChargeService::class, $mock);

        $this->withoutMiddleware()
            ->postJson(route('inbound.clients.paya-test-credentials', $client->pms_client_id), [
                'fund_type' => 'TRUST', 'username' => 'typed-user', 'password' => '', 'terminal_id' => '',
            ])
            ->assertOk()
            ->assertJsonPath('checks.0.status', 'pass');

        // Typed username; blank fields fall back to the saved IOLTA values, never the operating ones.
        $this->assertSame('typed-user', $seen['username']);
        $this->assertSame('trust-pass', $seen['password']);
        $this->assertSame('1892', $seen['terminal_id']);
        $this->assertSame('production', $seen['environment']);
    }
}
