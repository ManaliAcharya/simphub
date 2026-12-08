<?php

namespace Modules\Inbound\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * TerminalHub's provisioning API: creates (or updates) a merchant and its in-person
 * terminals in one call. The base URL and bearer token come from config, so each
 * environment points at its own TerminalHub.
 */
class TerminalHubClient
{
    public function isConfigured(): bool
    {
        return trim((string) config('services.terminalhub.base_url')) !== ''
            && trim((string) config('services.terminalhub.token')) !== '';
    }

    public function baseUrl(): string
    {
        return rtrim((string) config('services.terminalhub.base_url'), '/');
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
            $response = Http::baseUrl($this->baseUrl())
                ->withToken((string) config('services.terminalhub.token'))
                ->withHeaders(['Idempotency-Key' => $idempotencyKey])
                ->acceptJson()
                ->asJson()
                ->timeout((int) config('services.terminalhub.timeout', 30))
                ->post('/v1/provisioning', $body);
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
