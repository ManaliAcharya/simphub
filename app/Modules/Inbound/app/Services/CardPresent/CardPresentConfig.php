<?php

namespace Modules\Inbound\Services\CardPresent;

use Modules\Inbound\Models\Client;

/**
 * Keys, ids and URLs for TerminalHub's card-present API, read from config/services.php
 * (terminalhub.*). Nothing secret is ever returned for display.
 */
class CardPresentConfig
{
    public const SANDBOX_HOST = 'terminalhub.myreporthub.dev';

    /** TerminalHub's published sandbox key (developer guide v2026.12.10.1, section 2). Public, not a secret. */
    public const SANDBOX_PUBLIC_KEYS = [
        'thk_sandbox_2026_12' => "-----BEGIN PUBLIC KEY-----\n"
            ."MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAE4ej8EX47HZqht11i5zIdBzmzgRSE\n"
            ."T2wSGESlba88KvVF28OUI73boyBdvlcGr2SnnVQhg2YcKTaQt4c6RAQ0+g==\n"
            ."-----END PUBLIC KEY-----\n",
    ];

    /** Our key id: 1 to 64 of letters, digits, _ . - and never TerminalHub's thk_ prefix. */
    public const KEY_ID_PATTERN = '/^(?!thk_)[A-Za-z0-9_.\-]{1,64}$/';

    /** SimpHub's merchant id for TerminalHub: "sm_" + the client UUID without dashes. */
    public const MERCHANT_ID_PREFIX = 'sm_';

    public function baseUrl(): string
    {
        return rtrim(trim((string) config('services.terminalhub.base_url')), '/');
    }

    public function clientId(): string
    {
        return trim((string) config('services.terminalhub.client_id'));
    }

    public function keyId(): string
    {
        return trim((string) config('services.terminalhub.signing_key_id'));
    }

    public function isSandbox(): bool
    {
        return strtolower((string) parse_url($this->baseUrl(), PHP_URL_HOST)) === self::SANDBOX_HOST;
    }

    public function timeout(): int
    {
        return max(5, (int) config('services.terminalhub.cp_timeout', 30));
    }

    /** The signing private key as PEM, or null when it is missing or unreadable. */
    public function privateKey(): ?string
    {
        $pem = self::pem((string) config('services.terminalhub.signing_private_key'));

        return $pem !== null && openssl_pkey_get_private($pem) !== false ? $pem : null;
    }

    /**
     * TerminalHub's public keys by kid. TERMINALHUB_PUBLIC_KEYS when set; otherwise the
     * published sandbox key, but only while the base URL is the sandbox.
     *
     * @return array<string, string>
     */
    public function publicKeys(): array
    {
        $configured = config('services.terminalhub.public_keys');
        $keys       = is_array($configured) ? $configured : json_decode((string) $configured, true);

        if (! is_array($keys) || $keys === []) {
            return $this->isSandbox() ? self::SANDBOX_PUBLIC_KEYS : [];
        }

        $out = [];
        foreach ($keys as $kid => $pem) {
            $pem = is_string($pem) ? self::pem($pem) : null;
            if (is_string($kid) && $kid !== '' && $pem !== null && openssl_pkey_get_public($pem) !== false) {
                $out[$kid] = $pem;
            }
        }

        return $out;
    }

    /** What is missing before signed calls can be made (empty when ready). */
    public function problems(): array
    {
        $problems = [];
        if ($this->baseUrl() === '' || $this->clientId() === '' || trim((string) config('services.terminalhub.client_secret')) === '') {
            $problems[] = 'TERMINALHUB_BASE_URL, TERMINALHUB_CLIENT_ID and TERMINALHUB_CLIENT_SECRET must be set.';
        }
        if (! preg_match(self::KEY_ID_PATTERN, $this->keyId())) {
            $problems[] = 'TERMINALHUB_SIGNING_KEY_ID must be set (1 to 64 letters, digits, _ . -; not starting with thk_).';
        }
        if ($this->privateKey() === null) {
            $problems[] = 'TERMINALHUB_SIGNING_PRIVATE_KEY is missing or is not a readable PEM private key.';
        }
        if ($this->publicKeys() === []) {
            $problems[] = 'TERMINALHUB_PUBLIC_KEYS must hold TerminalHub\'s public key(s) as JSON {"kid": "PEM"}.';
        }

        return $problems;
    }

    public function isConfigured(): bool
    {
        return $this->problems() === [];
    }

    public static function merchantIdFor(Client|string $client): string
    {
        $id = $client instanceof Client ? (string) $client->id : $client;

        return self::MERCHANT_ID_PREFIX.strtolower(str_replace('-', '', $id));
    }

    /** The client UUID behind one of our merchant ids, or null when it isn't one. */
    public static function clientIdFor(string $merchantId): ?string
    {
        if (! preg_match('/^'.self::MERCHANT_ID_PREFIX.'([0-9a-f]{32})$/', $merchantId, $m)) {
            return null;
        }
        $h = $m[1];

        return substr($h, 0, 8).'-'.substr($h, 8, 4).'-'.substr($h, 12, 4).'-'.substr($h, 16, 4).'-'.substr($h, 20);
    }

    /** The URLs to send ITL for registration (public https, port 443, no query string). */
    public function webhookUrl(): string
    {
        return route('api.terminalhub.cp.webhook');
    }

    public function priceUrl(): string
    {
        return route('api.terminalhub.cp.price');
    }

    /** True when ITL could register $url: https, port 443, a DNS name (not an IP), no query. */
    public static function registrable(string $url): bool
    {
        $parts = parse_url($url);
        $host  = (string) ($parts['host'] ?? '');

        return ($parts['scheme'] ?? '') === 'https'
            && (! isset($parts['port']) || (int) $parts['port'] === 443)
            && $host !== '' && str_contains($host, '.') && filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) === false
            && ! isset($parts['query']);
    }

    /** A PEM from config: real line breaks, literal "\n", or the whole PEM base64-encoded. */
    private static function pem(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (! str_contains($value, '-----BEGIN')) {
            $decoded = base64_decode($value, true);
            $value   = is_string($decoded) ? trim($decoded) : '';
        }
        $value = str_replace(['\\n', "\r\n"], "\n", $value);

        return str_contains($value, '-----BEGIN') ? $value."\n" : null;
    }
}
