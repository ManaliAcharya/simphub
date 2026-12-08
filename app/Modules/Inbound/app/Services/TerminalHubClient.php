<?php

namespace Modules\Inbound\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * TerminalHub's provisioning API: creates (or updates) a merchant and its in-person
 * terminals in one call. The base URL, client id and client secret come from config, so
 * each environment points at its own TerminalHub.
 *
 * Auth is OAuth client credentials: SimpHub exchanges the client id and secret at
 * POST /oauth/token for a short-lived bearer token, caches it (encrypted) until shortly
 * before it expires, and fetches a new one when TerminalHub answers 401.
 */
class TerminalHubClient
{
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

        $response = Http::asForm()
            ->acceptJson()
            ->withBasicAuth((string) config('services.terminalhub.client_id'), (string) config('services.terminalhub.client_secret'))
            ->timeout((int) config('services.terminalhub.timeout', 30))
            ->post($this->baseUrl().'/oauth/token', ['grant_type' => 'client_credentials']);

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
     * POST /v1/provisioning. The Idempotency-Key makes a retried request safe: TerminalHub
     * returns the first result instead of provisioning twice.
     *
     * @param  array{externalRef?: string, merchant: array, terminals: array<int, array>}  $body
     * @return array{ok: bool, status: ?int, body: ?array, error: ?string, retryable: bool}
     */
    public function provision(array $body, string $idempotencyKey): array
    {
        try {
            $response = $this->sendProvisioning($body, $idempotencyKey, $this->accessToken());

            // The cached token may have expired or been revoked: get a new one and send the
            // same request again (same Idempotency-Key, so it can't provision twice).
            if ($response->status() === 401) {
                $response = $this->sendProvisioning($body, $idempotencyKey, $this->accessToken(fresh: true));
            }
        } catch (TerminalHubAuthException $e) {
            // Nothing was sent without a token, so nothing was provisioned; the key can be reused.
            return ['ok' => false, 'status' => $e->status, 'body' => null, 'error' => $e->getMessage(), 'retryable' => true];
        } catch (ConnectionException $e) {
            Log::warning('TerminalHub provisioning: could not reach TerminalHub', [
                'idempotency_key' => $idempotencyKey,
                'error'           => $e->getMessage(),
            ]);

            return ['ok' => false, 'status' => null, 'body' => null, 'error' => 'Could not reach TerminalHub. Please try again.', 'retryable' => true];
        }

        $json = $response->json();
        $json = is_array($json) ? $json : null;

        if ($response->successful()) {
            return ['ok' => true, 'status' => $response->status(), 'body' => $json, 'error' => null, 'retryable' => false];
        }

        Log::warning('TerminalHub provisioning rejected', [
            'idempotency_key' => $idempotencyKey,
            'status'          => $response->status(),
            'body'            => mb_substr($response->body(), 0, 2000),
        ]);

        return [
            'ok'        => false,
            'status'    => $response->status(),
            'body'      => $json,
            'error'     => self::errorMessage($json, $response->status(), $response->body()),
            // A server error or timeout may be retried as the same request; a 4xx needs a fix first.
            'retryable' => $response->serverError() || $response->status() === 429,
        ];
    }

    private function sendProvisioning(array $body, string $idempotencyKey, string $token): Response
    {
        return Http::baseUrl($this->baseUrl())
            ->withToken($token)
            ->withHeaders(['Idempotency-Key' => $idempotencyKey])
            ->acceptJson()
            ->asJson()
            ->timeout((int) config('services.terminalhub.timeout', 30))
            ->post('/v1/provisioning', $body);
    }

    /** The most useful message TerminalHub gave, for the admin. */
    public static function errorMessage(?array $json, int $status, string $raw = ''): string
    {
        $message = $json['message'] ?? $json['error']['message'] ?? $json['error'] ?? $json['detail'] ?? $json['title'] ?? null;

        if (is_array($message)) {
            $message = json_encode($message);
        }

        $details = [];
        foreach ((array) ($json['errors'] ?? []) as $field => $errors) {
            $text = is_array($errors) ? implode(' ', array_map(static fn ($e) => is_scalar($e) ? (string) $e : json_encode($e), $errors)) : (string) $errors;
            $details[] = is_string($field) ? "{$field}: {$text}" : $text;
        }

        $message = trim(implode(' ', array_filter([is_string($message) ? $message : null, implode('; ', $details)])));

        if ($message === '') {
            $message = trim(mb_substr(strip_tags($raw), 0, 300));
        }

        return "TerminalHub returned {$status}".($message !== '' ? ": {$message}" : '.');
    }
}
