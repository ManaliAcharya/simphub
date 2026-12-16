<?php

namespace Modules\Inbound\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Routing\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Modules\Audit\Services\AuditLogger;
use Modules\Inbound\Models\Client;
use Modules\Inbound\Models\TerminalHubApiLog;
use Modules\Inbound\Models\TerminalHubEvent;
use Modules\Inbound\Models\TerminalHubMerchant;
use Modules\Inbound\Models\TerminalHubPayment;
use Modules\Inbound\Models\TerminalHubRequest;
use Modules\Inbound\Models\TerminalProvisioning;
use Modules\Inbound\Services\CardPresent\CardPresentClient;
use Modules\Inbound\Services\CardPresent\CardPresentActor;
use Modules\Inbound\Services\CardPresent\CardPresentConfig;
use Modules\Inbound\Services\CardPresent\CardPresentPayments;
use Modules\Inbound\Services\TerminalHubClient;

/**
 * Admin panel: Manage Terminals for a client. The admin enters terminal numbers (and
 * device serial numbers), and SimpHub provisions them in TerminalHub under the client's
 * merchant details (POST /v1/provisioning).
 */
class TerminalHubController extends Controller
{
    public function __construct(private readonly TerminalHubClient $terminalHub) {}

    /**
     * "Provision new" tab. The serial number is picked from the devices TerminalHub has free in
     * the distributor account (anything else fails at check_device). ?sn= preselects one
     * (from "Link existing"); ?refresh=1 reloads the device list instead of the cached copy.
     */
    public function show(Request $request, string $clientId): View
    {
        $client = $this->client($clientId);
        $sn     = trim((string) $request->query('sn', ''));

        $devices = $this->terminalHub->isConfigured()
            ? $this->terminalHub->forClient($client->id)->availableDevices(fresh: $request->boolean('refresh'))
            : ['ok' => false, 'devices' => [], 'total' => null, 'truncated' => false, 'error' => null];

        return $this->page($client, [
            'prefillSn' => preg_match(TerminalHubClient::SN_PATTERN, $sn) ? $sn : '',
            'devices'   => $devices,
        ]);
    }

    /**
     * "Link existing" tab: look up a device the distributor already has in TerminalHub by its
     * serial number (GET /v1/devices/{sn}, read-only) and show what TerminalHub knows about it.
     */
    public function device(Request $request, string $clientId): View
    {
        $client = $this->client($clientId);
        $sn     = TerminalHubClient::cleanText((string) $request->query('sn', ''));

        $lookup = ['sn' => $sn ?? '', 'error' => null, 'result' => null];

        if ($sn === null) {
            if ($request->has('sn')) {
                $lookup['error'] = 'Enter the device serial number (SN).';
            }
        } elseif (! preg_match(TerminalHubClient::SN_PATTERN, $sn)) {
            $lookup['error'] = 'That is not a valid serial number. A serial number is up to 20 letters and digits.';
        } elseif (! $this->terminalHub->isConfigured()) {
            $lookup['error'] = 'TerminalHub is not set up. Add TERMINALHUB_BASE_URL, TERMINALHUB_CLIENT_ID and TERMINALHUB_CLIENT_SECRET to the environment.';
        } else {
            $result = $this->terminalHub->forClient($client->id)->device($sn);

            if ($result['ok']) {
                $lookup['result'] = $this->deviceView($result['device']);
            } else {
                $lookup['error'] = $result['error'];
            }
        }

        return $this->page($client, ['tab' => 'link', 'lookup' => $lookup]);
    }

    /**
     * The read-only Parameters calls the "API test" tab can make. Each lists the inputs it
     * needs; nothing here writes to TerminalHub.
     */
    public const TEST_CALLS = [
        'merchant-parameters' => [
            'label'  => 'A merchant’s parameter templates and values',
            'path'   => '/v1/merchants/{merchantNo}/parameters',
            'inputs' => ['merchantNo'],
        ],
        'terminal-parameters' => [
            'label'  => 'A terminal’s parameter templates and values',
            'path'   => '/v1/merchants/{merchantNo}/terminals/{terminalNo}/parameters',
            'inputs' => ['merchantNo', 'terminalNo'],
        ],
        'parameter-templates' => [
            'label'  => 'Merchant or terminal parameter templates',
            'path'   => '/v1/parameter-templates',
            'inputs' => ['scope', 'keyword', 'page', 'pageSize'],
        ],
        'pushable-devices' => [
            'label'  => 'Devices whose parameters can be pushed now',
            'path'   => '/v1/parameter-push/pushable-devices',
            'inputs' => ['sn', 'merchantName', 'page', 'pageSize'],
        ],
    ];

