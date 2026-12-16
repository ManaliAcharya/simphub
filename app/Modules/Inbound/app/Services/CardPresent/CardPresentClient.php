<?php

namespace Modules\Inbound\Services\CardPresent;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Inbound\Services\TerminalHubAuthException;
use Modules\Inbound\Services\TerminalHubClient;

/**
 * SimpHub's server → TerminalHub's card-present API (/v1/cp). Every call:
 *  - carries the bearer token (shared with the provisioning client) and is signed (3a);
 *  - has its answer's signature checked (3b). An answer that fails the check is never acted
 *    on: it counts as "no answer", and a create is retried with the same Idempotency-Key;
 *  - is written to terminalhub_api_logs (secrets masked).
 */
class CardPresentClient
{
    public const OUTCOME_SUCCESS = 'success';

    public const OUTCOME_FAILED = 'failed';

    /** Not known whether TerminalHub acted: retry with the same Idempotency-Key and body. */
    public const OUTCOME_UNKNOWN = 'unknown';

    public const IDEMPOTENCY_KEY_PATTERN = '/^[A-Za-z0-9\-_.:]{8,100}$/';

    /** Instructions may live at most 30 minutes (and a short one shortens the payment's life). */
    public const INSTRUCTION_MAX_SECONDS = 1800;

    public function __construct(
        private readonly TerminalHubClient $hub,
        private readonly CardPresentConfig $config,
    ) {}

    /** Tag the following calls' log rows with the SimpHub client they were made for. */
    public function forClient(?string $clientId): static
    {
        $this->hub->forClient($clientId);

        return $this;
    }

    public function config(): CardPresentConfig
    {
        return $this->config;
    }

    // ---- Events and webhooks --------------------------------------------------------------

    /** GET /v1/cp/events: catch up on events (30 days). */
    public function events(?string $after = null, int $limit = 100): array
    {
        return $this->send('GET', '/v1/cp/events', null, ['after' => $after, 'limit' => max(1, min(100, $limit))], null, 'cp-events');
    }

    /** POST /v1/cp/webhooks/test: TerminalHub sends a signed test.ping to our webhook URL. */
    public function webhookTest(): array
    {
        return $this->send('POST', '/v1/cp/webhooks/test', null, [], null, 'cp-webhook-test');
    }

    // ---- Merchant -------------------------------------------------------------------------

    public function merchant(string $smid): array
    {
        return $this->send('GET', self::merchantPath($smid), null, [], null, 'cp-merchant');
    }

    /** PUT {m}: turn card payments on (safe to repeat). */
    public function enableMerchant(string $smid, string $mid, string $name): array
    {
        return $this->send('PUT', self::merchantPath($smid), ['mid' => $mid, 'name' => $name], [], null, 'cp-merchant-on');
    }

    /** DELETE {m}: turn card payments off (revokes its terminals). */
    public function disableMerchant(string $smid): array
    {
        return $this->send('DELETE', self::merchantPath($smid), null, [], null, 'cp-merchant-off');
    }

    public function settings(string $smid): array
    {
        return $this->send('GET', self::merchantPath($smid).'/settings', null, [], null, 'cp-settings');
    }

    /** PATCH {m}/settings: only the fields that change. */
    public function updateSettings(string $smid, array $changes): array
    {
        return $this->send('PATCH', self::merchantPath($smid).'/settings', $changes, [], null, 'cp-settings-set');
    }

    // ---- Terminals ------------------------------------------------------------------------

    public function terminals(string $smid): array
    {
        return $this->send('GET', self::merchantPath($smid).'/terminals', null, [], null, 'cp-terminals');
    }

    public function approveTerminal(string $smid, string $pos, string $code, string $label, string $approvedBy): array
    {
        return $this->send('POST', self::merchantPath($smid).'/terminals/'.rawurlencode($pos).'/approve',
            ['confirmation_code' => $code, 'label' => $label, 'approved_by' => $approvedBy], [], null, 'cp-terminal-approve');
    }

    public function renameTerminal(string $smid, string $pos, string $label): array
    {
        return $this->send('PATCH', self::merchantPath($smid).'/terminals/'.rawurlencode($pos), ['label' => $label], [], null, 'cp-terminal-rename');
    }

    /** $reason: lost | stolen | replaced | other */
    public function revokeTerminal(string $smid, string $pos, string $reason, string $revokedBy): array
    {
        return $this->send('POST', self::merchantPath($smid).'/terminals/'.rawurlencode($pos).'/revoke',
            ['reason' => $reason, 'revoked_by' => $revokedBy], [], null, 'cp-terminal-revoke');
    }

