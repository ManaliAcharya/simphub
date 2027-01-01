<?php

namespace Modules\Inbound\Http\Controllers;


use Illuminate\Http\JsonResponse;
use Modules\Inbound\Jobs\MarkClioBillSentJob;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Storage;
use App\Support\PmsFeatures;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Modules\Auth\Services\InvitationService;
use Modules\Boarding\Models\BoardingClient;
use Modules\Inbound\Models\Client;
use Modules\Inbound\Models\ClientMidRoute;
use Modules\Inbound\Models\EmailConfiguration;
use Modules\Inbound\Models\PmsConnection;
use Modules\Inbound\Services\QbReadyToSend;
use Modules\Inbound\Services\SubscriptionService;
use Modules\Inbound\Services\ZohoRegionResolver;
use Modules\Payment\Services\InvoiceReminderPause;
use Modules\Payment\Services\PaymentEmailTemplate;
use Modules\Payment\Services\QbFeeOverride;
use Modules\Routing\Models\RoutingRule;
use Modules\Routing\Models\TerminalConfiguration;
use Modules\Auth\Models\ClientAccount;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Billing\Models\Invoice;
use Modules\Billing\Models\PaymentSession;
use Modules\Payment\Services\PaymentLinkService;
use Modules\Inbound\Services\PmsConnectorRegistry;
use Modules\Audit\Services\AuditLogger;
use Illuminate\Support\Facades\Log;
use Modules\Outbound\Adapters\FluidPayAdapter;
use Throwable;

class ClientConfigController extends Controller
{
    /**
     * PMS options shown on Create Client as disabled "Coming soon.." tiles.
     * Also rejected on store, so they can't be chosen by posting the form directly.
     */
    public const COMING_SOON_PMS = ['MINDBODY', 'ADVANCEDMD'];

    /** Cash/check "Additional instructions" (Operating and IOLTA): room for ~20 lines of wire details. */
    public const CASH_INSTRUCTIONS_MAX = 2000;

    protected InvitationService $invitationService;
    protected PaymentLinkService $paymentLinks;
    public function __construct(InvitationService $invitationService, PaymentLinkService $paymentLinks)
    {
        $this->invitationService = $invitationService;
        $this->paymentLinks = $paymentLinks;
    }

    public function index(): View
    {
        // Admins see every client; agents only the ones assigned to them.
        $clients = Client::with(['account', 'agent'])->visibleTo(auth()->user())->get()
            ->concat(BoardingClient::with(['account', 'agent'])->visibleTo(auth()->user())->get())
            ->sortBy(fn($client) => $client->client_name ?? $client->name)
            ->values();

        return view('inbound::clients.index', compact('clients'));
    }

    /**
     * A client created by an agent belongs to that agent. Clients created by
     * an admin start unassigned (assign later with `client:assign-agent`).
     */
    private function creatingAgentId(): ?int
    {
        $user = auth()->user();

        return $user?->isAgent() ? $user->getKey() : null;
    }

    public function create(ZohoRegionResolver $zohoRegions): View
    {
        $availableGateways = RoutingRule::query()
            ->where('is_active', true)
            ->distinct()
            ->orderBy('gateway')
            ->pluck('gateway')
            ->filter()
            ->map(fn($gateway) => strtoupper((string) $gateway))
            ->values()
            ->all();

        $availableTerminals = TerminalConfiguration::query()
            ->where('is_active', true)
            ->distinct()
            ->orderBy('terminal')
            ->pluck('terminal')
            ->filter()
            ->map(fn($terminal) => strtoupper((string) $terminal))
            ->values()
            ->all();

        return view('inbound::clients.create', [
            'clients'            => Client::query()->visibleTo(auth()->user())->latest('created_at')->get(),
            'availableGateways'  => $availableGateways,
            'availableTerminals' => $availableTerminals,
            'zohoRegions'        => $zohoRegions->options(),
        ]);
    }

    public function store(Request $request, ZohoRegionResolver $zohoRegions): RedirectResponse
    {
        if ($request->input('integration_type') === 'boarding') {
            return $this->storeBoardingClient($request);
        }

        $availableGateways = RoutingRule::query()
            ->where('is_active', true)
            ->distinct()
            ->pluck('gateway')
            ->filter()
            ->map(fn($gateway) => strtoupper((string) $gateway))
            ->values()
            ->all();

        $availableTerminals = TerminalConfiguration::query()
            ->where('is_active', true)
            ->distinct()
            ->pluck('terminal')
            ->filter()
            ->map(fn($terminal) => strtoupper((string) $terminal))
            ->values()
            ->all();

        $isTerminal = ! empty($request->input('allowed_terminals'));

        $validated = $request->validate([
            'client_name'                => ['required', 'string', 'max:255'],

            'client_pms'                 => ['required', 'string', 'max:50', function (string $attribute, mixed $value, \Closure $fail): void {
                if (in_array(strtoupper((string) $value), self::COMING_SOON_PMS, true)) {
                    $fail('This practice management system is coming soon and can\'t be selected yet.');
                }
            }],
            'zoho_region'                => ['nullable', 'string', Rule::in(array_keys($zohoRegions->options()))],
            'allowed_payment_gateways'   => ! $isTerminal && $availableGateways !== []
                ? ['required', 'array', 'min:1']
                : ['nullable', 'array'],
            'allowed_payment_gateways.*' => ['string', Rule::in($availableGateways)],
            'allowed_terminals'          => ['nullable', 'array'],
            'allowed_terminals.*'        => $availableTerminals !== []
                ? ['string', Rule::in($availableTerminals)]
                : ['string'],
            'webhook_url'                => ['nullable', 'url', 'max:500'],
            'webhook_flow_enabled'       => ['nullable', 'boolean'],
            'call_api_to_pms'            => ['nullable', 'boolean'],
            'client_calls_our_api'       => ['nullable', 'boolean'],
            'client_email'               => ['required', 'email', 'max:255', 'unique:client_accounts,email_lower'],
        ]);

        // Zoho Books and Zoho CRM both sign in through the region's Zoho accounts server.
        $isZoho = in_array(strtoupper($validated['client_pms']), ['ZOHO', 'ZOHOCRM'], true);

        if ($isZoho && empty($validated['zoho_region'])) {
            return back()
                ->withErrors(['zoho_region' => 'Zoho region is required when PMS is Zoho.'])
                ->withInput();
        }

        $isCustomPms = strtoupper($validated['client_pms']) === 'CUSTOM';

        $client = Client::query()->create([
            'agent_id'                 => $this->creatingAgentId(),
            'pms_client_id'            => (string) Str::uuid(),
            'setup_token'              => strtolower(Str::random(12)),
            'webhook_secret'           => $isCustomPms ? 'whsec_' . Str::random(32) : null,
            'webhook_url'              => $isCustomPms ? ($validated['webhook_url'] ?? null) : null,
            'client_name'              => $validated['client_name'],
            'client_pms'               => strtoupper($validated['client_pms']),
            'zoho_region'              => $isZoho
                ? $zohoRegions->normalize($validated['zoho_region'] ?? 'US')
                : null,
            'allowed_payment_gateways' => $isTerminal ? [] : collect($validated['allowed_payment_gateways'] ?? [])
                ->map(fn($g) => strtoupper((string) $g))
                ->unique()->values()->all(),
            'allowed_terminals'        => $isTerminal
                ? collect($validated['allowed_terminals'])
                ->map(fn($t) => strtolower((string) $t))
                ->unique()->values()->all()
                : [],
            'webhook_flow_enabled'  => ($isTerminal || strtoupper($validated['client_pms']) === 'CUSTOM') ? false : (bool) ($validated['webhook_flow_enabled'] ?? false),
            'call_api_to_pms'      => ($isTerminal || strtoupper($validated['client_pms']) === 'CUSTOM') ? false : (bool) ($validated['call_api_to_pms'] ?? false),
            'client_calls_our_api' => strtoupper($validated['client_pms']) === 'CUSTOM' ? true : ($isTerminal ? false : (bool) ($validated['client_calls_our_api'] ?? false)),
        ]);


        // Create a client account and send invitation email
        $this->invitationService->createInvitation([
            'owner' => $client,
            'email' => $validated['client_email'],
            'admin_id' => 0
        ]);


        if ($isTerminal) {
            return redirect()->route('inbound.clients.terminal-created', [
                'pms_client_id' => $client->pms_client_id,
            ]);
        }

        $provider = match ($client->client_pms) {
            'ZOHO'        => 'zoho',
            'ZOHOCRM'     => 'zohocrm',
            'LAWCUS'      => 'lawcus',
            'JOBTREAD'    => 'jobtread',
            'QUICKBOOKS'  => 'quickbooks',
            'WAVE'        => 'wave',
            'MINDBODY'    => 'mindbody',
            'ADVANCEDMD'  => 'advancedmd',
            'CUSTOM'      => 'custom',
            default       => 'clio',
        };

        return redirect()->route('inbound.clients.created', [
            'pms_client_id' => $client->pms_client_id,
            'provider'      => $provider,
        ]);
    }