    /**
     * "API test" tab: run one of TerminalHub's read-only Parameters GETs and show exactly what
     * it answered. ?call= picks the call; without it the page only shows the forms.
     */
    public function apiTest(Request $request, string $clientId): View
    {
        $client = $this->client($clientId);
        $call   = (string) $request->query('call', '');
        $input  = array_map(
            static fn ($v) => is_string($v) ? trim($v) : null,
            $request->only(['merchantNo', 'terminalNo', 'scope', 'keyword', 'sn', 'merchantName', 'page', 'pageSize']),
        );

        $test = ['call' => $call, 'input' => $input, 'url' => null, 'result' => null, 'error' => null];

        if (isset(self::TEST_CALLS[$call])) {
            $def    = self::TEST_CALLS[$call];
            $rules  = [
                'merchantNo'   => [TerminalHubClient::MID_PATTERN, true, 'The MID is up to 20 letters, digits, - or _.'],
                'terminalNo'   => [TerminalHubClient::TID_PATTERN, true, 'The TID is up to 10 letters, digits, - or _.'],
                'scope'        => ['/^(merchant|terminal)$/', true, 'Choose merchant or terminal.'],
                'keyword'      => ['/^.{1,100}$/', false, 'The keyword is up to 100 characters.'],
                'sn'           => ['/^[A-Za-z0-9]{1,20}$/', false, 'The SN is up to 20 letters and digits.'],
                'merchantName' => ['/^.{1,100}$/', false, 'The merchant name is up to 100 characters.'],
                'page'         => ['/^([1-9]\d{0,4}|100000)$/', false, 'Page is a number from 1 to 100000.'],
                'pageSize'     => ['/^([1-9]\d?|100)$/', false, 'Page size is a number from 1 to 100.'],
            ];

            $path  = $def['path'];
            $query = [];
            foreach ($def['inputs'] as $name) {
                [$pattern, $required, $message] = $rules[$name];
                $value = $input[$name] ?? '';
                if ($value === '' || $value === null) {
                    if ($required) {
                        $test['error'] = 'Fill in '.$name.'.';
                        break;
                    }
                    continue;
                }
                if (! preg_match($pattern, $value)) {
                    $test['error'] = $message;
                    break;
                }
                if (str_contains($path, '{'.$name.'}')) {
                    $path = str_replace('{'.$name.'}', rawurlencode($value), $path);
                } else {
                    $query[$name] = $value;
                }
            }

            if ($test['error'] === null) {
                $test['url'] = $this->terminalHub->baseUrl().$path.($query ? '?'.http_build_query($query) : '');

                if (! $this->terminalHub->isConfigured()) {
                    $test['error'] = 'TerminalHub is not set up. Add TERMINALHUB_BASE_URL, TERMINALHUB_CLIENT_ID and TERMINALHUB_CLIENT_SECRET to the environment.';
                } else {
                    $test['result'] = $this->terminalHub->forClient($client->id)->read($path, $query, 'test-'.$call);
                }
            }
        } elseif ($call !== '') {
            $test['error'] = 'Unknown call.';
        }

        // MIDs and TIDs this client was provisioned with, offered as suggestions.
        $known = TerminalProvisioning::query()->where('client_id', $client->id)->latest()->get();

        return $this->page($client, [
            'tab'       => 'test',
            'test'      => $test,
            'testCalls' => self::TEST_CALLS,
            'knownMids' => $known->map(fn ($p) => (string) ($p->merchant['merchantNo'] ?? ''))->filter()->unique()->values()->all(),
            'knownTids' => $known->flatMap(fn ($p) => array_column((array) $p->terminals, 'terminalNo'))->filter()->unique()->values()->all(),
        ]);
    }

