<?php

namespace Modules\Inbound\Services\PartnerApi;

/**
 * Reads a Public API query string strictly: only the parameters an endpoint knows, no empty
 * values, and page / pageSize within range. Anything else is a 400 with details.issues.
 */
final class PartnerApiQuery
{
    public const DEFAULT_PAGE_SIZE = 50;

    public const MAX_PAGE_SIZE = 100;

    /**
     * @param  array<string, mixed>  $query
     * @param  list<string>  $allowed
     * @return array<string, string>
     *
     * @throws PartnerApiException
     */
    public static function strict(array $query, array $allowed): array
    {
        $issues = [];
        $clean  = [];
        foreach ($query as $name => $value) {
            $name = (string) $name;
            if (! in_array($name, $allowed, true)) {
                $issues[] = ['field' => $name, 'problem' => 'unknown parameter'];

                continue;
            }
            if (! is_scalar($value) || trim((string) $value) === '') {
                $issues[] = ['field' => $name, 'problem' => 'empty value; leave the parameter out instead'];

                continue;
            }
            $clean[$name] = trim((string) $value);
        }

        if ($issues !== []) {
            throw new PartnerApiException(400, 'invalid_request', 'The query string is not valid.', ['issues' => $issues]);
        }

        return $clean;
    }

    /**
     * @param  array<string, string>  $query
     * @return array{0: int, 1: int} [page, pageSize]
     *
     * @throws PartnerApiException
     */
    public static function paging(array $query): array
    {
        $issues = [];
        $page   = $query['page'] ?? '1';
        $size   = $query['pageSize'] ?? (string) self::DEFAULT_PAGE_SIZE;

        if (! ctype_digit($page) || (int) $page < 1 || strlen($page) > 6) {
            $issues[] = ['field' => 'page', 'problem' => 'must be a whole number from 1'];
        }
        if (! ctype_digit($size) || (int) $size < 1 || (int) $size > self::MAX_PAGE_SIZE) {
            $issues[] = ['field' => 'pageSize', 'problem' => 'must be a whole number from 1 to '.self::MAX_PAGE_SIZE];
        }
        if ($issues !== []) {
            throw new PartnerApiException(400, 'invalid_request', 'The query string is not valid.', ['issues' => $issues]);
        }

        return [(int) $page, (int) $size];
    }

    /** The paging block every list answer ends with. */
    public static function pageBlock(int $page, int $pageSize, int $total): array
    {
        return [
            'page'       => $page,
            'pageSize'   => $pageSize,
            'total'      => $total,
            'totalPages' => (int) ceil($total / max(1, $pageSize)),
        ];
    }
}
