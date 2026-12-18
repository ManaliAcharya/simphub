<?php

namespace Modules\Inbound\Services\PartnerApi;

use DateTimeZone;
use Modules\Inbound\Models\Client;
use RuntimeException;

/**
 * Settings of the SimpHub Public API, read from config/services.php (partner_api.*).
 * Nothing secret is ever returned for display: only the key id and the public key.
 */
class PartnerApiConfig
{
    /** SimpHub's own key ids start with smk_; partner key ids never may. */
    public const SIMPHUB_KEY_ID_PATTERN = '/^smk_[A-Za-z0-9_.\-]{1,60}$/';

    public const PARTNER_KEY_ID_PATTERN = '/^(?!smk_)[A-Za-z0-9_.\-]{1,64}$/';

    public function keyId(): string
    {
        return trim((string) config('services.partner_api.signing_key_id'));
    }

    /** SimpHub's signing private key as PEM, or null when it is missing or unreadable. */
    public function privateKey(): ?string
    {
        $pem = self::pem((string) config('services.partner_api.signing_private_key'));

        return $pem !== null && openssl_pkey_get_private($pem) !== false ? $pem : null;
    }

    /** SimpHub's public key (PEM), derived from the private key, for the partner guide. */
    public function publicKey(): ?string
    {
        $pem = $this->privateKey();
        if ($pem === null) {
            return null;
        }
        $details = openssl_pkey_get_details(openssl_pkey_get_private($pem));

        return is_array($details) ? ($details['key'] ?? null) : null;
    }

    public function requireHttps(): bool
    {
        return (bool) config('services.partner_api.require_https', true);
    }

    public function tokenTtl(): int
    {
        return max(60, (int) config('services.partner_api.token_ttl', 3600));
    }

    public function ratePerMinute(): int
    {
        return max(1, (int) config('services.partner_api.rate_per_minute', 60));
    }

    public function defaultTimezone(): string
    {
        $tz = trim((string) config('services.partner_api.default_timezone', 'America/New_York'));

        return self::validTimezone($tz) ? $tz : 'America/New_York';
    }

    /** The time zone a client's periods are read in. */
    public function timezoneFor(Client $client): string
    {
        $tz = trim((string) $client->timezone);

        return self::validTimezone($tz) ? $tz : $this->defaultTimezone();
    }

    public static function validTimezone(string $tz): bool
    {
        return $tz !== '' && in_array($tz, DateTimeZone::listIdentifiers(), true);
    }

    /** What is missing before signed answers can be sent (empty when ready). */
    public function problems(): array
    {
        $problems = [];
        if (! preg_match(self::SIMPHUB_KEY_ID_PATTERN, $this->keyId())) {
            $problems[] = 'PARTNER_API_SIGNING_KEY_ID must be set ("smk_" followed by 1 to 60 letters, digits, _ . -).';
        }
        if ($this->privateKey() === null) {
            $problems[] = 'PARTNER_API_SIGNING_PRIVATE_KEY is missing or is not a readable PEM private key.';
        }

        return $problems;
    }

    public function isConfigured(): bool
    {
        return $this->problems() === [];
    }

    /**
     * A new ECDSA P-256 key pair as [privatePem, publicPem], for a partner's sandbox key.
     * The private half is shown once and never stored.
     *
     * @return array{0: string, 1: string}
     */
    public static function generateKeyPair(): array
    {
        $options = ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'];
        // Windows PHP needs its bundled openssl.cnf to make keys.
        $cnf = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
        if (is_file($cnf)) {
            $options['config'] = $cnf;
        }
        $key = openssl_pkey_new($options);
        if ($key === false || ! openssl_pkey_export($key, $private, null, $options)) {
            throw new RuntimeException('Could not create an ECDSA P-256 key pair on this server.');
        }

        return [$private, openssl_pkey_get_details($key)['key']];
    }

    /** True when $pem is an ECDSA P-256 public key. */
    public static function isP256PublicKey(string $pem): bool
    {
        $key = openssl_pkey_get_public(self::pem($pem) ?? '');
        if ($key === false) {
            return false;
        }
        $details = openssl_pkey_get_details($key);

        return ($details['type'] ?? null) === OPENSSL_KEYTYPE_EC && ($details['ec']['curve_name'] ?? null) === 'prime256v1';
    }

    /** A PEM from config or a form: real line breaks, literal "\n", or the whole PEM base64-encoded. */
    public static function pem(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (! str_contains($value, '-----BEGIN')) {
            $decoded = base64_decode($value, true);
            $value   = is_string($decoded) ? trim($decoded) : '';
        }
        $value = trim(str_replace(['\\n', "\r\n", "\r"], "\n", $value));

        return str_contains($value, '-----BEGIN') ? $value."\n" : null;
    }
}
