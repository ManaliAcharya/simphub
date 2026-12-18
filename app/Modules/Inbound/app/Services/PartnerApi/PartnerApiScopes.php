<?php

namespace Modules\Inbound\Services\PartnerApi;

/** The scopes a partner can be granted. All are read-only in the first release. */
final class PartnerApiScopes
{
    public const CLIENTS_READ = 'clients:read';

    public const TRANSACTIONS_READ = 'transactions:read';

    /** @return array<string, string> scope => what it allows */
    public static function all(): array
    {
        return [
            self::CLIENTS_READ      => 'List the clients this partner may read',
            self::TRANSACTIONS_READ => 'Read those clients\' transactions by period',
        ];
    }

    /** @param  array<mixed>  $scopes  @return list<string> only known scopes, in a stable order */
    public static function clean(array $scopes): array
    {
        return array_values(array_intersect(array_keys(self::all()), array_map('strval', $scopes)));
    }
}