    // ---- Payments -------------------------------------------------------------------------

    /** GET {m}/payments/{id}: the payment as TerminalHub has it now; act on this, never on a webhook body. */
    public function payment(string $smid, string $paymentId): array
    {
        return $this->send('GET', self::merchantPath($smid).'/payments/'.rawurlencode($paymentId), null, [], null, 'cp-payment');
    }

    /** GET {m}/payments with optional filters (status, type, pos_terminal_id, needs_review, updated_after, limit, cursor). */
    public function payments(string $smid, array $filters = []): array
    {
        return $this->send('GET', self::merchantPath($smid).'/payments', null, $filters, null, 'cp-payments');
    }

    public function withdraw(string $smid, string $paymentId, string $reason, string $requestedBy): array
    {
        return $this->send('POST', self::merchantPath($smid).'/payments/'.rawurlencode($paymentId).'/withdraw',
            ['reason' => $reason, 'requested_by' => $requestedBy], [], null, 'cp-payment-withdraw');
    }

    /** POST {m}/payments: send a sale to a terminal (create: Idempotency-Key, instruction in $body). */
    public function createPayment(string $smid, array $body, string $idempotencyKey): array
    {
        return $this->send('POST', self::merchantPath($smid).'/payments', $body, [], $idempotencyKey, 'cp-payment-create');
    }

    /** POST {m}/payments/{id}/void: cancel an approved sale the same day ({id} is the sale). */
    public function voidPayment(string $smid, string $saleId, array $body, string $idempotencyKey): array
    {
        return $this->send('POST', self::merchantPath($smid).'/payments/'.rawurlencode($saleId).'/void', $body, [], $idempotencyKey, 'cp-payment-void');
    }

    /** POST {m}/payments/{id}/refunds: full or partial refund ({id} is the sale). */
    public function refundPayment(string $smid, string $saleId, array $body, string $idempotencyKey): array
    {
        return $this->send('POST', self::merchantPath($smid).'/payments/'.rawurlencode($saleId).'/refunds', $body, [], $idempotencyKey, 'cp-payment-refund');
    }

    /** POST {m}/payments/{id}/resolve: a person says whether a pending_review payment was charged. */
    public function resolvePayment(string $smid, string $paymentId, array $body): array
    {
        return $this->send('POST', self::merchantPath($smid).'/payments/'.rawurlencode($paymentId).'/resolve', $body, [], null, 'cp-payment-resolve');
    }

    /** POST {m}/payments/{id}/acknowledge: a person cleared a flagged payment (every flag named). */
    public function acknowledgePayment(string $smid, string $paymentId, array $body): array
    {
        return $this->send('POST', self::merchantPath($smid).'/payments/'.rawurlencode($paymentId).'/acknowledge', $body, [], null, 'cp-payment-acknowledge');
    }

    /** The create path for a stored request, so an unconfirmed one is sent again unchanged. */
    public function resend(string $kind, string $smid, ?string $saleId, array $body, string $idempotencyKey): array
    {
        return match ($kind) {
            'sale'   => $this->createPayment($smid, $body, $idempotencyKey),
            'void'   => $this->voidPayment($smid, (string) $saleId, $body, $idempotencyKey),
            'refund' => $this->refundPayment($smid, (string) $saleId, $body, $idempotencyKey),
        };
    }

    /**
     * A signed instruction (3c). The amounts, terminal, invoice and currency must equal the
     * request it goes with; v, ins, iat and exp are filled in here.
     *
     * @param  array{type: string, smid: string, mid: string, pos: ?string, amount_cents: int, fee_cents: int, total_cents: int, currency: string, invoice_id: ?string, original_payment_id: ?string}  $claims
     */
    public function instruction(array $claims, int $lifetimeSeconds = self::INSTRUCTION_MAX_SECONDS): string
    {
        $key = $this->config->privateKey();
        if ($key === null) {
            throw new InvalidArgumentException('TerminalHub signing key is not configured.');
        }

        $now = time();

        return CardPresentSigner::instruction([
            'v'                   => 1,
            'ins'                 => 'ins_'.Str::ulid(),
            'type'                => $claims['type'],
            'smid'                => $claims['smid'],
            'mid'                 => $claims['mid'],
            'pos'                 => $claims['pos'] ?? null,
            'amount_cents'        => (int) $claims['amount_cents'],
            'fee_cents'           => (int) $claims['fee_cents'],
            'total_cents'         => (int) $claims['total_cents'],
            'currency'            => $claims['currency'],
            'invoice_id'          => $claims['invoice_id'] ?? null,
            'original_payment_id' => $claims['original_payment_id'] ?? null,
            'iat'                 => $now,
            'exp'                 => $now + max(60, min(self::INSTRUCTION_MAX_SECONDS, $lifetimeSeconds)),
        ], $key, $this->config->keyId());
    }

