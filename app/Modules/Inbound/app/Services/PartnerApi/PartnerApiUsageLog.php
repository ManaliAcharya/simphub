<?php

namespace Modules\Inbound\Services\PartnerApi;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Inbound\Models\ApiPartner;
use Modules\Inbound\Models\ApiPartnerLog;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** Writes one usage-log row per Public API call: metadata only, never bodies or credentials. */
final class PartnerApiUsageLog
{
    public static function record(Request $request, Response $response, ?ApiPartner $partner, float $started): void
    {
        try {
            $body     = json_decode((string) $response->getContent(), true);
            $clientId = (string) $request->route('client_id');
            $error    = is_array($body) ? ($body['error'] ?? null) : null;
            $code     = is_array($error) ? ($error['code'] ?? null) : $error;

            ApiPartnerLog::query()->create([
                'api_partner_id' => $partner?->id,
                'request_id'     => PartnerApiResponse::requestId($request),
                'method'         => $request->method(),
                'path'           => Str::limit($request->getPathInfo(), 250, ''),
                'client_id'      => Str::isUuid($clientId) ? $clientId : null,
                'status'         => $response->getStatusCode(),
                'error_code'     => is_string($code) ? Str::limit($code, 40, '') : null,
                'duration_ms'    => (int) round((microtime(true) - $started) * 1000),
                'ip'             => $request->ip(),
                'created_at'     => now(),
            ]);
        } catch (Throwable $e) {
            Log::warning('Partner API: could not write the usage log', ['error' => $e->getMessage()]);
        }
    }
}
