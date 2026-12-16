<?php

namespace Modules\Inbound\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Modules\Inbound\Models\TerminalHubEvent;
use Modules\Inbound\Services\CardPresent\CardPresentConfig;
use Modules\Inbound\Services\CardPresent\CardPresentEvents;
use Modules\Inbound\Services\CardPresent\CardPresentPayments;
use Modules\Inbound\Services\CardPresent\CardPresentSigner;

/**
 * The two endpoints TerminalHub calls on SimpHub's server (developer guide, section 5).
 * Both are public URLs; nothing is trusted until TerminalHub's signature checks out.
 */
class TerminalHubCallbackController extends Controller
{
    public function __construct(
        private readonly CardPresentConfig $config,
        private readonly CardPresentEvents $events,
        private readonly CardPresentPayments $payments,
    ) {}

    /**
     * 5a. Webhook receiver: check the signature, store the event once by id, answer 200
     * at once, and handle it in a job that reads the payment back.
     */
    public function webhook(Request $request): JsonResponse
    {
        $raw     = $request->getContent();
        $eventId = (string) $request->header('TerminalHub-Event-Id', '');

        $check = $eventId === '' || strlen($eventId) > 64
            ? ['ok' => false, 'reason' => 'missing_event_id']
            : CardPresentSigner::verifySignatureHeader(
                (string) $request->header('TerminalHub-Signature', ''),
                $this->config->publicKeys(),
                fn (int $t) => CardPresentSigner::webhookText($eventId, $t, $raw),
            );

        if (! $check['ok']) {
            Log::warning('TerminalHub webhook refused', ['reason' => $check['reason'], 'event_id' => mb_substr($eventId, 0, 64), 'ip' => $request->ip()]);

            return response()->json(['error' => 'invalid_signature'], 401);
        }

        $event = json_decode($raw, true);
        if (! is_array($event) || ($event['id'] ?? null) !== $eventId) {
            return response()->json(['error' => 'invalid_body'], 400);
        }

        $row = $this->events->record($event, TerminalHubEvent::SOURCE_WEBHOOK);
        if ($row !== null) {
            $this->events->dispatch($row);
        }

        return response()->json(['received' => true]);
    }

    /**
     * 5b. Ad-hoc price: TerminalHub asks for the fee on a sale typed on the terminal. Accepted
     * only for one unpaid invoice at its full amount, and only while the merchant has typed
     * sales on (see CardPresentPayments::adhocQuote); every answer is signed.
     */
    public function price(Request $request): Response|JsonResponse
    {
        $raw       = $request->getContent();
        $requestId = (string) $request->header('TerminalHub-Request-Id', '');
        $path      = (string) parse_url($request->getRequestUri(), PHP_URL_PATH);

        $check = $requestId === '' || strlen($requestId) > 100
            ? ['ok' => false, 'reason' => 'missing_request_id']
            : CardPresentSigner::verifySignatureHeader(
                (string) $request->header('TerminalHub-Signature', ''),
                $this->config->publicKeys(),
                fn (int $t) => CardPresentSigner::callbackText($requestId, $request->method(), $path, $t, $raw),
            );

        if (! $check['ok']) {
            Log::warning('TerminalHub price call refused', ['reason' => $check['reason'], 'ip' => $request->ip()]);

            return response()->json(['error' => 'invalid_signature'], 401);
        }

        $call = json_decode($raw, true);
        try {
            $answer = is_array($call) ? $this->payments->adhocQuote($call) : ['accepted' => false, 'reason' => 'invoice_not_found'];
        } catch (\Throwable $e) {
            Log::error('TerminalHub price call failed', ['error' => $e->getMessage()]);
            $answer = ['accepted' => false, 'reason' => 'adhoc_disabled'];
        }

        return $this->signedQuote($requestId, $answer);
    }

    /** Our answer to a price call, signed over SIMPHUB-QUOTE-V1 with our key. */
    private function signedQuote(string $requestId, array $answer): Response|JsonResponse
    {
        $key = $this->config->privateKey();
        if ($key === null) {
            // Unsigned answers count as a refusal on TerminalHub's side anyway.
            return response()->json(['error' => 'not_configured'], 503);
        }

        $raw = json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $t   = time();
        $sig = CardPresentSigner::sign(CardPresentSigner::quoteText($requestId, $t, $raw), $key);

        return response($raw, 200, [
            'Content-Type'      => 'application/json',
            'SimpHub-Signature' => "t={$t},kid={$this->config->keyId()},es256={$sig}",
        ]);
    }
}
