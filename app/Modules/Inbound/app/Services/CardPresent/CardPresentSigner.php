<?php

namespace Modules\Inbound\Services\CardPresent;

use InvalidArgumentException;

/**
 * The signing rules of TerminalHub's card-present API (developer guide v2026.12.10.1,
 * section 3), as pure functions so they can be checked against TerminalHub's test vectors.
 *
 * Every signature is ECDSA P-256 with SHA-256, sent as base64 DER (what openssl_sign makes).
 * The instruction is a compact JWS (ES256), whose signature is the raw 64-byte r||s instead.
 * Each text is its lines joined with a single LF, with no trailing LF.
 */
final class CardPresentSigner
{
    public const REQUEST_PREFIX = 'TERMINALHUB-SIMPHUB-V1';

    public const RESPONSE_PREFIX = 'TERMINALHUB-RESPONSE-V1';

    public const WEBHOOK_PREFIX = 'TERMINALHUB-WEBHOOK-V1';

    public const CALLBACK_PREFIX = 'TERMINALHUB-CALLBACK-V1';

    public const QUOTE_PREFIX = 'SIMPHUB-QUOTE-V1';

    /** Webhooks and price calls more than this far from our clock are refused. */
    public const MAX_SKEW_SECONDS = 300;

    /** SHA-256 hex of the raw body ("" when there is none). */
    public static function bodyHash(string $raw): string
    {
        return hash('sha256', $raw);
    }

    /**
     * The query string as it is signed and sent: sorted by name, RFC 3986 encoded. Booleans
     * become the text true/false (http_build_query would send 1, which TerminalHub refuses),
     * and empty values are left out (TerminalHub refuses "status=").
     */
    public static function canonicalQuery(array $query): string
    {
        $clean = [];
        foreach ($query as $name => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $clean[(string) $name] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        }
        ksort($clean, SORT_STRING);

        return http_build_query($clean, '', '&', PHP_QUERY_RFC3986);
    }

    /** 3a: what SimpHub signs on every /v1/cp request (X-TH-Signature). */
    public static function requestText(string $method, string $path, string $canonicalQuery, string $clientId, string $timestamp, string $nonce, ?string $idempotencyKey, string $rawBody): string
    {
        return implode("\n", [
            self::REQUEST_PREFIX,
            strtoupper($method),
            $path,
            $canonicalQuery,
            $clientId,
            $timestamp,
            $nonce,
            $idempotencyKey ?? '',
            self::bodyHash($rawBody),
        ]);
    }

    /** 3b: what TerminalHub signs on every answer, tied to our request's nonce. */
    public static function responseText(int $status, string $method, string $path, string $requestNonce, string $clientId, string $timestamp, string $rawBody): string
    {
        return implode("\n", [
            self::RESPONSE_PREFIX,
            (string) $status,
            strtoupper($method),
            $path,
            $requestNonce,
            $clientId,
            $timestamp,
            self::bodyHash($rawBody),
        ]);
    }

    /** 5a: what TerminalHub signs on a webhook. */
    public static function webhookText(string $eventId, int $t, string $rawBody): string
    {
        return implode("\n", [self::WEBHOOK_PREFIX, $eventId, (string) $t, self::bodyHash($rawBody)]);
    }

    /** 5b: what TerminalHub signs on a call to our price URL. */
    public static function callbackText(string $requestId, string $method, string $path, int $t, string $rawBody): string
    {
        return implode("\n", [self::CALLBACK_PREFIX, $requestId, strtoupper($method), $path, (string) $t, self::bodyHash($rawBody)]);
    }

    /** 5b: what SimpHub signs on its answer to a price call (SimpHub-Signature). */
    public static function quoteText(string $requestId, int $t, string $rawBody): string
    {
        return implode("\n", [self::QUOTE_PREFIX, $requestId, (string) $t, self::bodyHash($rawBody)]);
    }