    // ---- Transport ------------------------------------------------------------------------

    /**
     * One signed call. Returns:
     *  ok        2xx with a verified answer
     *  outcome   success | failed | unknown (unknown: retry with the same key and body)
     *  verified  the answer's signature checked out (false: nothing in it may be trusted)
     *  code      TerminalHub's error code (section 9), details its error details
     *
     * @return array{ok: bool, outcome: string, status: ?int, verified: bool, json: mixed, raw: ?string, code: ?string, details: ?array, error: ?string, retryable: bool, ms: int}
     */
    public function send(string $method, string $path, ?array $body = null, array $query = [], ?string $idempotencyKey = null, string $kind = 'cp'): array
    {
        $method  = strtoupper($method);
        $started = microtime(true);
        $ms      = static fn () => (int) round((microtime(true) - $started) * 1000);

        if (($problems = $this->config->problems()) !== []) {
            return $this->result(self::OUTCOME_FAILED, null, false, null, null, null, null, 'TerminalHub card payments are not set up: '.implode(' ', $problems), false, $ms());
        }
        if ($idempotencyKey !== null && ! preg_match(self::IDEMPOTENCY_KEY_PATTERN, $idempotencyKey)) {
            throw new InvalidArgumentException('Idempotency-Key must be 8 to 100 of A-Z a-z 0-9 - _ . :');
        }

        $raw = $body === null ? '' : ($body === [] ? '{}' : json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $qs  = CardPresentSigner::canonicalQuery($query);

        try {
            [$response, $nonce] = $this->attempt($method, $path, $qs, $raw, $body, $idempotencyKey, $kind, $this->hub->accessToken());

            // The cached token may have expired or been revoked: one more try with a new one.
            if ($response->status() === 401 && self::code($response) === 'invalid_token') {
                [$response, $nonce] = $this->attempt($method, $path, $qs, $raw, $body, $idempotencyKey, $kind, $this->hub->accessToken(fresh: true));
            }
        } catch (TerminalHubAuthException $e) {
            // No token, so nothing was sent.
            return $this->result(self::OUTCOME_FAILED, $e->status, false, null, null, null, null, $e->getMessage(), true, $ms());
        } catch (ConnectionException $e) {
            Log::warning('TerminalHub card-present: no answer', ['method' => $method, 'path' => $path, 'error' => $e->getMessage()]);

            // A create may have reached TerminalHub: unknown, not failed.
            return $this->result($idempotencyKey !== null ? self::OUTCOME_UNKNOWN : self::OUTCOME_FAILED, null, false, null, null, null, null,
                'TerminalHub did not answer'.($idempotencyKey !== null ? ', so it is not known whether it acted. Try again: the same request is sent again and cannot run twice.' : '. Try again.'),
                true, $ms());
        }

        $status   = $response->status();
        $verified = $this->answerIsGenuine($response, $method, $path, $nonce);
        $json     = $response->json();

        if (! $verified) {
            Log::warning('TerminalHub card-present: answer signature did not verify', [
                'method' => $method, 'path' => $path, 'status' => $status, 'kid' => $response->header('X-TH-Key-Id'),
            ]);

            // Treated as a network error (3b): nothing in it is acted on.
            return $this->result($idempotencyKey !== null ? self::OUTCOME_UNKNOWN : self::OUTCOME_FAILED, $status, false, $json, $response->body(), null, null,
                "TerminalHub's answer (HTTP {$status}) did not carry a valid TerminalHub signature, so SimpHub ignored it. Try again; if it repeats, check TERMINALHUB_PUBLIC_KEYS.",
                true, $ms());
        }

        if ($response->successful()) {
            return $this->result(self::OUTCOME_SUCCESS, $status, true, $json, $response->body(), null, null, null, false, $ms());
        }

        $code    = self::code($response);
        $details = is_array($json['error']['details'] ?? null) ? $json['error']['details'] : null;
        $message = is_string($json['error']['message'] ?? null) ? $json['error']['message'] : null;

        $unknown   = in_array($code, ['idempotency_in_progress', 'internal_error', 'busy'], true) || $response->serverError();
        $retryable = $unknown || $status === 429;

        return $this->result(
            $unknown && $idempotencyKey !== null ? self::OUTCOME_UNKNOWN : self::OUTCOME_FAILED,
            $status, true, $json, $response->body(), $code, $details,
            self::describe($status, $code, $message, $details, $response->header('Retry-After')),
            $retryable, $ms(),
        );
    }

    /** @return array{0: Response, 1: string} the answer and the nonce it must be tied to */
    private function attempt(string $method, string $path, string $qs, string $raw, ?array $body, ?string $idempotencyKey, string $kind, string $token): array
    {
        $timestamp = (string) time();
        $nonce     = CardPresentSigner::nonce();
        $signature = CardPresentSigner::sign(
            CardPresentSigner::requestText($method, $path, $qs, $this->config->clientId(), $timestamp, $nonce, $idempotencyKey, $raw),
            (string) $this->config->privateKey(),
        );

        $headers = array_filter([
            'X-TH-Key-Id'     => $this->config->keyId(),
            'X-TH-Timestamp'  => $timestamp,
            'X-TH-Nonce'      => $nonce,
            'X-TH-Signature'  => $signature,
            'Idempotency-Key' => $idempotencyKey,
        ], static fn ($v) => $v !== null);

        $url     = $this->config->baseUrl().$path.($qs !== '' ? '?'.$qs : '');
        $hasBody = ! in_array($method, ['GET', 'DELETE'], true) || $raw !== '';

        $response = $this->hub->logged(
            $kind, $method, $url,
            ['Authorization' => 'Bearer [token, not logged]'] + $headers + ($hasBody ? ['Content-Type' => 'application/json'] : []),
            $body, $idempotencyKey,
            function () use ($method, $url, $raw, $token, $headers, $hasBody) {
                $request = Http::withToken($token)->withHeaders($headers)->acceptJson()->timeout($this->config->timeout());
                if ($hasBody) {
                    $request = $request->withBody($raw, 'application/json');
                }

                return $request->send($method, $url);
            },
        );

        return [$response, $nonce];
    }

    /** 3b: the answer is signed by a TerminalHub key we hold, over this exact request. */
    private function answerIsGenuine(Response $response, string $method, string $path, string $nonce): bool
    {
        $pem       = $this->config->publicKeys()[(string) $response->header('X-TH-Key-Id')] ?? null;
        $timestamp = (string) $response->header('X-TH-Timestamp');
        $signature = (string) $response->header('X-TH-Signature');

        if ($pem === null || $timestamp === '' || $signature === '') {
            return false;
        }

        return CardPresentSigner::verify(
            CardPresentSigner::responseText($response->status(), $method, $path, $nonce, $this->config->clientId(), $timestamp, $response->body()),
            $signature,
            $pem,
        );
    }

    public static function merchantPath(string $smid): string
    {
        return '/v1/cp/merchants/'.rawurlencode($smid);
    }

    private static function code(Response $response): ?string
    {
        $code = $response->json('error.code');

        return is_string($code) ? $code : null;
    }

    /** A readable sentence for the admin from TerminalHub's error. */
    public static function describe(int $status, ?string $code, ?string $message, ?array $details, ?string $retryAfter = null): string
    {
        $text = "TerminalHub returned {$status}".($code ? " {$code}" : '').($message ? ": {$message}" : '.');

        $extra = [];
        foreach ((array) ($details['issues'] ?? []) as $issue) {
            $extra[] = is_array($issue)
                ? trim(implode(': ', array_filter([is_scalar($issue['path'] ?? null) ? (string) $issue['path'] : (is_array($issue['path'] ?? null) ? implode('.', $issue['path']) : null), is_scalar($issue['message'] ?? null) ? (string) $issue['message'] : null])))
                : (string) $issue;
        }
        foreach (['reason', 'status', 'missing_flags', 'server_time'] as $key) {
            if (isset($details[$key])) {
                $extra[] = $key.': '.(is_array($details[$key]) ? implode(', ', $details[$key]) : (string) $details[$key]);
            }
        }
        if ($retryAfter !== null && $retryAfter !== '') {
            $extra[] = "retry after {$retryAfter}s";
        }
        $extra = array_filter($extra, static fn ($e) => $e !== '');

        return $text.($extra !== [] ? ' ('.implode('; ', $extra).')' : '');
    }

    private function result(string $outcome, ?int $status, bool $verified, mixed $json, ?string $raw, ?string $code, ?array $details, ?string $error, bool $retryable, int $ms): array
    {
        return [
            'ok'        => $outcome === self::OUTCOME_SUCCESS,
            'outcome'   => $outcome,
            'status'    => $status,
            'verified'  => $verified,
            'json'      => $json,
            'raw'       => $raw,
            'code'      => $code,
            'details'   => $details,
            'error'     => $error,
            'retryable' => $retryable,
            'ms'        => $ms,
        ];
    }
}
