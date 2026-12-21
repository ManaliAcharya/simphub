<?php

namespace Modules\Inbound\Http\Controllers\PartnerApi;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Modules\Inbound\Services\PartnerApi\PartnerApiConfig;
use Modules\Inbound\Services\PartnerApi\PartnerApiQuery;
use Modules\Inbound\Services\PartnerApi\PartnerApiResponse;
use Modules\Inbound\Services\PartnerApi\PartnerApiScopes;
use Modules\Inbound\Services\PartnerApi\PartnerTransactionReport;

/** GET /api/v1/openapi.json: the Public API contract, served without authentication. */
class OpenApiController extends Controller
{
    public function __invoke(PartnerApiConfig $config): JsonResponse
    {
        return new JsonResponse($this->spec($config), 200, ['Cache-Control' => 'public, max-age=300'], PartnerApiResponse::JSON_FLAGS);
    }

    private function spec(PartnerApiConfig $config): array
    {
        $signed = [
            ['name' => 'X-SH-Key-Id', 'in' => 'header', 'required' => true, 'schema' => ['type' => 'string', 'pattern' => '^(?!smk_)[A-Za-z0-9_.\\-]{1,64}$']],
            ['name' => 'X-SH-Timestamp', 'in' => 'header', 'required' => true, 'description' => 'Unix seconds, within 5 minutes of SimpHub\'s clock.', 'schema' => ['type' => 'string', 'pattern' => '^[0-9]{1,12}$']],
            ['name' => 'X-SH-Nonce', 'in' => 'header', 'required' => true, 'description' => '32 random lower-case hex characters, new for every request.', 'schema' => ['type' => 'string', 'pattern' => '^[0-9a-f]{32}$']],
            ['name' => 'X-SH-Signature', 'in' => 'header', 'required' => true, 'description' => 'Base64 DER ECDSA P-256 / SHA-256 signature of the SIMPHUB-PARTNER-V1 text.', 'schema' => ['type' => 'string']],
        ];
        $paging = [
            ['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1, 'default' => 1]],
            ['name' => 'pageSize', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => PartnerApiQuery::MAX_PAGE_SIZE, 'default' => PartnerApiQuery::DEFAULT_PAGE_SIZE]],
        ];
        $errors = fn (array $codes) => collect($codes)->mapWithKeys(fn (string $text, int $status) => [
            (string) $status => ['description' => $text, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Error']]]],
        ])->all();
        $common = [
            401 => 'invalid_token, signature_invalid, key_unknown, clock_skew, nonce_reused',
            403 => 'insufficient_scope, ip_not_allowed',
            429 => 'rate_limited (see Retry-After)',
            500 => 'internal_error',
        ];
        $publicKey = $config->publicKey();

        return [
            'openapi' => '3.0.3',
            'info'    => [
                'title'       => 'SimpHub Public API',
                'version'     => '1.0.0',
                'description' => "Read-only API for approved partners. Get a token from /oauth/token, then sign every call (SIMPHUB-PARTNER-V1) and check SimpHub's signature on every answer (SIMPHUB-RESPONSE-V1). Money is always integer cents. The PATH you sign is the full path of the URL, including /api (for example /api/v1/clients), not the path relative to the server below.",
                'x-simphub-signing-keys' => $publicKey ? [['kid' => $config->keyId(), 'alg' => 'ES256 (ECDSA P-256, SHA-256, base64 DER)', 'public_key_pem' => $publicKey]] : [],
            ],
            'servers'    => [['url' => rtrim((string) config('app.url'), '/').'/api']],
            'security'   => [['bearer' => []]],
            'paths'      => [
                '/oauth/token' => ['post' => [
                    'summary'     => 'Get a 1-hour access token (client credentials). Not signed.',
                    'security'    => [['basic' => []]],
                    'requestBody' => ['required' => true, 'content' => ['application/x-www-form-urlencoded' => ['schema' => [
                        'type' => 'object', 'required' => ['grant_type'],
                        'properties' => ['grant_type' => ['type' => 'string', 'enum' => ['client_credentials']], 'scope' => ['type' => 'string', 'description' => 'Optional, space-separated; a subset of the granted scopes.']],
                    ]]]],
                    'responses' => [
                        '200' => ['description' => 'A token', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Token']]]],
                        '400' => ['description' => 'invalid_request, unsupported_grant_type, invalid_scope (OAuth shape)'],
                        '401' => ['description' => 'invalid_client (OAuth shape)'],
                        '429' => ['description' => 'slow_down (OAuth shape, see Retry-After)'],
                    ],
                ]],
                '/v1/clients' => ['get' => [
                    'summary'    => 'List the clients this partner may read.',
                    'x-scope'    => PartnerApiScopes::CLIENTS_READ,
                    'parameters' => array_merge($signed, $paging),
                    'responses'  => ['200' => ['description' => 'Clients', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/ClientList']]]]]
                        + $errors([400 => 'invalid_request'] + $common),
                ]],
                '/v1/clients/{client_id}/transactions' => ['get' => [
                    'summary'     => 'One client\'s transactions for a period, newest first, with totals.',
                    'description' => 'Send exactly one of from+to, month or year; periods are read in the client\'s time zone. Empty parameter values are refused.',
                    'x-scope'     => PartnerApiScopes::TRANSACTIONS_READ,
                    'parameters'  => array_merge($signed, [
                        ['name' => 'client_id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string', 'format' => 'uuid']],
                        ['name' => 'from', 'in' => 'query', 'schema' => ['type' => 'string', 'format' => 'date'], 'description' => 'With to; inclusive; at most '.PartnerTransactionReport::MAX_RANGE_DAYS.' days.'],
                        ['name' => 'to', 'in' => 'query', 'schema' => ['type' => 'string', 'format' => 'date']],
                        ['name' => 'month', 'in' => 'query', 'schema' => ['type' => 'string', 'pattern' => '^[0-9]{4}-(0[1-9]|1[0-2])$']],
                        ['name' => 'year', 'in' => 'query', 'schema' => ['type' => 'string', 'pattern' => '^[0-9]{4}$']],
                        ['name' => 'status', 'in' => 'query', 'schema' => ['type' => 'string', 'example' => 'CAPTURED']],
                        ['name' => 'type', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => ['payment', 'refund']]],
                        ['name' => 'method', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => ['card', 'ach']]],
                        ['name' => 'channel', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => ['online', 'terminal']]],
                    ], $paging),
                    'responses' => ['200' => ['description' => 'Transactions', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/TransactionReport']]]]]
                        + $errors([400 => 'invalid_request', 404 => 'client_not_found', 422 => 'invalid_period'] + $common),
                ]],
            ],
            'components' => [
                'securitySchemes' => [
                    'basic'  => ['type' => 'http', 'scheme' => 'basic', 'description' => 'client_id:client_secret'],
                    'bearer' => ['type' => 'http', 'scheme' => 'bearer'],
                ],
                'schemas' => [
                    'Error' => ['type' => 'object', 'properties' => [
                        'error'     => ['type' => 'object', 'properties' => ['code' => ['type' => 'string'], 'message' => ['type' => 'string'], 'details' => ['type' => 'object']]],
                        'requestId' => ['type' => 'string'],
                    ]],
                    'Token' => ['type' => 'object', 'properties' => [
                        'access_token' => ['type' => 'string'], 'token_type' => ['type' => 'string', 'enum' => ['Bearer']],
                        'expires_in' => ['type' => 'integer'], 'scope' => ['type' => 'string'],
                    ]],
                    'ClientList' => ['type' => 'object', 'properties' => [
                        'items' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                            'client_id' => ['type' => 'string', 'format' => 'uuid'], 'name' => ['type' => 'string'], 'timezone' => ['type' => 'string'],
                        ]]],
                    ] + $this->pageProps()],
                    'TransactionReport' => ['type' => 'object', 'properties' => [
                        'client'  => ['type' => 'object', 'properties' => ['client_id' => ['type' => 'string'], 'name' => ['type' => 'string']]],
                        'period'  => ['type' => 'object', 'properties' => ['from' => ['type' => 'string', 'format' => 'date'], 'to' => ['type' => 'string', 'format' => 'date'], 'timezone' => ['type' => 'string']]],
                        'summary' => ['type' => 'object', 'description' => 'Over the whole period and filters. payments/fees: captured charges; refunds: completed refunds; net = payments - refunds - fees.', 'properties' => [
                            'count' => ['type' => 'integer'], 'payments_cents' => ['type' => 'integer'], 'refunds_cents' => ['type' => 'integer'],
                            'fees_cents' => ['type' => 'integer'], 'net_cents' => ['type' => 'integer'], 'currency' => ['type' => 'string', 'nullable' => true],
                        ]],
                        'items' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Transaction']],
                    ] + $this->pageProps()],
                    'Transaction' => ['type' => 'object', 'properties' => [
                        'transaction_id' => ['type' => 'string', 'format' => 'uuid'],
                        'gateway_txn_id' => ['type' => 'string', 'nullable' => true],
                        'type' => ['type' => 'string', 'enum' => ['payment', 'refund']],
                        'status' => ['type' => 'string'],
                        'method' => ['type' => 'string', 'enum' => ['card', 'ach'], 'nullable' => true],
                        'channel' => ['type' => 'string', 'enum' => ['online', 'terminal']],
                        'gateway' => ['type' => 'string'],
                        'amount_cents' => ['type' => 'integer'], 'fee_cents' => ['type' => 'integer'], 'currency' => ['type' => 'string'],
                        'card_brand' => ['type' => 'string', 'nullable' => true], 'card_last4' => ['type' => 'string', 'nullable' => true],
                        'invoice_number' => ['type' => 'string', 'nullable' => true], 'external_invoice_id' => ['type' => 'string', 'nullable' => true],
                        'parent_transaction_id' => ['type' => 'string', 'nullable' => true],
                        'ach' => ['type' => 'object', 'nullable' => true, 'properties' => [
                            'settlement_status' => ['type' => 'string', 'nullable' => true], 'settled_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
                            'returned_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
                            'return_code' => ['type' => 'string', 'nullable' => true], 'return_reason' => ['type' => 'string', 'nullable' => true],
                        ]],
                        'created_at' => ['type' => 'string', 'format' => 'date-time'],
                        'settled_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
                    ]],
                ],
            ],
        ];
    }

    private function pageProps(): array
    {
        return [
            'page' => ['type' => 'integer'], 'pageSize' => ['type' => 'integer'],
            'total' => ['type' => 'integer'], 'totalPages' => ['type' => 'integer'], 'requestId' => ['type' => 'string'],
        ];
    }
}