    private function storeBoardingClient(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'client_name'          => ['required', 'string', 'max:255'],
            'client_email'         => ['required', 'email', 'max:255', 'unique:client_accounts,email_lower'],
            'allowed_processors'   => ['required', 'array', 'min:1'],
            'allowed_processors.*' => ['string', Rule::in(['square'])],
        ]);

        $client = BoardingClient::create([
            'agent_id'           => $this->creatingAgentId(),
            'name'               => $validated['client_name'],
            'contact_email'      => $validated['client_email'],
            'client_id'          => 'iso_' . Str::uuid()->toString(),
            'client_api_key'     => 'sbk_' . Str::random(48),
            'webhook_secret'     => Str::random(48),
            'status'             => 'active',
            'allowed_processors' => collect($validated['allowed_processors'])
                ->map(fn($p) => strtolower($p))
                ->unique()->values()->all(),
        ]);

        $this->invitationService->createInvitation([
            'owner' => $client,
            'email' => $validated['client_email'],
            'admin_id' => 0,
        ]);

        return redirect()->route('inbound.clients.created', [
            'client_id' => $client->client_id,
            'type'      => 'boarding',
        ]);
    }

    public function created(Request $request): View
    {
        if ($request->query('type') === 'boarding') {
            $client = BoardingClient::query()
                ->visibleTo(auth()->user())
                ->where('client_id', $request->query('client_id'))
                ->firstOrFail();

            return view('inbound::clients.created', [
                'client'   => $client,
                'shareUrl' => null,
                'provider' => 'boarding',
                'apiKey'   => $client->client_api_key,
            ]);
        }

        $client = Client::query()
            ->visibleTo(auth()->user())
            ->where('pms_client_id', $request->query('pms_client_id'))
            ->firstOrFail();

        $provider = (string) $request->query('provider', 'clio');

        $shareUrl = $client->setup_token
            ? route('inbound.setup.share', ['provider' => $provider, 'token' => $client->setup_token])
            : null;

        return view('inbound::clients.created', compact('client', 'shareUrl', 'provider'));
    }

    public function redirectAction(string $pmsClientId): RedirectResponse
    {
        $connection = PmsConnection::query()
            ->where('pms_client_id', $pmsClientId)
            ->orderByDesc('updated_at')
            ->first();

        $provider = $connection?->provider ?? 'clio';

        $routeName = match ($provider) {
            'quickbooks' => 'inbound.quickbooks.page',
            'zoho'       => 'inbound.zoho.page',
            'zohocrm'    => 'inbound.zohocrm.page',
            'lawcus'     => 'inbound.lawcus.page',
            'jobtread'   => 'inbound.jobtread.page',
            'wave'       => 'inbound.wave.page',
            'mindbody'   => 'inbound.mindbody.page',
            'advancedmd' => 'inbound.advancedmd.page',
            'custom'     => 'inbound.clients.api-docs',
            default      => 'inbound.clio.page',
        };

        return redirect()->route($routeName, ['pms_client_id' => $pmsClientId]);
    }

    public function updateWebhookUrl(Request $request, string $pmsClientId): RedirectResponse
    {
        $client = Client::query()->where('pms_client_id', $pmsClientId)->firstOrFail();

        $validated = $request->validate([
            'webhook_url' => ['nullable', 'url', 'max:500'],
        ]);

        $client->update(['webhook_url' => $validated['webhook_url'] ?? null]);

        return redirect()->route('inbound.clients.api-docs', [
            'pms_client_id' => $pmsClientId,
        ])->with('success', 'Webhook URL updated.');
    }

    /**
     * Blank fields mean "keep the saved key", so only non-empty values are checked.
     * Returns null when the keys look right.
     */
    private function invalidFluidpayKeyMessage(array $credentials): ?string
    {
        $apiKey    = trim((string) ($credentials['api_key'] ?? ''));
        $publicKey = trim((string) ($credentials['public_key'] ?? ''));

        if ($apiKey !== '' && ! str_starts_with($apiKey, 'api_')) {
            return 'The Private Key must be a FluidPay private key starting with "api_". The credentials were not saved — if your browser filled that field in automatically, clear it and paste the key from FluidPay.';
        }

        if ($publicKey !== '' && ! str_starts_with($publicKey, 'pub_')) {
            return 'The Public Key must be a FluidPay public key starting with "pub_". The credentials were not saved.';
        }

        return null;
    }

    /**
     * Issues (or rotates) a Zoho CRM client's subscription API key. The plain key is
     * flashed once and never stored, so it is kept out of the URL and logs.
     */
    public function generateSubscriptionApiKey(string $pmsClientId): RedirectResponse
    {
        $client = Client::query()->where('pms_client_id', $pmsClientId)->firstOrFail();

        abort_unless($client->client_pms === 'ZOHOCRM', 422, 'Subscription API keys are only available for Zoho CRM clients.');

        $rotated  = $client->subscription_api_key_hash !== null;
        $plainKey = $client->issueSubscriptionApiKey();

        AuditLogger::log('SUBSCRIPTION_API_KEY_ISSUED', 'client', (string) $client->id, [
            'pms_client_id' => $client->pms_client_id,
            'rotated'       => $rotated,
        ]);

        return redirect()->route('inbound.zohocrm.page', [
            'pms_client_id' => $pmsClientId,
            'tab'           => 'connection',
        ])
            ->with('success', $rotated ? 'New API key generated. The previous key no longer works.' : 'API key generated.')
            ->with('subscription_api_key', $plainKey);
    }

    public function updateSubscriptionBillingDay(Request $request, string $pmsClientId, SubscriptionService $subscriptions): RedirectResponse
    {
        $client = Client::query()->where('pms_client_id', $pmsClientId)->firstOrFail();

        abort_unless($client->client_pms === 'ZOHOCRM', 422, 'Billing day is only available for Zoho CRM clients.');

        $validated = $request->validate([
            'subscription_billing_day' => ['required', 'integer', 'between:1,31'],
        ]);

        $day   = (int) $validated['subscription_billing_day'];
        $moved = $subscriptions->changeBillingDay($client, $day);

        return redirect()->route('inbound.zohocrm.page', [
            'pms_client_id' => $pmsClientId,
            'tab'           => 'subscriptions',
        ])->with('subscription_settings_success', $moved > 0
            ? "Billing day saved. {$moved} existing subscription(s) moved to the new day."
            : 'Billing day saved.');
    }

    /**
     * FluidPay card auto-pay for this client's Zoho CRM subscriptions: on/off, and the
     * signing secret of the FluidPay webhook (blank keeps the saved one).
     * Turning it off affects new first payments only; running auto-pay keeps charging.
     */
    public function updateSubscriptionAutopay(Request $request, string $pmsClientId): RedirectResponse
    {
        $client = Client::query()->where('pms_client_id', $pmsClientId)->firstOrFail();

        abort_unless($client->client_pms === 'ZOHOCRM', 422, 'Card auto-pay is only available for Zoho CRM clients.');

        $validated = $request->validate([
            'subscription_autopay_enabled' => ['nullable', 'boolean'],
            'fluidpay_webhook_secret'      => ['nullable', 'string', 'max:500'],
            'clear_webhook_secret'         => ['nullable', 'boolean'],
        ]);

        $enabled = (bool) ($validated['subscription_autopay_enabled'] ?? false);
        $updates = ['subscription_autopay_enabled' => $enabled];

        if (! empty($validated['clear_webhook_secret'])) {
            $updates['fluidpay_webhook_secret'] = null;
        } elseif (trim((string) ($validated['fluidpay_webhook_secret'] ?? '')) !== '') {
            $updates['fluidpay_webhook_secret'] = trim((string) $validated['fluidpay_webhook_secret']);
        }

        $wasEnabled = (bool) $client->subscription_autopay_enabled;

        $client->forceFill($updates)->save();

        // Switched off: customers who had not set up their card yet go back to monthly payment links.
        $moved = ($wasEnabled && ! $enabled)
            ? app(SubscriptionService::class)->moveAwaitingSetupToPaymentLinks($client)
            : 0;

        AuditLogger::log('SUBSCRIPTION_AUTOPAY_SETTINGS_UPDATED', 'client', (string) $client->id, [
            'pms_client_id'         => $pmsClientId,
            'autopay_enabled'       => $enabled,
            'webhook_secret_set'    => (string) $client->fluidpay_webhook_secret !== '',
            'moved_to_payment_links' => $moved,
        ]);

        $message = $enabled
            ? 'Card auto-pay is on. New subscribers are emailed a card setup link ($1.00 check) and charged automatically each month. Existing subscribers keep getting monthly payment links unless you send them a card setup link.'
            : 'Card auto-pay is off. New subscribers get a payment link by email each month. Customers already on auto-pay keep being charged until they cancel.';

        if ($moved > 0) {
            $message .= ' '.$moved.' '.($moved === 1 ? 'customer who had' : 'customers who had').' not set up a card yet '.($moved === 1 ? 'was' : 'were').' emailed this month\'s payment link instead.';
        }

        return redirect()->route('inbound.zohocrm.page', [
            'pms_client_id' => $pmsClientId,
            'tab'           => 'subscriptions',
        ])->with('subscription_settings_success', $message);
    }

    /**
     * The client's Terms and Conditions document for the card setup page (PDF or Word,
     * up to 10 MB). Replaces the previous one; customers who already agreed keep the
     * name and SHA-256 of the version they saw on their subscription.
     */
    public function uploadSubscriptionTerms(Request $request, string $pmsClientId): RedirectResponse
    {
        $client = Client::query()->where('pms_client_id', $pmsClientId)->firstOrFail();

        abort_unless($client->client_pms === 'ZOHOCRM', 422, 'Terms and Conditions are only used by Zoho CRM subscriptions.');

        $request->validate([
            'subscription_terms' => ['required', 'file', 'mimes:pdf,doc,docx', 'max:10240'],
        ], [
            'subscription_terms.mimes' => 'Upload the Terms and Conditions as a PDF or Word document.',
            'subscription_terms.max'   => 'The Terms and Conditions document must be 10 MB or smaller.',
        ]);

        $file     = $request->file('subscription_terms');
        $name     = Str::limit(preg_replace('/[^\w.\- ()]+/u', '_', $file->getClientOriginalName()) ?: 'terms.pdf', 150, '');
        $path     = $file->storeAs('subscription-terms/'.$client->id, Str::uuid().'.'.strtolower($file->getClientOriginalExtension()), 'local');
        $previous = (string) $client->subscription_terms_path;

        $client->forceFill([
            'subscription_terms_path'        => $path,
            'subscription_terms_name'        => $name,
            'subscription_terms_uploaded_at' => now(),
        ])->save();

        if ($previous !== '' && $previous !== $path) {
            Storage::disk('local')->delete($previous);
        }

        AuditLogger::log('SUBSCRIPTION_TERMS_UPLOADED', 'client', (string) $client->id, [
            'pms_client_id' => $pmsClientId,
            'name'          => $name,
            'sha256'        => hash('sha256', (string) Storage::disk('local')->get($path)),
        ]);

        return redirect()->route('inbound.zohocrm.page', ['pms_client_id' => $pmsClientId, 'tab' => 'subscriptions'])
            ->with('subscription_settings_success', 'Terms and Conditions saved. New card setup pages show this document.');
    }

    public function viewSubscriptionTerms(string $pmsClientId): \Symfony\Component\HttpFoundation\Response
    {
        $client   = Client::query()->where('pms_client_id', $pmsClientId)->firstOrFail();
        $document = app(\Modules\Inbound\Services\SubscriptionAutopayService::class)->termsDocument($client);

        abort_unless($document, 404);

        return Storage::disk('local')->response($document['path'], $document['name']);
    }

    public function removeSubscriptionTerms(string $pmsClientId): RedirectResponse
    {
        $client = Client::query()->where('pms_client_id', $pmsClientId)->firstOrFail();

        if ($client->subscription_terms_path) {
            Storage::disk('local')->delete($client->subscription_terms_path);
        }

        $client->forceFill([
            'subscription_terms_path'        => null,
            'subscription_terms_name'        => null,
            'subscription_terms_uploaded_at' => null,
        ])->save();

        AuditLogger::log('SUBSCRIPTION_TERMS_REMOVED', 'client', (string) $client->id, ['pms_client_id' => $pmsClientId]);

        return redirect()->route('inbound.zohocrm.page', ['pms_client_id' => $pmsClientId, 'tab' => 'subscriptions'])
            ->with('subscription_settings_success', 'Terms and Conditions removed. Card setup pages show only the payment authorization.');
    }

    /** Emails (or re-emails) a customer their card setup link. */
    public function sendSubscriptionSetupLink(string $pmsClientId, int $subscription): RedirectResponse
    {
        $client = Client::query()->where('pms_client_id', $pmsClientId)->firstOrFail();
        $record = \Modules\Inbound\Models\Subscription::query()
            ->where('pms_client_id', $client->pms_client_id)
            ->findOrFail($subscription);

        $redirect = redirect()->route('inbound.zohocrm.page', ['pms_client_id' => $pmsClientId, 'tab' => 'subscriptions']);

        if (! $client->subscription_autopay_enabled) {
            return $redirect->withErrors(['subscription_setup' => 'Turn on card auto-pay before sending card setup links.']);
        }

        try {
            app(\Modules\Inbound\Services\SubscriptionAutopayService::class)->sendSetupLink($record);
        } catch (\Modules\Inbound\Exceptions\SubscriptionException $e) {
            return $redirect->withErrors(['subscription_setup' => $e->getMessage()]);
        }

        return $redirect->with('subscription_settings_success', "Card setup link sent to {$record->customer_email}.");
    }

    public function updateGatewayCredentials(Request $request, string $pmsClientId): RedirectResponse
    {
        $client = Client::query()->where('pms_client_id', $pmsClientId)->firstOrFail();

        $request->validate([
            'gateway_credentials'                      => ['nullable', 'array'],
            'gateway_credentials.environment'          => ['nullable', 'string', 'in:sandbox,production'],
            'gateway_credentials.fluidpay.api_key'    => ['nullable', 'string', 'max:500'],
            'gateway_credentials.fluidpay.public_key' => ['nullable', 'string', 'max:500'],
            'gateway_credentials.paya.username'       => ['nullable', 'string', 'max:255'],
            'gateway_credentials.paya.password'       => ['nullable', 'string', 'max:255'],
            'gateway_credentials.paya.terminal_id'    => ['nullable', 'string', 'max:50'],
            'gateway_credentials.nmi.security_key'    => ['nullable', 'string', 'max:500'],
            'gateway_credentials.nmi.public_key'      => ['nullable', 'string', 'max:500'],
            'gateway_credentials.*.mid_identifier'    => ['nullable', 'string', 'max:100'],
            'gateway_credentials.*.processor_id'      => ['nullable', 'string', 'max:100'],
            // IOLTA (trust) MID — same fields per gateway; the environment is shared.
            'trust_gateway_credentials'                    => ['nullable', 'array'],
            'trust_gateway_credentials.*'                  => ['nullable', 'array'],
            'trust_gateway_credentials.*.*'                => ['nullable', 'string', 'max:500'],
            'gateway_display_names'                   => ['nullable', 'array'],
            'gateway_display_names.*'                 => ['nullable', 'string', 'max:60'],
        ]);

        $incoming      = (array) ($request->input('gateway_credentials') ?? []);
        $incomingTrust = (array) ($request->input('trust_gateway_credentials') ?? []);

        if ($message = $this->invalidFluidpayKeyMessage((array) ($incoming['fluidpay'] ?? []))) {
            return redirect()->back()->withInput()->with('error', "FLUIDPAY: {$message}");
        }

        if ($message = $this->invalidFluidpayKeyMessage((array) ($incomingTrust['fluidpay'] ?? []))) {
            return redirect()->back()->withInput()->with('error', "FLUIDPAY (IOLTA): {$message}");
        }

        // Start from existing stored credentials so blank password fields (left intentionally
        // empty to keep the current value) do not overwrite saved private keys.
        try {
            $stored = (array) ($client->gateway_credentials ?? []);
        } catch (\Illuminate\Contracts\Encryption\DecryptException) {
            $stored = [];
        }

        // Update common environment at the top level
        $env = trim((string) ($incoming['environment'] ?? ''));
        if ($env !== '') {
            $stored['environment'] = $env;
        }

        // Merge per-gateway credentials — only overwrite fields that are non-empty in the request
        foreach ($incoming as $gateway => $fields) {
            if ($gateway === 'environment' || ! is_array($fields)) {
                continue;
            }
            foreach ($fields as $key => $value) {
                if ($value !== null && trim((string) $value) !== '') {
                    $stored[$gateway][$key] = trim((string) $value);
                }
                // Empty value = keep existing (do not overwrite)
            }
        }

        $displayNames = collect((array) ($request->input('gateway_display_names') ?? []))
            ->mapWithKeys(fn($name, $gateway) => [strtolower((string) $gateway) => trim((string) $name)])
            ->filter(fn($name) => $name !== '')
            ->all();

        try {
            $storedTrust = (array) ($client->trust_gateway_credentials ?? []);
        } catch (\Illuminate\Contracts\Encryption\DecryptException) {
            $storedTrust = [];
        }

        // Same rule for the IOLTA set: only non-empty fields overwrite.
        foreach ($incomingTrust as $gateway => $fields) {
            if (! in_array($gateway, ['fluidpay', 'paya', 'nmi'], true)) {
                continue;
            }
            foreach ((array) $fields as $key => $value) {
                if ($value !== null && trim((string) $value) !== '') {
                    $storedTrust[strtolower((string) $gateway)][$key] = trim((string) $value);
                }
            }
        }

        $client->update([
            'gateway_credentials'       => ! empty($stored) ? $stored : null,
            'trust_gateway_credentials' => ! empty($storedTrust) ? $storedTrust : null,
            'gateway_display_names'     => ! empty($displayNames) ? $displayNames : null,
        ]);

        return redirect()->back()->with('success', 'Gateway credentials saved.');
    }

    public function updateGateways(Request $request, string $pmsClientId): RedirectResponse
    {
        $client = Client::query()->where('pms_client_id', $pmsClientId)->firstOrFail();

        $availableGateways = RoutingRule::query()
            ->where('is_active', true)
            ->distinct()
            ->pluck('gateway')
            ->filter()
            ->map(fn($g) => strtoupper((string) $g))
            ->values()
            ->all();

        $validated = $request->validate([
            'allowed_payment_gateways'   => ['required', 'array', 'min:1'],
            'allowed_payment_gateways.*' => $availableGateways !== []
                ? ['string', Rule::in($availableGateways)]
                : ['string'],
        ]);

        $client->update([
            'allowed_payment_gateways' => collect($validated['allowed_payment_gateways'] ?? [])
                ->map(fn($g) => strtoupper((string) $g))
                ->unique()->values()->all(),
        ]);

        return redirect()->back()->with('success', 'Allowed gateways updated.');
    }

    public function toggleGatewayPause(Request $request, string $pmsClientId): RedirectResponse
    {
        $client = Client::query()->where('pms_client_id', $pmsClientId)->firstOrFail();

        $validated = $request->validate([
            'gateway' => ['required', 'string'],
            'paused'  => ['required', 'boolean'],
        ]);

        $gateway = strtoupper((string) $validated['gateway']);
        $paused  = collect($client->paused_payment_gateways ?? [])
            ->map(fn($g) => strtoupper((string) $g));

        if ($validated['paused']) {
            $paused = $paused->push($gateway)->unique()->values();
        } else {
            $paused = $paused->reject(fn($g) => $g === $gateway)->values();
        }

        $client->update(['paused_payment_gateways' => $paused->all()]);

        return redirect()->back()->with('success', $gateway . ' gateway ' . ($validated['paused'] ? 'paused' : 'resumed') . '.');
    }

    public function updateFees(Request $request, string $pmsClientId): RedirectResponse
    {
        $client       = Client::query()->where('pms_client_id', $pmsClientId)->firstOrFail();
        $allowedModes = PmsFeatures::for(strtolower((string) $client->client_pms))->feeModes();
        $isCd         = $request->input('fee_mode') === 'cash_discount';
        $feeOn        = (bool) $request->input('fee_surcharge_enabled');

        // Browsers submit textarea line breaks as \r\n but count them as one character for
        // maxlength; store \n so the limit means the same on both sides.
        foreach (['cd_instructions', 'cd_trust_instructions'] as $field) {
            if (is_string($request->input($field))) {
                $request->merge([$field => str_replace("\r\n", "\n", $request->input($field))]);
            }
        }

        $validated = $request->validate([
            'fee_surcharge_enabled'  => ['nullable', 'boolean'],
            'fee_mode'               => ['nullable', 'string', Rule::in($allowedModes)],
            'cc_fee_percent'         => ['nullable', 'numeric', 'min:0', 'max:999.99999', 'decimal:0,5'],
            'ach_fee_percent'        => ['nullable', 'numeric', 'min:0', 'max:999.99999', 'decimal:0,5'],
            'trust_cc_fee_percent'   => ['nullable', 'numeric', 'min:0', 'max:999.99999', 'decimal:0,5'],
            'trust_ach_fee_percent'  => ['nullable', 'numeric', 'min:0', 'max:999.99999', 'decimal:0,5'],
            'exact_cent_fee_rounding_enabled' => ['nullable', 'boolean'],
            'fee_disclosure'         => [$isCd ? 'required' : 'nullable', 'string', 'max:1000'],
            'cd_business_name'       => [$isCd ? 'required' : 'nullable', 'string', 'max:255'],
            'cd_address'             => [$isCd ? 'required' : 'nullable', 'string', 'max:255'],
            'cd_city'                => [$isCd ? 'required' : 'nullable', 'string', 'max:100'],
            'cd_state'               => [$isCd ? 'required' : 'nullable', 'string', 'max:2'],
            'cd_zip'                 => [$isCd ? 'required' : 'nullable', 'string', 'max:10'],
            'cd_phone'               => [$isCd ? 'required' : 'nullable', 'string', 'max:30'],
            'cd_email'               => [$isCd ? 'required' : 'nullable', 'email', 'max:255'],
            'cd_instructions'        => ['nullable', 'string', 'max:'.self::CASH_INSTRUCTIONS_MAX],
            'cd_trust_instructions'  => ['nullable', 'string', 'max:'.self::CASH_INSTRUCTIONS_MAX],
            'cd_zelle_id'            => ['nullable', 'string', 'max:255'],
            'cd_trust_zelle_id'      => ['nullable', 'string', 'max:255'],
            'cd_disclosure'          => ['nullable', 'string', 'max:500'],
        ]);

        // Lawcus/Clio set a separate fee for their IOLTA MID, on the fee form's IOLTA tab.
        $hasIoltaTab = $client->requiresIoltaMid();

        // If fee is enabled, at least one gateway fee must be > 0 (on either account tab)
        if ($feeOn) {
            $fees = [$validated['cc_fee_percent'] ?? 0, $validated['ach_fee_percent'] ?? 0];
            if ($hasIoltaTab) {
                array_push($fees, $validated['trust_cc_fee_percent'] ?? 0, $validated['trust_ach_fee_percent'] ?? 0);
            }
            if (collect($fees)->every(fn ($fee) => (float) $fee <= 0)) {
                return redirect()->back()
                    ->withErrors(['cc_fee_percent' => 'When processing fee is enabled, at least one gateway fee must be greater than 0.'])
                    ->withInput();
            }
        }

        $cashDetails = null;
        if (($validated['fee_mode'] ?? 'surcharge') === 'cash_discount') {
            $cashDetails = array_filter([
                'business_name' => $validated['cd_business_name'] ?? null,
                'address'       => $validated['cd_address'] ?? null,
                'city'          => $validated['cd_city'] ?? null,
                'state'         => $validated['cd_state'] ?? null,
                'zip'           => $validated['cd_zip'] ?? null,
                'phone'         => $validated['cd_phone'] ?? null,
                'email'         => $validated['cd_email'] ?? null,
                'instructions'  => $validated['cd_instructions'] ?? null,
                // Lawcus/Clio: the IOLTA account's own instructions (e.g. its own Zelle).
                'trust_instructions' => $hasIoltaTab ? ($validated['cd_trust_instructions'] ?? null) : null,
                // Zelle routes to a specific bank account, so Operating and IOLTA each have their own.
                'zelle_id'       => trim((string) ($validated['cd_zelle_id'] ?? '')) ?: null,
                'trust_zelle_id' => $hasIoltaTab ? (trim((string) ($validated['cd_trust_zelle_id'] ?? '')) ?: null) : null,
                'disclosure'    => $validated['cd_disclosure'] ?? null,
            ], fn($v) => $v !== null && $v !== '');
        }

        $client->update(array_merge([
            'fee_surcharge_enabled'  => (bool) ($validated['fee_surcharge_enabled'] ?? false),
            'fee_mode'               => $validated['fee_mode'] ?? 'surcharge',
            'cc_fee_percent'         => $validated['cc_fee_percent'] ?? null,
            'ach_fee_percent'        => $validated['ach_fee_percent'] ?? null,
            'exact_cent_fee_rounding_enabled' => (bool) ($validated['exact_cent_fee_rounding_enabled'] ?? false),
            'fee_disclosure'         => $validated['fee_disclosure'] ?? null,
            'cash_discount_details'  => !empty($cashDetails) ? $cashDetails : null,
        ], $hasIoltaTab ? [
            'trust_cc_fee_percent'   => $validated['trust_cc_fee_percent'] ?? null,
            'trust_ach_fee_percent'  => $validated['trust_ach_fee_percent'] ?? null,
        ] : []));

        return redirect()->back()->with('success', 'Processing fee configuration saved.');
    }

    public function updateQbSettings(Request $request, string $pmsClientId): RedirectResponse
    {
        $client = Client::query()->where('pms_client_id', $pmsClientId)->firstOrFail();

        $validated = $request->validate([
            'qb_fee_override_enabled' => ['nullable', 'boolean'],
            'qb_fee_override_field'   => ['nullable', 'string', 'max:100'],
            'qb_fee_override_blank_default' => ['nullable', Rule::in([QbFeeOverride::BLANK_ABSORB, QbFeeOverride::BLANK_PASS])],
            'qb_multi_mid_enabled'    => ['nullable', 'boolean'],
            'ready_to_send_mode'      => ['nullable', Rule::in(QbReadyToSend::MODES)],
            'ready_to_send_field'     => ['nullable', 'string', 'max:100'],
            'ready_to_send_use_override_field' => ['nullable', 'boolean'],
        ]);

        // Trigger-Send may read the Per-Invoice Override field; never leave it pointing at
        // an override that's off, or its invoices would silently stop sending.
        $rtsPosted       = isset($validated['ready_to_send_mode']);
        $overrideEnabled = (bool) ($validated['qb_fee_override_enabled'] ?? false);
        $usesOverride    = $rtsPosted
            ? $validated['ready_to_send_mode'] === QbReadyToSend::TRIGGER && (bool) ($validated['ready_to_send_use_override_field'] ?? false)
            : QbReadyToSend::dependsOnOverrideField($client);

        if ($usesOverride && ! $overrideEnabled) {
            return redirect()->back()->withInput()->with('error', $rtsPosted
                ? 'Turn on Per-Invoice Fee Override before Trigger-Send can use its field.'
                : 'Per-Invoice Fee Override can\'t be turned off while Trigger-Send uses its field. Switch Trigger-Send to its own field name or another mode first.');
        }

        $client->update([
            'qb_fee_override_enabled' => (bool) ($validated['qb_fee_override_enabled'] ?? false),
            'qb_fee_override_field'   => $validated['qb_fee_override_field'] ?? 'Cash Discount',
            'qb_multi_mid_enabled'    => (bool) ($validated['qb_multi_mid_enabled'] ?? false),
            // Only the override form sends this; other forms posting here leave it as it is.
            ...(isset($validated['qb_fee_override_blank_default'])
                ? ['qb_fee_override_blank_default' => $validated['qb_fee_override_blank_default']]
                : []),
            // Likewise only the Ready to Send form.
            ...($rtsPosted
                ? [
                    'ready_to_send_mode'  => $validated['ready_to_send_mode'],
                    'ready_to_send_use_override_field' => (bool) ($validated['ready_to_send_use_override_field'] ?? false),
                    // While shared, the box shows the override's name; keep the merchant's own.
                    ...(! empty($validated['ready_to_send_use_override_field'])
                        ? []
                        : ['ready_to_send_field' => trim((string) ($validated['ready_to_send_field'] ?? '')) ?: QbReadyToSend::DEFAULT_FIELD]),
                ]
                : []),
        ]);

        if ($client->wasChanged('qb_fee_override_blank_default')) {
            AuditLogger::log('QB_FEE_OVERRIDE_BLANK_DEFAULT_CHANGED', 'client', (string) $client->id, [
                'pms_client_id' => $client->pms_client_id,
                'blank_default' => $client->qb_fee_override_blank_default,
            ]);
        }

        return redirect()->back()->with('success', 'Fee override settings saved.');
    }

    public function updateReminderSettings(Request $request, string $pmsClientId): RedirectResponse
    {
        $client = Client::query()->where('pms_client_id', $pmsClientId)->firstOrFail();

        $validated = $request->validate([
            'reminders_enabled'         => ['required', 'boolean'],
            'reminder_schedule_days'    => ['nullable', 'array', 'min:1', 'max:10'],
            'reminder_schedule_days.*'  => ['integer', 'min:1', 'max:365'],
            'reminder_subject_template' => ['required', 'string', 'max:500'],
        ]);

        $days = $validated['reminder_schedule_days'] ?? null;

        if ($days !== null) {
            $sorted = $days;
            sort($sorted);

            if ($days !== $sorted || count($days) !== count(array_unique($days))) {
                return redirect()->back()
                    ->withErrors(['reminder_schedule_days' => 'Cadence days must be unique and ascending.'])
                    ->withInput();
            }
        }

        $client->update([
            'reminders_enabled'         => (bool) $validated['reminders_enabled'],
            'reminder_schedule_days'    => $days,
            'reminder_subject_template' => $validated['reminder_subject_template'],
        ]);

        return redirect()->back()->with('success', 'Payment reminder settings saved.');
    }

    /**
     * List the FluidPay MIDs a key can act for, so MID Identifier can be picked instead of
     * typed — for a Multi-MID row (route_type) or Gateway Credentials (fund_type). Read-only.
     */
    public function fluidpayMerchants(Request $request, string $pmsClientId): JsonResponse
    {
        $request->validate($this->fluidpayLookupRules());

        $client = Client::query()->where('pms_client_id', $pmsClientId)->firstOrFail();

        $result = app(FluidPayAdapter::class)->listMerchants($this->fluidpayLookupCredentials($request, $client));

        return response()->json([
            'success'   => $result['error'] === null,
            'merchants' => $result['merchants'],
            'message'   => $result['error'],
        ]);
    }

    /**
     * List the processors for a FluidPay MID, so the Multi-MID Routing UI and Gateway
     * Credentials can offer processor_id as a picker. "MID" is short for Merchant ID —
     * FluidPay's processors endpoint is keyed on merchant_id, so the selected MID Identifier
     * is passed straight through as $merchantId, using the same key the MID list came from.
     */
    public function fluidpayProcessors(Request $request, string $pmsClientId): JsonResponse
    {
        $request->validate($this->fluidpayLookupRules() + [
            'merchant_id' => ['required', 'string', 'max:100'],
        ]);
        $merchantId = trim((string) $request->input('merchant_id'));

        $client = Client::query()->where('pms_client_id', $pmsClientId)->firstOrFail();

        $result = app(FluidPayAdapter::class)->listProcessors($this->fluidpayLookupCredentials($request, $client), $merchantId);

        return response()->json([
            'success'    => $result['error'] === null,
            'processors' => $result['processors'],
            'message'    => $result['error'],
        ]);
    }

    /** A MID / processor lookup comes from a Multi-MID row (route_type) or Gateway Credentials (fund_type). */
    private function fluidpayLookupRules(): array
    {
        return [
            'route_type'  => ['required_without:fund_type', 'nullable', 'string', Rule::in(['fees_on', 'fees_off'])],
            'fund_type'   => ['required_without:route_type', 'nullable', 'string', Rule::in(['OPERATING', 'TRUST'])],
            'environment' => ['nullable', 'string', Rule::in(['sandbox', 'production'])],
            'api_key'     => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * Gateway Credentials lookups use the key typed in the form, else the saved one for that
     * fund type — the same key the charge will use, so an IOLTA lookup never borrows the
     * operating key. The Environment dropdown may have been changed but not saved yet, so
     * it's sent too.
     */
    private function fluidpayLookupCredentials(Request $request, Client $client): array
    {
        if ($request->filled('route_type')) {
            return $this->midRowFluidpayCredentials($request, $client);
        }

        $saved = $client->gatewayCredentialsFor('fluidpay', $request->input('fund_type'));

        return array_filter([
            'environment' => $request->input('environment') ?: ($saved['environment'] ?? 'sandbox'),
            'api_key'     => trim((string) $request->input('api_key')) ?: trim((string) ($saved['api_key'] ?? '')),
        ], fn ($v) => $v !== '');
    }

    /**
     * FluidPay credentials for one Multi-MID row: the key typed in the row (not saved yet),
     * else the row's saved key, else the client-level key from Gateway Credentials (rows
     * often share it). Environment always comes from Gateway Credentials, as the Multi-MID
     * form saves it onto the route.
     */
    private function midRowFluidpayCredentials(Request $request, Client $client): array
    {
        $clientGw = (array) ($client->gateway_credentials ?? []);
        $fundType = $this->midRouteFundType($client, $request->all());

        $saved = (array) (ClientMidRoute::query()
            ->where('client_id', $client->id)
            ->where('fund_type', $fundType)
            ->where('route_type', $request->input('route_type'))
            ->where('gateway', 'fluidpay')
            ->first()?->credentials ?? []);

        // A trust row falls back to the IOLTA key, never the operating one.
        $apiKey = trim((string) $request->input('api_key'))
            ?: trim((string) ($saved['api_key'] ?? ''))
            ?: trim((string) ($client->gatewayCredentialsFor('fluidpay', $fundType)['api_key'] ?? ''));

        return array_filter([
            'environment' => $clientGw['environment'] ?? 'sandbox',
            'api_key'     => $apiKey,
        ], fn ($v) => $v !== '');
    }

    /**
     * "Test credentials" for FluidPay keys. With a route_type it tests a Multi-MID row;
     * without one it tests the client-level keys in Gateway Credentials. Tests what is typed,
     * falling back to the saved keys for any field left blank ("Configured — leave blank to
     * keep"). Read-only: nothing is saved and no transaction is created.
     */
    public function testFluidpayCredentials(Request $request, string $pmsClientId): JsonResponse
    {
        $request->validate([
            'route_type'     => ['nullable', 'string', Rule::in(['fees_on', 'fees_off'])],
            'fund_type'      => ['nullable', 'string', Rule::in(['OPERATING', 'TRUST'])],
            'mid_identifier' => ['nullable', 'string', 'max:100'],
            'environment'    => ['nullable', 'string', Rule::in(['sandbox', 'production'])],
            'api_key'        => ['nullable', 'string', 'max:1000'],
            'public_key'     => ['nullable', 'string', 'max:1000'],
        ]);

        $client     = Client::query()->where('pms_client_id', $pmsClientId)->firstOrFail();
        $clientGw   = (array) ($client->gateway_credentials ?? []);
        $isMidRoute = $request->filled('route_type');

        if ($isMidRoute) {
            $saved = (array) (ClientMidRoute::query()
                ->where('client_id', $client->id)
                ->where('fund_type', $this->midRouteFundType($client, $request->all()))
                ->where('route_type', $request->input('route_type'))
                ->where('gateway', 'fluidpay')
                ->first()?->credentials ?? []);

            // Same environment the Multi-MID form saves onto the route (from Gateway Credentials).
            $environment = $clientGw['environment'] ?? 'sandbox';
            $merchantId  = trim((string) $request->input('mid_identifier'));
        } else {
            // fund_type TRUST tests the IOLTA set, whose blank keys fall back to the operating ones.
            $saved = $client->gatewayCredentialsFor('fluidpay', $request->input('fund_type'));

            // The Environment dropdown may have been changed but not saved yet — test against it.
            $environment = $request->input('environment') ?: ($clientGw['environment'] ?? 'sandbox');
            $merchantId  = trim((string) $request->input('mid_identifier')) ?: null;
        }

        $credentials = [
            'environment' => $environment,
            'api_key'     => trim((string) $request->input('api_key')) ?: (string) ($saved['api_key'] ?? ''),
            'public_key'  => trim((string) $request->input('public_key')) ?: (string) ($saved['public_key'] ?? ''),
        ];

        return response()->json(
            app(FluidPayAdapter::class)->testCredentials($credentials, $merchantId)
        );
    }

    /**
     * "Test credentials" for Paya (ACH). fund_type TRUST tests the IOLTA set. Tests what is
     * typed, falling back to the saved value for any field left blank. Read-only: asks Paya for
     * the terminal's settings; nothing is saved and no check is processed.
     */
    public function testPayaCredentials(Request $request, string $pmsClientId): JsonResponse
    {
        $request->validate([
            'fund_type'   => ['nullable', 'string', Rule::in(['OPERATING', 'TRUST'])],
            'environment' => ['nullable', 'string', Rule::in(['sandbox', 'production'])],
            'username'    => ['nullable', 'string', 'max:255'],
            'password'    => ['nullable', 'string', 'max:255'],
            'terminal_id' => ['nullable', 'string', 'max:100'],
        ]);

        $client = Client::query()->where('pms_client_id', $pmsClientId)->firstOrFail();
        $saved  = $client->gatewayCredentialsFor('paya', $request->input('fund_type'));

        $credentials = [
            // The Environment dropdown may have been changed but not saved yet: test against it.
            'environment' => $request->input('environment') ?: (((array) $client->gateway_credentials)['environment'] ?? 'sandbox'),
        ];

        foreach (['username', 'password', 'terminal_id'] as $key) {
            $credentials[$key] = trim((string) $request->input($key)) ?: (string) ($saved[$key] ?? '');
        }

        if (! empty($saved['namespace'])) {
            $credentials['namespace'] = $saved['namespace'];
        }

        $checks = app(\Modules\Outbound\Services\PayaSandboxChargeService::class)->testCredentials($credentials);

        \Log::info('Paya credential test', [
            'pms_client_id' => $pmsClientId,
            'fund_type'     => $request->input('fund_type') ?: 'OPERATING',
            'environment'   => $credentials['environment'],
            'username'      => $credentials['username'],
            'result'        => array_column($checks, 'status'),
        ]);

        return response()->json(['checks' => $checks]);
    }

    public function saveMidRoutes(Request $request, string $pmsClientId): RedirectResponse
    {
        $client = Client::query()->where('pms_client_id', $pmsClientId)->firstOrFail();

        // Save the toggle flag immediately — independent of route validation
        $client->update([
            'qb_multi_mid_enabled' => (bool) $request->boolean('qb_multi_mid_enabled'),
        ]);

        $request->validate([
            'routes'                        => ['nullable', 'array'],
            'routes.*.route_type'           => ['nullable', 'string', Rule::in(['fees_on', 'fees_off'])],
            'routes.*.fund_type'            => ['nullable', 'string', Rule::in(['OPERATING', 'TRUST'])],
            'routes.*.gateway'              => ['nullable', 'string', 'max:50'],
            'routes.*.mid_identifier'       => ['nullable', 'string', 'max:100'],
            'routes.*.mid_label'            => ['nullable', 'string', 'max:255'],
            'routes.*.processor_id'         => ['nullable', 'string', 'max:100'],
            'routes.*.rate_percent'         => ['nullable', 'numeric', 'min:0', 'max:99.99999', 'decimal:0,5'],
            'routes.*.environment'          => ['nullable', 'string', Rule::in(['sandbox', 'production'])],
            'routes.*.credentials'          => ['nullable', 'array'],
            'routes.*.credentials.*'        => ['nullable', 'string', 'max:1000'],
            'routes.*.remove'               => ['nullable', 'boolean'],
        ]);

        // Use $request->input() for routes to ensure nested credential keys are not stripped
        $routes = $request->input('routes', []);

        // Browsers autofill a saved login password into the Private Key field; never store
        // anything that isn't shaped like the FluidPay key it claims to be. Checked before
        // any row is removed or saved, so a rejected submit changes no routes.
        foreach ($routes as $route) {
            if (! empty($route['remove']) || strtolower((string) ($route['gateway'] ?? '')) !== 'fluidpay') {
                continue;
            }
            if ($message = $this->invalidFluidpayKeyMessage((array) ($route['credentials'] ?? []))) {
                $routeTypeLabel = $this->midRouteLabel($route);

                return redirect()->back()
                    ->withInput()
                    ->with('error', "FLUIDPAY ({$routeTypeLabel}): {$message}");
            }
        }

        // Rows checked "Remove this configuration" are deleted outright and excluded from
        // the save/validation below — the client is explicitly clearing them, so whatever
        // else is (or isn't) filled in for that row no longer matters.
        foreach ($routes as $route) {
            if (empty($route['remove'])) {
                continue;
            }

            ClientMidRoute::query()
                ->where('client_id',  $client->id)
                ->where('fund_type',  $this->midRouteFundType($client, $route))
                ->where('route_type', $route['route_type'] ?? null)
                ->where('gateway',    strtolower((string) ($route['gateway'] ?? '')))
                ->delete();
        }

        $routes = array_filter($routes, fn($route) => empty($route['remove']));

        // A row with no MID Identifier is silently skipped below (it's an unused gateway/route
        // slot). But if the client filled in other fields for that row and just missed the MID
        // Identifier, skipping it silently produces a false "saved successfully" message while
        // nothing persists — surface it instead so they know exactly what's missing.
        $incomplete = [];

        foreach ($routes as $route) {
            if (! empty($route['mid_identifier'])) {
                continue;
            }

            $hasOtherData = ! empty($route['mid_label'])
                || (($route['rate_percent'] ?? '') !== '')
                || collect($route['credentials'] ?? [])->filter(fn($v) => trim((string) $v) !== '')->isNotEmpty();

            if ($hasOtherData) {
                $gatewayLabel   = strtoupper((string) ($route['gateway'] ?? ''));
                $routeTypeLabel = $this->midRouteLabel($route);
                $incomplete[]   = "{$gatewayLabel} ({$routeTypeLabel})";
            }
        }

        if (! empty($incomplete)) {
            return redirect()->back()
                ->withInput()
                ->with('error', 'MID Identifier is required to save: ' . implode(', ', $incomplete) . '. Enter a MID Identifier for that row, or clear its other fields.');
        }

        // FluidPay resolves the processor from a processor_id on the transaction, not from the
        // API key (keys are account-scoped, not MID-scoped). When a client has more than one
        // FluidPay MID configured, an omitted processor_id makes FluidPay silently fall back to
        // the account's default processor — so require it on each FluidPay MID once there's more
        // than one to disambiguate between.
        $fluidpayMidCount = 0;
        foreach ($routes as $route) {
            if (strtolower((string) ($route['gateway'] ?? '')) === 'fluidpay' && ! empty($route['mid_identifier'])) {
                $fluidpayMidCount++;
            }
        }

        // Missing processor_id is surfaced as a warning, not a save-blocker — a client shouldn't
        // lose their MID/label/credentials edits just because FluidPay's processor lookup is
        // temporarily unavailable or hasn't been filled in yet. The charge-time behavior (silent
        // fallback to the default processor when omitted) is the real safety net either way.
        $missingProcessorIdWarning = null;
        if ($fluidpayMidCount > 1) {
            $missingProcessorId = [];
            foreach ($routes as $route) {
                if (strtolower((string) ($route['gateway'] ?? '')) !== 'fluidpay' || empty($route['mid_identifier'])) {
                    continue;
                }
                if (empty($route['processor_id'])) {
                    $missingProcessorId[] = $this->midRouteLabel($route);
                }
            }

            if (! empty($missingProcessorId)) {
                $missingProcessorIdWarning = 'Warning: Processor ID is not set for ' . implode(', ', $missingProcessorId) . '. FluidPay will silently fall back to the default processor for these MIDs until it is set.';
            }
        }

        foreach ($routes as $route) {
            // Skip routes with no MID identifier filled in yet
            if (empty($route['mid_identifier'])) continue;

            $gateway   = strtolower($route['gateway']);
            $routeType = $route['route_type'];
            $fundType  = $this->midRouteFundType($client, $route);

            // Load existing route to merge credentials (preserve fields not re-entered)
            $existingRoute = ClientMidRoute::query()
                ->where('client_id',  $client->id)
                ->where('fund_type',  $fundType)
                ->where('route_type', $routeType)
                ->where('gateway',    $gateway)
                ->first();

            try {
                $mergedCredentials = (array) ($existingRoute?->credentials ?? []);
            } catch (\Illuminate\Contracts\Encryption\DecryptException) {
                $mergedCredentials = [];
            }

            // Merge: only non-empty submitted values override existing
            foreach ((array) ($route['credentials'] ?? []) as $k => $v) {
                if ($v !== null && trim((string) $v) !== '') {
                    $mergedCredentials[$k] = trim((string) $v);
                }
            }

            ClientMidRoute::updateOrCreate(
                [
                    'client_id'  => $client->id,
                    'fund_type'  => $fundType,
                    'route_type' => $routeType,
                    'gateway'    => $gateway,
                ],
                [
                    'mid_identifier' => $route['mid_identifier'],
                    'mid_label'      => $route['mid_label'] ?? null,
                    'processor_id'   => $route['processor_id'] ?? null,
                    'rate_percent'   => $route['rate_percent'] ?? null,
                    'environment'    => $route['environment'] ?? 'sandbox',
                    'credentials'    => !empty($mergedCredentials) ? $mergedCredentials : null,
                    'is_active'      => true,
                ]
            );
        }

        $successMessage = 'MID routes saved successfully.';
        if ($missingProcessorIdWarning) {
            $successMessage .= ' ' . $missingProcessorIdWarning;
        }

        return redirect()->back()->with('success', $successMessage);
    }

    /**
     * Only Clio has Trust Requests on Multi-MID, so only a Clio client can have TRUST
     * (IOLTA) routes; every other client's routes are OPERATING whatever the form posts.
     */
    private function midRouteFundType(Client $client, array $route): string
    {
        return strtoupper((string) $client->client_pms) === 'CLIO' && ($route['fund_type'] ?? null) === 'TRUST'
            ? 'TRUST'
            : 'OPERATING';
    }

    private function midRouteLabel(array $route): string
    {
        $label = ($route['route_type'] ?? '') === 'fees_on' ? 'Fees On' : 'Fees Off';

        return ($route['fund_type'] ?? null) === 'TRUST' ? "IOLTA {$label}" : $label;
    }

    public function uploadLogo(Request $request, string $pmsClientId): RedirectResponse
    {
        $client = Client::query()->where('pms_client_id', $pmsClientId)->firstOrFail();

        $request->validate([
            'logo' => ['required', 'file', 'mimes:jpg,jpeg,png', 'max:2048'],
        ]);

        if ($client->logo_path) {
            Storage::disk('public')->delete($client->logo_path);
        }

        $path = $request->file('logo')->store("client-logos/{$pmsClientId}", 'public');

        $client->update(['logo_path' => $path]);

        return redirect()->back()->with('success', 'Logo uploaded successfully.');
    }

    public function removeLogo(Request $request, string $pmsClientId): RedirectResponse
    {
        $client = Client::query()->where('pms_client_id', $pmsClientId)->firstOrFail();

        if ($client->logo_path) {
            Storage::disk('public')->delete($client->logo_path);
            $client->update(['logo_path' => null]);
        }

        return redirect()->back()->with('success', 'Logo removed.');
    }

    public function updateNotificationSettings(Request $request, string $pmsClientId): RedirectResponse
    {
        $client  = Client::query()->where('pms_client_id', $pmsClientId)->firstOrFail();
        $enabled = (bool) $request->input('payment_link_override_enabled');

        $validated = $request->validate([
            'payment_link_override_enabled' => ['nullable', 'boolean'],
            'payment_link_recipient'        => ['nullable', 'string', Rule::in(['admin', 'both'])],
            'payment_link_admin_email'      => [
                $enabled && in_array($request->input('payment_link_recipient'), ['admin', 'both'], true)
                    ? 'required' : 'nullable',
                'email',
                'max:255',
            ],
        ]);

        $recipient = $validated['payment_link_recipient'] ?? 'admin';

        $client->update([
            'payment_link_override_enabled' => $enabled,
            'payment_link_recipient'        => $recipient,
            'payment_link_admin_email'      => $enabled && in_array($recipient, ['admin', 'both'], true)
                ? $validated['payment_link_admin_email']
                : null,
        ]);

        return redirect()->back()->with('success', 'Payment link settings saved.');
    }

    public function updateEmailConfig(Request $request, string $pmsClientId): RedirectResponse
    {
        $client = Client::query()->where('pms_client_id', $pmsClientId)->firstOrFail();

        $validated = $request->validate([
            'subject_template'         => ['nullable', 'string', 'max:500'],
            'subject_template_updated' => ['nullable', 'string', 'max:500'],
            'body_header'              => ['nullable', 'string', 'max:5000'],
            'body_footer'              => ['nullable', 'string', 'max:5000'],
            'primary_color'            => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'reply_to_email'           => ['nullable', 'email', 'max:255'],
            'reply_to_name'            => ['nullable', 'string', 'max:255'],
            'from_name'                => ['nullable', 'string', 'max:255'],
            'attach_pdf'               => ['nullable', 'in:0,1'],
            'templates'                => ['nullable', 'array:'.implode(',', PaymentEmailTemplate::EXTRA_KINDS)],
            'templates.*.subject'         => ['nullable', 'string', 'max:500'],
            'templates.*.subject_updated' => ['nullable', 'string', 'max:500'],
            'templates.*.reminder_subject' => ['nullable', 'string', 'max:500'],
            'templates.*.body_header'     => ['nullable', 'string', 'max:5000'],
            'templates.*.body_footer'     => ['nullable', 'string', 'max:5000'],
            'templates.*.attach_pdf'      => ['nullable', 'in:0,1'],
        ]);

        // Law firms pick a template per trigger (billable hours, flat fee, retainer request); blank
        // fields fall back as described in PaymentEmailTemplate.
        $templates = null;
        if ($client->requiresIoltaMid()) {
            $templates = [];
            foreach (PaymentEmailTemplate::EXTRA_KINDS as $kind) {
                $posted = (array) ($validated['templates'][$kind] ?? []);
                $templates[$kind] = [
                    'subject'         => ($posted['subject'] ?? null) ?: null,
                    'subject_updated' => ($posted['subject_updated'] ?? null) ?: null,
                    'reminder_subject' => ($posted['reminder_subject'] ?? null) ?: null,
                    'body_header'     => ($posted['body_header'] ?? null) ?: null,
                    'body_footer'     => ($posted['body_footer'] ?? null) ?: null,
                    'attach_pdf'      => ($posted['attach_pdf'] ?? '0') === '1',
                ];
            }
        }

        EmailConfiguration::updateOrCreate(
            ['client_id' => $client->id],
            [
                'subject_template'         => ($validated['subject_template'] ?? null) ?: 'Invoice #{invoice_number} – Payment Required',
                'subject_template_updated' => ($validated['subject_template_updated'] ?? null) ?: 'Updated: Invoice #{invoice_number} – Payment Required',
                'body_header'              => ($validated['body_header'] ?? null) ?: null,
                'body_footer'              => ($validated['body_footer'] ?? null) ?: null,
                'primary_color'            => $validated['primary_color'] ?? '#2196F3',
                'reply_to_email'           => ($validated['reply_to_email'] ?? null) ?: null,
                'reply_to_name'            => ($validated['reply_to_name'] ?? null) ?: null,
                'from_name'                => ($validated['from_name'] ?? null) ?: null,
                'attach_pdf'               => ($validated['attach_pdf'] ?? '1') === '1',
            ] + ($templates !== null ? ['templates' => $templates] : [])
        );

        return redirect()->back()->with('success', 'Email settings saved.');
    }

    public function updateStatus($clientId): RedirectResponse
    {
        // Resolve through the visibility scope so an agent gets a 404 for a
        // client that isn't theirs instead of toggling it.
        $user      = auth()->user();
        $ownerType = match (true) {
            Client::visibleTo($user)->where('id', $clientId)->exists()         => Client::class,
            BoardingClient::visibleTo($user)->where('id', $clientId)->exists() => BoardingClient::class,
            default                                                             => abort(404),
        };

        $clientAccount = ClientAccount::where('owner_type', $ownerType)
            ->where('owner_id', $clientId)
            ->firstOrFail();

        $clientAccount->is_active = !$clientAccount->is_active;

        $clientAccount->save();

        return redirect()
            ->route('inbound.clients.index')
            ->with(
                'success',
                $clientAccount->is_active
                    ? 'Client activated successfully.'
                    : 'Client inactivated successfully.'
            );
    }

    public function destroy($clientId)
    {
        $client = Client::visibleTo(auth()->user())->where('id', $clientId)->first();

        if ($client) {
            $client->delete();
        } else {
            // BoardingClient has no soft-delete/restore concept, so unlike Inbound's
            // Client (soft-deleted, account left intact for a possible restore), we
            // must also remove its ClientAccount here or the row is orphaned and its
            // email is permanently blocked from reuse.
            $client = BoardingClient::visibleTo(auth()->user())->where('id', $clientId)->firstOrFail();
            $client->account?->delete();
            $client->delete();
        }

        return redirect()
            ->route('inbound.clients.index')
            ->with('success', 'Client deleted successfully.');
    }

    public function resendInvoice(
        string $pms_client_id,
        Invoice $invoice,
        PmsConnectorRegistry $registry
    ) {
        // The invoice must belong to the client in the URL — merchant auth only covers the client.
        abort_unless((string) $invoice->pms_client_id === $pms_client_id, 404);

        try {
            $provider = request('provider');

            $connector = $registry->for($provider);
            $connection = $connector->connection($pms_client_id);

            $paymentSession = PaymentSession::query()
                ->where('invoice_id', $invoice->id)
                ->latest('created_at')
                ->firstOrFail();

            // Never email a link that would only say "already paid" or "no longer
            // available". For QuickBooks this also reopens a link closed by a payment
            // recorded there when a balance is due again, at the current balance.
            $blocked = app(\Modules\Inbound\Services\ResendLinkCheck::class)
                ->blockReason($invoice, $paymentSession, $connection);

            if ($blocked !== null) {
                return back()->with('error', $blocked);
            }

            $invoice->refresh();
            $paymentSession->refresh();

            $pdf = null;
            $useNativePdf = Client::query()->where('pms_client_id', $pms_client_id)->value('qb_use_native_pdf') ?? true;

            if ($useNativePdf && method_exists($connector, 'fetchInvoicePdf')) {
                $pdf = $connector->fetchInvoicePdf(
                    $connection,
                    $invoice->external_invoice_id
                );
            }

            // Clio: use the client's current primary email, e.g. one just added after a
            // "no client email" alert.
            $invoice = app(\Modules\Inbound\Services\ClioRecipientRefreshService::class)->refresh($invoice);

            // This session may have never actually sent yet — e.g. a "Ready to Send?"
            // client whose initial auto-send was suppressed. Route through
            // sendInvoiceLinkOnce() for a genuine first send so first_email_sent_at /
            // the reminder cadence seed correctly; resendPaymentLink() doesn't touch
            // either. For every other case this is an ordinary resend, unchanged.
            $isFirstSend = $paymentSession->payment_link_sent_at === null;

            $emailsSent = $isFirstSend
                ? $this->paymentLinks->sendInvoiceLinkOnce(
                    $invoice,
                    $paymentSession,
                    $invoice->recipient_emails ?? [],
                    $pdf
                )
                : $this->paymentLinks->resendPaymentLink(
                    $invoice,
                    $paymentSession,
                    $invoice->recipient_emails ?? [],
                    $pdf
                );

            if ($emailsSent > 0) {
                // Sent by someone pressing Send/Resend on the invoice list, so the
                // invoice history can say who did it.
                AuditLogger::log($isFirstSend ? 'PAYMENT_LINK_SENT' : 'PAYMENT_LINK_RESENT', 'payment_session', $paymentSession->id, [
                    'invoice_id'       => $invoice->id,
                    'pms_client_id'    => $pms_client_id,
                    'emails_sent'      => $emailsSent,
                    'recipient_emails' => $invoice->recipient_emails,
                ], request()->attributes->get('is_impersonating') ? 'admin' : 'merchant');

                // A held Clio Trust Request (or "Ready to Send?" bill) is first sent from here.
                if ($isFirstSend) {
                    MarkClioBillSentJob::dispatchFor($invoice);
                }

                return back()->with('success', $isFirstSend
                    ? 'Invoice email sent successfully.'
                    : 'Invoice email resent successfully.');
            }

            // sendInvoiceLinkOnce()/resendPaymentLink() themselves log a
            // payment_link.initial_send_failed / payment_link.resend_failed audit entry
            // with the specific per-recipient reason when a send fails.
            return back()->with('error', 'Failed to send invoice email. Check the audit log for details.');
        } catch (Throwable $e) {
            Log::error('Failed to resend invoice email.', [
                'invoice_id'    => $invoice->id,
                'pms_client_id' => $pms_client_id,
                'provider'      => request('provider'),
                'error'         => $e->getMessage(),
                'trace'         => $e->getTraceAsString(),
            ]);

            report($e);

            return back()->with('error', 'Failed to resend invoice email. Please try again.');
        }
    }

    /** Pause / Resume reminders for one invoice from the Invoice List tab. */
    public function updateInvoiceReminders(Request $request, string $pms_client_id, Invoice $invoice, InvoiceReminderPause $pauses): RedirectResponse
    {
        abort_unless((string) $invoice->pms_client_id === $pms_client_id, 404);

        $validated = $request->validate(['action' => ['required', Rule::in(['pause', 'resume'])]]);
        $client    = Client::query()->where('pms_client_id', $pms_client_id)->firstOrFail();
        $session   = PaymentSession::query()->where('invoice_id', $invoice->id)->latest('created_at')->first();
        $label     = $invoice->invoice_number ? '#'.$invoice->invoice_number : 'this invoice';

        if (! InvoiceReminderPause::available($client, $invoice, $session)) {
            return back()->with('error', "Reminders can't be paused or resumed for invoice {$label}.");
        }

        if ($validated['action'] === 'pause') {
            $pauses->pause($session);

            return back()->with('success', "Reminders paused for invoice {$label}.");
        }

        $pauses->resume($session, $client);

        return back()->with('success', "Reminders resumed for invoice {$label}. A reminder is being sent now.");
    }
}