    /** What the "Card payments" tab can run against TerminalHub's card-present API. */
    public const CARD_CALLS = [
        'events'       => ['label' => 'Read events', 'call' => 'GET /v1/cp/events'],
        'webhook-test' => ['label' => 'Send a test webhook', 'call' => 'POST /v1/cp/webhooks/test'],
        'merchant'     => ['label' => 'This merchant’s status', 'call' => 'GET /v1/cp/merchants/{smid}'],
        'terminals'    => ['label' => 'This merchant’s terminals', 'call' => 'GET /v1/cp/merchants/{smid}/terminals'],
    ];

    /**
     * "Card payments" tab (admins only: events and the test webhook are not per client):
     * setup status, the URLs to give ITL, a few signed test calls and the events received.
     */
    public function cardPayments(Request $request, CardPresentClient $cardPresent, CardPresentPayments $payments, string $clientId): View
    {
        $this->adminOnly();
        $client = $this->client($clientId);
        $config = $cardPresent->config();
        $smid   = CardPresentConfig::merchantIdFor($client);

        $merchant  = TerminalHubMerchant::query()->where('client_id', $client->id)->first();
        $terminals = ['ok' => false, 'items' => [], 'error' => null];
        if ($merchant?->isActive() && $config->isConfigured()) {
            $terminals = $payments->terminals($merchant, fresh: $request->boolean('refresh'));
        }
        $sales = TerminalHubPayment::query()->where('client_id', $client->id)->where('type', 'sale')
            ->where('status', 'approved')->latest('updated_at')->limit(25)->get();

        return $this->page($client, [
            'tab'  => 'card',
            'card' => [
                'problems'    => $config->problems(),
                'sandbox'     => $config->isSandbox(),
                'keyId'       => $config->keyId(),
                'publicKids'  => array_keys($config->publicKeys()),
                'smid'        => $smid,
                'webhookUrl'  => $config->webhookUrl(),
                'priceUrl'    => $config->priceUrl(),
                'webhookOk'   => CardPresentConfig::registrable($config->webhookUrl()),
                'priceOk'     => CardPresentConfig::registrable($config->priceUrl()),
                'calls'       => self::CARD_CALLS,
                'result'      => session('cardResult'),
                'events'      => TerminalHubEvent::query()
                    ->where(fn ($q) => $q->where('simphub_merchant_id', $smid)->orWhereNull('simphub_merchant_id'))
                    ->latest('id')->limit(25)->get(),
                'payments'    => TerminalHubPayment::query()->where('simphub_merchant_id', $smid)->latest('updated_at')->limit(25)->get(),
                'merchant'    => $merchant,
                'knownMids'   => TerminalProvisioning::query()->where('client_id', $client->id)->latest()->get()
                    ->map(fn ($p) => (string) ($p->merchant['merchantNo'] ?? ''))->filter()->unique()->values()->all(),
                'settingLabels' => CardPresentPayments::SETTINGS,
                'terminals'   => $terminals,
                'active'      => CardPresentPayments::activeTerminals($terminals['items']),
                'waiting'     => CardPresentPayments::waitingTerminals($terminals['items']),
                'revoked'     => array_values(array_filter($terminals['items'], fn ($t) => ($t['status'] ?? '') === 'revoked')),
                // Needs checking: unknown (pending_review) or flagged payments.
                'needsChecking' => TerminalHubPayment::query()->where('client_id', $client->id)
                    ->where(fn ($q) => $q->where('status', 'pending_review')->orWhere('needs_review', true))
                    ->latest('updated_at')->get(),
                'sales'       => $sales,
                'refundable'  => $sales->mapWithKeys(fn ($s) => [$s->payment_id => $payments->refundableCents($s)])->all(),
                'followUps'   => TerminalHubPayment::query()->where('client_id', $client->id)->whereIn('type', ['void', 'refund'])
                    ->latest('updated_at')->limit(25)->get(),
                'requests'    => TerminalHubRequest::query()->where('client_id', $client->id)
                    ->whereIn('status', [TerminalHubRequest::STATUS_AWAITING_APPROVAL, TerminalHubRequest::STATUS_UNKNOWN])
                    ->latest('id')->get(),
                'actor'       => CardPresentActor::current(),
            ],
        ]);
    }

