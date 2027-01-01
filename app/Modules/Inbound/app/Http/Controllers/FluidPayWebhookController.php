<?php

namespace Modules\Inbound\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Modules\Inbound\Jobs\SyncSubscriptionAutopayJob;
use Modules\Inbound\Models\Client;
use Modules\Inbound\Models\Subscription;

/**
 * FluidPay webhook for subscription card auto-pay ("transaction" events).
 *
 * The event only says which subscription to look at: after its signature checks out,
 * SyncSubscriptionAutopayJob reads the charges from FluidPay's API and records them,
 * so nothing in the body is trusted beyond the ids. subscriptions:fluidpay-sync does
 * the same hourly, so a missed or unsigned event only delays the record.
 *
 * Signature: header "Signature" = base64url (no padding) HMAC-SHA256 of the raw body with
 * the webhook's signing secret; "Signature-Previous" while the secret is being rotated.
 */
class FluidPayWebhookController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $raw   = $request->getContent();
        $event = json_decode($raw, true);

        if (! is_array($event)) {
            return response()->json(['message' => 'Invalid JSON.'], 400);
        }

        $data           = (array) ($event['data'] ?? []);
        $subscriptionId = (string) ($data['subscription_id'] ?? '');
        $customerId     = (string) ($data['customer_id'] ?? '');

        $subscription = match (true) {
            $subscriptionId !== '' => Subscription::query()->where('gateway_subscription_id', $subscriptionId)->first(),
            $customerId !== ''     => Subscription::query()->where('gateway_customer_id', $customerId)->first(),
            default                => null,
        };

        if (! $subscription) {
            // Not one of ours (e.g. another sale on the same FluidPay account): acknowledge.
            return response()->json(['status' => 'ignored']);
        }

        $client = Client::query()->where('pms_client_id', $subscription->pms_client_id)->first();
        $secret = (string) (($client?->fluidpay_webhook_secret ?: null) ?? config('services.fluidpay.webhook_secret', ''));

        if ($secret === '' || ! self::signatureValid($raw, $secret, [
            (string) $request->header('Signature'),
            (string) $request->header('Signature-Previous'),
        ])) {
            Log::warning('FluidPay webhook signature rejected', [
                'subscription_id' => $subscription->id,
                'has_secret'      => $secret !== '',
                'event_id'        => $request->header('X-Webhook-Event-Id'),
            ]);

            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        SyncSubscriptionAutopayJob::dispatch($subscription->id);

        return response()->json(['status' => 'queued']);
    }

    /** @param  list<string>  $signatures */
    public static function signatureValid(string $raw, string $secret, array $signatures): bool
    {
        $expected = rtrim(strtr(base64_encode(hash_hmac('sha256', $raw, $secret, true)), '+/', '-_'), '=');

        foreach ($signatures as $signature) {
            $signature = trim($signature);
            if ($signature !== '' && hash_equals($expected, rtrim($signature, '='))) {
                return true;
            }
        }

        return false;
    }
}
