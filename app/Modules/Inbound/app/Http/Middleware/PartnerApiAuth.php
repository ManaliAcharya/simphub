<?php

namespace Modules\Inbound\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Inbound\Models\ApiPartner;
use Modules\Inbound\Models\ApiPartnerToken;
use Modules\Inbound\Services\PartnerApi\PartnerApiConfig;
use Modules\Inbound\Services\PartnerApi\PartnerApiCredentials;
use Modules\Inbound\Services\PartnerApi\PartnerApiResponse as Answer;
use Modules\Inbound\Services\PartnerApi\PartnerApiSigner as Signer;
use Modules\Inbound\Services\PartnerApi\PartnerApiUsageLog;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards every signed Public API endpoint (usage: partner.api:transactions:read).
 *
 * In order: HTTPS, bearer token, IP allowlist, request signature (key, clock, nonce),
 * rate limit, scope. Every answer it lets out, errors included, is signed by SimpHub
 * (X-SH-Key-Id / X-SH-Timestamp / X-SH-Signature) and logged without its body.
 */
class PartnerApiAuth
{
    /** More refused signed calls than this a minute also gives 429. */
    private const REFUSED_PER_MINUTE = 30;

    public function __construct(private readonly PartnerApiConfig $config) {}

    public function handle(Request $request, Closure $next, string $scope): Response
    {
        $started = microtime(true);
        Answer::requestId($request);

        if (! $this->config->isConfigured()) {
            Log::error('Partner API: SimpHub signing key is not configured', ['problems' => $this->config->problems()]);
            $response = Answer::error($request, 500, 'internal_error', 'The API is not available right now.');
            $this->log($request, $response, null, $started);

            return $response;
        }

        $partner  = null;
        $response = $this->check($request, $scope, $partner) ?? $next($request);
        $response = $this->shaped($request, $response);

        $this->sign($request, $response, $partner);
        $this->log($request, $response, $partner, $started);

        return $response;
    }

    /** Null when the request may go on; otherwise the error answer. Sets $partner once known. */
    private function check(Request $request, string $scope, ?ApiPartner &$partner): ?Response
    {
        if ($this->config->requireHttps() && ! $request->secure()) {
            return Answer::error($request, 400, 'invalid_request', 'HTTPS is required.');
        }

        // Bearer token.
        $bearer = (string) $request->bearerToken();
        $token  = str_starts_with($bearer, PartnerApiCredentials::TOKEN_PREFIX)
            ? ApiPartnerToken::query()->with('partner')->where('token_hash', PartnerApiCredentials::hash($bearer))->first()
            : null;
        if (! $token || $token->revoked_at || $token->expires_at->isPast() || ! $token->partner?->isActive()) {
            return Answer::error($request, 401, 'invalid_token', 'The access token is missing, expired or revoked. Get a new token.');
        }
        $partner = $token->partner;
        $request->attributes->set('partner_api.partner', $partner);

        if (! $partner->allowsIp($request->ip())) {
            return Answer::error($request, 403, 'ip_not_allowed', 'Calls from this address are not allowed for this client id.');
        }

        // Too many refused signed calls: stop answering them one by one.
        $refusedKey = 'partner_api:refused:'.$partner->id;
        if (RateLimiter::tooManyAttempts($refusedKey, self::REFUSED_PER_MINUTE)) {
            return $this->tooMany($request, RateLimiter::availableIn($refusedKey));
        }

        if ($refused = $this->checkSignature($request, $partner)) {
            RateLimiter::hit($refusedKey, 60);

            return $refused;
        }

        $rateKey = 'partner_api:calls:'.$partner->id;
        if (RateLimiter::tooManyAttempts($rateKey, $this->config->ratePerMinute())) {
            return $this->tooMany($request, RateLimiter::availableIn($rateKey));
        }
        RateLimiter::hit($rateKey, 60);

        if (! in_array($scope, $token->scopeList(), true) || ! $partner->hasScope($scope)) {
            return Answer::error($request, 403, 'insufficient_scope', "This call needs the {$scope} scope.", ['required_scope' => $scope]);
        }

        return null;
    }

