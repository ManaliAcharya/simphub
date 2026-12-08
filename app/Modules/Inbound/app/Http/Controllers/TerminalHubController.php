<?php

namespace Modules\Inbound\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Routing\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Modules\Audit\Services\AuditLogger;
use Modules\Inbound\Models\Client;
use Modules\Inbound\Models\TerminalProvisioning;
use Modules\Inbound\Services\TerminalHubClient;

/**
 * Admin panel: Manage Terminals for a client. The admin enters terminal numbers (and
 * device serial numbers), and SimpHub provisions them in TerminalHub under the client's
 * merchant details (POST /v1/provisioning).
 */
class TerminalHubController extends Controller
{
    public function __construct(private readonly TerminalHubClient $terminalHub) {}

    public function show(string $clientId): View
    {
        $client = $this->client($clientId);

        $provisionings = TerminalProvisioning::query()
            ->where('client_id', $client->id)
            ->latest()
            ->get();

        return view('inbound::clients.terminals', [
            'client'         => $client,
            'merchant'       => $this->merchantDefaults($client, $provisionings->firstWhere('status', TerminalProvisioning::STATUS_SUCCESS)),
            'provisionings'  => $provisionings,
            'configured'     => $this->terminalHub->isConfigured(),
            'baseUrl'        => $this->terminalHub->baseUrl(),
            'idempotencyKey' => old('idempotency_key') ?: (string) Str::uuid(),
        ]);
    }

    public function provision(Request $request, string $clientId): RedirectResponse
    {
        $client = $this->client($clientId);

        if (! $this->terminalHub->isConfigured()) {
            return back()->withInput()->with('error', 'TerminalHub is not set up. Add TERMINALHUB_BASE_URL, TERMINALHUB_CLIENT_ID and TERMINALHUB_CLIENT_SECRET to the environment.');
        }

        $validated = $request->validate([
            'idempotency_key'          => ['required', 'string', 'max:100'],
            'merchant.merchantNo'      => ['required', 'string', 'max:50'],
            'merchant.name'            => ['required', 'string', 'max:255'],
            'merchant.contactName'     => ['nullable', 'string', 'max:255'],
            'merchant.contactPhone'    => ['nullable', 'string', 'max:30'],
            'merchant.email'           => ['nullable', 'email', 'max:255'],
            'merchant.city'            => ['nullable', 'string', 'max:100'],
            'merchant.postCode'        => ['nullable', 'string', 'max:20'],
            'merchant.address'         => ['nullable', 'string', 'max:255'],
            'merchant.registerAddress' => ['nullable', 'string', 'max:255'],
            'terminals'                => ['required', 'array', 'min:1', 'max:50'],
            'terminals.*.terminalNo'   => ['required', 'string', 'max:50', 'distinct:ignore_case'],
            'terminals.*.sn'           => ['nullable', 'string', 'max:100', 'distinct:ignore_case'],
        ], [
            'terminals.*.terminalNo.required' => 'Each terminal needs a terminal number (TID).',
            'terminals.*.terminalNo.distinct' => 'The same terminal number is entered twice.',
            'terminals.*.sn.distinct'         => 'The same serial number is entered twice.',
        ], [
            'merchant.merchantNo' => 'Merchant ID (MID)',
            'merchant.name'       => 'merchant name',
            'merchant.email'      => 'email',
        ]);

        $merchant  = $this->clean($validated['merchant']);
        $merchant['registerAddress'] ??= $merchant['address'] ?? null;
        $merchant  = array_filter($merchant, static fn ($v) => $v !== null);
        $terminals = array_values(array_map(
            fn (array $t) => array_filter($this->clean($t), static fn ($v) => $v !== null),
            $validated['terminals'],
        ));

        $key  = $validated['idempotency_key'];
        $body = ['externalRef' => (string) $client->pms_client_id, 'merchant' => $merchant, 'terminals' => $terminals];

        // A different client must never reuse another's key (it would get that client's result).
        $existing = TerminalProvisioning::query()->where('idempotency_key', $key)->first();
        if ($existing && $existing->client_id !== $client->id) {
            return back()->withInput($request->except('idempotency_key'))->with('error', 'Please submit the form again.');
        }

        $result = $this->terminalHub->provision($body, $key);

        $record = TerminalProvisioning::query()->updateOrCreate(['idempotency_key' => $key], [
            'client_id'    => $client->id,
            'external_ref' => $body['externalRef'],
            'merchant'     => $merchant,
            'terminals'    => $terminals,
            'status'       => $result['ok'] ? TerminalProvisioning::STATUS_SUCCESS : TerminalProvisioning::STATUS_FAILED,
            'http_status'  => $result['status'],
            'response'     => $result['body'],
            'error'        => $result['error'],
            'created_by'   => auth()->id(),
        ]);

        AuditLogger::log($result['ok'] ? 'TERMINALS_PROVISIONED' : 'TERMINAL_PROVISIONING_FAILED', 'client', (string) $client->id, [
            'provisioning_id' => $record->id,
            'terminal_nos'    => array_column($terminals, 'terminalNo'),
            'http_status'     => $result['status'],
            'error'           => $result['error'],
        ]);

        if ($result['ok']) {
            $count = count($terminals);

            return redirect()
                ->route('inbound.clients.terminals', $client->id)
                ->with('success', $count === 1 ? 'Terminal provisioned in TerminalHub.' : "{$count} terminals provisioned in TerminalHub.");
        }

        // A retryable failure keeps the same key, so trying again can't provision twice. A
        // rejected request needs a fix, and its corrected body goes out under a new key.
        return back()
            ->withInput($result['retryable'] ? $request->all() : $request->except('idempotency_key'))
            ->with('error', $result['error']);
    }

    /** Admins see every client; agents only theirs. */
    private function client(string $clientId): Client
    {
        return Client::query()->visibleTo(auth()->user())->whereKey($clientId)->firstOrFail();
    }

    /**
     * The merchant details to start from: the last successful provisioning (so a second
     * terminal needs no retyping), else what SimpHub has on the client.
     */
    private function merchantDefaults(Client $client, ?TerminalProvisioning $last): array
    {
        if ($last) {
            return (array) $last->merchant;
        }

        $cash = (array) ($client->cash_discount_details ?? []);

        return array_filter([
            'merchantNo'   => $this->gatewayMid($client),
            'name'         => $cash['business_name'] ?? $client->client_name,
            'contactPhone' => $cash['phone'] ?? null,
            'email'        => $cash['email'] ?? $client->emailConfiguration?->reply_to_email ?? $client->account?->email,
            'city'         => $cash['city'] ?? null,
            'postCode'     => $cash['zip'] ?? null,
            'address'      => $cash['address'] ?? null,
        ], static fn ($v) => $v !== null && $v !== '');
    }

    /** A MID already saved on one of the client's gateways, if any. */
    private function gatewayMid(Client $client): ?string
    {
        foreach ((array) ($client->gateway_credentials ?? []) as $creds) {
            foreach (['mid', 'merchant_id', 'mid_identifier'] as $key) {
                $value = is_array($creds) ? trim((string) ($creds[$key] ?? '')) : '';
                if ($value !== '' && preg_match('/^\d{6,20}$/', $value)) {
                    return $value;
                }
            }
        }

        return null;
    }

    /** Trims every value; blank becomes null. */
    private function clean(array $values): array
    {
        return array_map(static function ($v) {
            $v = is_string($v) ? trim($v) : $v;

            return $v === '' ? null : $v;
        }, $values);
    }
}
