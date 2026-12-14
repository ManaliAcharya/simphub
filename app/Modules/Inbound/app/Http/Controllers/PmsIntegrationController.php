<?php

namespace Modules\Inbound\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Modules\Audit\Services\AuditLogger;
use Modules\Inbound\Models\Client;
use Modules\Inbound\Models\EmailConfiguration;
use Modules\Inbound\Models\ClioConnection;
use Modules\Inbound\Models\LawcusConnection;
use Modules\Inbound\Models\PmsConnection;
use Modules\Inbound\Models\QuickBooksConnection;
use Modules\Inbound\Services\ClioApiClient;
use Modules\Inbound\Services\ClioOAuthService;
use Modules\Inbound\Services\LawcusApiClient;
use Modules\Inbound\Services\LawcusOAuthService;
use Modules\Inbound\Services\PmsConnectorRegistry;
use Modules\Inbound\Services\QuickBooksApiClient;
use App\Support\PmsFeatures;
use Modules\Routing\Models\RoutingRule;
use Modules\Inbound\Services\QuickBooksOAuthService;
use Modules\Inbound\Models\WaveConnection;
use Modules\Inbound\Services\WaveApiClient;
use Modules\Inbound\Services\WaveOAuthService;
use Modules\Inbound\Services\ZohoApiClient;
use Modules\Inbound\Services\ZohoBooksSubscriptionSyncService;
use Modules\Inbound\Services\ZohoCrmPaymentSyncService;
use Modules\Inbound\Services\ZohoOAuthService;
use Modules\Billing\Models\Invoice;
use Modules\Billing\Models\PaymentSession;
use Modules\Payment\Services\InvoiceListStatus;
use Modules\Payment\Services\InvoiceReminderPause;

class PmsIntegrationController extends Controller
{
    public function show(string $provider, PmsConnectorRegistry $registry): View|RedirectResponse
    {
        $pmsClientId = (string) request()->query('pms_client_id', '');
        $clientPms = strtolower((string) Client::query()->where('pms_client_id', $pmsClientId)->value('client_pms'));

        // A client always sees its own PMS page (e.g. a Zoho CRM client never gets the
        // Zoho Books page); messages such as an OAuth callback error are carried over.
        if ($clientPms !== '' && $clientPms !== $provider && Route::has("inbound.{$clientPms}.page")) {
            return redirect()->route("inbound.{$clientPms}.page", request()->query());
        }

        return $this->render(
            $provider,
            $pmsClientId,
            $registry,
            false,
        );
    }

    public function showByToken(string $provider, string $token, PmsConnectorRegistry $registry): View|\Illuminate\Http\RedirectResponse
    {
        $client = Client::query()
            ->where(function ($query) use ($token): void {
                $query->where('setup_token', $token)
                    ->orWhere('pms_client_id', $token);
            })
            ->firstOrFail();

        abort_unless(strtoupper($provider) === (string) $client->client_pms, 404);

        // Mark this session as client-initiated so setup links stay hidden
        // even after OAuth redirect brings them back to the admin-style URL.
        session(['client_session_id' => $client->pms_client_id]);

        // Mindbody has its own dedicated controller/view
        if ($provider === 'mindbody') {
            return redirect()->route('inbound.mindbody.page', [
                'pms_client_id' => $client->pms_client_id,
            ]);
        }

        return $this->render(
            $provider,
            (string) $client->pms_client_id,
            $registry,
            true,
        );
    }

    public function saveZohoDefaultAccount(
        Request $request,
        ZohoOAuthService $zohoOAuth,
        ZohoApiClient $zohoApi,
    ): RedirectResponse
    {
        $validated = $request->validate([
            'pms_client_id' => ['required', 'string'],
            'zoho_default_account_id' => ['required', 'string', 'max:100'],
        ]);

        $client = Client::query()
            ->where('pms_client_id', $validated['pms_client_id'])
            ->firstOrFail();

        abort_unless(strtoupper((string) $client->client_pms) === 'ZOHO', 422, 'Default account is only supported for Zoho clients.');

        $connection = PmsConnection::query()
            ->where('provider', 'zoho')
            ->where('pms_client_id', $client->pms_client_id)
            ->firstOrFail();

        $connection = $zohoOAuth->ensureValidAccessToken($connection);
        $organizationId = (string) data_get($connection->meta, 'default_organization_id', '');
        abort_if($organizationId === '', 422, 'Zoho organization id is missing for this client.');

        $accounts = $zohoApi->fetchPaymentAccounts($connection, $organizationId);
        $selectedAccount = collect($accounts)
            ->first(fn (array $account): bool => (string) ($account['account_id'] ?? '') === (string) $validated['zoho_default_account_id']);

        abort_unless(is_array($selectedAccount), 422, 'Selected account is invalid. Please choose from Zoho account dropdown.');

        $client->forceFill([
            'zoho_default_account_id' => (string) $selectedAccount['account_id'],
            'zoho_default_account_name' => (string) ($selectedAccount['account_name'] ?? ''),
        ])->save();

        return redirect()->route('inbound.zoho.page', [
            'pms_client_id' => $client->pms_client_id,
            'success' => 'Default Zoho deposit account saved.',
        ]);
    }

