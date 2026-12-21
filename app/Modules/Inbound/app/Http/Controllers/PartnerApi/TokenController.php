<?php

namespace Modules\Inbound\Http\Controllers\PartnerApi;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Inbound\Models\ApiPartner;
use Modules\Inbound\Models\ApiPartnerToken;
use Modules\Inbound\Services\PartnerApi\PartnerApiConfig;
use Modules\Inbound\Services\PartnerApi\PartnerApiCredentials as Credentials;
use Modules\Inbound\Services\PartnerApi\PartnerApiResponse as Answer;
use Modules\Inbound\Services\PartnerApi\PartnerApiUsageLog;

/**
 * POST /api/oauth/token: OAuth 2.0 client credentials (HTTP Basic client_id:client_secret,
 * grant_type=client_credentials). The only unsigned call; errors use the OAuth shape.
 */
class TokenController extends Controller
{
    /** Failed tries from one address in 15 minutes before 429 slow_down. */
    private const FAILURES_PER_15_MIN = 10;

    /** Tokens a minute for one partner before 429 slow_down. */
    private const TOKENS_PER_MINUTE = 30;

    public function __construct(private readonly PartnerApiConfig $config) {}

    public function issue(Request $request): JsonResponse
    {
        $started  = microtime(true);
        $partner  = null;
        $response = $this->answer($request, $partner);
        PartnerApiUsageLog::record($request, $response, $partner, $started);

        return $response;
    }

    private function answer(Request $request, ?ApiPartner &$partner): JsonResponse
    {
        if ($this->config->requireHttps() && ! $request->secure()) {
            return Answer::oauthError($request, 400, 'invalid_request', 'HTTPS is required.');
        }

        $failKey = 'partner_api:token_fail:'.sha1((string) $request->ip());
        if (RateLimiter::tooManyAttempts($failKey, self::FAILURES_PER_15_MIN)) {
            return $this->slowDown($request, RateLimiter::availableIn($failKey));
        }

        [$clientId, $secret] = $this->basic($request);
        $partner = $clientId !== '' ? ApiPartner::query()->where('client_id', $clientId)->first() : null;
        $match   = $partner && $partner->isActive() && $secret !== '' ? $this->activeSecret($partner, $secret) : null;
        if (! $match) {
            // $partner stays set when the client id exists, so the failed try shows in its usage log.
            RateLimiter::hit($failKey, 900);

            return Answer::oauthError($request, 401, 'invalid_client', 'The client id or secret is wrong, or the client is not active.', ['WWW-Authenticate' => 'Basic realm="SimpHub"']);
        }

        if (! $partner->allowsIp($request->ip())) {
            return Answer::oauthError($request, 403, 'access_denied', 'Calls from this address are not allowed for this client id.');
        }

        if ($request->input('grant_type') !== 'client_credentials') {
            return Answer::oauthError($request, 400, 'unsupported_grant_type', 'grant_type must be client_credentials.');
        }

        $granted   = $partner->scopeList();
        $requested = array_values(array_filter(preg_split('/\s+/', trim((string) $request->input('scope', ''))) ?: []));
        if ($requested !== []) {
            if (array_diff($requested, $granted) !== []) {
                return Answer::oauthError($request, 400, 'invalid_scope', 'Ask only for scopes this client id was granted: '.implode(' ', $granted).'.');
            }
            $granted = array_values(array_intersect($granted, $requested));
        }
        if ($granted === []) {
            return Answer::oauthError($request, 400, 'invalid_scope', 'This client id has no scopes. Ask SimpHub support.');
        }

        $tokenKey = 'partner_api:tokens:'.$partner->id;
        if (RateLimiter::tooManyAttempts($tokenKey, self::TOKENS_PER_MINUTE)) {
            return $this->slowDown($request, RateLimiter::availableIn($tokenKey));
        }
        RateLimiter::hit($tokenKey, 60);

        $plain = Credentials::newToken();
        $ttl   = $this->config->tokenTtl();
        ApiPartnerToken::query()->create([
            'api_partner_id' => $partner->id,
            'token_hash'     => Credentials::hash($plain),
            'scopes'         => $granted,
            'expires_at'     => now()->addSeconds($ttl),
        ]);
        $match->forceFill(['last_used_at' => now()])->saveQuietly();
        // Keep the table small: tokens that ended more than a day ago are of no further use.
        ApiPartnerToken::query()->where('api_partner_id', $partner->id)->where('expires_at', '<', now()->subDay())->delete();

        return new JsonResponse([
            'access_token' => $plain,
            'token_type'   => 'Bearer',
            'expires_in'   => $ttl,
            'scope'        => implode(' ', $granted),
            'requestId'    => Answer::requestId($request),
        ], 200, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache'], Answer::JSON_FLAGS);
    }

    /** @return array{0: string, 1: string} client id and secret from HTTP Basic, or empty strings */
    private function basic(Request $request): array
    {
        $header = (string) $request->header('Authorization', '');
        if (! preg_match('/^Basic\s+([A-Za-z0-9+\/=]+)$/i', trim($header), $m)) {
            return ['', ''];
        }
        $decoded = base64_decode($m[1], true);
        if ($decoded === false || ! str_contains($decoded, ':')) {
            return ['', ''];
        }
        [$id, $secret] = explode(':', $decoded, 2);

        return [rawurldecode($id), rawurldecode($secret)];
    }

    private function activeSecret(ApiPartner $partner, string $secret)
    {
        $hash = Credentials::hash($secret);
        foreach ($partner->secrets()->whereNull('revoked_at')->get() as $row) {
            if (hash_equals((string) $row->secret_hash, $hash)) {
                return $row;
            }
        }

        return null;
    }

    private function slowDown(Request $request, int $retryAfter): JsonResponse
    {
        $retryAfter = max(1, $retryAfter);

        return Answer::oauthError($request, 429, 'slow_down', 'Too many token requests. Wait Retry-After seconds and reuse your token.', ['Retry-After' => (string) $retryAfter]);
    }
}