    public function cardPaymentsRun(Request $request, CardPresentClient $cardPresent, string $clientId): RedirectResponse
    {
        $this->adminOnly();
        $client = $this->client($clientId);
        $call   = (string) $request->input('call');
        abort_unless(isset(self::CARD_CALLS[$call]), 404);

        $smid   = CardPresentConfig::merchantIdFor($client);
        $cp     = $cardPresent->forClient($client->id);
        $result = match ($call) {
            'events'       => $cp->events(),
            'webhook-test' => $cp->webhookTest(),
            'merchant'     => $cp->merchant($smid),
            'terminals'    => $cp->terminals($smid),
        };

        $raw = $result['raw'];
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        return redirect()->route('inbound.clients.terminals.card', $client->id)->with('cardResult', [
            'call'     => $call,
            'label'    => self::CARD_CALLS[$call]['call'],
            'status'   => $result['status'],
            'verified' => $result['verified'],
            'ok'       => $result['ok'],
            'error'    => $result['error'],
            'ms'       => $result['ms'],
            'body'     => is_array($decoded)
                ? json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                : mb_substr((string) $raw, 0, 20000),
        ]);
    }

    private function adminOnly(): void
    {
        abort_if(auth()->user()?->isAgent() ?? true, 403);
    }

    private function page(Client $client, array $extra = []): View
    {
        $provisionings = TerminalProvisioning::query()
            ->where('client_id', $client->id)
            ->latest()
            ->get();

        $liveTerminals = $this->liveTerminals($client, $provisionings);

        return view('inbound::clients.terminals', array_merge([
            'client'         => $client,
            'liveTerminals'  => $liveTerminals,
            'merchant'       => $this->merchantDefaults($client, $provisionings->firstWhere('status', TerminalProvisioning::STATUS_SUCCESS)),
            'provisionings'  => $provisionings,
            'configured'     => $this->terminalHub->isConfigured(),
            'baseUrl'        => $this->terminalHub->baseUrl(),
            'idempotencyKey' => old('idempotency_key') ?: (string) Str::uuid(),
            'maxTerminals'   => TerminalHubClient::MAX_TERMINALS,
            'tab'            => 'new',
            'prefillSn'      => '',
            'devices'        => ['ok' => false, 'devices' => [], 'total' => null, 'truncated' => false, 'error' => null],
            'lookup'         => ['sn' => '', 'error' => null, 'result' => null],
            // Every call made for this client, newest first (TerminalHubClient logs them all).
            'apiLogs'        => TerminalHubApiLog::query()->where('client_id', $client->id)->latest('id')->limit(50)->get(),
        ], $extra));
    }

    /**
     * The client's terminals as TerminalHub has them now, for every MID this client was
     * provisioned under (successful or not-confirmed runs). ?refresh=1 skips the short cache.
     *
     * @return array{mids: list<string>, terminals: list<array>, errors: array<string, string>}
     */
    private function liveTerminals(Client $client, $provisionings): array
    {
        $mids = $provisionings
            ->whereIn('status', [TerminalProvisioning::STATUS_SUCCESS, TerminalProvisioning::STATUS_UNKNOWN])
            ->map(fn (TerminalProvisioning $p) => (string) ($p->merchant['merchantNo'] ?? ''))
            ->filter(fn (string $mid) => preg_match(TerminalHubClient::MID_PATTERN, $mid) === 1)
            ->unique()
            ->values()
            ->all();

        $result = ['mids' => $mids, 'terminals' => [], 'errors' => []];
        if ($mids === [] || ! $this->terminalHub->isConfigured()) {
            return $result;
        }

        $fresh = request()->boolean('refresh');
        foreach ($mids as $mid) {
            $list = $this->terminalHub->forClient($client->id)->merchantTerminals($mid, $fresh);
            if ($list['ok']) {
                array_push($result['terminals'], ...$list['terminals']);
            } else {
                $result['errors'][$mid] = $list['error'];
            }
        }

        return $result;
    }