    public function saveZohoCrmContactFields(Request $request, ZohoCrmPaymentSyncService $paymentSync): RedirectResponse
    {
        $validated = $request->validate([
            'pms_client_id'    => ['required', 'string'],
            'contact_fields'   => ['nullable', 'array'],
            'contact_fields.*' => ['nullable', 'string', 'max:255'],
        ]);

        $client = Client::query()
            ->where('pms_client_id', $validated['pms_client_id'])
            ->firstOrFail();

        abort_unless(strtoupper((string) $client->client_pms) === 'ZOHOCRM', 422, 'Contact field mapping is only supported for Zoho CRM clients.');

        $connection = PmsConnection::query()
            ->where('provider', 'zohocrm')
            ->where('pms_client_id', $client->pms_client_id)
            ->latest('created_at')
            ->firstOrFail();

        try {
            $map = $paymentSync->saveMapping($connection, (array) ($validated['contact_fields'] ?? []));
        } catch (\Throwable $e) {
            return redirect()->route('inbound.zohocrm.page', [
                'pms_client_id' => $client->pms_client_id,
                'error'         => 'Contact field mapping not saved: '.$e->getMessage(),
            ]);
        }

        AuditLogger::log('ZOHOCRM_CONTACT_FIELDS_MAPPED', 'client', (string) $client->id, [
            'pms_client_id'  => $client->pms_client_id,
            'contact_fields' => $map,
        ]);

        return redirect()->route('inbound.zohocrm.page', [
            'pms_client_id' => $client->pms_client_id,
            'success'       => 'Zoho CRM Contact field mapping saved.',
        ]);
    }

    public function saveZohoCrmBooksSettings(Request $request, ZohoBooksSubscriptionSyncService $booksSync): RedirectResponse
    {
        $validated = $request->validate([
            'pms_client_id'   => ['required', 'string'],
            'enabled'         => ['nullable', 'boolean'],
            'organization_id' => ['nullable', 'string', 'max:64'],
            'account_id'      => ['nullable', 'string', 'max:64'],
            'item_id'         => ['nullable', 'string', 'max:64'],
        ]);

        [$client, $connection] = $this->zohoCrmClientConnection($validated['pms_client_id']);

        try {
            $settings = $booksSync->saveSettings($connection, $validated);
        } catch (\Throwable $e) {
            return redirect()->route('inbound.zohocrm.page', [
                'pms_client_id' => $client->pms_client_id,
                'error'         => 'Zoho Books settings not saved: '.$e->getMessage(),
            ]);
        }

        AuditLogger::log('ZOHOCRM_BOOKS_SETTINGS_SAVED', 'client', (string) $client->id, [
            'pms_client_id' => $client->pms_client_id,
            'settings'      => $settings,
        ]);

        return redirect()->route('inbound.zohocrm.page', [
            'pms_client_id' => $client->pms_client_id,
            'success'       => $settings['enabled']
                ? 'Zoho Books settings saved. Paid subscription invoices will now be created in Zoho Books.'
                : 'Zoho Books settings saved.',
        ]);
    }

    public function retryZohoCrmBooksSync(Request $request, ZohoBooksSubscriptionSyncService $booksSync): RedirectResponse
    {
        $validated = $request->validate(['pms_client_id' => ['required', 'string']]);

        [$client] = $this->zohoCrmClientConnection($validated['pms_client_id']);

        $queued = $booksSync->queueFailed($client->pms_client_id);

        AuditLogger::log('ZOHOCRM_BOOKS_SYNC_RETRIED', 'client', (string) $client->id, [
            'pms_client_id' => $client->pms_client_id,
            'queued'        => $queued,
        ]);

        return redirect()->route('inbound.zohocrm.page', [
            'pms_client_id' => $client->pms_client_id,
            'success'       => "Retrying {$queued} Zoho Books ".($queued === 1 ? 'invoice' : 'invoices').'. Refresh in a minute to see the result.',
        ]);
    }

    /** @return array{0: Client, 1: PmsConnection} */
    private function zohoCrmClientConnection(string $pmsClientId): array
    {
        $client = Client::query()->where('pms_client_id', $pmsClientId)->firstOrFail();

        abort_unless(strtoupper((string) $client->client_pms) === 'ZOHOCRM', 422, 'Zoho Books invoices are only supported for Zoho CRM clients.');

        $connection = PmsConnection::query()
            ->where('provider', 'zohocrm')
            ->where('pms_client_id', $client->pms_client_id)
            ->latest('created_at')
            ->firstOrFail();

        return [$client, $connection];
    }

