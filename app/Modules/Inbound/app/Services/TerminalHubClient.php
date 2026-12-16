<?php

namespace Modules\Inbound\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Modules\Inbound\Models\TerminalHubApiLog;

/**
 * TerminalHub's provisioning API: creates (or updates) a merchant and its in-person
 * terminals in one call. The base URL, client id and client secret come from config, so
 * each environment points at its own TerminalHub.
 *
 * Every SimpHub caller goes through this class, so TerminalHub's integration rules live
 * here, not in a controller:
 *  - Auth: OAuth client credentials (POST /oauth/token). The bearer token lasts an hour; it
 *    is cached (encrypted) and renewed a minute early, or when TerminalHub answers 401.
 *  - Idempotency-Key: 8–100 characters, one per business action. The same key and body
 *    within 24h replays the first result (Idempotent-Replayed: true); the same key with a
 *    different body is refused (422), so a changed request needs a new key.
 *  - The call is synchronous and TerminalHub stops itself at 75s, so our timeout is longer.
 *  - 409 idempotency_in_progress, 502 nexgo_outcome_unknown and a timeout do NOT mean it
 *    failed: the outcome is unknown, and the same key (and body) must be sent again to
 *    finish (every step is an upsert).
 *  - At most 20 terminals per request. Free text is printable ASCII without " \ < > & = '
 *    ("&" is written "and"). Unknown body fields are refused (400), so only known ones go.
 */
class TerminalHubClient
{
    public const OUTCOME_SUCCESS = 'success';

    public const OUTCOME_FAILED = 'failed';

    /** TerminalHub may or may not have finished: resend the same key and body. */
    public const OUTCOME_UNKNOWN = 'unknown';

    public const MAX_TERMINALS = 20;

    public const KEY_MIN = 8;

    public const KEY_MAX = 100;

    /** Printable ASCII, minus the characters TerminalHub refuses in free text. */
    public const TEXT_PATTERN = '/^[\x20-\x7E]*$/';

    public const FORBIDDEN_CHARS = ['"', '\\', '<', '>', '&', '=', "'"];

    /** Merchant and terminal fields TerminalHub accepts (its OpenAPI spec); anything else is a 400. */
    public const MERCHANT_FIELDS = ['merchantNo', 'name', 'contactName', 'contactPhone', 'email', 'areaCode', 'postCode', 'city', 'address', 'registerAddress', 'taxNo', 'remark', 'customParameters'];

    public const TERMINAL_FIELDS = ['terminalNo', 'sn', 'customParameters'];

    // Formats from TerminalHub's OpenAPI spec (GET {base}/v1/openapi.json).
    public const MID_PATTERN = '/^[A-Za-z0-9_-]{1,20}$/';

    public const TID_PATTERN = '/^[A-Za-z0-9_-]{1,10}$/';

    public const SN_PATTERN = '/^[A-Za-z0-9]{1,20}$/';

    public const KEY_PATTERN = '/^[A-Za-z0-9\-_.:]{8,100}$/';

    /** Devices per page of GET /v1/devices (TerminalHub's maximum), and how many pages to read. */
    private const DEVICE_PAGE_SIZE = 100;

    private const DEVICE_MAX_PAGES = 20;

    /** How long the available-device list is reused before asking TerminalHub again. */
    private const DEVICE_CACHE_SECONDS = 120;

    /** TerminalHub stops a provisioning call itself at 75s; wait a little longer than that. */
    private const DEFAULT_TIMEOUT_SECONDS = 90;

    /** Renew this many seconds before TerminalHub says the token expires. */
    private const TOKEN_EARLY_RENEW_SECONDS = 60;

    /** How long to keep a token when TerminalHub doesn't say how long it lasts. */
    private const TOKEN_DEFAULT_TTL_SECONDS = 300;

    public function isConfigured(): bool
    {
        return $this->baseUrl() !== ''
            && trim((string) config('services.terminalhub.client_id')) !== ''
            && trim((string) config('services.terminalhub.client_secret')) !== '';
    }

    public function baseUrl(): string
    {
        return rtrim(trim((string) config('services.terminalhub.base_url')), '/');
    }

    /** The OAuth token endpoint: TERMINALHUB_TOKEN_URL, else {base URL}/oauth/token. */
    public function tokenUrl(): string
    {
        $url = trim((string) config('services.terminalhub.token_url'));

        return $url !== '' ? $url : $this->baseUrl().'/oauth/token';
    }