    private function checkSignature(Request $request, ApiPartner $partner): ?Response
    {
        $keyId     = (string) $request->header('X-SH-Key-Id', '');
        $timestamp = (string) $request->header('X-SH-Timestamp', '');
        $nonce     = (string) $request->header('X-SH-Nonce', '');
        $signature = (string) $request->header('X-SH-Signature', '');

        $missing = array_keys(array_filter([
            'X-SH-Key-Id' => $keyId, 'X-SH-Timestamp' => $timestamp, 'X-SH-Nonce' => $nonce, 'X-SH-Signature' => $signature,
        ], fn (string $v) => $v === ''));
        if ($missing !== []) {
            return Answer::error($request, 401, 'signature_invalid', 'The request is not signed.', ['missing_headers' => $missing]);
        }

        $now = time();
        if (! ctype_digit($timestamp) || strlen($timestamp) > 12 || abs($now - (int) $timestamp) > Signer::MAX_SKEW_SECONDS) {
            return Answer::error($request, 401, 'clock_skew', 'X-SH-Timestamp is more than 5 minutes from SimpHub\'s clock.', ['server_time' => $now]);
        }

        if (! preg_match(Signer::NONCE_PATTERN, $nonce)) {
            return Answer::error($request, 401, 'signature_invalid', 'X-SH-Nonce must be 32 lower-case hex characters.');
        }

        $key = $partner->activeKey($keyId);
        if (! $key) {
            return Answer::error($request, 401, 'key_unknown', 'X-SH-Key-Id does not name an active key of this client id.');
        }

        $query = Signer::canonicalQuery($request->query());
        if ($query === null) {
            return Answer::error($request, 400, 'invalid_request', 'Query parameters may not repeat or be arrays.');
        }

        $text = Signer::requestText(
            $request->method(),
            $request->getPathInfo(),
            $query,
            $partner->client_id,
            $timestamp,
            $nonce,
            $request->headers->has('Idempotency-Key') ? (string) $request->header('Idempotency-Key') : null,
            (string) $request->getContent(),
        );
        if (! Signer::verify($text, $signature, $key->public_key)) {
            return Answer::error($request, 401, 'signature_invalid', 'The request signature does not match.');
        }

        // Checked after the signature, so nobody can burn a partner's nonces.
        if (! Cache::add('partner_api:nonce:'.$partner->id.':'.$nonce, 1, Signer::NONCE_TTL_SECONDS)) {
            return Answer::error($request, 401, 'nonce_reused', 'This X-SH-Nonce was already used. Sign again with a new one.');
        }

        if (! $key->last_used_at || $key->last_used_at->lt(now()->subMinutes(5))) {
            $key->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        return null;
    }

    private function tooMany(Request $request, int $retryAfter): Response
    {
        $retryAfter = max(1, $retryAfter);

        return Answer::error($request, 429, 'rate_limited', 'Too many requests. Wait Retry-After seconds.', ['retry_after' => $retryAfter], ['Retry-After' => (string) $retryAfter]);
    }

    /** Anything that left the controller without our shape (an exception page) gets it here. */
    private function shaped(Request $request, Response $response): Response
    {
        $body = json_decode((string) $response->getContent(), true);
        if (is_array($body) && array_key_exists('requestId', $body)) {
            return $response;
        }

        $status = $response->getStatusCode();

        return match (true) {
            $status >= 500 => Answer::error($request, 500, 'internal_error', 'Something went wrong at SimpHub. Retry later.'),
            $status === 404 => Answer::error($request, 404, 'not_found', 'No such endpoint.'),
            $status === 429 => Answer::error($request, 429, 'rate_limited', 'Too many requests.', [], array_filter(['Retry-After' => $response->headers->get('Retry-After')])),
            default => Answer::error($request, $status >= 400 ? $status : 400, 'invalid_request', 'The request is not valid.'),
        };
    }

    /** 3b: SimpHub's signature over the exact answer, tied to the request's nonce. */
    private function sign(Request $request, Response $response, ?ApiPartner $partner): void
    {
        $nonce = (string) $request->header('X-SH-Nonce', '');
        $nonce = preg_match(Signer::NONCE_PATTERN, $nonce) ? $nonce : '';
        $ts    = (string) time();
        $text  = Signer::responseText(
            $response->getStatusCode(),
            $request->method(),
            $request->getPathInfo(),
            $nonce,
            $partner?->client_id ?? '',
            $ts,
            (string) $response->getContent(),
        );

        $response->headers->set('X-SH-Key-Id', $this->config->keyId());
        $response->headers->set('X-SH-Timestamp', $ts);
        $response->headers->set('X-SH-Signature', Signer::sign($text, (string) $this->config->privateKey()));
        $response->headers->set('X-Request-Id', Answer::requestId($request));
        $response->headers->set('Cache-Control', 'no-store');
    }

    private function log(Request $request, Response $response, ?ApiPartner $partner, float $started): void
    {
        PartnerApiUsageLog::record($request, $response, $partner, $started);
    }
}