    public function saveClioDefaultBankAccount(
        Request $request,
        ClioOAuthService $clioOAuth,
        ClioApiClient $clioApi,
    ): RedirectResponse {
        $validated = $request->validate([
            'pms_client_id'                => ['required', 'string'],
            'clio_default_bank_account_id' => ['required', 'string', 'max:100'],
        ]);

        $client = Client::query()
            ->where('pms_client_id', $validated['pms_client_id'])
            ->firstOrFail();

        abort_unless(strtoupper((string) $client->client_pms) === 'CLIO', 422, 'Default bank account is only supported for Clio clients.');

        $connection = ClioConnection::query()
            ->where('provider', 'clio')
            ->where('pms_client_id', $client->pms_client_id)
            ->firstOrFail();

        $connection = $clioOAuth->ensureValidAccessToken($connection);
        $accounts = $clioApi->fetchBankAccounts($connection);

        $selected = collect($accounts)
            ->first(fn (array $a): bool => (string) ($a['account_id'] ?? '') === (string) $validated['clio_default_bank_account_id']);

        abort_unless(is_array($selected), 422, 'Selected bank account is invalid. Please choose from the dropdown.');
        abort_if(
            self::isClioTrustAccount($selected),
            422,
            'A trust account cannot be the default account. Choose it under Trust Requests instead.'
        );

        $client->forceFill([
            'clio_default_bank_account_id'   => (string) $selected['account_id'],
            'clio_default_bank_account_name' => (string) ($selected['account_name'] ?? ''),
        ])->save();

        return redirect()->route('inbound.clio.page', [
            'pms_client_id' => $client->pms_client_id,
            'success'       => 'Default Clio bank account saved.',
        ]);
    }

    /**
     * Trust Request settings: the Clio trust account their payments are deposited to,
     * and whether their payment links are emailed (off until the firm approves wording).
     */
    public function saveClioTrustSettings(
        Request $request,
        ClioOAuthService $clioOAuth,
        ClioApiClient $clioApi,
    ): RedirectResponse {
        $validated = $request->validate([
            'pms_client_id'              => ['required', 'string'],
            'clio_trust_bank_account_id' => ['nullable', 'string', 'max:100'],
            'clio_send_trust_links'      => ['nullable', 'boolean'],
        ]);

        $client = Client::query()
            ->where('pms_client_id', $validated['pms_client_id'])
            ->firstOrFail();

        abort_unless(strtoupper((string) $client->client_pms) === 'CLIO', 422, 'Trust settings are only supported for Clio clients.');

        $trustAccountId   = null;
        $trustAccountName = null;

        if (! empty($validated['clio_trust_bank_account_id'])) {
            $connection = ClioConnection::query()
                ->where('provider', 'clio')
                ->where('pms_client_id', $client->pms_client_id)
                ->latest('created_at')
                ->firstOrFail();

            $selected = collect($clioApi->fetchBankAccounts($clioOAuth->ensureValidAccessToken($connection)))
                ->first(fn (array $a): bool => (string) ($a['account_id'] ?? '') === (string) $validated['clio_trust_bank_account_id']);

            abort_unless(
                is_array($selected) && self::isClioTrustAccount($selected),
                422,
                'Choose a Clio bank account of type Trust.'
            );

            $trustAccountId   = (string) $selected['account_id'];
            $trustAccountName = (string) ($selected['account_name'] ?? '');
        }

        $client->forceFill([
            'clio_trust_bank_account_id'   => $trustAccountId,
            'clio_trust_bank_account_name' => $trustAccountName,
            'clio_send_trust_links'        => (bool) ($validated['clio_send_trust_links'] ?? false),
        ])->save();

        AuditLogger::log('CLIO_TRUST_SETTINGS_UPDATED', 'client', (string) $client->id, [
            'pms_client_id'         => $client->pms_client_id,
            'trust_bank_account_id' => $trustAccountId,
            'send_trust_links'      => $client->clio_send_trust_links,
        ]);

        return redirect()->route('inbound.clio.page', [
            'pms_client_id' => $client->pms_client_id,
            'success'       => 'Trust Request settings saved.',
        ]);
    }

    /**
     * `is_trust` comes from Clio's own trust-account filter (see ClioApiClient::fetchBankAccounts);
     * the type text ("Trust" / "TrustAccount") is only a fallback.
     */
    public static function isClioTrustAccount(array $account): bool
    {
        if (array_key_exists('is_trust', $account)) {
            return (bool) $account['is_trust'];
        }

        return str_contains(strtolower((string) ($account['account_type'] ?? '')), 'trust');
    }

