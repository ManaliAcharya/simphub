<?php

namespace Modules\Inbound\Services\PartnerApi;

use Illuminate\Support\Str;

/**
 * Ids, secrets and tokens of the Public API. Secrets and tokens are long random values, so a
 * SHA-256 hash is enough to store them safely; they are compared with hash_equals.
 */
final class PartnerApiCredentials
{
    public const CLIENT_ID_PREFIX = 'spc_';

    public const SECRET_PREFIX = 'sps_';

    public const TOKEN_PREFIX = 'spa_';

    public static function newClientId(): string
    {
        return self::CLIENT_ID_PREFIX.bin2hex(random_bytes(12));
    }

    public static function newSecret(): string
    {
        return self::SECRET_PREFIX.Str::random(48);
    }

    public static function newToken(): string
    {
        return self::TOKEN_PREFIX.Str::random(48);
    }

    public static function hash(string $value): string
    {
        return hash('sha256', $value);
    }

    /** "req_" + a ULID, returned on every answer and kept in the usage log. */
    public static function newRequestId(): string
    {
        return 'req_'.strtolower((string) Str::ulid());
    }
}
