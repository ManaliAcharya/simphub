<?php

namespace Modules\Inbound\Services\PartnerApi;

use Modules\Inbound\Services\CardPresent\CardPresentSigner;

/**
 * The signing rules of the SimpHub Public API, as pure functions so partners can be given
 * test vectors. ECDSA P-256 with SHA-256, base64 DER; each text is its lines joined with LF.
 * The cryptography itself is shared with the card-present code (CardPresentSigner).
 */
final class PartnerApiSigner
{
    public const REQUEST_PREFIX = 'SIMPHUB-PARTNER-V1';

    public const RESPONSE_PREFIX = 'SIMPHUB-RESPONSE-V1';

    /** Requests more than this far from SimpHub's clock are refused. */
    public const MAX_SKEW_SECONDS = 300;

    /** 32 random lower-case hex characters, new for every request. */
    public const NONCE_PATTERN = '/^[0-9a-f]{32}$/';

    /** How long a used nonce is remembered (longer than the skew window on both sides). */
    public const NONCE_TTL_SECONDS = 600;

    /**
     * The query string as signed: every name=value pair, sorted by name, RFC 3986 encoded.
     * Empty values are kept (they are refused later with a clear 400, not a signature error).
     * Returns null when a parameter is repeated or an array, which the API never accepts.
     */
    public static function canonicalQuery(array $query): ?string
    {
        $clean = [];
        foreach ($query as $name => $value) {
            if (! is_scalar($value) && $value !== null) {
                return null;
            }
            $clean[(string) $name] = (string) $value;
        }
        ksort($clean, SORT_STRING);

        return http_build_query($clean, '', '&', PHP_QUERY_RFC3986);
    }

    /** 3a: what the partner signs on every request (X-SH-Signature). */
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
            CardPresentSigner::bodyHash($rawBody),
        ]);
    }

    /** 3b: what SimpHub signs on every answer, tied to the request's nonce. */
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
            CardPresentSigner::bodyHash($rawBody),
        ]);
    }

    public static function sign(string $text, string $privateKeyPem): string
    {
        return CardPresentSigner::sign($text, $privateKeyPem);
    }

    public static function verify(string $text, string $signatureB64, string $publicKeyPem): bool
    {
        return CardPresentSigner::verify($text, $signatureB64, $publicKeyPem);
    }

    public static function nonce(): string
    {
        return CardPresentSigner::nonce();
    }
}