    public function saveLawcusDefaultBankAccount(
        Request $request,
        LawcusOAuthService $lawcusOAuth,
        LawcusApiClient $lawcusApi,
    ): RedirectResponse {
        $validated = $request->validate([
            'pms_client_id'                   => ['required', 'string'],
            'lawcus_default_bank_account_id'  => ['required', 'string', 'max:100'],
        ]);

        $client = Client::query()
            ->where('pms_client_id', $validated['pms_client_id'])
            ->firstOrFail();

        abort_unless(strtoupper((string) $client->client_pms) === 'LAWCUS', 422, 'Default bank account is only supported for Lawcus clients.');

        $connection = LawcusConnection::query()
            ->where('provider', 'lawcus')
            ->where('pms_client_id', $client->pms_client_id)
            ->firstOrFail();

        $connection = $lawcusOAuth->ensureValidAccessToken($connection);
        $accounts   = $lawcusApi->fetchBankAccounts($connection);

        $selected = collect($accounts)
            ->first(fn (array $a): bool => (string) ($a['account_id'] ?? '') === (string) $validated['lawcus_default_bank_account_id']);

        abort_unless(is_array($selected), 422, 'Selected bank account is invalid. Please choose from the dropdown.');
        abort_if(
            strtoupper((string) ($selected['account_type'] ?? '')) === 'TRUST',
            422,
            'A trust account cannot be the default account. Choose it under Trust Requests instead.'
        );

        $client->forceFill([
            'lawcus_default_bank_account_id'   => (string) $selected['account_id'],
            'lawcus_default_bank_account_name' => (string) ($selected['account_name'] ?? ''),
        ])->save();

        return redirect()->route('inbound.lawcus.page', [
            'pms_client_id' => $client->pms_client_id,
            'success'       => 'Default Lawcus bank account saved.',
        ]);
    }

    /**
     * Trust Request settings: the Lawcus trust account their payments are recorded to,
     * and whether their payment links are emailed (off until the firm approves wording).
     */
    public function saveLawcusTrustSettings(
        Request $request,
        LawcusOAuthService $lawcusOAuth,
        LawcusApiClient $lawcusApi,
    ): RedirectResponse {
        $validated = $request->validate([
            'pms_client_id'                => ['required', 'string'],
            'lawcus_trust_bank_account_id' => ['nullable', 'string', 'max:100'],
            'lawcus_send_trust_links'      => ['nullable', 'boolean'],
        ]);

        $client = Client::query()
            ->where('pms_client_id', $validated['pms_client_id'])
            ->firstOrFail();

        abort_unless(strtoupper((string) $client->client_pms) === 'LAWCUS', 422, 'Trust settings are only supported for Lawcus clients.');

        $trustAccountId   = null;
        $trustAccountName = null;

        if (! empty($validated['lawcus_trust_bank_account_id'])) {
            $connection = LawcusConnection::query()
                ->where('provider', 'lawcus')
                ->where('pms_client_id', $client->pms_client_id)
                ->latest('created_at')
                ->firstOrFail();

            $selected = collect($lawcusApi->fetchBankAccounts($lawcusOAuth->ensureValidAccessToken($connection)))
                ->first(fn (array $a): bool => (string) ($a['account_id'] ?? '') === (string) $validated['lawcus_trust_bank_account_id']);

            abort_unless(
                is_array($selected) && strtoupper((string) ($selected['account_type'] ?? '')) === 'TRUST',
                422,
                'Choose a Lawcus account of type Trust.'
            );

            $trustAccountId   = (string) $selected['account_id'];
            $trustAccountName = (string) ($selected['account_name'] ?? '');
        }

        $client->forceFill([
            'lawcus_trust_bank_account_id'   => $trustAccountId,
            'lawcus_trust_bank_account_name' => $trustAccountName,
            'lawcus_send_trust_links'        => (bool) ($validated['lawcus_send_trust_links'] ?? false),
        ])->save();

        AuditLogger::log('LAWCUS_TRUST_SETTINGS_UPDATED', 'client', (string) $client->id, [
            'pms_client_id'           => $client->pms_client_id,
            'trust_bank_account_id'   => $trustAccountId,
            'send_trust_links'        => $client->lawcus_send_trust_links,
        ]);

        return redirect()->route('inbound.lawcus.page', [
            'pms_client_id' => $client->pms_client_id,
            'success'       => 'Trust Request settings saved.',
        ]);
    }