    /** 32 random lower-case hex characters, new for every request. */
    public static function nonce(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * Base64 DER ECDSA P-256 / SHA-256 signature of $text.
     *
     * @throws InvalidArgumentException when the private key can't be used
     */
    public static function sign(string $text, string $privateKeyPem): string
    {
        $key = openssl_pkey_get_private($privateKeyPem);
        if ($key === false) {
            throw new InvalidArgumentException('The TerminalHub signing private key could not be read.');
        }
        if (! openssl_sign($text, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new InvalidArgumentException('Could not sign with the TerminalHub signing private key.');
        }

        return base64_encode($signature);
    }

    /** True only when $signatureB64 is a valid base64 DER signature of $text by $publicKeyPem. */
    public static function verify(string $text, string $signatureB64, string $publicKeyPem): bool
    {
        $signature = base64_decode($signatureB64, true);
        $key       = openssl_pkey_get_public($publicKeyPem);
        if ($signature === false || $signature === '' || $key === false) {
            return false;
        }

        return openssl_verify($text, $signature, $key, OPENSSL_ALGO_SHA256) === 1;
    }

    /**
     * Reads "t=...,kid=...,es256=..." (TerminalHub-Signature). During a key change there are
     * two kid/es256 pairs; every pair is returned so either may verify.
     *
     * @return array{t: ?int, pairs: list<array{0: string, 1: string}>}
     */
    public static function parseSignatureHeader(string $header): array
    {
        $t     = null;
        $kid   = null;
        $pairs = [];
        foreach (explode(',', $header) as $part) {
            [$k, $v] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($k === 't') {
                $t = ctype_digit($v) && strlen($v) <= 12 ? (int) $v : null;
            } elseif ($k === 'kid') {
                $kid = $v;
            } elseif ($k === 'es256' && $kid !== null && $kid !== '') {
                $pairs[] = [$kid, $v];
                $kid     = null;
            }
        }

        return ['t' => $t, 'pairs' => $pairs];
    }

    /**
     * Checks a TerminalHub-Signature header against $text (built with the header's t) using
     * the public key named by each kid. $textFor gets t and returns the signed text.
     *
     * @param  array<string, string>  $publicKeys  kid => PEM
     * @param  callable(int): string  $textFor
     * @return array{ok: bool, reason: ?string, t: ?int, kid: ?string}
     */
    public static function verifySignatureHeader(string $header, array $publicKeys, callable $textFor, ?int $now = null): array
    {
        $parsed = self::parseSignatureHeader($header);
        $t      = $parsed['t'];
        if ($t === null || $parsed['pairs'] === []) {
            return ['ok' => false, 'reason' => 'missing_signature', 't' => $t, 'kid' => null];
        }
        if (abs(($now ?? time()) - $t) > self::MAX_SKEW_SECONDS) {
            return ['ok' => false, 'reason' => 'clock_skew', 't' => $t, 'kid' => null];
        }

        $text = $textFor($t);
        foreach ($parsed['pairs'] as [$kid, $signature]) {
            $pem = $publicKeys[$kid] ?? null;
            if ($pem !== null && self::verify($text, $signature, $pem)) {
                return ['ok' => true, 'reason' => null, 't' => $t, 'kid' => $kid];
            }
        }

        return ['ok' => false, 'reason' => 'signature_invalid', 't' => $t, 'kid' => null];
    }

    /**
     * 3c: a compact JWS (ES256, kid in the header) over $claims. The claims are sent exactly
     * as given, so the caller decides their order and makes them equal the request body.
     */
    public static function instruction(array $claims, string $privateKeyPem, string $keyId): string
    {
        $header  = self::base64url(json_encode(['alg' => 'ES256', 'kid' => $keyId], JSON_UNESCAPED_SLASHES));
        $payload = self::base64url(json_encode($claims, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $der     = base64_decode(self::sign($header.'.'.$payload, $privateKeyPem));

        return $header.'.'.$payload.'.'.self::base64url(self::derToRaw($der));
    }

    /**
     * The claims of an ES256 JWS when its signature checks with $publicKeyPem, else null.
     * SimpHub never receives instructions; this exists to check our own (tests, admin page).
     */
    public static function verifyInstruction(string $token, string $publicKeyPem): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return null;
        }
        $header = json_decode((string) self::base64urlDecode($parts[0]), true);
        $raw    = self::base64urlDecode($parts[2]);
        if (! is_array($header) || ($header['alg'] ?? null) !== 'ES256' || $raw === null || strlen($raw) !== 64) {
            return null;
        }
        if (! self::verify($parts[0].'.'.$parts[1], base64_encode(self::rawToDer($raw)), $publicKeyPem)) {
            return null;
        }
        $claims = json_decode((string) self::base64urlDecode($parts[1]), true);

        return is_array($claims) ? $claims : null;
    }

    public static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function base64urlDecode(string $text): ?string
    {
        $decoded = base64_decode(strtr($text, '-_', '+/').str_repeat('=', (4 - strlen($text) % 4) % 4), true);

        return $decoded === false ? null : $decoded;
    }

    /** DER ECDSA signature (SEQUENCE of two INTEGERs) → 64-byte r||s for P-256. */
    public static function derToRaw(string $der): string
    {
        $offset = 0;
        if (ord($der[$offset++] ?? "\0") !== 0x30) {
            throw new InvalidArgumentException('Not a DER ECDSA signature.');
        }
        self::derLength($der, $offset);

        $out = '';
        for ($i = 0; $i < 2; $i++) {
            if (ord($der[$offset++] ?? "\0") !== 0x02) {
                throw new InvalidArgumentException('Not a DER ECDSA signature.');
            }
            $len = self::derLength($der, $offset);
            $int = ltrim(substr($der, $offset, $len), "\0");
            $offset += $len;
            if (strlen($int) > 32) {
                throw new InvalidArgumentException('Not a P-256 signature.');
            }
            $out .= str_pad($int, 32, "\0", STR_PAD_LEFT);
        }

        return $out;
    }

    /** 64-byte r||s → DER ECDSA signature. */
    public static function rawToDer(string $raw): string
    {
        $der = '';
        foreach (str_split($raw, 32) as $int) {
            $int = ltrim($int, "\0");
            if ($int === '' || ord($int[0]) > 0x7F) {
                $int = "\0".$int;
            }
            $der .= "\x02".chr(strlen($int)).$int;
        }

        return "\x30".chr(strlen($der)).$der;
    }

    private static function derLength(string $der, int &$offset): int
    {
        $len = ord($der[$offset++] ?? "\0");
        if ($len & 0x80) {
            $bytes = $len & 0x7F;
            $len   = 0;
            for ($i = 0; $i < $bytes; $i++) {
                $len = ($len << 8) | ord($der[$offset++] ?? "\0");
            }
        }

        return $len;
    }
}