    /**
     * The device as the page shows it: the main facts first, then everything TerminalHub
     * returned. Fields per TerminalHub's spec: sn, model, online, lastHeartbeatAt,
     * merchantNo, merchantName, terminalNo, installedApps… A device is free when it has no
     * terminalNo.
     *
     * @return array{summary: array<string, string>, state: ?string, bound: bool, sn: ?string, details: array<string, string>}
     */
    private function deviceView(array $device): array
    {
        $first = static function (array $paths) use ($device): ?string {
            foreach ($paths as $path) {
                $value = data_get($device, $path);
                if (is_scalar($value) && trim((string) $value) !== '') {
                    return is_bool($value) ? ($value ? 'Yes' : 'No') : trim((string) $value);
                }
            }

            return null;
        };

        $sn    = $first(['sn', 'serialNumber', 'serialNo']);
        $tid   = $first(['terminalNo', 'terminal.terminalNo', 'tid', 'boundTerminalNo']);
        $state = $first(['state', 'status']) ?? ($tid !== null ? 'Bound' : 'Not bound');

        $summary = array_filter([
            'Serial number (SN)' => $sn,
            'Model'              => $first(['model', 'modelName', 'deviceModel', 'model.name']),
            'State'              => $state,
            'Online'             => $first(['online']),
            'Merchant (MID)'     => $first(['merchantNo', 'merchant.merchantNo', 'merchantId', 'mid']),
            'Merchant name'      => $first(['merchantName']),
            'Terminal (TID)'     => $tid,
            'Last heartbeat'     => $first(['lastHeartbeatAt']),
        ], static fn ($v) => $v !== null);

        $details = [];
        foreach ($device as $key => $value) {
            $details[(string) $key] = is_scalar($value) || $value === null
                ? (is_bool($value) ? ($value ? 'true' : 'false') : (string) ($value ?? '—'))
                : (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        return [
            'summary' => $summary,
            'state'   => $state,
            'bound'   => $tid !== null || in_array(strtolower((string) $state), ['bound', 'assigned', 'active'], true),
            'sn'      => $sn,
            'details' => $details,
        ];
    }

    public function provision(Request $request, string $clientId): RedirectResponse
    {
        $client = $this->client($clientId);

        if (! $this->terminalHub->isConfigured()) {
            return back()->withInput()->with('error', 'TerminalHub is not set up. Add TERMINALHUB_BASE_URL, TERMINALHUB_CLIENT_ID and TERMINALHUB_CLIENT_SECRET to the environment.');
        }

        // TerminalHub can take up to 75s (it stops itself then); don't let PHP give up first.
        @set_time_limit(150);

        // TerminalHub takes "&" only written as "and"; do that for the admin instead of refusing.
        $request->merge([
            'merchant'  => array_map(fn ($v) => is_string($v) ? TerminalHubClient::cleanText($v) : $v, (array) $request->input('merchant', [])),
            'terminals' => array_map(
                fn ($t) => is_array($t) ? array_map(fn ($v) => is_string($v) ? TerminalHubClient::cleanText($v) : $v, $t) : $t,
                (array) $request->input('terminals', []),
            ),
        ]);

        $plainText = static function (string $attribute, mixed $value, \Closure $fail): void {
            if (is_string($value) && TerminalHubClient::hasForbiddenText($value)) {
                $fail('Use plain letters, numbers and simple punctuation: TerminalHub does not accept accented letters or " \\ < > = \'.');
            }
        };

        $validated = $request->validate([
            'idempotency_key'          => ['required', 'string', 'regex:'.TerminalHubClient::KEY_PATTERN],
            'merchant.merchantNo'      => ['required', 'string', 'regex:'.TerminalHubClient::MID_PATTERN],
            'merchant.name'            => ['required', 'string', 'max:100', $plainText],
            'merchant.contactName'     => ['nullable', 'string', 'max:100', $plainText],
            'merchant.contactPhone'    => ['nullable', 'string', 'max:30', $plainText],
            'merchant.email'           => ['nullable', 'email', 'max:100', $plainText],
            'merchant.city'            => ['nullable', 'string', 'max:100', $plainText],
            'merchant.postCode'        => ['nullable', 'string', 'max:20', $plainText],
            'merchant.address'         => ['nullable', 'string', 'max:255', $plainText],
            'merchant.registerAddress' => ['nullable', 'string', 'max:255', $plainText],
            'terminals'                => ['required', 'array', 'min:1', 'max:'.TerminalHubClient::MAX_TERMINALS],
            'terminals.*.terminalNo'   => ['required', 'string', 'regex:'.TerminalHubClient::TID_PATTERN, 'distinct:ignore_case'],
            'terminals.*.sn'           => ['nullable', 'string', 'regex:'.TerminalHubClient::SN_PATTERN, 'distinct:ignore_case'],
        ], [
            'terminals.max'                   => 'TerminalHub takes at most '.TerminalHubClient::MAX_TERMINALS.' terminals at a time. Provision the rest in a second request.',
            'terminals.*.terminalNo.required' => 'Each terminal needs a terminal number (TID).',
            'terminals.*.terminalNo.distinct' => 'The same terminal number is entered twice.',
            'terminals.*.sn.distinct'         => 'The same serial number is entered twice.',
            'merchant.merchantNo.regex'       => 'The MID can be up to 20 letters, digits, - or _ (no spaces).',
            'terminals.*.terminalNo.regex'    => 'A TID can be up to 10 letters, digits, - or _ (no spaces).',
            'terminals.*.sn.regex'            => 'A serial number is up to 20 letters and digits.',
            'idempotency_key.regex'           => 'Please reload the page and submit again.',
        ], [
            'merchant.merchantNo' => 'Merchant ID (MID)',
            'merchant.name'       => 'merchant name',
            'merchant.email'      => 'email',
        ]);

        // The MID is what the admin typed (from the merchant's VAR sheet).
        $merchant  = $this->clean($validated['merchant']);
        $merchant['registerAddress'] ??= $merchant['address'] ?? null;
        $merchant  = array_filter($merchant, static fn ($v) => $v !== null);
        $terminals = array_values(array_map(
            fn (array $t) => array_filter($this->clean($t), static fn ($v) => $v !== null),
            $validated['terminals'],
        ));

        // A TID belongs to one merchant across TerminalHub. Catch the ones SimpHub already
        // provisioned for another client before sending (TerminalHub checks the rest).
        // Keyed like the form rows, so each error lands on its own row.
        $tids = array_map(static fn (array $t) => trim((string) $t['terminalNo']), $validated['terminals']);
        if ($taken = $this->tidsTakenByOtherClients($client, $tids)) {
            return back()->withInput()->withErrors($taken);
        }

        $externalRef = (string) $client->pms_client_id;
        $body        = ['externalRef' => $externalRef, 'merchant' => $merchant, 'terminals' => $terminals];
        $key         = $this->idempotencyKeyFor($client, $validated['idempotency_key'], $externalRef, $merchant, $terminals);

        $result = $this->terminalHub->forClient($client->id)->provision($body, $key);

        // Devices may now be bound: the next page load asks TerminalHub for a fresh list.
        $this->terminalHub->forgetAvailableDevices();
        $this->terminalHub->forgetMerchantTerminals($merchant['merchantNo']);

        $status = match ($result['outcome']) {
            TerminalHubClient::OUTCOME_SUCCESS => TerminalProvisioning::STATUS_SUCCESS,
            TerminalHubClient::OUTCOME_UNKNOWN => TerminalProvisioning::STATUS_UNKNOWN,
            default                            => TerminalProvisioning::STATUS_FAILED,
        };

        $record = TerminalProvisioning::query()->updateOrCreate(['idempotency_key' => $key], [
            'client_id'    => $client->id,
            'external_ref' => $externalRef,
            'merchant'     => $merchant,
            'terminals'    => $terminals,
            'status'       => $status,
            'http_status'  => $result['status'],
            'response'     => $result['body'],
            'error'        => $result['error'],
            'created_by'   => auth()->id(),
        ]);

        $event = match ($status) {
            TerminalProvisioning::STATUS_SUCCESS => 'TERMINALS_PROVISIONED',
            TerminalProvisioning::STATUS_UNKNOWN => 'TERMINAL_PROVISIONING_UNCONFIRMED',
            default                              => 'TERMINAL_PROVISIONING_FAILED',
        };
        AuditLogger::log($event, 'client', (string) $client->id, [
            'provisioning_id' => $record->id,
            'terminal_nos'    => array_column($terminals, 'terminalNo'),
            'http_status'     => $result['status'],
            'replayed'        => $result['replayed'],
            'error'           => $result['error'],
        ]);

        if ($result['ok']) {
            $count   = count($terminals);
            $message = $count === 1 ? 'Terminal provisioned in TerminalHub.' : "{$count} terminals provisioned in TerminalHub.";
            if ($result['replayed']) {
                $message .= ' (TerminalHub had already done this request and returned its earlier result.)';
            }

            return redirect()->route('inbound.clients.terminals', $client->id)->with('success', $message);
        }

        // Not confirmed: keep the same key and form, so clicking Provision again finishes
        // the same request instead of starting a new one.
        if ($status === TerminalProvisioning::STATUS_UNKNOWN) {
            return back()->withInput(array_merge($request->all(), ['idempotency_key' => $key]))->with('warning', $result['error']);
        }

        // A retryable failure keeps the same key, so trying again can't provision twice. A
        // rejected request needs a fix, and its corrected body goes out under a new key.
        return back()
            ->withInput($result['retryable'] ? array_merge($request->all(), ['idempotency_key' => $key]) : $request->except('idempotency_key'))
            ->with('error', $result['error']);
    }

    /**
     * The Idempotency-Key to send. TerminalHub replays the same key with the same body, and
     * refuses the same key with a different body (422), so:
     *  - an edited form after a kept key gets a new key (it is a different request);
     *  - a key that belongs to another client is never reused;
     *  - a fresh form that repeats a request whose outcome was never confirmed reuses that
     *    request's key, so it finishes the same request instead of starting another.
     */
    private function idempotencyKeyFor(Client $client, string $submittedKey, string $externalRef, array $merchant, array $terminals): string
    {
        $existing = TerminalProvisioning::query()->where('idempotency_key', $submittedKey)->first();

        if ($existing) {
            return $existing->client_id === $client->id && $existing->sameRequestAs($externalRef, $merchant, $terminals)
                ? $submittedKey
                : (string) Str::uuid();
        }

        $unconfirmed = TerminalProvisioning::query()
            ->where('client_id', $client->id)
            ->where('status', TerminalProvisioning::STATUS_UNKNOWN)
            ->where('updated_at', '>=', now()->subHours(23)) // TerminalHub keeps keys for 24h
            ->latest()
            ->get()
            ->first(fn (TerminalProvisioning $row) => $row->sameRequestAs($externalRef, $merchant, $terminals));

        return $unconfirmed?->idempotency_key ?? $submittedKey;
    }

    /** @return array<string, string> validation errors for TIDs SimpHub provisioned for another client */
    private function tidsTakenByOtherClients(Client $client, array $tids): array
    {
        $wanted = array_map('strtolower', $tids);

        $errors = [];
        TerminalProvisioning::query()
            ->where('client_id', '!=', $client->id)
            ->whereIn('status', [TerminalProvisioning::STATUS_SUCCESS, TerminalProvisioning::STATUS_UNKNOWN])
            ->with('client:id,client_name')
            ->latest()
            ->get()
            ->each(function (TerminalProvisioning $row) use ($wanted, &$errors) {
                foreach ((array) $row->terminals as $t) {
                    $index = array_search(strtolower((string) ($t['terminalNo'] ?? '')), $wanted, true);
                    if ($index !== false && ! isset($errors["terminals.{$index}.terminalNo"])) {
                        $errors["terminals.{$index}.terminalNo"] = 'Terminal '.$t['terminalNo'].' is already provisioned for '.($row->client?->client_name ?? 'another client').'. A TID can belong to one merchant only.';
                    }
                }
            });

        return $errors;
    }

    /** Admins see every client; agents only theirs. */
    private function client(string $clientId): Client
    {
        return Client::query()->visibleTo(auth()->user())->whereKey($clientId)->firstOrFail();
    }

    /**
     * The merchant details to start from: the last successful provisioning (so a second
     * terminal needs no retyping), else what SimpHub has on the client. The MID is never
     * filled in: the admin enters it from the merchant's VAR sheet each time.
     */
    private function merchantDefaults(Client $client, ?TerminalProvisioning $last): array
    {
        if ($last) {
            return array_diff_key((array) $last->merchant, ['merchantNo' => true]);
        }

        $cash = (array) ($client->cash_discount_details ?? []);

        // Written the way TerminalHub takes it ("&" as "and"), so the admin sees what is sent.
        return array_map(static fn ($v) => TerminalHubClient::cleanText((string) $v), array_filter([
            'name'         => $cash['business_name'] ?? $client->client_name,
            'contactPhone' => $cash['phone'] ?? null,
            'email'        => $cash['email'] ?? $client->emailConfiguration?->reply_to_email ?? $client->account?->email,
            'city'         => $cash['city'] ?? null,
            'postCode'     => $cash['zip'] ?? null,
            'address'      => $cash['address'] ?? null,
        ], static fn ($v) => $v !== null && $v !== ''));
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