    /** Whether the firm is notified of Lawcus ACH payments on settlement (and of returns) or at submit. */
    public function saveLawcusAchSettings(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'pms_client_id'                => ['required', 'string'],
            'lawcus_ach_settlement_notify' => ['nullable', 'boolean'],
        ]);

        $client = Client::query()
            ->where('pms_client_id', $validated['pms_client_id'])
            ->firstOrFail();

        abort_unless(strtoupper((string) $client->client_pms) === 'LAWCUS', 422, 'ACH settlement notifications are only supported for Lawcus clients.');

        $client->forceFill([
            'lawcus_ach_settlement_notify' => (bool) ($validated['lawcus_ach_settlement_notify'] ?? false),
        ])->save();

        AuditLogger::log('LAWCUS_ACH_SETTINGS_UPDATED', 'client', (string) $client->id, [
            'pms_client_id'          => $client->pms_client_id,
            'ach_settlement_notify'  => $client->lawcus_ach_settlement_notify,
        ]);

        return redirect()->route('inbound.lawcus.page', [
            'pms_client_id' => $client->pms_client_id,
            'success'       => 'ACH settings saved.',
        ]);
    }

    public function saveWaveDefaultAccount(
        Request $request,
        WaveOAuthService $waveOAuth,
        WaveApiClient $waveApi,
    ): RedirectResponse {
        $validated = $request->validate([
            'pms_client_id'          => ['required', 'string'],
            'wave_default_account_id' => ['required', 'string', 'max:100'],
        ]);

        $client = Client::query()
            ->where('pms_client_id', $validated['pms_client_id'])
            ->firstOrFail();

        abort_unless(strtoupper((string) $client->client_pms) === 'WAVE', 422, 'Default account is only supported for Wave clients.');

        $connection = WaveConnection::query()
            ->where('provider', 'wave')
            ->where('pms_client_id', $client->pms_client_id)
            ->latest('created_at')
            ->firstOrFail();

        $connection = $waveOAuth->ensureValidAccessToken($connection);
        $accounts   = $waveApi->fetchPaymentAccounts($connection);

        $selected = collect($accounts)
            ->first(fn (array $a): bool => (string) ($a['account_id'] ?? '') === (string) $validated['wave_default_account_id']);

        abort_unless(is_array($selected), 422, 'Selected account is invalid. Please choose from the dropdown.');

        $client->forceFill([
            'wave_default_account_id'   => (string) $selected['account_id'],
            'wave_default_account_name' => (string) ($selected['account_name'] ?? ''),
        ])->save();

        return redirect()->route('inbound.wave.page', [
            'pms_client_id' => $client->pms_client_id,
            'success'       => 'Default Wave payment account saved.',
        ]);
    }

    public function saveQbDefaultAccount(
        Request $request,
        QuickBooksOAuthService $qbOAuth,
        QuickBooksApiClient $qbApi,
    ): RedirectResponse {
        $validated = $request->validate([
            'pms_client_id'      => ['required', 'string'],
            'qb_default_account_id' => ['required', 'string', 'max:100'],
        ]);

        $client = Client::query()
            ->where('pms_client_id', $validated['pms_client_id'])
            ->firstOrFail();

        abort_unless(strtoupper((string) $client->client_pms) === 'QUICKBOOKS', 422, 'Default deposit account is only supported for QuickBooks clients.');

        $connection = QuickBooksConnection::query()
            ->where('provider', 'quickbooks')
            ->where('pms_client_id', $client->pms_client_id)
            ->firstOrFail();

        $connection = $qbOAuth->ensureValidAccessToken($connection);
        $accounts   = $qbApi->fetchChartOfAccounts($connection);

        $selected = collect($accounts)
            ->first(fn (array $a): bool => (string) ($a['account_id'] ?? '') === (string) $validated['qb_default_account_id']);

        abort_unless(is_array($selected), 422, 'Selected account is invalid. Please choose from the dropdown.');

        $client->forceFill([
            'qb_default_account_id'   => (string) $selected['account_id'],
            'qb_default_account_name' => (string) ($selected['account_name'] ?? ''),
        ])->save();

        return redirect()->route('inbound.quickbooks.page', [
            'pms_client_id' => $client->pms_client_id,
            'success'       => 'Default QuickBooks deposit account saved.',
        ]);
    }

    public function saveWaveSurchargeToggle(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'pms_client_id'        => ['required', 'string'],
            'wave_surcharge_enabled' => ['required', 'boolean'],
        ]);

        $client = Client::query()
            ->where('pms_client_id', $validated['pms_client_id'])
            ->firstOrFail();

        abort_unless(strtoupper((string) $client->client_pms) === 'WAVE', 422, 'Surcharge toggle is only for Wave clients.');

        $client->forceFill(['wave_surcharge_enabled' => (bool) $validated['wave_surcharge_enabled']])->save();

        return redirect()->back()->with('success', 'Surcharge split ' . ($validated['wave_surcharge_enabled'] ? 'enabled' : 'disabled') . '.');
    }

    public function saveWaveSurchargeAccount(
        Request $request,
        WaveOAuthService $waveOAuth,
        WaveApiClient $waveApi,
    ): RedirectResponse {
        $validated = $request->validate([
            'pms_client_id'            => ['required', 'string'],
            'wave_surcharge_account_id' => ['required', 'string', 'max:100'],
        ]);

        $client = Client::query()
            ->where('pms_client_id', $validated['pms_client_id'])
            ->firstOrFail();

        abort_unless(strtoupper((string) $client->client_pms) === 'WAVE', 422, 'Surcharge account is only supported for Wave clients.');

        $connection = WaveConnection::query()
            ->where('provider', 'wave')
            ->where('pms_client_id', $client->pms_client_id)
            ->latest('created_at')
            ->firstOrFail();

        $connection = $waveOAuth->ensureValidAccessToken($connection);
        $accounts   = $waveApi->fetchIncomeAccounts($connection);

        $selected = collect($accounts)
            ->first(fn (array $a): bool => (string) ($a['account_id'] ?? '') === (string) $validated['wave_surcharge_account_id']);

        abort_unless(is_array($selected), 422, 'Selected account is invalid. Please choose from the dropdown.');

        $client->forceFill([
            'wave_surcharge_account_id'   => (string) $selected['account_id'],
            'wave_surcharge_account_name' => (string) ($selected['account_name'] ?? ''),
        ])->save();

        return redirect()->route('inbound.wave.page', [
            'pms_client_id' => $client->pms_client_id,
            'success'       => 'Surcharge income account saved.',
        ]);
    }

    public function saveQbSurchargeToggle(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'pms_client_id'      => ['required', 'string'],
            'qb_surcharge_enabled' => ['required', 'boolean'],
        ]);

        $client = Client::query()
            ->where('pms_client_id', $validated['pms_client_id'])
            ->firstOrFail();

        abort_unless(strtoupper((string) $client->client_pms) === 'QUICKBOOKS', 422, 'Surcharge toggle is only for QuickBooks clients.');

        $client->forceFill(['qb_surcharge_enabled' => (bool) $validated['qb_surcharge_enabled']])->save();

        return redirect()->back()->with('success', 'Surcharge split ' . ($validated['qb_surcharge_enabled'] ? 'enabled' : 'disabled') . '.');
    }

    public function saveQbPdfMode(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'pms_client_id' => ['required', 'string'],
            'qb_pdf_mode'   => ['required', 'in:disabled,native,simphub'],
        ]);

        $client = Client::query()
            ->where('pms_client_id', $validated['pms_client_id'])
            ->firstOrFail();

        abort_unless(strtoupper((string) $client->client_pms) === 'QUICKBOOKS', 422, 'PDF mode is only for QuickBooks clients.');

        $mode = $validated['qb_pdf_mode'];

        // qb_use_native_pdf still decides QB-vs-SimpHub when a PDF is generated at all;
        // attach_pdf (on EmailConfiguration) is the actual on/off switch PaymentLinkMail
        // checks before attaching anything, which is what "disabled" hooks into.
        $client->forceFill(['qb_use_native_pdf' => $mode === 'native'])->save();

        EmailConfiguration::updateOrCreate(
            ['client_id' => $client->id],
            ['attach_pdf' => $mode !== 'disabled'],
        );

        $message = match ($mode) {
            'disabled' => 'No PDF will be attached to payment-link emails.',
            'native'   => 'Payment-link emails will now attach the QuickBooks invoice PDF.',
            'simphub'  => 'Payment-link emails will now attach the SimpHub-generated PDF.',
        };

        return redirect()->back()->with('success', $message);
    }

    public function saveAutoResendToggle(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'pms_client_id'        => ['required', 'string'],
            'auto_resend_on_change' => ['required', 'boolean'],
        ]);

        $client = Client::query()
            ->where('pms_client_id', $validated['pms_client_id'])
            ->firstOrFail();

        abort_unless(
            in_array(strtoupper((string) $client->client_pms), ['QUICKBOOKS', 'CLIO', 'ZOHO', 'WAVE', 'LAWCUS', 'JOBTREAD'], true),
            422,
            'Auto-resend toggle is not supported for this PMS.'
        );

        $client->forceFill(['auto_resend_on_change' => (bool) $validated['auto_resend_on_change']])->save();

        return redirect()->back()->with('success', 'Auto-resend on invoice change ' . ($validated['auto_resend_on_change'] ? 'enabled' : 'disabled') . '.');
    }

    public function saveQbSurchargeAccount(
        Request $request,
        QuickBooksOAuthService $qbOAuth,
        QuickBooksApiClient $qbApi,
    ): RedirectResponse {
        $validated = $request->validate([
            'pms_client_id'          => ['required', 'string'],
            'qb_surcharge_account_id' => ['required', 'string', 'max:100'],
        ]);

        $client = Client::query()
            ->where('pms_client_id', $validated['pms_client_id'])
            ->firstOrFail();

        abort_unless(strtoupper((string) $client->client_pms) === 'QUICKBOOKS', 422, 'Surcharge account is only supported for QuickBooks clients.');

        $connection = QuickBooksConnection::query()
            ->where('provider', 'quickbooks')
            ->where('pms_client_id', $client->pms_client_id)
            ->firstOrFail();

        $connection = $qbOAuth->ensureValidAccessToken($connection);
        $accounts   = $qbApi->fetchIncomeAccounts($connection);

        $selected = collect($accounts)
            ->first(fn (array $a): bool => (string) ($a['account_id'] ?? '') === (string) $validated['qb_surcharge_account_id']);

        abort_unless(is_array($selected), 422, 'Selected account is invalid. Please choose from the dropdown.');

        $client->forceFill([
            'qb_surcharge_account_id'   => (string) $selected['account_id'],
            'qb_surcharge_account_name' => (string) ($selected['account_name'] ?? ''),
        ])->save();

        return redirect()->route('inbound.quickbooks.page', [
            'pms_client_id' => $client->pms_client_id,
            'success'       => 'Surcharge income account saved.',
        ]);
    }

    public function refreshQbCompanyName(
        Request $request,
        QuickBooksOAuthService $oauth,
        QuickBooksApiClient $api,
    ): RedirectResponse {
        $validated = $request->validate([
            'pms_client_id' => ['required', 'string'],
        ]);

        $client = Client::query()
            ->where('pms_client_id', $validated['pms_client_id'])
            ->firstOrFail();

        $connection = QuickBooksConnection::query()
            ->where('provider', 'quickbooks')
            ->where('pms_client_id', $client->pms_client_id)
            ->first();

        if (! $connection) {
            return redirect()->route('inbound.quickbooks.page', [
                'pms_client_id' => $client->pms_client_id,
                'error'         => 'No QuickBooks connection found.',
                'tab'           => 'email',
            ]);
        }

        try {
            $fresh      = $oauth->ensureValidAccessToken($connection);
            $fetched    = $api->fetchCompanyName($fresh);

            if ($fetched === '') {
                return redirect()->route('inbound.quickbooks.page', [
                    'pms_client_id' => $client->pms_client_id,
                    'error'         => 'Could not retrieve company name from QuickBooks.',
                    'tab'           => 'email',
                ]);
            }

            $meta = (array) ($fresh->meta ?? []);
            $meta['company_name'] = $fetched;
            $fresh->forceFill(['meta' => $meta])->save();

            return redirect()->route('inbound.quickbooks.page', [
                'pms_client_id' => $client->pms_client_id,
                'success'       => "Company name updated to \"{$fetched}\".",
                'tab'           => 'email',
            ]);
        } catch (\Throwable $e) {
            return redirect()->route('inbound.quickbooks.page', [
                'pms_client_id' => $client->pms_client_id,
                'error'         => 'Failed to refresh company name: ' . $e->getMessage(),
                'tab'           => 'email',
            ]);
        }
    }

    private function render(
        string $provider,
        string $pmsClientId,
        PmsConnectorRegistry $registry,
        bool $openedViaShareLink = false
    ): View
    {
        $connector = $registry->for($provider);
        $client = $pmsClientId !== ''
            ? Client::query()->where('pms_client_id', $pmsClientId)->first()
            : null;

        if ($client && (! is_string($client->setup_token) || trim($client->setup_token) === '')) {
            $client->forceFill([
                'setup_token' => strtolower(Str::random(12)),
            ])->save();

            $client = $client->fresh();
        }

        $connection = $connector->connection($pmsClientId);
        $data = $connector->integrationData($client, $connection);

        $availableGateways = RoutingRule::query()
            ->where('is_active', true)
            ->distinct()
            ->orderBy('gateway')
            ->pluck('gateway')
            ->filter()
            ->map(fn ($g) => strtoupper((string) $g))
            ->values()
            ->all();

     $invoices = Invoice::query()
                ->select([
                    'id',
                    'invoice_number',
                    'fund_type',
                    'recipient_emails',
                    'currency',
                    'amount_cents',
                    'status',
                    'pms_source',
                    'created_at',
                ])
                ->where('pms_client_id', $pmsClientId)
                ->latest('created_at')
                // One poll can record several invoices in the same second, and ids are
                // UUIDs, so break the tie by invoice number to keep the newest on top.
                ->orderByDesc('invoice_number')
                ->get();

        // Latest payment session per invoice, so the Invoice List tab can tell "never
        // actually sent" (Send button) apart from "already sent at least once" (Resend).
        $latestSessionByInvoice = PaymentSession::query()
            ->whereIn('invoice_id', $invoices->pluck('id'))
            ->orderByDesc('created_at')
            ->get(['id', 'invoice_id', 'status', 'link_status', 'hosted_url_token', 'payment_link_sent_at', 'first_email_sent_at', 'reminders_paused_at'])
            ->unique('invoice_id')
            ->keyBy('invoice_id');

        $paymentLinks = app(\Modules\Payment\Services\PaymentLinkService::class);
        // Who "Open link" visits are logged as: the signed-in user, or the merchant on a share link.
        $viewer = auth()->id() ? 'user:'.auth()->id() : 'merchant';

        // Email and Payment columns — invoices.status mixes the PMS's own status with
        // our checkout result, so neither is shown from it (see InvoiceListStatus).
        $listStatuses = app(InvoiceListStatus::class)->forInvoices($invoices);

        $invoices = $invoices->map(function ($invoice) use ($latestSessionByInvoice, $listStatuses, $client, $paymentLinks, $viewer) {
            $session = $latestSessionByInvoice->get($invoice->id);
            $invoice->recipient_email_list = implode(', ', $invoice->recipient_emails ?? []);
            $invoice->has_been_sent = (bool) $session?->payment_link_sent_at;
            // Pause / Resume reminders — only while there's still something to remind about.
            $invoice->can_pause_reminders = InvoiceReminderPause::available($client, $invoice, $session);
            $invoice->reminders_paused    = (bool) $session?->reminders_paused_at;
            // No payment link at all (e.g. a Lawcus invoice with nothing due): nothing to send.
            $invoice->has_payment_link = $latestSessionByInvoice->has($invoice->id);
            // The customer's link, so staff can open it and see exactly what the customer sees.
            $invoice->payment_url = $session?->hosted_url_token ? $paymentLinks->urlForSession($session) : null;
            // "Open link" uses a signed copy so the visit is logged as staff, not the customer.
            $invoice->staff_view_url = $session?->hosted_url_token
                ? $paymentLinks->staffViewUrl($session, $viewer)
                : null;
            $invoice->email_status   = $listStatuses[$invoice->id]['email'];
            $invoice->payment_status = $listStatuses[$invoice->id]['payment'];

            return $invoice;
        });

        // Pay on terminal (TerminalHub card-present): only for a signed-in merchant (never on
        // a share link) whose card payments are on.
        $cardPresent = $client && ! $openedViaShareLink ? $this->cardPresentForList($client, $invoices) : null;

        return view('inbound::pms-integration', [
            'cardPresent' => $cardPresent,
            'provider' => $provider,
            'providerLabel' => $connector->label(),
            'client' => $client,
            'clients' => Client::query()->where('client_pms', strtoupper($provider))->latest('created_at')->get(),
            'connection' => $connection,
            'availableGateways' => $availableGateways,
            'success' => request()->query('success'),
            'error' => request()->query('error'),
            'connectUrl' => $client
                ? route("inbound.{$provider}.connect", ['pms_client_id' => $client->pms_client_id])
                : null,
            'shareUrl' => $client?->setup_token
                ? route('inbound.setup.share', ['provider' => $provider, 'token' => $client->setup_token])
                : null,
            'openedViaShareLink' => $openedViaShareLink,
            // Show the one-time setup link only if: admin just created client AND this is not a client session
            'showSetupLink'      => ! $openedViaShareLink
                                    && session('show_setup_link') === true
                                    && session('client_session_id') !== ($client?->pms_client_id ?? ''),
            // Hide the permanent setup link card from clients who arrived via shortlink (persists through OAuth)
            'isClientSession'    => session('client_session_id') === ($client?->pms_client_id ?? null),
            'callbackUrl' => route("inbound.{$provider}.callback"),
            'invoices' => $invoices ?? [],
            'features'    => PmsFeatures::for($provider),
            ...$data,
        ]);
    }

    /**
     * Terminal status of every listed invoice, and for each invoice that can be paid on a
     * terminal now, what would be charged (amount + fee from the client's card fee settings).
     * Null when card payments are off or not set up.
     *
     * @return ?array{terminals: list<array>, terminals_error: ?string, statuses: array<string, array>, quotes: array<string, array>}
     */
    private function cardPresentForList(Client $client, $invoices): ?array
    {
        $merchant = \Modules\Inbound\Models\TerminalHubMerchant::activeFor($client->id);
        if (! $merchant || ! app(\Modules\Inbound\Services\CardPresent\CardPresentConfig::class)->isConfigured()) {
            return null;
        }

        try {
            $payments  = app(\Modules\Inbound\Services\CardPresent\CardPresentPayments::class);
            $terminals = $payments->terminals($merchant);
            $ids       = $invoices->pluck('id')->map(fn ($id) => (string) $id)->all();
            $statuses  = \Modules\Inbound\Services\CardPresent\CardPresentInvoiceStatus::for($ids);

            // An invoice with an open or paid terminal payment gets no new one.
            $free = array_values(array_filter($ids, function (string $id) use ($statuses) {
                $status = $statuses[$id] ?? null;

                return $status === null || ! $status['blocks'];
            }));

            $quotes = [];
            // The list loads only a few columns; the fee rules need the whole invoice.
            Invoice::query()->whereIn('id', $free)->get()->each(function (Invoice $invoice) use ($payments, $client, &$quotes) {
                $quote = $payments->quote($client, $invoice, checkOpen: false);
                if ($quote['ok']) {
                    $quotes[(string) $invoice->id] = $quote;
                }
            });

            return [
                'terminals'       => \Modules\Inbound\Services\CardPresent\CardPresentPayments::activeTerminals($terminals['items']),
                'terminals_error' => $terminals['error'],
                'statuses'        => $statuses,
                'quotes'          => $quotes,
            ];
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Pay on terminal: invoice list data failed', ['client_id' => $client->id, 'error' => $e->getMessage()]);

            return null;
        }
    }
}
