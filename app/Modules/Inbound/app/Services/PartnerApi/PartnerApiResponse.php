<?php

namespace Modules\Inbound\Services\PartnerApi;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Every Public API answer is JSON with a requestId. Errors share one shape:
 * {"error": {"code", "message", "details"}, "requestId"}.
 */
final class PartnerApiResponse
{
    public const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    public static function requestId(Request $request): string
    {
        $id = $request->attributes->get('partner_api.request_id');
        if (! is_string($id) || $id === '') {
            $id = PartnerApiCredentials::newRequestId();
            $request->attributes->set('partner_api.request_id', $id);
        }

        return $id;
    }

    public static function ok(Request $request, array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data + ['requestId' => self::requestId($request)], $status, [], self::JSON_FLAGS);
    }

    public static function error(Request $request, int $status, string $code, string $message, array $details = [], array $headers = []): JsonResponse
    {
        return new JsonResponse([
            'error'     => ['code' => $code, 'message' => $message, 'details' => (object) $details],
            'requestId' => self::requestId($request),
        ], $status, $headers, self::JSON_FLAGS);
    }

    /** OAuth-shaped error for /oauth/token (RFC 6749 section 5.2). */
    public static function oauthError(Request $request, int $status, string $error, string $description, array $headers = []): JsonResponse
    {
        return new JsonResponse([
            'error'             => $error,
            'error_description' => $description,
            'requestId'         => self::requestId($request),
        ], $status, $headers + ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache'], self::JSON_FLAGS);
    }
}
