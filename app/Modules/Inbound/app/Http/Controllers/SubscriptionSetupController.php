<?php

namespace Modules\Inbound\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Modules\Audit\Services\AuditLogger;
use Modules\Inbound\Models\Client;
use Modules\Inbound\Models\Subscription;
use Modules\Inbound\Services\SubscriptionAutopayService;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Public card setup page for Zoho CRM subscriptions on card auto-pay: the customer
 * agrees to the client's Terms and Conditions, enters their card (FluidPay's secure
 * fields), and the card is checked with a $1.00 authorization that is voided at once.
 */
class SubscriptionSetupController extends Controller
{
    public function __construct(
        private readonly SubscriptionAutopayService $autopay,
    ) {}

    public function show(string $token): View|Response
    {
        $subscription = $this->autopay->subscriptionForToken($token);

        if (! $subscription) {
            return $this->notice(null, 'This link is not valid', 'Please use the latest link from your email, or contact the merchant.', 404);
        }

        $client = Client::query()->where('pms_client_id', $subscription->pms_client_id)->firstOrFail();

        if ($subscription->isCancelled()) {
            return $this->notice($client, 'This subscription has been cancelled', 'No card details are needed. Please contact '.($client->client_name ?: 'the merchant').' if this is a mistake.');
        }

        if ($subscription->setup_completed_at || $subscription->isAutopayActive()) {
            return $this->notice($client, 'Your card is set up', $this->doneMessage($subscription));
        }

        if (! $this->autopay->enabledFor($client)) {
            return $this->notice($client, 'Card setup is no longer needed', SubscriptionAutopayService::NO_LONGER_OFFERED);
        }

        try {
            $gateway = $this->autopay->gateway($subscription);
        } catch (RuntimeException $e) {
            AuditLogger::log('SUBSCRIPTION_SETUP_UNAVAILABLE', 'subscription', (string) $subscription->id, ['error' => $e->getMessage()]);

            return $this->notice($client, 'Card setup is not available right now', 'Please try again later or contact '.($client->client_name ?: 'the merchant').'.', 503);
        }

        return view('inbound::subscription-setup.show', [
            'subscription' => $subscription,
            'terms'        => $this->autopay->terms($subscription),
            'hasTermsDoc'  => $this->autopay->termsDocument($client) !== null,
            'termsUrl'     => route('subscription.setup.terms', ['token' => $token]),
            'submitUrl'    => route('subscription.setup.store', ['token' => $token]),
            'hostedFields' => $gateway['hosted_fields'],
            ...$this->branding($client),
        ]);
    }

    /** The client's Terms and Conditions document, for customers holding a setup link. */
    public function terms(string $token): Response
    {
        $subscription = $this->autopay->subscriptionForToken($token);
        $client       = $subscription ? Client::query()->where('pms_client_id', $subscription->pms_client_id)->first() : null;
        $document     = $client ? $this->autopay->termsDocument($client) : null;

        abort_unless($document, 404);

        return Storage::disk('local')->response($document['path'], $document['name'], [
            'Content-Disposition' => (str_ends_with(strtolower($document['name']), '.pdf') ? 'inline' : 'attachment').'; filename="'.addcslashes($document['name'], '"\\').'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function store(Request $request, string $token): JsonResponse
    {
        $subscription = $this->autopay->subscriptionForToken($token);

        if (! $subscription) {
            return response()->json(['message' => 'This link is not valid.'], 404);
        }

        $validated = $request->validate([
            'card_token'               => ['required', 'string', 'max:255'],
            'agree'                    => ['accepted'],
            'first_name'               => ['required', 'string', 'max:60'],
            'last_name'                => ['required', 'string', 'max:60'],
            'billing_address.address1' => ['required', 'string', 'max:120'],
            'billing_address.city'     => ['required', 'string', 'max:60'],
            'billing_address.state'    => ['required', 'string', 'size:2'],
            'billing_address.zip'      => ['required', 'regex:/^\d{5}(-\d{4})?$/'],
        ], [
            'agree.accepted'             => 'Please agree to the Terms and Conditions to continue.',
            'billing_address.zip.regex'  => 'Enter a 5-digit ZIP code.',
        ]);

        try {
            $subscription = $this->autopay->completeSetup($subscription, $validated['card_token'], [
                'first_name'      => trim($validated['first_name']),
                'last_name'       => trim($validated['last_name']),
                'billing_address' => array_map('trim', $validated['billing_address']),
            ], $request->ip());
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'status'  => 'set_up',
            'message' => $this->doneMessage($subscription),
        ]);
    }

    private function doneMessage(Subscription $subscription): string
    {
        $card  = $subscription->cardLabel() ?? 'Your card';
        $first = $subscription->next_billing_on?->format('F j, Y');

        return $first
            ? "{$card} is saved. Your first monthly payment of $".number_format(((int) $subscription->autopay_amount_cents) / 100, 2)." will be charged on {$first}."
            : "{$card} is saved for your monthly payments.";
    }

    private function notice(?Client $client, string $title, string $message, int $status = 200): Response
    {
        return response()->view('inbound::subscription-setup.notice', [
            'title'   => $title,
            'message' => $message,
            ...$this->branding($client),
        ], $status);
    }

    /** @return array{clientName: ?string, logoUrl: ?string, brandColor: ?string} */
    private function branding(?Client $client): array
    {
        return [
            'clientName' => $client?->client_name,
            'logoUrl'    => $client?->logo_path ? '/storage/'.$client->logo_path : null,
            'brandColor' => $client?->emailConfiguration?->primary_color,
        ];
    }
}