    /** Seconds to wait for TerminalHub; never shorter than its own 75s limit. */
    public function timeout(): int
    {
        return max(80, (int) config('services.terminalhub.timeout', self::DEFAULT_TIMEOUT_SECONDS));
    }

    /** Free text as TerminalHub takes it: trimmed, "&" written as "and", spaces collapsed. */
    public static function cleanText(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) preg_replace('/\s+/', ' ', preg_replace('/\s*&\s*/', ' and ', $value)));

        return $value === '' ? null : $value;
    }

    /** True when TerminalHub would refuse this free text. */
    public static function hasForbiddenText(string $value): bool
    {
        if (! preg_match(self::TEXT_PATTERN, $value)) {
            return true;
        }

        foreach (self::FORBIDDEN_CHARS as $char) {
            if (str_contains($value, $char)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A bearer token for TerminalHub, from the cache unless $fresh.
     *
     * @throws TerminalHubAuthException when TerminalHub won't issue one
     * @throws ConnectionException
     */
    public function accessToken(bool $fresh = false): string
    {
        $cacheKey = 'terminalhub:token:'.sha1($this->baseUrl().'|'.config('services.terminalhub.client_id'));

        if (! $fresh && ($cached = Cache::get($cacheKey))) {
            try {
                return Crypt::decryptString($cached);
            } catch (\Throwable) {
                // APP_KEY changed or the entry is damaged: fetch a new token below.
            }
        }

        $form     = ['grant_type' => 'client_credentials'];
        $response = $this->logged(
            'token', 'POST', $this->tokenUrl(),
            ['Authorization' => 'Basic [client id and secret, not logged]', 'Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'application/json'],
            $form, null,
            fn () => Http::asForm()
                ->acceptJson()
                ->withBasicAuth((string) config('services.terminalhub.client_id'), (string) config('services.terminalhub.client_secret'))
                ->timeout(30)
                ->post($this->tokenUrl(), $form),
        );

        $token = $response->successful() ? trim((string) $response->json('access_token')) : '';

        if ($token === '') {
            Cache::forget($cacheKey);
            Log::warning('TerminalHub token request failed', [
                'status' => $response->status(),
                'body'   => mb_substr($response->body(), 0, 1000),
            ]);

            throw new TerminalHubAuthException(
                $response->status() === 401 || $response->status() === 400
                    ? 'TerminalHub did not accept SimpHub\'s client ID and secret. Check TERMINALHUB_CLIENT_ID and TERMINALHUB_CLIENT_SECRET.'
                    : 'Could not get a TerminalHub access token ('.self::errorMessage(is_array($response->json()) ? $response->json() : null, $response->status(), $response->body()).').',
                $response->status(),
            );
        }

        $expiresIn = (int) $response->json('expires_in', 0);
        $ttl       = $expiresIn > 0 ? max(30, $expiresIn - self::TOKEN_EARLY_RENEW_SECONDS) : self::TOKEN_DEFAULT_TTL_SECONDS;
        Cache::put($cacheKey, Crypt::encryptString($token), $ttl);

        return $token;
    }

    /**
     * POST /v1/provisioning.
     *
     * `retryable` means: send the same key with the same body again (safe, never provisions
     * twice). When it is false, a changed request must go out under a new key.
     *
     * @param  array{externalRef?: string, merchant: array, terminals: array<int, array>}  $body
     * @return array{ok: bool, outcome: string, status: ?int, body: ?array, error: ?string, retryable: bool, replayed: bool}
     *
     * @throws InvalidArgumentException when the request breaks TerminalHub's rules (a caller bug)
     */
    public function provision(array $body, string $idempotencyKey): array
    {
        $this->assertValidRequest($body, $idempotencyKey);

        try {
            $response = $this->sendProvisioning($body, $idempotencyKey, $this->accessToken());

            // The cached token may have expired or been revoked: get a new one and send the
            // same request again (same Idempotency-Key, so it can't provision twice).
            if ($response->status() === 401) {
                $response = $this->sendProvisioning($body, $idempotencyKey, $this->accessToken(fresh: true));
            }
        } catch (TerminalHubAuthException $e) {
            // Nothing was sent without a token, so nothing was provisioned.
            return $this->result(self::OUTCOME_FAILED, $e->status, null, $e->getMessage(), retryable: true);
        } catch (ConnectionException $e) {
            Log::warning('TerminalHub provisioning: no answer from TerminalHub', [
                'idempotency_key' => $idempotencyKey,
                'error'           => $e->getMessage(),
            ]);

            // A timeout may have reached TerminalHub, which keeps working: never assume it failed.
            if (self::isTimeout($e)) {
                return $this->result(self::OUTCOME_UNKNOWN, null, null,
                    'TerminalHub did not answer in time, so it is not confirmed whether the terminals were provisioned. Click Provision again (without changing anything) to finish or confirm it.',
                    retryable: true);
            }

            return $this->result(self::OUTCOME_FAILED, null, null, 'Could not reach TerminalHub. Please try again.', retryable: true);
        }

        $json     = is_array($response->json()) ? $response->json() : null;
        $status   = $response->status();
        $code     = self::errorCode($json);
        $replayed = strtolower((string) $response->header('Idempotent-Replayed')) === 'true';

        if ($response->successful()) {
            // TerminalHub answers {"provisioning": {"status": "running|completed|failed", ...}, "merchant": ...}.
            $state = strtolower((string) ($json['provisioning']['status'] ?? $json['status'] ?? ''));

            if ($state === 'failed') {
                $error = $json['provisioning']['error'] ?? null;

                return $this->result(self::OUTCOME_FAILED, $status, $json,
                    'TerminalHub could not finish provisioning'.(is_array($error) ? ': '.($error['message'] ?? '').' ['.($error['code'] ?? '').']' : '.'),
                    retryable: true, replayed: $replayed);
            }

            // A 2xx that hasn't completed yet (running) is not confirmed: resend to finish.
            if ($state !== '' && $state !== 'completed') {
                return $this->result(self::OUTCOME_UNKNOWN, $status, $json,
                    "TerminalHub answered with status \"{$state}\" instead of completed. Click Provision again (without changing anything) to finish it.",
                    retryable: true, replayed: $replayed);
            }

            return $this->result(self::OUTCOME_SUCCESS, $status, $json, null, retryable: false, replayed: $replayed);
        }

        Log::warning('TerminalHub provisioning not completed', [
            'idempotency_key' => $idempotencyKey,
            'status'          => $status,
            'body'            => mb_substr($response->body(), 0, 2000),
        ]);

        // A 409 is usually "device, TID or terminal is taken" (a real failure); only this code
        // means the same request is still running.
        if ($code === 'idempotency_in_progress') {
            return $this->result(self::OUTCOME_UNKNOWN, $status, $json,
                'TerminalHub is still working on this request. Wait a minute, then click Provision again (without changing anything) to see the result.',
                retryable: true);
        }

        if ($status === 502 || $code === 'nexgo_outcome_unknown') {
            return $this->result(self::OUTCOME_UNKNOWN, $status, $json,
                'TerminalHub could not confirm the result with NEXGO, so the terminals may or may not be provisioned. Click Provision again (without changing anything) to finish or confirm it.',
                retryable: true);
        }

        // Rate limit or a server error: the same request may be sent again. A 4xx needs a fix first.
        $retryable = $status === 429 || $response->serverError();

        return $this->result(self::OUTCOME_FAILED, $status, $json, self::errorMessage($json, $status, $response->body()), retryable: $retryable);
    }

    /**
     * Devices in the distributor account that are not bound to a terminal yet, i.e. the
     * serial numbers provisioning can use (GET /v1/devices, read page by page). TerminalHub
     * rejects any other SN at check_device, so the form offers only these.
     *
     * @return array{ok: bool, devices: list<array{sn: string, model: ?string, online: ?bool}>, total: ?int, truncated: bool, error: ?string}
     */
    public function availableDevices(bool $fresh = false): array
    {
        $cacheKey = $this->deviceCacheKey();
        if (! $fresh && is_array($cached = Cache::get($cacheKey))) {
            return $cached;
        }

        $devices = [];
        $total   = null;
        $pages   = 1;

        try {
            for ($page = 1; $page <= min($pages, self::DEVICE_MAX_PAGES); $page++) {
                $path     = '/v1/devices?page='.$page.'&pageSize='.self::DEVICE_PAGE_SIZE;
                $response = $this->get($path, $this->accessToken(), 'devices');
                if ($response->status() === 401) {
                    $response = $this->get($path, $this->accessToken(fresh: true), 'devices');
                }

                $json = $response->json();
                if (! $response->successful() || ! is_array($json) || ! is_array($json['items'] ?? null)) {
                    $status = $response->status();

                    return ['ok' => false, 'devices' => [], 'total' => null, 'truncated' => false, 'error' => match (true) {
                        $status === 403 => 'SimpHub\'s TerminalHub client is not allowed to list devices (it needs the devices:read scope).',
                        $status === 429 => 'TerminalHub is receiving too many requests. Wait a minute and reload.',
                        default         => 'Could not load the device list: '.self::errorMessage(is_array($json) ? $json : null, $status, $response->body()),
                    }];
                }

                $total = isset($json['total']) ? (int) $json['total'] : $total;
                $pages = max(1, (int) ($json['totalPages'] ?? 1));

                foreach ($json['items'] as $item) {
                    $sn = is_array($item) ? trim((string) ($item['sn'] ?? '')) : '';
                    // Free = not bound to any terminal.
                    if ($sn !== '' && ($item['terminalNo'] ?? null) === null) {
                        $devices[] = ['sn' => $sn, 'model' => $item['model'] ?? null, 'online' => $item['online'] ?? null];
                    }
                }
            }
        } catch (TerminalHubAuthException $e) {
            return ['ok' => false, 'devices' => [], 'total' => null, 'truncated' => false, 'error' => $e->getMessage()];
        } catch (ConnectionException) {
            return ['ok' => false, 'devices' => [], 'total' => null, 'truncated' => false, 'error' => 'Could not reach TerminalHub to load the device list.'];
        }

        usort($devices, static fn ($a, $b) => strnatcasecmp($a['sn'], $b['sn']));

        $result = ['ok' => true, 'devices' => $devices, 'total' => $total, 'truncated' => $pages > self::DEVICE_MAX_PAGES, 'error' => null];
        Cache::put($cacheKey, $result, self::DEVICE_CACHE_SECONDS);

        return $result;
    }

    /**
     * A merchant's terminals as TerminalHub has them now (GET /v1/merchants/{mid}/terminals),
     * each with its bound device's model and online status from
     * GET /v1/merchants/{mid}/devices. Cached briefly; $fresh asks TerminalHub again.
     *
     * @return array{ok: bool, terminals: list<array{terminalNo: string, merchantNo: string, sn: ?string, state: ?string, changedAt: ?string, createdAt: ?string, model: ?string, online: ?bool, lastOnlineAt: ?string}>, error: ?string}
     */
    public function merchantTerminals(string $merchantNo, bool $fresh = false): array
    {
        if (! preg_match(self::MID_PATTERN, $merchantNo)) {
            return ['ok' => false, 'terminals' => [], 'error' => 'Not a valid MID.'];
        }

        $cacheKey = $this->merchantTerminalsCacheKey($merchantNo);
        if (! $fresh && is_array($cached = Cache::get($cacheKey))) {
            return $cached;
        }

        $base      = '/v1/merchants/'.rawurlencode($merchantNo);
        $terminals = $this->allPages($base.'/terminals');
        if (! $terminals['ok']) {
            return ['ok' => false, 'terminals' => [], 'error' => $terminals['error']];
        }

        // Device details are extra: if they can't load, the terminals still show.
        $devices = $this->allPages($base.'/devices');
        $bySn    = [];
        foreach ($devices['ok'] ? $devices['items'] : [] as $d) {
            if (is_array($d) && isset($d['sn'])) {
                $bySn[strtolower((string) $d['sn'])] = $d;
            }
        }

        $rows = [];
        foreach ($terminals['items'] as $t) {
            if (! is_array($t) || ! isset($t['terminalNo'])) {
                continue;
            }
            $sn     = isset($t['sn']) && $t['sn'] !== '' ? (string) $t['sn'] : null;
            $device = $sn !== null ? ($bySn[strtolower($sn)] ?? null) : null;
            $rows[] = [
                'terminalNo'   => (string) $t['terminalNo'],
                'merchantNo'   => (string) ($t['merchantNo'] ?? $merchantNo),
                'sn'           => $sn,
                'state'        => $t['state'] ?? null,
                'changedAt'    => $t['boundOrUnboundAt'] ?? null,
                'createdAt'    => $t['createdAt'] ?? null,
                'model'        => $device['model'] ?? null,
                'online'       => $device['online'] ?? null,
                'lastOnlineAt' => $device['lastOnlineAt'] ?? null,
            ];
        }
        usort($rows, static fn ($a, $b) => strnatcasecmp($a['terminalNo'], $b['terminalNo']));

        $result = ['ok' => true, 'terminals' => $rows, 'error' => null];
        Cache::put($cacheKey, $result, self::DEVICE_CACHE_SECONDS);

        return $result;
    }

    public function forgetMerchantTerminals(string $merchantNo): void
    {
        Cache::forget($this->merchantTerminalsCacheKey($merchantNo));
    }

    private function merchantTerminalsCacheKey(string $merchantNo): string
    {
        return 'terminalhub:merchant-terminals:'.sha1($this->baseUrl().'|'.config('services.terminalhub.client_id').'|'.$merchantNo);
    }

    /**
     * Reads every page of a TerminalHub list endpoint ({page, pageSize, totalPages, items}).
     *
     * @return array{ok: bool, items: array, error: ?string}
     */
    private function allPages(string $path): array
    {
        $items = [];
        $pages = 1;
        $kind  = 'merchant-'.basename($path); // merchant-terminals | merchant-devices, in the API log

        try {
            for ($page = 1; $page <= min($pages, self::DEVICE_MAX_PAGES); $page++) {
                $url      = $path.'?page='.$page.'&pageSize='.self::DEVICE_PAGE_SIZE;
                $response = $this->get($url, $this->accessToken(), $kind);
                if ($response->status() === 401) {
                    $response = $this->get($url, $this->accessToken(fresh: true), $kind);
                }

                $json = $response->json();
                if (! $response->successful() || ! is_array($json) || ! is_array($json['items'] ?? null)) {
                    $status = $response->status();

                    return ['ok' => false, 'items' => [], 'error' => match (true) {
                        $status === 403 => 'SimpHub\'s TerminalHub client is not allowed to read this (missing scope).',
                        $status === 429 => 'TerminalHub is receiving too many requests. Wait a minute and refresh.',
                        default         => self::errorMessage(is_array($json) ? $json : null, $status, $response->body()),
                    }];
                }

                $pages = max(1, (int) ($json['totalPages'] ?? 1));
                array_push($items, ...array_values($json['items']));
            }
        } catch (TerminalHubAuthException $e) {
            return ['ok' => false, 'items' => [], 'error' => $e->getMessage()];
        } catch (ConnectionException) {
            return ['ok' => false, 'items' => [], 'error' => 'Could not reach TerminalHub.'];
        }

        return ['ok' => true, 'items' => $items, 'error' => null];
    }

    /** Drop the cached device list (after provisioning binds some of them). */
    public function forgetAvailableDevices(): void
    {
        Cache::forget($this->deviceCacheKey());
    }

    private function deviceCacheKey(): string
    {
        return 'terminalhub:available-devices:'.sha1($this->baseUrl().'|'.config('services.terminalhub.client_id'));
    }

    /**
     * GET /v1/devices/{sn}: what TerminalHub knows about one device in the distributor's
     * inventory (state, model, apps, binding). Read-only; needs the devices:read scope.
     *
     * @return array{ok: bool, status: ?int, device: ?array, error: ?string}
     */
    public function device(string $sn): array
    {
        $sn = trim($sn);
        if (! preg_match(self::SN_PATTERN, $sn)) {
            return ['ok' => false, 'status' => null, 'device' => null, 'error' => 'That is not a valid serial number (up to 20 letters and digits).'];
        }

        $path = '/v1/devices/'.rawurlencode($sn);

        try {
            $response = $this->get($path, $this->accessToken());
            if ($response->status() === 401) {
                $response = $this->get($path, $this->accessToken(fresh: true));
            }
        } catch (TerminalHubAuthException $e) {
            return ['ok' => false, 'status' => $e->status, 'device' => null, 'error' => $e->getMessage()];
        } catch (ConnectionException $e) {
            Log::warning('TerminalHub device lookup: no answer from TerminalHub', ['sn' => $sn, 'error' => $e->getMessage()]);

            return ['ok' => false, 'status' => null, 'device' => null, 'error' => 'Could not reach TerminalHub. Please try again.'];
        }

        $json   = is_array($response->json()) ? $response->json() : null;
        $status = $response->status();

        if ($response->successful() && $json !== null) {
            // Accept both a bare device and one wrapped as {"data": {...}}.
            $device = isset($json['data']) && is_array($json['data']) && ! array_is_list($json['data']) ? $json['data'] : $json;

            return ['ok' => true, 'status' => $status, 'device' => $device, 'error' => null];
        }

        $error = match (true) {
            $status === 404 => "No device with serial number {$sn} was found in the distributor's TerminalHub inventory. Check the SN on the device label.",
            $status === 403 => 'SimpHub\'s TerminalHub client is not allowed to read devices (it needs the devices:read scope). Ask TerminalHub to add it.',
            $status === 429 => 'TerminalHub is receiving too many requests. Wait a minute and try again.',
            default         => self::errorMessage($json, $status, $response->body()),
        };

        if ($status !== 404) {
            Log::warning('TerminalHub device lookup failed', ['sn' => $sn, 'status' => $status, 'body' => mb_substr($response->body(), 0, 1000)]);
        }

        return ['ok' => false, 'status' => $status, 'device' => null, 'error' => $error];
    }

    /**
     * One read-only GET for the admin "API test" tab: sends exactly the path and query given
     * and returns TerminalHub's answer as is (renewing the token once on 401). Never writes.
     *
     * @return array{ok: bool, status: ?int, json: mixed, raw: ?string, error: ?string, ms: int}
     */
    public function read(string $path, array $query = [], string $kind = 'api-test'): array
    {
        $query = array_filter($query, static fn ($v) => $v !== null && $v !== '');
        $url   = $path.($query !== [] ? '?'.http_build_query($query) : '');
        $start = microtime(true);
        $ms    = static fn () => (int) round((microtime(true) - $start) * 1000);

        try {
            $response = $this->get($url, $this->accessToken(), $kind);
            if ($response->status() === 401) {
                $response = $this->get($url, $this->accessToken(fresh: true), $kind);
            }
        } catch (TerminalHubAuthException $e) {
            return ['ok' => false, 'status' => $e->status, 'json' => null, 'raw' => null, 'error' => $e->getMessage(), 'ms' => $ms()];
        } catch (ConnectionException $e) {
            return ['ok' => false, 'status' => null, 'json' => null, 'raw' => null, 'error' => 'Could not reach TerminalHub: '.$e->getMessage(), 'ms' => $ms()];
        }

        $json = $response->json();

        return [
            'ok'     => $response->successful(),
            'status' => $response->status(),
            'json'   => $json,
            'raw'    => $response->body(),
            'error'  => $response->successful() ? null : match ($response->status()) {
                403     => 'TerminalHub refused: SimpHub\'s client is missing the scope this call needs (params:read). '.self::errorMessage(is_array($json) ? $json : null, 403, $response->body()),
                default => self::errorMessage(is_array($json) ? $json : null, $response->status(), $response->body()),
            },
            'ms'     => $ms(),
        ];
    }

    private function get(string $path, string $token, string $kind = 'device'): Response
    {
        return $this->logged(
            $kind, 'GET', $this->baseUrl().$path,
            ['Authorization' => 'Bearer [token, not logged]', 'Accept' => 'application/json'],
            null, null,
            fn () => Http::baseUrl($this->baseUrl())
                ->withToken($token)
                ->acceptJson()
                ->timeout(30)
                ->get($path),
        );
    }

    /** Tag the following calls' log rows with the SimpHub client they were made for. */
    public function forClient(?string $clientId): static
    {
        $this->logClientId = $clientId;

        return $this;
    }

    private ?string $logClientId = null;

    /**
     * Sends one call and records it in terminalhub_api_logs: what SimpHub sent and what
     * TerminalHub answered (or that it didn't). Secrets are never stored: the Authorization
     * header is replaced and an issued access_token is masked. A logging failure never
     * breaks the call itself. Public so the card-present client logs to the same table.
     *
     * @param  callable(): Response  $send
     *
     * @throws ConnectionException
     */
    public function logged(string $kind, string $method, string $url, array $headers, ?array $body, ?string $idempotencyKey, callable $send): Response
    {
        $started  = microtime(true);
        $response = null;
        $error    = null;

        try {
            return $response = $send();
        } catch (ConnectionException $e) {
            $error = $e->getMessage();

            throw $e;
        } finally {
            $this->writeLog($kind, $method, $url, $headers, $body, $idempotencyKey, $response, $error, (int) round((microtime(true) - $started) * 1000));
        }
    }

    private function writeLog(string $kind, string $method, string $url, array $headers, ?array $body, ?string $idempotencyKey, ?Response $response, ?string $error, int $ms): void
    {
        try {
            $responseBody = $response?->body();
            if ($kind === 'token' && $responseBody !== null) {
                $responseBody = (string) preg_replace('/("access_token"\s*:\s*")[^"]*(")/', '$1[not logged]$2', $responseBody);
            }

            TerminalHubApiLog::query()->create([
                'client_id'        => $this->logClientId,
                'user_id'          => auth()->id(),
                'kind'             => $kind,
                'method'           => $method,
                'url'              => mb_substr($url, 0, 500),
                'idempotency_key'  => $idempotencyKey,
                'request_headers'  => $headers,
                'request_body'     => $body,
                'response_status'  => $response?->status(),
                'response_headers' => $response ? array_map(static fn ($v) => is_array($v) ? implode(', ', $v) : (string) $v, $response->headers()) : null,
                'response_body'    => $responseBody !== null ? mb_substr($responseBody, 0, 65000) : null,
                'error'            => $error !== null ? mb_substr($error, 0, 2000) : null,
                'duration_ms'      => $ms,
            ]);
        } catch (\Throwable $e) {
            Log::warning('TerminalHub API log could not be written', ['kind' => $kind, 'error' => $e->getMessage()]);
        }
    }

    /** @throws InvalidArgumentException */
    private function assertValidRequest(array $body, string $key): void
    {
        if (! preg_match(self::KEY_PATTERN, $key)) {
            throw new InvalidArgumentException('TerminalHub Idempotency-Key must be 8–100 of A-Z a-z 0-9 - _ . :');
        }

        $terminals = $body['terminals'] ?? [];
        if (! is_array($terminals) || $terminals === [] || count($terminals) > self::MAX_TERMINALS) {
            throw new InvalidArgumentException('TerminalHub takes 1 to '.self::MAX_TERMINALS.' terminals per request.');
        }

        if (! preg_match(self::MID_PATTERN, (string) ($body['merchant']['merchantNo'] ?? ''))) {
            throw new InvalidArgumentException('TerminalHub merchantNo must be 1–20 of A-Z a-z 0-9 - _');
        }
        foreach ($terminals as $t) {
            if (! preg_match(self::TID_PATTERN, (string) ($t['terminalNo'] ?? ''))) {
                throw new InvalidArgumentException('TerminalHub terminalNo must be 1–10 of A-Z a-z 0-9 - _');
            }
            if (isset($t['sn']) && ! preg_match(self::SN_PATTERN, (string) $t['sn'])) {
                throw new InvalidArgumentException('TerminalHub sn must be 1–20 letters and digits.');
            }
        }

        $unknown = array_merge(
            array_diff(array_keys($body), ['externalRef', 'merchant', 'terminals']),
            array_diff(array_keys((array) ($body['merchant'] ?? [])), self::MERCHANT_FIELDS),
            ...array_map(static fn ($t) => array_diff(array_keys((array) $t), self::TERMINAL_FIELDS), $terminals),
        );
        if ($unknown !== []) {
            throw new InvalidArgumentException('TerminalHub refuses unknown fields: '.implode(', ', array_unique($unknown)));
        }

        $texts = array_merge([(string) ($body['externalRef'] ?? '')], array_filter((array) ($body['merchant'] ?? []), 'is_string'));
        foreach ($terminals as $t) {
            $texts = array_merge($texts, array_filter((array) $t, 'is_string'));
        }
        foreach ($texts as $text) {
            if (self::hasForbiddenText($text)) {
                throw new InvalidArgumentException('TerminalHub refuses this text (use printable ASCII without " \\ < > & = \'): '.$text);
            }
        }
    }

    private function result(string $outcome, ?int $status, ?array $body, ?string $error, bool $retryable, bool $replayed = false): array
    {
        return [
            'ok'        => $outcome === self::OUTCOME_SUCCESS,
            'outcome'   => $outcome,
            'status'    => $status,
            'body'      => $body,
            'error'     => $error,
            'retryable' => $retryable,
            'replayed'  => $replayed,
        ];
    }

    private function sendProvisioning(array $body, string $idempotencyKey, string $token): Response
    {
        return $this->logged(
            'provisioning', 'POST', $this->baseUrl().'/v1/provisioning',
            ['Authorization' => 'Bearer [token, not logged]', 'Idempotency-Key' => $idempotencyKey, 'Content-Type' => 'application/json', 'Accept' => 'application/json'],
            $body, $idempotencyKey,
            fn () => Http::baseUrl($this->baseUrl())
                ->withToken($token)
                ->withHeaders(['Idempotency-Key' => $idempotencyKey])
                ->acceptJson()
                ->asJson()
                ->timeout($this->timeout())
                ->post('/v1/provisioning', $body),
        );
    }

    private static function isTimeout(ConnectionException $e): bool
    {
        $message = strtolower($e->getMessage());

        return str_contains($message, 'timed out') || str_contains($message, 'curl error 28') || str_contains($message, 'timeout');
    }

    /** TerminalHub's machine-readable error code, e.g. nexgo_outcome_unknown. */
    private static function errorCode(?array $json): ?string
    {
        foreach ([$json['error']['code'] ?? null, $json['code'] ?? null, $json['error'] ?? null] as $candidate) {
            if (is_string($candidate) && preg_match('/^[a-z0-9_]+$/', $candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /** The most useful message TerminalHub gave, for the admin. */
    public static function errorMessage(?array $json, int $status, string $raw = ''): string
    {
        $message = $json['message'] ?? $json['error']['message'] ?? $json['error'] ?? $json['detail'] ?? $json['title'] ?? null;

        if (is_array($message)) {
            $message = json_encode($message);
        }

        // Field-level reasons, wherever TerminalHub puts them: {"field": ["msg"]}, ["msg"], or
        // [{"field"|"path"|"loc"|"param": ..., "message"|"msg"|"reason"|"detail": ...}].
        $details = [];
        $lists   = [$json['errors'] ?? null, $json['details'] ?? null, $json['violations'] ?? null, $json['invalid_params'] ?? null,
            $json['fieldErrors'] ?? null, is_array($json['error'] ?? null) ? ($json['error']['details'] ?? $json['error']['errors'] ?? null) : null];
        foreach ($lists as $list) {
            if (! is_array($list)) {
                continue;
            }
            foreach ($list as $field => $errors) {
                if (is_array($errors) && ! array_is_list($errors)) {
                    $where = $errors['field'] ?? $errors['path'] ?? $errors['loc'] ?? $errors['param'] ?? $errors['name'] ?? $errors['pointer'] ?? null;
                    $what  = $errors['message'] ?? $errors['msg'] ?? $errors['reason'] ?? $errors['detail'] ?? $errors['code'] ?? json_encode($errors);
                    $where = is_array($where) ? implode('.', $where) : $where;
                    $details[] = ($where !== null && $where !== '' ? "{$where}: " : (is_string($field) ? "{$field}: " : '')).(is_scalar($what) ? (string) $what : json_encode($what));

                    continue;
                }
                $text      = is_array($errors) ? implode(' ', array_map(static fn ($e) => is_scalar($e) ? (string) $e : json_encode($e), $errors)) : (string) $errors;
                $details[] = is_string($field) ? "{$field}: {$text}" : $text;
            }
        }
        $details = array_values(array_unique(array_filter($details, static fn ($d) => trim($d) !== '')));

        $message = trim(implode(' ', array_filter([is_string($message) ? $message : null, implode('; ', $details)])));

        if ($message === '') {
            $message = trim(mb_substr(strip_tags($raw), 0, 300));
        }

        // TerminalHub's machine code (e.g. invalid_request) helps when the message is generic.
        $code = self::errorCode($json);
        if ($code !== null && ! str_contains($message, $code)) {
            $message = trim($message.' ['.$code.']');
        }

        return "TerminalHub returned {$status}".($message !== '' ? ": {$message}" : '.');
    }
}
