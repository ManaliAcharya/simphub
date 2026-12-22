@php
    $pmsTabs = [
        ['id' => 'connection', 'label' => $providerLabel . ' Connection'],
        ['id' => 'gateways', 'label' => 'Gateways'],
        ['id' => 'fees', 'label' => 'Fee Configuration'],
        ['id' => 'webhooks', 'label' => 'Webhooks'],
        ['id' => 'email', 'label' => 'Email Settings'],
        ['id' => 'invoices', 'label' => 'Invoice List'],
    ];

    // Zoho CRM calls our subscription API rather than sending webhooks: no Webhooks tab,
    // and a Subscriptions tab right after Connection.
    if ($provider === 'zohocrm') {
        $pmsTabs = array_values(array_filter($pmsTabs, fn ($tab) => $tab['id'] !== 'webhooks'));
        array_splice($pmsTabs, 1, 0, [['id' => 'subscriptions', 'label' => 'Subscriptions']]);
    }
@endphp

<style>
    .cc-preview-overlay {

        display: none;

        position: fixed;

        top: 0;
        left: 0;

        width: 100%;
        height: 100%;

        background: rgba(0, 0, 0, .45);

        z-index: 9999;

        justify-content: center;

        align-items: center;

    }

    .cc-preview-modal {

        width: 820px;

        max-width: 95%;

        max-height: 90vh;

        overflow: hidden;

        background: #fff;

        border-radius: 10px;

        box-shadow: 0 20px 60px rgba(0, 0, 0, .25);

        display: flex;

        flex-direction: column;

    }

    .cc-preview-header {

        padding: 16px 22px;

        border-bottom: 1px solid #e5e7eb;

        display: flex;

        justify-content: space-between;

        align-items: center;

    }

    .cc-preview-title {

        font-size: 18px;

        font-weight: 700;

    }

    .cc-preview-close {

        border: none;

        background: none;

        cursor: pointer;

        font-size: 22px;

    }

    .cc-preview-body {

        padding: 30px;

        overflow: auto;

        background: #f8fafc;

    }

    .cc-preview-footer {

        padding: 16px;

        border-top: 1px solid #e5e7eb;

        text-align: right;

    }

    .cc-action-bar {

        display: flex;

        justify-content: flex-end;

        align-items: center;

        gap: 12px;

        margin-top: 30px;

    }

    .button-light {

        background: #ffffff;

        color: #132238;

        border: 1px solid #d6dce5;

        display: flex;

        align-items: center;

        gap: 8px;

        padding: 10px 18px;

        border-radius: 30px;

        transition: .2s;

    }

    .button-light:hover {

        background: #f8fafc;

        border-color: #132238;

    }

    .button.primary {

        padding: 10px 24px;

        border-radius: 30px;

    }

    .cc-table {
        width: 100%;
        border-collapse: collapse;
    }

    .cc-table th,
    .cc-table td {
        padding: 10px;
        border: 1px solid #e5e7eb;
    }

    .cc-table th {
        background: #f9fafb;
        text-align: left;
    }

    /* Invoice list actions: one compact row — main action, History, and a "More" menu. */
    /* The buttons wrap and long emails break, so the table always fits inside the card. */
    .cc-table td.ia-cell { vertical-align: middle; }
    .cc-table td.ia-email { overflow-wrap: anywhere; }
    .ia-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; }
    .ia-actions form { margin: 0; }
    .ia-btn { display: inline-flex; align-items: center; gap: 4px; white-space: nowrap; padding: 6px 12px; font-size: 13px; font-weight: 600; line-height: 1.2; border-radius: 999px; border: 1px solid #d6dce5; background: #fff; color: #132238; cursor: pointer; list-style: none; }
    .ia-btn::-webkit-details-marker { display: none; }
    .ia-btn:hover { border-color: #132238; }
    .ia-btn:focus-visible, .ia-item:focus-visible { outline: 2px solid #4f46e5; outline-offset: 2px; }
    .ia-primary { background: #132238; border-color: #132238; color: #fff; }
    .ia-primary:hover { background: #1f3354; }
    .ia-more { position: relative; }
    .ia-menu { position: absolute; right: 0; top: calc(100% + 4px); z-index: 20; min-width: 190px; padding: 4px; background: #fff; border: 1px solid #e5e7eb; border-radius: 8px; box-shadow: 0 10px 24px rgba(0,0,0,.12); }
    .ia-menu form { margin: 0; }
    .ia-item { display: block; width: 100%; padding: 8px 10px; font-size: 13px; font-weight: 500; text-align: left; color: #132238; background: none; border: 0; border-radius: 6px; cursor: pointer; text-decoration: none; white-space: nowrap; }
    .ia-item:hover { background: #f3f4f6; }
</style>

<x-inbound::layouts.master :title="($providerLabel ?? 'PMS') . ' Configuration'">

    @if ($client)
        <x-inbound::client-config-layout :client="$client" :provider-label="$providerLabel ?? ''" :tabs="$pmsTabs">

            {{-- ── Connection tab ── --}}
            <div id="cc-panel-connection" class="cc-tab-panel">

                @if (request()->query('success'))
                    <div class="cc-notice success" style="margin-bottom:14px;"> {{ request()->query('success') }}</div>
                @endif

                @if (request()->query('error'))
                    <div class="cc-notice error" style="margin-bottom:14px;"> {{ request()->query('error') }}</div>
                @endif

                {{-- Connected Services --}}
                <div class="cc-card">
                    <div class="cc-card-title">Connected Services</div>
                    <div class="cc-card-desc">Active PMS and payment gateway connections for this client.</div>
                    <div style="display:flex;gap:8px;flex-wrap:wrap;">
                        <div class="cc-conn-badge">
                            <span class="cc-conn-dot" style="{{ $connection ? '' : 'background:#f59e0b;' }}"></span>
                            {{ $providerLabel }}
                            @if (!$connection)
                                <span style="font-weight:400;color:#92400e;"> · Not connected</span>
                            @endif
                        </div>
                        @foreach ($client->allowed_payment_gateways ?? [] as $gw)
                            @php $isPaused = in_array(strtoupper($gw), array_map('strtoupper', $client->paused_payment_gateways ?? [])); @endphp
                            <div class="cc-conn-badge" style="{{ $isPaused ? 'opacity:.5;' : '' }}">
                                <span class="cc-conn-dot" style="{{ $isPaused ? 'background:#9ca3af;' : '' }}"></span>
                                {{ strtoupper($gw) }}
                                @if ($isPaused)
                                    <span style="font-weight:400;"> · Paused</span>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </div>

                {{-- PMS Connection Status --}}
                @if ($connection)
                    <div class="cc-card">
                        <div
                            style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;">
                            <div style="display:flex;align-items:center;gap:12px;">
                                <div
                                    style="width:36px;height:36px;border-radius:50%;background:#dcfce7;display:flex;align-items:center;justify-content:center;font-size:18px;color:#15803d;flex-shrink:0;">
                                    &#10003;</div>
                                <div>
                                    <div class="cc-card-title" style="color:#15803d;">{{ $providerLabel }} Connected
                                    </div>
                                    <div style="font-size:12px;color:#6b7280;margin-top:1px;">Connected
                                        {{ $connection->created_at->diffForHumans() }}</div>
                                </div>
                            </div>
                            <div style="display:flex;gap:8px;flex-wrap:wrap;">

                                @if ($connectUrl && ! in_array($provider, ['lawcus', 'jobtread'], true))
                                    {{-- <a href="{{ $connectUrl }}" class="reconnect-btn"
                                        style="font-size:12px;padding:7px 16px;">Reconnect</a> --}}

                                    <a href="{{ $connectUrl }}" class="button secondary"
                                        style="background:#eff6ff;color:#2563eb;border:1px solid #bfdbfe;font-size:12px;padding:7px 16px;display:inline-block;text-decoration:none;line-height:1.2;vertical-align:middle;box-sizing:border-box;">
                                        Reconnect
                                    </a>
                                @endif
                                @if ($provider === 'quickbooks' && $client)
                                    <form method="POST" action="{{ route('inbound.quickbooks.disconnect') }}"
                                        onsubmit="return confirm('Disconnect QuickBooks? The client will need to reconnect to resume invoice processing.');">
                                        @csrf
                                        <input type="hidden" name="pms_client_id"
                                            value="{{ $client->pms_client_id }}">
                                        {{-- <button type="submit" class="button secondary"
                                            style="font-size:12px;padding:7px 16px;color:#dc2626;border-color:#dc2626;">Disconnect</button> --}}

                                        <button type="submit" class="button secondary"
                                            style="font-size:12px;padding:7px 16px;color:#dc2626;border-color:#dc2626;background:#fef2f2;">
                                            Disconnect
                                        </button>
                                    </form>
                                @endif

                                @if ($provider === 'wave' && $client)
                                    <form method="POST" action="{{ route('inbound.wave.disconnect') }}"
                                        onsubmit="return confirm('Disconnect Wave? The client will need to reconnect to resume invoice processing.');">
                                        @csrf
                                        <input type="hidden" name="pms_client_id"
                                            value="{{ $client->pms_client_id }}">
                                        {{-- <button type="submit" class="button secondary"
                                            style="font-size:12px;padding:7px 16px;color:#dc2626;border-color:#dc2626;">Disconnect</button> --}}

                                        <button type="submit" class="button secondary"
                                            style="font-size:12px;padding:7px 16px;color:#dc2626;border-color:#dc2626;background:#fef2f2;">
                                            Disconnect
                                        </button>
                                    </form>
                                @endif

                                @if (in_array($provider, ['zoho', 'zohocrm'], true) && $client)
                                    <form method="POST" action="{{ route("inbound.{$provider}.disconnect") }}"
                                        onsubmit="return confirm({{ Js::from($provider === 'zoho'
                                            ? 'Disconnect Zoho Books? SimpHub will remove its webhooks and workflow rules from Zoho Books, and new invoices will stop coming in until the client reconnects.'
                                            : 'Disconnect Zoho CRM? Subscription payments will stop updating Zoho CRM and Zoho Books, and the Zoho Books invoice settings will be cleared, until the client reconnects.') }});">
                                        @csrf
                                        <input type="hidden" name="pms_client_id"
                                            value="{{ $client->pms_client_id }}">
                                        <button type="submit" class="button secondary"
                                            style="font-size:12px;padding:7px 16px;color:#dc2626;border-color:#dc2626;background:#fef2f2;">
                                            Disconnect
                                        </button>
                                    </form>
                                @endif

                                @if ($provider === 'jobtread' && $client)
                                    <form method="POST" action="{{ route('inbound.jobtread.disconnect') }}"
                                        onsubmit="return confirm('Disconnect JobTread? SimpHub will remove its webhook, and invoices will stop coming in until a grant key is entered again.');">
                                        @csrf
                                        <input type="hidden" name="pms_client_id"
                                            value="{{ $client->pms_client_id }}">
                                        <button type="submit" class="button secondary"
                                            style="font-size:12px;padding:7px 16px;color:#dc2626;border-color:#dc2626;background:#fef2f2;">
                                            Disconnect
                                        </button>
                                    </form>
                                @endif

                                @if ($provider === 'clio' && $client)
                                    <form method="POST" action="{{ route('inbound.clio.disconnect') }}"
                                        onsubmit="return confirm('Disconnect Clio? The client will need to reconnect to resume invoice processing.');">
                                        @csrf
                                        <input type="hidden" name="pms_client_id"
                                            value="{{ $client->pms_client_id }}">
                                        <button type="submit" class="button secondary"
                                            style="font-size:12px;padding:7px 16px;color:#dc2626;border-color:#dc2626;background:#fef2f2;">
                                            Disconnect
                                        </button>
                                    </form>
                                @endif
                            </div>
                        </div>
                        @php
                            $connDetails = [];
                            if (!empty($company_name)) {
                                $connDetails['Company Name'] = $company_name;
                            }
                            if (!empty($realm_id)) {
                                $connDetails['Company Realm ID'] = $realm_id;
                            }
                            if (!empty($organization_name)) {
                                $connDetails['Organization'] = $organization_name;
                            }
                            if (!empty($organization_id)) {
                                $connDetails['Organization ID'] = $organization_id;
                            }
                            if (!empty($connection_environment)) {
                                $connDetails['Environment'] = ucfirst($connection_environment);
                            }
                            if ($connection->token_expires_at) {
                                $connDetails['Token Expires'] = $connection->token_expires_at->format('M j, Y');
                            }
                            if ($provider === 'jobtread') {
                                if (!empty($jobtread_organization_name)) {
                                    $connDetails['Organization'] = $jobtread_organization_name;
                                }
                                if (!empty($jobtread_organization_id)) {
                                    $connDetails['Organization ID'] = $jobtread_organization_id;
                                }
                                $connDetails['Webhook'] = !empty($jobtread_webhook_id) ? 'Registered' : 'Not registered (polling every 5 min)';
                                if (!empty($jobtread_last_success_at)) {
                                    $connDetails['Last Synced'] = \Illuminate\Support\Carbon::parse($jobtread_last_success_at)->diffForHumans();
                                }
                                if ($jobtread_baseline_count !== null) {
                                    $connDetails['Pending At Connect (not emailed)'] = $jobtread_baseline_count;
                                }
                            }
                        @endphp
                        @if (count($connDetails))
                            <hr class="cc-card-divider">
                            <div style="display:flex;flex-wrap:wrap;gap:20px;">
                                @foreach ($connDetails as $lbl => $val)
                                    <div>
                                        <div
                                            style="font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:#9ca3af;margin-bottom:2px;">
                                            {{ $lbl }}</div>
                                        <div
                                            style="font-size:13px;font-weight:600;color:#1a1a2e;{{ str_contains($lbl, 'ID') ? 'font-family:ui-monospace,monospace;' : '' }}">
                                            {{ $val }}</div>
                                    </div>
                                @endforeach
                            </div>
                        @endif

                        @if ($provider === 'lawcus' && ($connection->consecutive_failures ?? 0) > 0)
                            <hr class="cc-card-divider">
                            <div class="cc-notice error" style="margin-bottom:12px;">
                                This connection is broken — the last {{ $connection->consecutive_failures }}
                                attempt(s) to reach Lawcus failed authentication
                                ({{ $connection->last_error }}). Invoices for this client are not syncing.
                                Have the firm generate a fresh access token and paste it below.
                            </div>
                        @endif

                        @if ($provider === 'jobtread' && ($connection->consecutive_failures ?? 0) > 0)
                            <hr class="cc-card-divider">
                            <div class="cc-notice error" style="margin-bottom:12px;">
                                This connection is broken: the last {{ $connection->consecutive_failures }}
                                request(s) to JobTread failed authentication ({{ $connection->last_error }}).
                                Invoices and payments for this client are not syncing. Have the merchant create a
                                new grant key in JobTread and paste it below.
                            </div>
                        @endif

                        @if ($provider === 'jobtread' && $client)
                            <form method="POST"
                                action="{{ route('inbound.jobtread.connect-key') }}"
                                style="margin-top:10px;display:flex;gap:10px;align-items:flex-start;flex-wrap:wrap;">
                                @csrf
                                <input type="hidden" name="pms_client_id" value="{{ $client->pms_client_id }}">
                                <input type="hidden" name="organization_id" value="{{ $jobtread_organization_id ?? '' }}">
                                <div style="flex:1;min-width:260px;">
                                    <label for="jobtread-replace-key" class="sr-only" style="position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0,0,0,0);">New JobTread grant key</label>
                                    <input type="password" id="jobtread-replace-key" name="grant_key" required autocomplete="off"
                                        placeholder="Paste a new JobTread grant key to replace the current one"
                                        style="width:100%;padding:8px 12px;border:1px solid rgba(19,34,56,.15);border-radius:8px;font:inherit;font-size:13px;">
                                </div>
                                <button type="submit" class="button secondary" style="font-size:12px;padding:7px 16px;flex-shrink:0;">Replace key</button>
                            </form>
                        @endif

                        @if ($provider === 'lawcus' && $client)
                            <form method="POST"
                                action="{{ route('inbound.lawcus.connect-token') }}"
                                style="margin-top:10px;display:flex;gap:10px;align-items:flex-start;flex-wrap:wrap;">
                                @csrf
                                <input type="hidden" name="pms_client_id" value="{{ $client->pms_client_id }}">
                                <div style="flex:1;min-width:260px;">
                                    <input type="text" name="access_token" required
                                        placeholder="Paste a new Lawcus access token to replace the current one"
                                        style="width:100%;padding:8px 12px;border:1px solid rgba(19,34,56,.15);border-radius:8px;font:inherit;font-size:13px;">
                                </div>
                                <button type="submit" class="button secondary" style="font-size:12px;padding:7px 16px;flex-shrink:0;">Replace token</button>
                            </form>
                        @endif
                    </div>
                    @if (
                        $provider === 'quickbooks' &&
                            !empty($connection_environment) &&
                            $connection_environment !== ($configured_environment ?? 'sandbox'))
                        <div class="cc-notice error">
                            This client is configured for {{ ucfirst($configured_environment ?? 'sandbox') }}, but the
                            active QuickBooks connection is {{ ucfirst($connection_environment) }}. Disconnect and
                            reconnect QuickBooks to switch environments.
                        </div>
                    @endif
                @else
                    <div class="cc-card" style="background:#fffbeb;border-color:#fde68a;">
                        <div
                            style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;">
                            <div style="display:flex;align-items:center;gap:12px;">
                                <span
                                    style="width:10px;height:10px;border-radius:50%;background:#f59e0b;flex-shrink:0;display:inline-block;"></span>
                                <div>
                                    <div class="cc-card-title" style="color:#92400e;">{{ $providerLabel }} not
                                        connected</div>
                                    @if ($provider === 'zohocrm')
                                    <div style="font-size:13px;color:#78350f;margin-top:2px;">Connect Zoho CRM to
                                        record each subscription payment on the customer's Contact. Subscriptions
                                        work through the API key below either way.</div>
                                    @else
                                    <div style="font-size:13px;color:#78350f;margin-top:2px;">Complete the connection to
                                        start processing invoices.</div>
                                    @endif
                                    @if ($provider === 'quickbooks')
                                        @php $connectEnv = $configured_environment ?? 'sandbox'; @endphp
                                        <div
                                            style="font-size:12px;color:#78350f;margin-top:6px;display:flex;align-items:center;gap:6px;">
                                            <span
                                                style="width:8px;height:8px;border-radius:50%;background:{{ $connectEnv === 'production' ? '#16a34a' : '#f59e0b' }};flex-shrink:0;"></span>
                                            @if (empty($configured_environment_raw ?? null))
                                                No environment selected in Gateway Credentials — connecting will default
                                                to <strong>Sandbox</strong>.
                                            @else
                                                Connecting will use the <strong>{{ ucfirst($connectEnv) }}</strong>
                                                QuickBooks environment (from this client's Gateway Credentials setting).
                                            @endif
                                        </div>
                                    @endif
                                </div>
                            </div>
                            @if ($connectUrl && ! in_array($provider, ['lawcus', 'jobtread'], true))
                                <a href="{{ $connectUrl }}" class="button primary">Connect {{ $providerLabel }}</a>
                            @endif
                        </div>

                        {{-- JobTread has no OAuth: the merchant creates a grant key in JobTread and it's pasted here. --}}
                        @if ($provider === 'jobtread' && $client)
                            <form method="POST"
                                action="{{ route('inbound.jobtread.connect-key') }}"
                                style="margin-top:14px;display:flex;flex-direction:column;gap:10px;max-width:640px;">
                                @csrf
                                <input type="hidden" name="pms_client_id" value="{{ $client->pms_client_id }}">
                                <div>
                                    <label for="jobtread-grant-key" style="display:block;font-size:12px;font-weight:600;color:#78350f;margin-bottom:4px;">Grant key</label>
                                    <input type="password" id="jobtread-grant-key" name="grant_key" required autocomplete="off"
                                        aria-describedby="jobtread-grant-key-help"
                                        placeholder="Paste the JobTread grant key here"
                                        style="width:100%;padding:8px 12px;border:1px solid rgba(19,34,56,.15);border-radius:8px;font:inherit;font-size:13px;">
                                    <div id="jobtread-grant-key-help" style="font-size:12px;color:#78350f;margin-top:4px;">
                                        Created in JobTread under Settings &gt; Integrations &gt; API &gt; Grants, and shown only once.
                                        Create it from an admin or dedicated integration user, not a staff member's personal login:
                                        the key stops working if that user is removed.
                                    </div>
                                </div>
                                <div>
                                    <label for="jobtread-org-id" style="display:block;font-size:12px;font-weight:600;color:#78350f;margin-bottom:4px;">Organization ID (optional)</label>
                                    <input type="text" id="jobtread-org-id" name="organization_id"
                                        aria-describedby="jobtread-org-id-help"
                                        style="width:100%;padding:8px 12px;border:1px solid rgba(19,34,56,.15);border-radius:8px;font:inherit;font-size:13px;">
                                    <div id="jobtread-org-id-help" style="font-size:12px;color:#78350f;margin-top:4px;">
                                        Only needed if the key has access to more than one JobTread organization.
                                        Invoices already pending when you connect are not emailed.
                                    </div>
                                </div>
                                <div><button type="submit" class="button primary">Connect JobTread</button></div>
                            </form>
                        @endif

                        {{-- Lawcus has no usable OAuth app for us (no client_id/client_secret) — a firm's
                             own owner/admin generates a personal access token from their Lawcus account
                             instead, and pastes it here. --}}
                        @if ($provider === 'lawcus' && $client)
                            <form method="POST"
                                action="{{ route('inbound.lawcus.connect-token') }}"
                                style="margin-top:14px;display:flex;gap:10px;align-items:flex-start;flex-wrap:wrap;">
                                @csrf
                                <input type="hidden" name="pms_client_id" value="{{ $client->pms_client_id }}">
                                <div style="flex:1;min-width:260px;">
                                    <input type="text" name="access_token" required
                                        placeholder="Paste the Lawcus access token here"
                                        style="width:100%;padding:8px 12px;border:1px solid rgba(19,34,56,.15);border-radius:8px;font:inherit;font-size:13px;">
                                    <div style="font-size:12px;color:#78350f;margin-top:4px;">
                                        Generate this from the firm owner's or admin's own Lawcus account — the
                                        token is tied to whoever created it, so it should be theirs, not a
                                        general staff account.
                                    </div>
                                </div>
                                <button type="submit" class="button primary" style="flex-shrink:0;">Save token</button>
                            </form>
                        @endif
                    </div>
                @endif

                {{-- Default Account (QB) --}}
                @if ($provider === 'quickbooks' && $connection && $client)
                    <div class="cc-card">
                        <div class="cc-card-title">Default Deposit Account</div>
                        <div class="cc-card-desc">Chart of accounts entry where collected payments are deposited in
                            QuickBooks.</div>
                        @if ($client->qb_default_account_name)
                            <div style="font-size:13px;font-weight:600;color:#1a1a2e;margin-bottom:12px;">
                                Currently: {{ $client->qb_default_account_name }}
                            </div>
                        @endif
                        @error('qb_default_account_id')
                            <p style="font-size:12px;color:#dc2626;margin-bottom:8px;">{{ $message }}</p>
                        @enderror
                        @if (!empty($qb_account_load_error))
                            <div class="cc-notice error">{{ $qb_account_load_error }}</div>
                        @elseif(!empty($qb_accounts))
                            <form method="POST" action="{{ route('inbound.quickbooks.default-account') }}">
                                @csrf
                                <input type="hidden" name="pms_client_id" value="{{ $client->pms_client_id }}">
                                <div class="cc-field">
                                    <label>Select account</label>
                                    <select name="qb_default_account_id" required>
                                        <option value="">Choose from chart of accounts…</option>
                                        @foreach ($qb_accounts as $account)
                                            <option value="{{ $account['account_id'] }}" @selected((string) $client->qb_default_account_id === (string) $account['account_id'])>
                                                {{ $account['account_name'] }}{{ $account['account_type'] ? ' (' . $account['account_type'] . ')' : '' }}
                                            </option>
                                        @endforeach
                                    </select>
                                </div>
                                <button type="submit" class="button primary" style="font-size:13px;">Save
                                    account</button>
                            </form>
                        @else
                            <div class="cc-notice error">No accounts returned from QuickBooks. Reconnect or verify the
                                connected user has access.</div>
                        @endif
                    </div>
                @endif

                {{-- Contact fields written after each payment (Zoho CRM) --}}
                @if ($provider === 'zohocrm' && $client && $connection)
                    @include('inbound::clients.partials.zohocrm-contact-fields')
                    @include('inbound::clients.partials.zohocrm-books-settings')
                @endif

                {{-- Subscription API credentials (Zoho CRM) --}}
                @if ($provider === 'zohocrm' && $client)
                    @include('inbound::clients.partials.subscription-credentials')
                @endif

                {{-- Default Account (Clio) --}}
                @if ($provider === 'clio' && $client && $connection)
                    <div class="cc-card">
                        @php
                            $clioAccounts = collect($clio_bank_accounts ?? []);
                            $isClioTrustAccount = fn ($a) => \Modules\Inbound\Http\Controllers\PmsIntegrationController::isClioTrustAccount($a);
                            $clioOperatingAccounts = $clioAccounts->reject($isClioTrustAccount);
                            $clioTrustAccounts = $clioAccounts->filter($isClioTrustAccount);
                            $clioDefaultIsTrust = $clioTrustAccounts->contains(fn ($a) => (string) $a['account_id'] === (string) $client->clio_default_bank_account_id);
                        @endphp
                        <div class="cc-card-title">Default Clio Bank Account</div>
                        <div class="cc-card-desc">Operating account used when recording invoice payments back to Clio. Trust Request payments use the trust account below.</div>
                        @if ($client->clio_default_bank_account_name)
                            <div style="font-size:13px;font-weight:600;color:#1a1a2e;margin-bottom:12px;">Currently:
                                {{ $client->clio_default_bank_account_name }}</div>
                        @endif
                        @if ($clioDefaultIsTrust)
                            <div class="cc-notice error" role="alert" style="margin-bottom:12px;">The default account is a trust account, so
                                regular invoice payments would be recorded into trust. Choose an operating account.</div>
                        @endif
                        @if (!empty($clio_bank_account_load_error))
                            <div class="cc-notice error">{{ $clio_bank_account_load_error }}</div>
                        @elseif(!empty($clio_bank_accounts))
                            <form method="POST" action="{{ route('inbound.clio.default-bank-account') }}">
                                @csrf
                                <input type="hidden" name="pms_client_id" value="{{ $client->pms_client_id }}">
                                <div class="cc-field">
                                    <label>Select bank account</label>
                                    <select name="clio_default_bank_account_id" required>
                                        <option value="">Choose account…</option>
                                        @foreach ($clioOperatingAccounts as $account)
                                            <option value="{{ $account['account_id'] }}" @selected((string) $client->clio_default_bank_account_id === (string) $account['account_id'])>
                                                {{ $account['account_name'] }}{{ $account['account_type'] ? ' (' . $account['account_type'] . ')' : '' }}
                                            </option>
                                        @endforeach
                                    </select>
                                </div>
                                <button type="submit" class="button primary" style="font-size:13px;">Save
                                    account</button>
                            </form>
                        @else
                            <div class="cc-notice error">No Clio bank accounts returned. Reconnect or verify the user
                                has access.</div>
                        @endif
                    </div>

                    {{-- Trust Requests (Clio) --}}
                    <div class="cc-card">
                        <div class="cc-card-title">Trust Requests</div>
                        <div class="cc-card-desc">Clio Trust Requests are paid to the IOLTA MID (Gateway Credentials, IOLTA tab) and
                            deposited to this Clio trust account on the client's matter ledger.</div>
                        @if (!empty($clio_bank_account_load_error))
                            <div class="cc-notice error">Couldn't load Clio bank accounts, so trust settings can't be changed
                                right now: {{ $clio_bank_account_load_error }}</div>
                        @else
                            <form method="POST" action="{{ route('inbound.clio.trust-settings') }}">
                                @csrf
                                <input type="hidden" name="pms_client_id" value="{{ $client->pms_client_id }}">
                                <div class="cc-field">
                                    <label for="clio-trust-account">Trust bank account</label>
                                    @if ($clioTrustAccounts->isEmpty())
                                        <div class="cc-notice error">No Clio bank account of type Trust found. Create the trust
                                            account in Clio first; until then trust payments are not recorded back.</div>
                                    @else
                                        <select id="clio-trust-account" name="clio_trust_bank_account_id">
                                            <option value="">Not set — trust payments won't be recorded</option>
                                            @foreach ($clioTrustAccounts as $account)
                                                <option value="{{ $account['account_id'] }}" @selected((string) $client->clio_trust_bank_account_id === (string) $account['account_id'])>{{ $account['account_name'] }}</option>
                                            @endforeach
                                        </select>
                                    @endif
                                </div>
                                <div class="cc-field">
                                    <input type="hidden" name="clio_send_trust_links" value="0">
                                    <label style="display:flex;align-items:center;gap:8px;font-weight:500;">
                                        <input type="checkbox" name="clio_send_trust_links" value="1" @checked($client->clio_send_trust_links)>
                                        Email payment links for Trust Requests
                                    </label>
                                    <div style="font-size:12px;color:#6b7280;margin-top:4px;">Off: Trust Requests appear in the Invoice
                                        List but no email is sent (use Resend to send one). Turn on once the trust email wording is approved.</div>
                                </div>
                                <button type="submit" class="button primary" style="font-size:13px;">Save trust settings</button>
                            </form>
                        @endif
                    </div>
                @endif

                {{-- Default Account (Lawcus) --}}
                @if ($provider === 'lawcus' && $client && $connection)
                    <div class="cc-card">
                        @php
                            $lawcusAccounts = collect($lawcus_bank_accounts ?? []);
                            $isTrustAccount = fn ($a) => strtoupper((string) ($a['account_type'] ?? '')) === 'TRUST';
                            $lawcusOperatingAccounts = $lawcusAccounts->reject($isTrustAccount);
                            $lawcusTrustAccounts = $lawcusAccounts->filter($isTrustAccount);
                            $defaultIsTrust = $lawcusTrustAccounts->contains(fn ($a) => (string) $a['account_id'] === (string) $client->lawcus_default_bank_account_id);
                        @endphp
                        <div class="cc-card-title">Default Lawcus Bank Account</div>
                        <div class="cc-card-desc">Operating account used when recording invoice payments back to Lawcus. Trust Request payments use the trust account below.</div>
                        @if ($client->lawcus_default_bank_account_name)
                            <div style="font-size:13px;font-weight:600;color:#1a1a2e;margin-bottom:12px;">Currently:
                                {{ $client->lawcus_default_bank_account_name }}</div>
                        @endif
                        @if ($defaultIsTrust)
                            <div class="cc-notice error" role="alert" style="margin-bottom:12px;">The default account is a trust account, so
                                regular invoice payments would be recorded into trust. Choose an operating account.</div>
                        @endif
                        @if (!empty($lawcus_bank_account_load_error))
                            <div class="cc-notice error">{{ $lawcus_bank_account_load_error }}</div>
                        @elseif(!empty($lawcus_bank_accounts))
                            <form method="POST" action="{{ route('inbound.lawcus.default-bank-account') }}">
                                @csrf
                                <input type="hidden" name="pms_client_id" value="{{ $client->pms_client_id }}">
                                <div class="cc-field">
                                    <label>Select bank account</label>
                                    <select name="lawcus_default_bank_account_id" required>
                                        <option value="">Choose account…</option>
                                        @foreach ($lawcusOperatingAccounts as $account)
                                            <option value="{{ $account['account_id'] }}" @selected((string) $client->lawcus_default_bank_account_id === (string) $account['account_id'])>
                                                {{ $account['account_name'] }}{{ $account['account_type'] ? ' (' . $account['account_type'] . ')' : '' }}
                                            </option>
                                        @endforeach
                                    </select>
                                </div>
                                <button type="submit" class="button primary" style="font-size:13px;">Save
                                    account</button>
                            </form>
                        @else
                            <div class="cc-notice error">No Lawcus bank accounts returned. Reconnect or verify the user
                                has access.</div>
                        @endif
                    </div>

                    {{-- Trust Requests (Lawcus) --}}
                    <div class="cc-card">
                        <div class="cc-card-title">Trust Requests</div>
                        <div class="cc-card-desc">Lawcus Trust Requests are paid to the IOLTA MID (the routing rule with fund type
                            Trust) and recorded to this Lawcus trust account.</div>
                        @if (empty($lawcus_bank_account_load_error))
                            <form method="POST" action="{{ route('inbound.lawcus.trust-settings') }}">
                                @csrf
                                <input type="hidden" name="pms_client_id" value="{{ $client->pms_client_id }}">
                                <div class="cc-field">
                                    <label for="lawcus-trust-account">Trust bank account</label>
                                    @if ($lawcusTrustAccounts->isEmpty())
                                        <div class="cc-notice error">No Lawcus account of type Trust found. Create the trust
                                            account in Lawcus first; until then trust payments are not recorded back.</div>
                                    @else
                                        <select id="lawcus-trust-account" name="lawcus_trust_bank_account_id">
                                            <option value="">Not set — trust payments won't be recorded</option>
                                            @foreach ($lawcusTrustAccounts as $account)
                                                <option value="{{ $account['account_id'] }}" @selected((string) $client->lawcus_trust_bank_account_id === (string) $account['account_id'])>{{ $account['account_name'] }}</option>
                                            @endforeach
                                        </select>
                                    @endif
                                </div>
                                <div class="cc-field">
                                    <input type="hidden" name="lawcus_send_trust_links" value="0">
                                    <label style="display:flex;align-items:center;gap:8px;font-weight:500;">
                                        <input type="checkbox" name="lawcus_send_trust_links" value="1" @checked($client->lawcus_send_trust_links)>
                                        Email payment links for Trust Requests
                                    </label>
                                    <div style="font-size:12px;color:#6b7280;margin-top:4px;">Off: Trust Requests appear in the Invoice
                                        List but no email is sent (use Resend to send one). Turn on once the trust email wording is approved.</div>
                                </div>
                                <button type="submit" class="button primary" style="font-size:13px;">Save trust settings</button>
                            </form>
                        @endif
                    </div>

                    {{-- ACH settlement notifications (Lawcus) — hidden until Paya gives us a settlement status endpoint. --}}
                    @if (app(\Modules\Outbound\Services\PayaAchStatusService::class)->isConfigured())
                    <div class="cc-card">
                        <div class="cc-card-title">ACH Settlement Notifications</div>
                        <div class="cc-card-desc">ACH (Paya) payments take a few business days to settle and can still be
                            returned by the bank. SimpHub checks Paya once a day for each pending ACH payment.</div>
                        <form method="POST" action="{{ route('inbound.lawcus.ach-settings') }}">
                            @csrf
                            <input type="hidden" name="pms_client_id" value="{{ $client->pms_client_id }}">
                            <div class="cc-field">
                                <input type="hidden" name="lawcus_ach_settlement_notify" value="0">
                                <label style="display:flex;align-items:center;gap:8px;font-weight:500;">
                                    <input type="checkbox" name="lawcus_ach_settlement_notify" value="1" @checked($client->lawcus_ach_settlement_notify)>
                                    Notify the firm when an ACH payment settles
                                </label>
                                <div style="font-size:12px;color:#6b7280;margin-top:4px;">On: the firm's payment email is sent once
                                    the payment settles, and a returned payment emails the firm to reverse it in Lawcus (IOLTA or
                                    operating). Off: the firm is emailed when the payment is submitted, as before.</div>
                            </div>
                            <button type="submit" class="button primary" style="font-size:13px;">Save ACH settings</button>
                        </form>
                    </div>
                    @endif
                @endif

                {{-- Default Account (Wave) --}}
                @if ($provider === 'wave' && $client && $connection)
                    <div class="cc-card">
                        <div class="cc-card-title">Default Wave Payment Account</div>
                        <div class="cc-card-desc">Wave account where payments are deposited after invoice settlement.
                        </div>
                        @if ($client->wave_default_account_name)
                            <div style="font-size:13px;font-weight:600;color:#1a1a2e;margin-bottom:12px;">Currently:
                                {{ $client->wave_default_account_name }}</div>
                        @endif
                        @if (!empty($wave_account_load_error))
                            <div class="cc-notice error">{{ $wave_account_load_error }}</div>
                        @elseif(!empty($wave_payment_accounts))
                            <form method="POST" action="{{ route('inbound.wave.default-account') }}">
                                @csrf
                                <input type="hidden" name="pms_client_id" value="{{ $client->pms_client_id }}">
                                <div class="cc-field">
                                    <label>Select payment account</label>
                                    <select name="wave_default_account_id" required>
                                        <option value="">Choose account…</option>
                                        @foreach ($wave_payment_accounts as $account)
                                            <option value="{{ $account['account_id'] }}" @selected((string) $client->wave_default_account_id === (string) $account['account_id'])>
                                                {{ $account['account_name'] }}{{ $account['account_type'] ? ' (' . $account['account_type'] . ')' : '' }}
                                            </option>
                                        @endforeach
                                    </select>
                                </div>
                                <button type="submit" class="button primary" style="font-size:13px;">Save
                                    account</button>
                            </form>
                        @else
                            <div class="cc-notice error">No Wave accounts returned. Reconnect or verify the user has
                                access.</div>
                        @endif
                    </div>
                @endif

                {{-- Default Account (Zoho) --}}
                @if ($provider === 'zoho' && $client && $connection)
                    <div class="cc-card">
                        <div class="cc-card-title">Default Zoho Deposit Account</div>
                        <div class="cc-card-desc">Zoho Books account where payments are recorded after settlement.
                        </div>
                        @if ($client->zoho_default_account_name)
                            <div style="font-size:13px;font-weight:600;color:#1a1a2e;margin-bottom:12px;">Currently:
                                {{ $client->zoho_default_account_name }}</div>
                        @endif
                        @if (!empty($zoho_account_load_error))
                            <div class="cc-notice error">{{ $zoho_account_load_error }}</div>
                        @elseif(!empty($zoho_payment_accounts))
                            <form method="POST" action="{{ route('inbound.zoho.default-account') }}">
                                @csrf
                                <input type="hidden" name="pms_client_id" value="{{ $client->pms_client_id }}">
                                <div class="cc-field">
                                    <label>Select deposit account</label>
                                    <select name="zoho_default_account_id" required>
                                        <option value="">Choose account…</option>
                                        @foreach ($zoho_payment_accounts as $account)
                                            <option value="{{ $account['account_id'] }}" @selected((string) $client->zoho_default_account_id === (string) $account['account_id'])>
                                                {{ $account['account_name'] }}
                                                ({{ $account['account_type'] ?: 'Account' }})
                                            </option>
                                        @endforeach
                                    </select>
                                </div>
                                <button type="submit" class="button primary" style="font-size:13px;">Save
                                    account</button>
                            </form>
                        @else
                            <div class="cc-notice error">No Zoho accounts returned. Reconnect or verify the user has
                                access.</div>
                        @endif
                    </div>
                @endif


                {{-- QB Surcharge Split (toggle + account selector) --}}
                @if ($provider === 'quickbooks' && $connection && $client)
                    <div class="cc-card">
                        {{-- Toggle row --}}
                        <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;">
                            <div>
                                <div class="cc-card-title" style="margin-bottom:2px;">Surcharge Income Account</div>
                                <div class="cc-card-desc" style="margin:0;">
                                    Payments always settle the invoice at its face value. On: the surcharge is also
                                    posted to the income account below. Off: the surcharge isn't recorded in QuickBooks.
                                    Leave off for dual pricing, where the processor keeps the surcharge.
                                </div>
                            </div>
                            <form method="POST" action="{{ route('inbound.quickbooks.surcharge-toggle') }}"
                                id="qb-surcharge-toggle-form">
                                @csrf
                                <input type="hidden" name="pms_client_id" value="{{ $client->pms_client_id }}">
                                <input type="hidden" name="qb_surcharge_enabled" id="qb-surcharge-enabled-val"
                                    value="{{ $client->qb_surcharge_enabled ? '1' : '0' }}">
                                <button type="button" onclick="qbSurchargeToggle()" id="qb-surcharge-btn"
                                    class="button {{ $client->qb_surcharge_enabled ? 'primary' : 'secondary' }}"
                                    style="white-space:nowrap;font-size:13px;min-width:72px;">
                                    {{ $client->qb_surcharge_enabled ? 'ON' : 'OFF' }}
                                </button>
                            </form>
                        </div>

                        {{-- Account selector — only when toggle is ON --}}
                        @if ($client->qb_surcharge_enabled)
                            <div style="margin-top:16px;border-top:1px solid var(--cc-border);padding-top:16px;">
                                @if ($client->qb_surcharge_account_name)
                                    <div style="font-size:13px;font-weight:600;color:#1a1a2e;margin-bottom:12px;">
                                        Currently: {{ $client->qb_surcharge_account_name }}
                                    </div>
                                @endif
                                @error('qb_surcharge_account_id')
                                    <p style="font-size:12px;color:#dc2626;margin-bottom:8px;">{{ $message }}</p>
                                @enderror
                                @if (!empty($qb_account_load_error))
                                    <div class="cc-notice error">{{ $qb_account_load_error }}</div>
                                @elseif(!empty($qb_income_accounts))
                                    <form method="POST"
                                        action="{{ route('inbound.quickbooks.surcharge-account') }}">
                                        @csrf
                                        <input type="hidden" name="pms_client_id"
                                            value="{{ $client->pms_client_id }}">
                                        <div class="cc-field">
                                            <label>Select income account</label>
                                            <select name="qb_surcharge_account_id" required>
                                                <option value="">Choose from income accounts…</option>
                                                @foreach ($qb_income_accounts as $account)
                                                    <option value="{{ $account['account_id'] }}"
                                                        @selected((string) $client->qb_surcharge_account_id === (string) $account['account_id'])>
                                                        {{ $account['account_name'] }}{{ $account['account_type'] ? ' (' . $account['account_type'] . ')' : '' }}
                                                    </option>
                                                @endforeach
                                            </select>
                                        </div>
                                        <button type="submit" class="button primary" style="font-size:13px;">Save
                                            account</button>
                                    </form>
                                @else
                                    <div class="cc-notice error">No income accounts returned from QuickBooks. Reconnect
                                        or verify the connected user has access.</div>
                                @endif
                            </div>
                        @endif
                    </div>

                    {{-- Payment-link PDF mode --}}
                    @php
                        $qbEmailConfig = $client->emailConfiguration;
                        $qbPdfMode = ($qbEmailConfig && ! $qbEmailConfig->attach_pdf)
                            ? 'disabled'
                            : ($client->qb_use_native_pdf ? 'native' : 'simphub');
                    @endphp
                    <div class="cc-card">
                        <div class="cc-card-title" style="margin-bottom:2px;">Payment-Link PDF</div>
                        <div class="cc-card-desc" style="margin:0 0 12px;">
                            Whether a PDF is attached to the payment-link email at all, and if so, whether
                            it's QuickBooks' own invoice export or the PDF SimpHub generates from the invoice
                            data.
                        </div>
                        <form method="POST" action="{{ route('inbound.quickbooks.pdf-mode') }}"
                            id="qb-pdf-mode-form">
                            @csrf
                            <input type="hidden" name="pms_client_id" value="{{ $client->pms_client_id }}">
                            <input type="hidden" name="qb_pdf_mode" id="qb-pdf-mode-val" value="{{ $qbPdfMode }}">
                            <div
                                style="display:inline-flex;border:1px solid rgba(19,34,56,.15);border-radius:8px;overflow:hidden;font-size:12px;font-weight:700;">
                                <button type="button" id="qb-pdf-mode-disabled" onclick="qbPdfModeSet('disabled')"
                                    style="padding:6px 14px;border:none;cursor:pointer;font-family:inherit;{{ $qbPdfMode === 'disabled' ? 'background:#132238;color:#fff;' : 'background:#fff;color:#9ca3af;' }}">Disabled</button>
                                <button type="button" id="qb-pdf-mode-native" onclick="qbPdfModeSet('native')"
                                    style="padding:6px 14px;border:none;border-left:1px solid rgba(19,34,56,.15);cursor:pointer;font-family:inherit;{{ $qbPdfMode === 'native' ? 'background:#132238;color:#fff;' : 'background:#fff;color:#9ca3af;' }}">QB PDF</button>
                                <button type="button" id="qb-pdf-mode-simphub" onclick="qbPdfModeSet('simphub')"
                                    style="padding:6px 14px;border:none;border-left:1px solid rgba(19,34,56,.15);cursor:pointer;font-family:inherit;{{ $qbPdfMode === 'simphub' ? 'background:#132238;color:#fff;' : 'background:#fff;color:#9ca3af;' }}">SimpHub PDF</button>
                            </div>
                        </form>
                        <script>
                            function qbPdfModeSet(mode) {
                                document.getElementById('qb-pdf-mode-val').value = mode;
                                ['disabled', 'native', 'simphub'].forEach(function(m) {
                                    var btn = document.getElementById('qb-pdf-mode-' + m);
                                    var on = m === mode;
                                    btn.style.background = on ? '#132238' : '#fff';
                                    btn.style.color = on ? '#fff' : '#9ca3af';
                                });
                                document.getElementById('qb-pdf-mode-form').submit();
                            }
                        </script>
                    </div>
                @endif

                {{-- Wave Surcharge Split (toggle + account selector) --}}
                @if ($provider === 'wave' && $connection && $client)
                    <div class="cc-card">
                        {{-- Toggle row --}}
                        <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;">
                            <div>
                                <div class="cc-card-title" style="margin-bottom:2px;">Surcharge Income Account</div>
                                <div class="cc-card-desc" style="margin:0;">
                                    Payments always settle the invoice at its face value. On: the surcharge is also
                                    posted to the income account below. Off: the surcharge isn't recorded in Wave.
                                    Leave off for dual pricing, where the processor keeps the surcharge.
                                </div>
                            </div>
                            <form method="POST" action="{{ route('inbound.wave.surcharge-toggle') }}"
                                id="wave-surcharge-toggle-form">
                                @csrf
                                <input type="hidden" name="pms_client_id" value="{{ $client->pms_client_id }}">
                                <input type="hidden" name="wave_surcharge_enabled" id="wave-surcharge-enabled-val"
                                    value="{{ $client->wave_surcharge_enabled ? '1' : '0' }}">
                                <button type="button" onclick="waveSurchargeToggle()" id="wave-surcharge-btn"
                                    class="button {{ $client->wave_surcharge_enabled ? 'primary' : 'secondary' }}"
                                    style="white-space:nowrap;font-size:13px;min-width:72px;">
                                    {{ $client->wave_surcharge_enabled ? 'ON' : 'OFF' }}
                                </button>
                            </form>
                        </div>

                        {{-- Account selector — only when toggle is ON --}}
                        @if ($client->wave_surcharge_enabled)
                            <div style="margin-top:16px;border-top:1px solid var(--cc-border);padding-top:16px;">
                                @if ($client->wave_surcharge_account_name)
                                    <div style="font-size:13px;font-weight:600;color:#1a1a2e;margin-bottom:12px;">
                                        Currently: {{ $client->wave_surcharge_account_name }}
                                    </div>
                                @endif
                                @error('wave_surcharge_account_id')
                                    <p style="font-size:12px;color:#dc2626;margin-bottom:8px;">{{ $message }}</p>
                                @enderror
                                @if (!empty($wave_account_load_error))
                                    <div class="cc-notice error">{{ $wave_account_load_error }}</div>
                                @elseif(!empty($wave_income_accounts))
                                    <form method="POST" action="{{ route('inbound.wave.surcharge-account') }}">
                                        @csrf
                                        <input type="hidden" name="pms_client_id"
                                            value="{{ $client->pms_client_id }}">
                                        <div class="cc-field">
                                            <label>Select income account</label>
                                            <select name="wave_surcharge_account_id" required>
                                                <option value="">Choose from income accounts…</option>
                                                @foreach ($wave_income_accounts as $account)
                                                    <option value="{{ $account['account_id'] }}"
                                                        @selected((string) $client->wave_surcharge_account_id === (string) $account['account_id'])>
                                                        {{ $account['account_name'] }}{{ $account['account_type'] ? ' (' . $account['account_type'] . ')' : '' }}
                                                    </option>
                                                @endforeach
                                            </select>
                                        </div>
                                        <button type="submit" class="button primary" style="font-size:13px;">Save
                                            account</button>
                                    </form>
                                @else
                                    <div class="cc-notice error">No income accounts returned from Wave. Reconnect
                                        or verify the connected user has access.</div>
                                @endif
                            </div>
                        @endif
                    </div>

                    <script>
                        function waveSurchargeToggle() {
                            var inp = document.getElementById('wave-surcharge-enabled-val');
                            var btn = document.getElementById('wave-surcharge-btn');
                            var current = inp.value === '1';
                            var next = !current;
                            inp.value = next ? '1' : '0';
                            btn.textContent = next ? 'ON' : 'OFF';
                            btn.className = next ? 'button primary' : 'button secondary';
                            document.getElementById('wave-surcharge-toggle-form').submit();
                        }
                    </script>
                @endif

                {{-- Auto-Resend on Invoice Change --}}
                @if (in_array($provider, ['quickbooks', 'clio', 'zoho', 'wave', 'lawcus', 'jobtread'], true) && $connection && $client)
                    <div class="cc-card">
                        <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;">
                            <div>
                                <div class="cc-card-title" style="margin-bottom:2px;">Auto-Resend Payment Link on
                                    Invoice Change</div>
                                <div class="cc-card-desc" style="margin:0;">
                                    When enabled, the payment link email is automatically re-sent whenever
                                    {{ $providerLabel ?? ucfirst($provider) }} reports the invoice was updated.
                                </div>
                            </div>
                            <form method="POST" action="{{ route('inbound.' . $provider . '.auto-resend-toggle') }}"
                                id="qb-auto-resend-toggle-form">
                                @csrf
                                <input type="hidden" name="pms_client_id" value="{{ $client->pms_client_id }}">
                                <input type="hidden" name="auto_resend_on_change" id="qb-auto-resend-val"
                                    value="{{ $client->auto_resend_on_change ? '1' : '0' }}">
                                <button type="button" onclick="qbAutoResendToggle()" id="qb-auto-resend-btn"
                                    class="button {{ $client->auto_resend_on_change ? 'primary' : 'secondary' }}"
                                    style="white-space:nowrap;font-size:13px;min-width:72px;">
                                    {{ $client->auto_resend_on_change ? 'ON' : 'OFF' }}
                                </button>
                            </form>
                        </div>
                    </div>

                    <script>
                        function qbAutoResendToggle() {
                            var inp = document.getElementById('qb-auto-resend-val');
                            var btn = document.getElementById('qb-auto-resend-btn');
                            var next = inp.value !== '1';
                            inp.value = next ? '1' : '0';
                            btn.textContent = next ? 'ON' : 'OFF';
                            btn.className = next ? 'button primary' : 'button secondary';
                            document.getElementById('qb-auto-resend-toggle-form').submit();
                        }
                    </script>
                @endif


                {{-- Zoho webhook auto-setup result --}}
                @if ($provider === 'zoho' && $connection && ($webhook_auto_setup_status ?? null))
                    <div class="cc-card"
                        style="{{ $webhook_auto_setup_status === 'success' ? 'background:#f0fdf4;border-color:#bbf7d0;' : 'background:#fef2f2;border-color:#fecaca;' }}">
                        @if ($webhook_auto_setup_status === 'success')
                            <div class="cc-card-title" style="color:#15803d;">&#10003; Webhook configured
                                automatically</div>
                            <div style="font-size:13px;color:#166534;margin-top:4px;">
                                Zoho Books will notify this middleware when invoices are created.
                                @if (!empty($webhook_id))
                                    · Webhook <code>{{ $webhook_id }}</code>
                                @endif
                                @if (!empty($workflow_id))
                                    · Workflow <code>{{ $workflow_id }}</code>
                                @endif
                            </div>
                        @else
                            <div class="cc-card-title" style="color:#dc2626;">Automatic webhook setup failed</div>
                            @if (!empty($webhook_auto_setup_error))
                                <div style="font-size:13px;color:#991b1b;margin-top:4px;">
                                    {{ $webhook_auto_setup_error }}</div>
                            @endif
                            <div style="font-size:13px;color:#7f1d1d;margin-top:4px;">Reconnect Zoho to retry, or
                                configure the webhook manually in the Webhooks tab.</div>
                        @endif
                    </div>
                @endif

                {{-- Wave integration info --}}
                @if ($provider === 'wave')
                    {{-- <div class="cc-card">
                        <div class="cc-card-title">How Wave Integration Works</div>
                        <div class="cc-card-desc">End-to-end flow from invoice approval to payment recording.</div>
                        <div
                            style="margin-bottom:16px;border-radius:8px;overflow:hidden;border:1px solid var(--cc-border);">
                            <div style="position:relative;padding-bottom:56.25%;height:0;">
                                <iframe src="https://www.loom.com/embed/22e129965ac649dcbe440078e3b4cbed"
                                    frameborder="0" allowfullscreen
                                    style="position:absolute;top:0;left:0;width:100%;height:100%;"></iframe>
                            </div>
                        </div>
                        <div
                            style="background:var(--cc-info-bg,#eff6ff);border:1px solid var(--cc-info-border,#bfdbfe);border-radius:8px;padding:12px 14px;font-size:13px;color:#1e40af;line-height:1.6;margin-bottom:12px;">
                            <strong style="display:block;margin-bottom:4px;">Payment flow</strong>
                            <ol style="margin:0 0 0 16px;padding:0;">
                                <li>Approve invoice in Wave → Wave fires <code
                                        style="background:#dbeafe;padding:1px 4px;border-radius:3px;">invoice.approved</code>
                                    to this middleware.</li>
                                <li>Middleware creates a payment session and emails a payment link.</li>
                                <li>Customer pays → middleware records it in Wave as <strong>Paid</strong>.</li>
                            </ol>
                        </div>
                        <div
                            style="background:#fff7ed;border:1px solid #fed7aa;border-radius:8px;padding:12px 14px;font-size:13px;color:#9a3412;line-height:1.6;">
                            <strong style="display:block;margin-bottom:4px;">Action needed for auto-resend / auto-disable on invoice changes</strong>
                            Wave's webhook topics are configured once for this app in Wave's own Developer Dashboard,
                            not per client here. To have the payment link automatically re-sent when an invoice is
                            edited, or disabled when it's deleted, the update and delete invoice topics must also be
                            enabled there (only <code style="background:#ffedd5;padding:1px 4px;border-radius:3px;">invoice.approved</code>
                            is enabled today).
                        </div>
                    </div> --}}
                @endif


                {{-- Company Logo --}}
                <x-inbound::client-settings-card :client="$client" :available-gateways="[]" :show-left-col="false" :show-gateways="false"
                    :show-fees="false" :show-logo="true" :compact="true" />

                <x-inbound::notification-settings-form :client="$client" :form-action="route('inbound.clients.update-notification-settings', $client->pms_client_id)" />

                {{-- Payment Reminders — applies uniformly across all PMS providers --}}
                <div class="cc-card">
                    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:4px;">
                        <div class="cc-card-title">Payment Reminders</div>
                    </div>
                    <div class="cc-card-desc">Automatically re-send the payment link on a schedule while the
                        invoice is still unpaid.</div>

                    <form method="POST"
                        action="{{ route('inbound.clients.update-reminder-settings', $client->pms_client_id) }}"
                        id="reminders-form">
                        @csrf
                        <div
                            style="display:flex;align-items:center;justify-content:space-between;padding:10px 14px;background:#f8f9fb;border:1px solid rgba(19,34,56,.08);border-radius:10px;margin:14px 0;">
                            <div style="font-size:14px;font-weight:600;color:var(--cc-text);">Enable Payment Reminders
                            </div>
                            <div
                                style="display:flex;border:1px solid rgba(19,34,56,.15);border-radius:8px;overflow:hidden;font-size:12px;font-weight:700;">
                                <input type="hidden" name="reminders_enabled" id="reminders-enabled-val"
                                    value="{{ $client->reminders_enabled ? '1' : '0' }}">
                                <button type="button" id="reminders-on" onclick="remindersToggle(true)"
                                    style="padding:5px 14px;border:none;cursor:pointer;font-family:inherit;{{ $client->reminders_enabled ? 'background:#132238;color:#fff;' : 'background:#fff;color:#9ca3af;' }}">ON</button>
                                <button type="button" id="reminders-off" onclick="remindersToggle(false)"
                                    style="padding:5px 14px;border:none;border-left:1px solid rgba(19,34,56,.15);cursor:pointer;font-family:inherit;{{ $client->reminders_enabled ? 'background:#fff;color:#9ca3af;' : 'background:#f1f5f9;color:#374151;' }}">OFF</button>
                            </div>
                        </div>

                        <div id="reminders-section" style="{{ $client->reminders_enabled ? '' : 'display:none;' }}">
                            <div class="cc-field" style="margin-bottom:14px;">
                                <label>Reminder Schedule (days after the first payment email, comma-separated)</label>
                                <input type="text" name="reminder_schedule_days_raw" id="reminder-schedule-input"
                                    value="{{ old('reminder_schedule_days_raw', implode(',', $client->reminderScheduleDays())) }}"
                                    placeholder="3,7,14,30,45">
                                @error('reminder_schedule_days')
                                    <p style="font-size:12px;color:#dc2626;margin-top:3px;">{{ $message }}</p>
                                @enderror
                                <div style="font-size:12px;color:var(--cc-text-3);margin-top:3px;">Must be ascending,
                                    unique, 1-365 each, up to 10 steps. Leave default to use the system schedule.</div>
                            </div>

                            <div class="cc-field" style="margin-bottom:14px;">
                                <label>Reminder Email Subject</label>
                                <input type="text" name="reminder_subject_template"
                                    value="{{ old('reminder_subject_template', $client->reminder_subject_template ?? 'Reminder: Invoice {invoice_number} is awaiting payment') }}">
                            </div>

                            <div style="font-size:12px;color:var(--cc-text-2);margin-bottom:14px;">Reminders are sent
                                only while the invoice is unpaid. They stop automatically when the invoice is paid,
                                voided, or deleted.</div>
                        </div>

                        <button type="submit" class="button primary" style="font-size:13px;">Save reminder
                            settings</button>
                    </form>
                </div>

                <script>
                    function remindersToggle(on) {
                        document.getElementById('reminders-enabled-val').value = on ? '1' : '0';
                        document.getElementById('reminders-on').style.background = on ? '#132238' : '#fff';
                        document.getElementById('reminders-on').style.color = on ? '#fff' : '#9ca3af';
                        document.getElementById('reminders-off').style.background = on ? '#fff' : '#f1f5f9';
                        document.getElementById('reminders-off').style.color = on ? '#9ca3af' : '#374151';
                        document.getElementById('reminders-section').style.display = on ? '' : 'none';
                        var input = document.getElementById('reminder-schedule-input');
                        if (on && input.value.trim() === '') input.value = '3,7,14,30,45';
                    }

                    (function() {
                        var form = document.getElementById('reminders-form');
                        if (!form) return;
                        form.addEventListener('submit', function(e) {
                            var enabled = document.getElementById('reminders-enabled-val').value === '1';
                            var hidden = form.querySelectorAll('input[name="reminder_schedule_days[]"]');
                            hidden.forEach(function(el) {
                                el.remove();
                            });
                            if (!enabled) return;

                            var raw = document.getElementById('reminder-schedule-input').value.trim();
                            var days = raw.split(',').map(function(s) {
                                return parseInt(s.trim(), 10);
                            }).filter(function(n) {
                                return !isNaN(n);
                            });
                            var sorted = days.slice().sort(function(a, b) {
                                return a - b;
                            });
                            var unique = Array.from(new Set(days));

                            if (days.length === 0 || days.length > 10 || JSON.stringify(days) !== JSON.stringify(sorted) ||
                                unique.length !== days.length) {
                                e.preventDefault();
                                alert('Cadence days must be unique, ascending, and at most 10 steps.');
                                return;
                            }

                            days.forEach(function(day) {
                                var input = document.createElement('input');
                                input.type = 'hidden';
                                input.name = 'reminder_schedule_days[]';
                                input.value = day;
                                form.appendChild(input);
                            });
                        });
                    })();
                </script>

            </div>{{-- end cc-panel-connection --}}

            {{-- ── Gateways tab ── --}}
            @if ($provider === 'zohocrm')
                {{-- ── Subscriptions tab (Zoho CRM) ── --}}
                <div id="cc-panel-subscriptions" class="cc-tab-panel">
                    @include('inbound::clients.partials.subscriptions-tab')
                </div>
            @endif

            <div id="cc-panel-gateways" class="cc-tab-panel">
                <x-inbound::client-settings-card :client="$client" :available-gateways="$availableGateways" :show-left-col="false"
                    :show-fees="false" :show-logo="false" :compact="true" />
            </div>

            {{-- ── Fee Configuration tab ── --}}
            <div id="cc-panel-fees" class="cc-tab-panel">
                <div class="cc-card">
                    <div class="cc-card-title">Processing Fee Configuration</div>
                    <div class="cc-card-desc">Configure processing fees passed to customers at checkout.</div>
                    <x-inbound::fee-config-form :client="$client" :form-action="route('inbound.clients.update-fees', $client->pms_client_id)" btn-class="button primary"
                        :features="$features" />
                </div>

                {{-- ── Per-Invoice Fee Override + Multi-MID (QuickBooks and Clio) ── --}}
                @if (in_array($provider, ['quickbooks', 'clio'], true) && $client)
                    @php
                        $isClio = $provider === 'clio';
                        $midRoutes = \Modules\Inbound\Models\ClientMidRoute::where('client_id', $client->id)
                            ->get()
                            ->keyBy(fn($r) => $r->fund_type . '_' . $r->route_type . '_' . $r->gateway);
                        // Clio Trust Requests get their own (IOLTA) routes.
                        $midFundTypes = $isClio ? ['OPERATING', 'TRUST'] : ['OPERATING'];
                        $pausedGateways = array_map('strtolower', $client->paused_payment_gateways ?? []);
                        $clientGateways = array_values(
                            array_diff(
                                array_map('strtolower', $client->allowed_payment_gateways ?? []),
                                $pausedGateways,
                            ),
                        );
                        $gwCredsAll = (array) ($client->gateway_credentials ?? []);
                    @endphp

                    {{-- Per-Invoice Fee Override --}}
                    @php
                        $ovrLockedByRts = ! $isClio && $client->qb_fee_override_enabled
                            && \Modules\Inbound\Services\QbReadyToSend::dependsOnOverrideField($client);
                    @endphp
                    <div class="cc-card" id="qb-override-card">
                        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:4px;">
                            <div class="cc-card-title">Per-Invoice Fee Override</div>
                            <button type="button" onclick="toggleCollapse('qb-override-body','qb-override-chev')"
                                style="background:none;border:none;cursor:pointer;font-size:12px;color:var(--cc-text-2);display:flex;align-items:center;gap:4px;">
                                <span id="qb-override-chev">&#9660;</span>
                            </button>
                        </div>
                        <div class="cc-card-desc">
                            @if ($isClio)
                                Allow individual Clio bills and Trust Requests to override the client-level
                                fee setting using a Yes/No custom field on the bill's matter.
                            @else
                                Allow individual QuickBooks invoices to override the client-level fee
                                setting using a custom Yes/No field.
                            @endif
                        </div>

                        <div id="qb-override-body">
                            <form method="POST"
                                action="{{ route('inbound.clients.update-qb-settings', $client->pms_client_id) }}">
                                @csrf
                                <input type="hidden" name="qb_multi_mid_enabled"
                                    value="{{ $client->qb_multi_mid_enabled ? '1' : '0' }}">

                                {{-- Enable toggle --}}
                                <div
                                    style="display:flex;align-items:center;justify-content:space-between;padding:10px 14px;background:#f8f9fb;border:1px solid rgba(19,34,56,.08);border-radius:10px;margin-bottom:14px;">
                                    <div>
                                        <div style="font-size:14px;font-weight:600;color:var(--cc-text);">Enable
                                            Per-Invoice Override</div>
                                        <div style="font-size:12px;color:var(--cc-text-2);margin-top:1px;">
                                            {{ $isClio ? 'Read a Clio matter custom field on each bill' : 'Read a QB custom field on each invoice' }}
                                            to override the fee setting.</div>
                                    </div>
                                    <div
                                        style="display:flex;border:1px solid rgba(19,34,56,.15);border-radius:8px;overflow:hidden;font-size:12px;font-weight:700;">
                                        <input type="hidden" name="qb_fee_override_enabled" id="qb-override-val"
                                            value="{{ $client->qb_fee_override_enabled ? '1' : '0' }}">
                                        <button type="button" id="qb-ovr-on"
                                            onclick="qbToggle('qb-override-val','qb-ovr-on','qb-ovr-off',true,'qb-ovr-section')"
                                            style="padding:5px 14px;border:none;cursor:pointer;font-family:inherit;{{ $client->qb_fee_override_enabled ? 'background:#132238;color:#fff;' : 'background:#fff;color:#9ca3af;' }}">ON</button>
                                        <button type="button" id="qb-ovr-off"
                                            onclick="qbToggle('qb-override-val','qb-ovr-on','qb-ovr-off',false,'qb-ovr-section')"
                                            @disabled($ovrLockedByRts)
                                            @if ($ovrLockedByRts) aria-describedby="qb-ovr-rts-lock" @endif
                                            style="padding:5px 14px;border:none;border-left:1px solid rgba(19,34,56,.15);cursor:{{ $ovrLockedByRts ? 'not-allowed' : 'pointer' }};font-family:inherit;{{ $client->qb_fee_override_enabled ? 'background:#fff;color:#9ca3af;' : 'background:#f1f5f9;color:#374151;' }}">OFF</button>
                                    </div>
                                </div>

                                @if ($ovrLockedByRts)
                                    <div id="qb-ovr-rts-lock"
                                        style="padding:10px 14px;background:#fffbeb;border:1px solid #fde68a;border-radius:var(--cc-r-md);font-size:13px;color:#92400e;margin-bottom:14px;">
                                        Trigger-Send (in Ready to Send? below) uses this field, so it can't be turned off.
                                        To turn it off, first give Trigger-Send its own field name or switch to another mode.
                                    </div>
                                @endif

                                {{-- Field name + mapping (shown when override is ON) --}}
                                <div id="qb-ovr-section"
                                    style="{{ $client->qb_fee_override_enabled ? '' : 'display:none;' }}">
                                    <div class="cc-field" style="margin-bottom:14px;">
                                        <label>{{ $isClio ? 'Clio Custom Field Name' : 'QBO Custom Field Name' }}</label>
                                        <input type="text" name="qb_fee_override_field"
                                            value="{{ old('qb_fee_override_field', $client->qb_fee_override_field ?? 'Cash Discount') }}"
                                            placeholder="e.g. Fee Override">
                                        <div style="font-size:12px;color:var(--cc-text-3);margin-top:3px;">
                                            @if ($isClio)
                                                Must match the exact name of the Matter custom field in Clio (a
                                                Contact custom field of the same name is used when the matter's is
                                                blank).
                                            @else
                                                Must match the exact custom field name on the QuickBooks invoice
                                                template.
                                            @endif
                                        </div>
                                    </div>

                                    {{-- What a blank field means --}}
                                    @php
                                        $qbBlankDefault = old('qb_fee_override_blank_default', $client->qb_fee_override_blank_default ?? 'absorb');
                                        // Trigger-Send sharing this field holds blank invoices, so the choice
                                        // rarely applies; greyed out, but still selectable.
                                        $qbBlankHeld = ! $isClio && \Modules\Inbound\Services\QbReadyToSend::sharesOverrideField($client);
                                    @endphp
                                    <fieldset class="cc-field"
                                        style="margin-bottom:14px;border:none;padding:0;{{ $qbBlankHeld ? 'opacity:.55;' : '' }}"
                                        @if ($qbBlankHeld) aria-describedby="qb-blank-held-note" @endif>
                                        <legend style="font-size:13px;font-weight:600;color:var(--cc-text);margin-bottom:6px;">
                                            When the field is blank</legend>
                                        <label style="display:flex;align-items:center;gap:8px;font-size:13px;margin-bottom:6px;cursor:pointer;">
                                            <input type="radio" name="qb_fee_override_blank_default" value="absorb"
                                                @checked($qbBlankDefault !== 'pass')>
                                            Merchant absorbs fees (same as "No")
                                        </label>
                                        <label style="display:flex;align-items:center;gap:8px;font-size:13px;cursor:pointer;">
                                            <input type="radio" name="qb_fee_override_blank_default" value="pass"
                                                @checked($qbBlankDefault === 'pass')>
                                            Pass fees to customer (same as "Yes")
                                        </label>
                                        <div style="font-size:12px;color:var(--cc-text-3);margin-top:6px;">
                                            Set "No" on {{ $isClio ? 'a matter or contact' : 'an invoice or customer' }} to absorb the fee for them. Changing this
                                            applies straight away to every unpaid invoice whose field is blank, including
                                            payment links already sent.</div>
                                        @if ($qbBlankHeld)
                                            <div id="qb-blank-held-note" style="font-size:12px;color:var(--cc-text-2);margin-top:6px;">
                                                Ready to Send? Trigger-Send uses this field, so invoices with it blank are held and
                                                not sent. This only applies to one sent with the Send button on the Invoice List tab.</div>
                                        @endif
                                    </fieldset>

                                    @if ($isClio)
                                    {{-- How to set up the custom field in Clio --}}
                                    <div
                                        style="padding:12px 14px;background:#eff6ff;border:1px solid #bfdbfe;border-radius:var(--cc-r-md);margin-bottom:14px;">
                                        <div style="font-size:13px;color:#1e40af;line-height:1.6;">
                                            <strong>Set up the custom field in Clio</strong>
                                            (Settings &rarr; Custom Fields &rarr; Matters &rarr; Add) with the name
                                            above, as a Text Line, a Picklist with "Yes" and "No" options, or a
                                            Checkbox (checked = Yes). The value is read when the bill syncs, so
                                            change the matter before the bill is approved or edit the bill afterwards.
                                        </div>
                                    </div>
                                    @else
                                    {{-- How to set up the custom field in QuickBooks --}}
                                    <div
                                        style="padding:12px 14px;background:#eff6ff;border:1px solid #bfdbfe;border-radius:var(--cc-r-md);margin-bottom:14px;">
                                        <div style="font-size:13px;color:#1e40af;line-height:1.6;">
                                            <strong>This only works if the custom field is set up exactly this way in
                                                QuickBooks</strong>
                                            (Settings &rarr; Custom fields &rarr; Add field) &mdash; otherwise the
                                            override is silently ignored.
                                            <a href="javascript:void(0)"
                                                onclick="document.getElementById('qbCustomFieldSetupModal').style.display='flex'"
                                                style="color:#1e40af;font-weight:700;text-decoration:underline;white-space:nowrap;">View
                                                setup screenshot &rarr;</a>
                                        </div>
                                    </div>

                                    {{-- QB Custom Field Setup Screenshot Modal --}}
                                    <div id="qbCustomFieldSetupModal" class="cc-preview-overlay"
                                        onclick="if(event.target === this) this.style.display='none';">
                                        <div class="cc-preview-modal">
                                            <div class="cc-preview-header">
                                                <div class="cc-preview-title">QuickBooks Custom Field Setup</div>
                                                <button type="button" class="cc-preview-close"
                                                    onclick="document.getElementById('qbCustomFieldSetupModal').style.display='none'">✕</button>
                                            </div>
                                            <div class="cc-preview-body">
                                                <img src="{{ asset('images/qb-custom-field-setup.png') }}"
                                                    alt="QuickBooks Add custom field dialog: Name matching the field above, Data type = Text and number, Category = Transaction, Invoice checked under Select forms"
                                                    style="max-width:100%;height:auto;border-radius:6px;display:block;">
                                            </div>
                                        </div>
                                    </div>
                                    @endif

                                    {{-- Field mapping table --}}
                                    <div style="margin-bottom:14px;">
                                        <div
                                            style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:var(--cc-text-2);margin-bottom:8px;">
                                            Field Value Mapping</div>
                                        <table
                                            style="width:100%;border-collapse:collapse;font-size:13px;border:1px solid var(--cc-border);border-radius:var(--cc-r-md);overflow:hidden;">
                                            <thead style="background:#f9fafb;">
                                                <tr>
                                                    <th
                                                        style="text-align:left;padding:8px 12px;font-size:11px;font-weight:700;color:var(--cc-text-2);text-transform:uppercase;letter-spacing:.04em;border-bottom:1px solid var(--cc-border);">
                                                        Field Value</th>
                                                    <th
                                                        style="text-align:left;padding:8px 12px;font-size:11px;font-weight:700;color:var(--cc-text-2);text-transform:uppercase;letter-spacing:.04em;border-bottom:1px solid var(--cc-border);">
                                                        Behaviour</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <tr style="border-top:1px solid var(--cc-border-light);">
                                                    <td style="padding:9px 12px;"><code
                                                            style="background:#dcfce7;color:#166534;padding:2px 7px;border-radius:4px;font-size:12px;">Yes</code>
                                                    </td>
                                                    <td
                                                        style="padding:9px 12px;color:var(--cc-text-2);font-size:13px;">
                                                        Pass fees to customer — fee shown on payment page</td>
                                                </tr>
                                                <tr style="border-top:1px solid var(--cc-border-light);">
                                                    <td style="padding:9px 12px;"><code
                                                            style="background:#fce4ec;color:#b71c1c;padding:2px 7px;border-radius:4px;font-size:12px;">No</code>
                                                    </td>
                                                    <td
                                                        style="padding:9px 12px;color:var(--cc-text-2);font-size:13px;">
                                                        Merchant absorbs fees — flat amount shown</td>
                                                </tr>
                                                <tr style="border-top:1px solid var(--cc-border-light);">
                                                    <td style="padding:9px 12px;"><code
                                                            style="background:#f3f4f6;color:var(--cc-text-2);padding:2px 7px;border-radius:4px;font-size:12px;">Blank
                                                            / not set</code></td>
                                                    <td
                                                        style="padding:9px 12px;color:var(--cc-text-2);font-size:13px;">
                                                        Follows "When the field is blank" above (currently:
                                                        {{ $qbBlankDefault === 'pass' ? 'pass fees to customer' : 'merchant absorbs fees' }})</td>
                                                </tr>
                                                <tr style="border-top:1px solid var(--cc-border-light);">
                                                    <td style="padding:9px 12px;"><code
                                                            style="background:#f3f4f6;color:var(--cc-text-2);padding:2px 7px;border-radius:4px;font-size:12px;">Anything
                                                            else</code></td>
                                                    <td
                                                        style="padding:9px 12px;color:var(--cc-text-2);font-size:13px;">
                                                        Merchant absorbs fees — flat amount shown (treated the same as
                                                        "No", so a typo never charges a customer)</td>
                                                </tr>
                                            </tbody>
                                        </table>
                                    </div>

                                </div>{{-- end qb-ovr-section --}}

                                <button type="submit" class="button primary"
                                    style="font-size:13px;margin-top:14px;">Save override settings</button>
                            </form>
                        </div>
                    </div>

                    {{-- Ready to Send? (QuickBooks only) --}}
                    @unless ($isClio)
                    <div class="cc-card" id="qb-rts-card">
                        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:4px;">
                            <div class="cc-card-title">Ready to Send?</div>
                            <button type="button" onclick="toggleCollapse('qb-rts-body','qb-rts-chev')"
                                style="background:none;border:none;cursor:pointer;font-size:12px;color:var(--cc-text-2);display:flex;align-items:center;gap:4px;">
                                <span id="qb-rts-chev">&#9660;</span>
                            </button>
                        </div>
                        <div class="cc-card-desc">Choose when saving an invoice in QuickBooks emails the customer the
                            payment link. Every invoice still syncs into SimpHub, and the Send button on the Invoice
                            List tab works in every mode.</div>

                        <div id="qb-rts-body">
                            <form method="POST"
                                action="{{ route('inbound.clients.update-qb-settings', $client->pms_client_id) }}">
                                @csrf
                                <input type="hidden" name="qb_fee_override_enabled"
                                    value="{{ $client->qb_fee_override_enabled ? '1' : '0' }}">
                                <input type="hidden" name="qb_fee_override_field"
                                    value="{{ $client->qb_fee_override_field ?? 'Cash Discount' }}">
                                <input type="hidden" name="qb_multi_mid_enabled"
                                    value="{{ $client->qb_multi_mid_enabled ? '1' : '0' }}">

                                {{-- Send mode --}}
                                @php
                                    $rtsMode = \Modules\Inbound\Services\QbReadyToSend::mode($client);
                                    $rtsModes = [
                                        'auto' => ['Auto-Send', 'Every save in QuickBooks emails the customer the payment link.'],
                                        'trigger' => ['Trigger-Send', 'Saves sync without emailing until the custom field below is set to Yes on the invoice. After that, every save emails the payment link, so the merchant never leaves QuickBooks.'],
                                        'manual' => ['Manual Send', 'Nothing is emailed automatically. The merchant clicks Send on the Invoice List tab.'],
                                    ];
                                @endphp
                                <fieldset style="border:none;margin:0;padding:0;display:flex;flex-direction:column;gap:8px;">
                                    <legend style="font-size:14px;font-weight:600;color:var(--cc-text);margin-bottom:8px;">
                                        Send mode</legend>
                                    @foreach ($rtsModes as $value => [$label, $help])
                                        <label
                                            style="display:flex;align-items:flex-start;gap:10px;padding:10px 14px;background:#f8f9fb;border:1px solid rgba(19,34,56,.08);border-radius:10px;cursor:pointer;">
                                            <input type="radio" name="ready_to_send_mode" value="{{ $value }}"
                                                onchange="qbRtsMode(this.value)" @checked($rtsMode === $value)
                                                aria-describedby="qb-rts-help-{{ $value }}" style="margin-top:3px;">
                                            <span>
                                                <span style="display:block;font-size:14px;font-weight:600;color:var(--cc-text);">{{ $label }}</span>
                                                <span id="qb-rts-help-{{ $value }}"
                                                    style="display:block;font-size:12px;color:var(--cc-text-2);margin-top:1px;">{{ $help }}</span>
                                            </span>
                                        </label>
                                    @endforeach
                                </fieldset>

                                {{-- Trigger field name --}}
                                @php
                                    $rtsOverrideField = $client->qb_fee_override_field ?: 'Cash Discount';
                                    $rtsOwnField = $client->ready_to_send_field ?? 'Ready to Send';
                                    $rtsUseOverride = (bool) old('ready_to_send_use_override_field', $client->ready_to_send_use_override_field);
                                    $rtsLocked = $client->qb_fee_override_enabled && $rtsUseOverride;
                                @endphp
                                <div id="qb-rts-trigger-section" class="cc-field"
                                    style="margin-top:14px;{{ $rtsMode === 'trigger' ? '' : 'display:none;' }}">
                                    {{-- Only offered while Per-Invoice Override is on; locks the name to its field. --}}
                                    @if ($client->qb_fee_override_enabled)
                                        <input type="hidden" name="ready_to_send_use_override_field" value="0">
                                        <label style="display:flex;align-items:center;gap:8px;font-size:13px;margin-bottom:10px;cursor:pointer;">
                                            <input type="checkbox" name="ready_to_send_use_override_field" value="1"
                                                id="qb-rts-use-override" onchange="qbRtsUseOverride(this.checked)"
                                                @checked($rtsUseOverride)>
                                            Use the same field as Per-Invoice Override
                                        </label>
                                    @endif
                                    <label for="qb-rts-field">QBO Custom Field Name</label>
                                    <input type="text" id="qb-rts-field" name="ready_to_send_field" maxlength="100"
                                        value="{{ $rtsLocked ? $rtsOverrideField : old('ready_to_send_field', $rtsOwnField) }}"
                                        data-own="{{ $rtsOwnField }}" data-override="{{ $rtsOverrideField }}"
                                        placeholder="e.g. Ready to Send" aria-describedby="qb-rts-field-help"
                                        @readonly($rtsLocked)
                                        style="{{ $rtsLocked ? 'background:#f1f5f9;color:var(--cc-text-2);' : '' }}">
                                    <div id="qb-rts-field-help" style="font-size:12px;color:var(--cc-text-3);margin-top:3px;">
                                        <span id="qb-rts-help-own" @if ($rtsLocked) style="display:none;" @endif>
                                            Create this custom field in QuickBooks. "Yes" (or "Y") starts sending; blank,
                                            "No" or any other value doesn't send.</span>
                                        <span id="qb-rts-help-shared" @unless ($rtsLocked) style="display:none;" @endunless>
                                            One field does both jobs: "Yes" (or "Y") sends and passes the fee to the customer
                                            (Multi-MID Fees-ON MID); "No" (or "N") sends and absorbs it (Fees-OFF MID); blank
                                            or any other value holds the invoice.</span></div>
                                </div>

                                <button type="submit" class="button primary"
                                    style="font-size:13px;margin-top:14px;">Save Ready to Send settings</button>
                            </form>
                        </div>
                    </div>
                    @endunless

                    {{-- Multi-MID Routing --}}
                    <div class="cc-card" id="qb-mid-card">
                        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:4px;">
                            <div class="cc-card-title">Multi-MID Routing</div>
                            <button type="button" onclick="toggleCollapse('qb-mid-body','qb-mid-chev')"
                                style="background:none;border:none;cursor:pointer;font-size:12px;color:var(--cc-text-2);display:flex;align-items:center;gap:4px;">
                                <span id="qb-mid-chev">&#9660;</span>
                            </button>
                        </div>
                        <div class="cc-card-desc">Route transactions to different merchant accounts based on the
                            per-invoice fee toggle.{{ $isClio ? ' Bills use the Operating MID tab and Trust Requests the IOLTA MID tab.' : '' }}</div>

                        <div id="qb-mid-body">
                            @if (!$client->qb_fee_override_enabled)
                                <div
                                    style="padding:12px 14px;background:#fffbeb;border:1px solid #fde68a;border-radius:var(--cc-r-md);font-size:13px;color:#92400e;margin-bottom:14px;">
                                    &#9888; Per-Invoice Fee Override must be enabled above before Multi-MID Routing can
                                    take effect.
                                </div>
                            @endif

                            <form method="POST"
                                action="{{ route('inbound.clients.save-mid-routes', $client->pms_client_id) }}"
                                id="mid-routes-form">
                                @csrf

                                {{-- Enable Multi-MID toggle --}}
                                <div
                                    style="display:flex;align-items:center;justify-content:space-between;padding:10px 14px;background:#f8f9fb;border:1px solid rgba(19,34,56,.08);border-radius:10px;margin-bottom:16px;">
                                    <div>
                                        <div style="font-size:14px;font-weight:600;color:var(--cc-text);">Enable
                                            Multi-MID Routing</div>
                                        <div style="font-size:12px;color:var(--cc-text-2);margin-top:1px;">Use
                                            different MIDs based on whether fees are passed or absorbed.</div>
                                    </div>
                                    <div
                                        style="display:flex;border:1px solid rgba(19,34,56,.15);border-radius:8px;overflow:hidden;font-size:12px;font-weight:700;">
                                        <input type="hidden" name="qb_multi_mid_enabled" id="qb-mid-val"
                                            value="{{ $client->qb_multi_mid_enabled ? '1' : '0' }}">
                                        <button type="button" id="qb-mid-on"
                                            onclick="qbToggle('qb-mid-val','qb-mid-on','qb-mid-off',true,'qb-mid-section')"
                                            style="padding:5px 14px;border:none;cursor:pointer;font-family:inherit;{{ $client->qb_multi_mid_enabled ? 'background:#132238;color:#fff;' : 'background:#fff;color:#9ca3af;' }}">ON</button>
                                        <button type="button" id="qb-mid-off"
                                            onclick="qbToggle('qb-mid-val','qb-mid-on','qb-mid-off',false,'qb-mid-section')"
                                            style="padding:5px 14px;border:none;border-left:1px solid rgba(19,34,56,.15);cursor:pointer;font-family:inherit;{{ $client->qb_multi_mid_enabled ? 'background:#fff;color:#9ca3af;' : 'background:#f1f5f9;color:#374151;' }}">OFF</button>
                                    </div>
                                </div>

                                <div id="qb-mid-section"
                                    style="{{ $client->qb_multi_mid_enabled ? '' : 'display:none;' }}">

                                    @if ($isClio)
                                        @php
                                            // A save error about an IOLTA route reopens that tab.
                                            $midActiveFund = str_contains((string) session('error'), 'IOLTA') ? 'TRUST' : 'OPERATING';
                                        @endphp
                                        <div role="tablist" aria-label="MID account" class="qb-mid-tabs"
                                            style="display:flex;gap:4px;border-bottom:1px solid rgba(19,34,56,.12);margin-bottom:16px;">
                                            @foreach (['OPERATING' => 'Operating MID', 'TRUST' => 'IOLTA MID'] as $tabFund => $tabLabel)
                                                @php $tabActive = $tabFund === $midActiveFund; @endphp
                                                <button type="button" role="tab" id="qb-mid-tab-{{ strtolower($tabFund) }}"
                                                    aria-controls="qb-mid-panel-{{ strtolower($tabFund) }}"
                                                    aria-selected="{{ $tabActive ? 'true' : 'false' }}" tabindex="{{ $tabActive ? '0' : '-1' }}"
                                                    style="display:flex;align-items:center;gap:8px;padding:9px 14px;border:none;background:none;cursor:pointer;font:inherit;font-size:13px;font-weight:600;margin-bottom:-1px;border-bottom:2px solid {{ $tabActive ? '#132238' : 'transparent' }};color:{{ $tabActive ? '#132238' : '#6b7c93' }};">
                                                    {{ $tabLabel }}
                                                </button>
                                            @endforeach
                                        </div>
                                        <script>
                                            (function() {
                                                var tabs = Array.prototype.slice.call(document.querySelectorAll('.qb-mid-tabs [role=tab]'));

                                                function select(tab) {
                                                    tabs.forEach(function(t) {
                                                        var on = t === tab;
                                                        t.setAttribute('aria-selected', on ? 'true' : 'false');
                                                        t.tabIndex = on ? 0 : -1;
                                                        t.style.borderBottomColor = on ? '#132238' : 'transparent';
                                                        t.style.color = on ? '#132238' : '#6b7c93';
                                                        document.getElementById(t.getAttribute('aria-controls')).hidden = !on;
                                                    });
                                                }

                                                tabs.forEach(function(tab, i) {
                                                    tab.addEventListener('click', function() { select(tab); });
                                                    // Arrow keys move between tabs (WAI-ARIA tabs pattern).
                                                    tab.addEventListener('keydown', function(e) {
                                                        var step = e.key === 'ArrowRight' ? 1 : e.key === 'ArrowLeft' ? -1 : 0;
                                                        if (!step) return;
                                                        e.preventDefault();
                                                        var next = tabs[(i + step + tabs.length) % tabs.length];
                                                        select(next);
                                                        next.focus();
                                                    });
                                                });
                                            })();
                                        </script>
                                    @endif

                                    @foreach ($midFundTypes as $fundType)
                                    {{-- Both panels stay in the form (only hidden), so saving keeps every route. --}}
                                    <div id="qb-mid-panel-{{ strtolower($fundType) }}"
                                        @if ($isClio) role="tabpanel" aria-labelledby="qb-mid-tab-{{ strtolower($fundType) }}" tabindex="0" @if ($fundType !== $midActiveFund) hidden @endif @endif>
                                    @if ($isClio && $fundType === 'TRUST')
                                        <div style="font-size:12px;color:var(--cc-text-2);margin-bottom:12px;">Trust Requests use
                                            these IOLTA MIDs, never an operating one. With no IOLTA route for the field's value,
                                            the IOLTA MID in Gateway Credentials is used.</div>
                                    @endif
                                    @foreach (['fees_on' => ['label' => 'TOGGLE ON — Fees Passed Through', 'desc' => 'Used when the '.($isClio ? 'Clio' : 'QB').' custom field = Yes. Customer pays the processing fee.', 'color' => '#f0fdf4', 'border' => '#a7f3d0', 'pill_bg' => '#065f46', 'pill_color' => '#fff'], 'fees_off' => ['label' => 'TOGGLE OFF — Fees Absorbed', 'desc' => 'Used when the '.($isClio ? 'Clio' : 'QB').' custom field = No or not set. Merchant absorbs the fee.', 'color' => '#f9fafb', 'border' => '#e5e7eb', 'pill_bg' => '#6b7280', 'pill_color' => '#fff']] as $routeType => $routeConfig)
                                        <div
                                            style="margin-bottom:16px;border:1px solid {{ $routeConfig['border'] }};border-radius:var(--cc-r-md);overflow:hidden;">
                                            <div
                                                style="background:{{ $routeConfig['color'] }};padding:10px 16px;border-bottom:1px solid {{ $routeConfig['border'] }};display:flex;align-items:center;gap:10px;">
                                                <span
                                                    style="background:{{ $routeConfig['pill_bg'] }};color:{{ $routeConfig['pill_color'] }};padding:2px 10px;border-radius:999px;font-size:11px;font-weight:700;">{{ strtoupper(str_replace('_', ' ', $routeType)) }}</span>
                                                <span
                                                    style="font-size:13px;font-weight:600;color:var(--cc-text);">{{ $routeConfig['label'] }}</span>
                                            </div>
                                            <div
                                                style="padding:14px 16px;background:#fff;font-size:12px;color:var(--cc-text-2);border-bottom:1px solid {{ $routeConfig['border'] }};">
                                                {{ $routeConfig['desc'] }}</div>
                                            <div style="padding:14px 16px;">
                                                @if (count($clientGateways))
                                                    @foreach ($clientGateways as $gw)
                                                        @php
                                                            $key = $fundType . '_' . $routeType . '_' . $gw;
                                                            $existing = $midRoutes[$key] ?? null;
                                                            $gwUp = strtoupper($gw);
                                                            $idx = ($fundType === 'TRUST' ? 'trust_' : '') . $routeType . '_' . $gw;
                                                        @endphp
                                                        <div
                                                            style="background:#f9fafb;border:1px solid var(--cc-border);border-radius:var(--cc-r-md);padding:14px;margin-bottom:10px;">
                                                            <div
                                                                style="font-size:13px;font-weight:700;color:var(--cc-text);margin-bottom:12px;display:flex;align-items:center;justify-content:space-between;">
                                                                <span>{{ $gwUp }}</span>
                                                                @if ($existing)
                                                                    <label
                                                                        style="display:flex;align-items:center;gap:6px;font-size:12px;font-weight:600;color:#dc2626;cursor:pointer;">
                                                                        <input type="checkbox"
                                                                            name="routes[{{ $idx }}][remove]"
                                                                            value="1"
                                                                            onchange="var f=document.getElementById('mid-fields-{{ $idx }}'); f.style.opacity=this.checked?'0.4':'1'; f.querySelectorAll('input, select').forEach(function(el){ el.disabled=this.checked; }, this);">
                                                                        Remove this configuration
                                                                    </label>
                                                                @endif
                                                            </div>

                                                            <input type="hidden"
                                                                name="routes[{{ $idx }}][route_type]"
                                                                value="{{ $routeType }}">
                                                            <input type="hidden"
                                                                name="routes[{{ $idx }}][gateway]"
                                                                value="{{ $gw }}">
                                                            <input type="hidden"
                                                                name="routes[{{ $idx }}][fund_type]"
                                                                value="{{ $fundType }}">

                                                            <div id="mid-fields-{{ $idx }}">
                                                                @php
                                                                    $creds = $existing?->credentials ?? [];
                                                                    $credFields = match ($gw) {
                                                                        'fluidpay' => [
                                                                            [
                                                                                'key' => 'api_key',
                                                                                'label' => 'Private Key',
                                                                                'type' => 'password',
                                                                            ],
                                                                            [
                                                                                'key' => 'public_key',
                                                                                'label' => 'Public Key (tokenizer)',
                                                                                'type' => 'text',
                                                                            ],
                                                                        ],
                                                                        'paya' => [
                                                                            [
                                                                                'key' => 'username',
                                                                                'label' => 'Paya Gateway Username',
                                                                                'type' => 'text',
                                                                            ],
                                                                            [
                                                                                'key' => 'password',
                                                                                'label' => 'Paya Gateway Password',
                                                                                'type' => 'password',
                                                                            ],
                                                                            [
                                                                                'key' => 'terminal_id',
                                                                                'label' => 'Terminal ID',
                                                                                'type' => 'text',
                                                                            ],
                                                                        ],
                                                                        'nmi' => [
                                                                            [
                                                                                'key' => 'security_key',
                                                                                'label' => 'Security Key',
                                                                                'type' => 'password',
                                                                            ],
                                                                            [
                                                                                'key' => 'public_key',
                                                                                'label' => 'Public Key',
                                                                                'type' => 'text',
                                                                            ],
                                                                        ],
                                                                        default => [
                                                                            [
                                                                                'key' => 'api_key',
                                                                                'label' => 'API Key',
                                                                                'type' => 'password',
                                                                            ],
                                                                        ],
                                                                    };
                                                                @endphp
                                                                <div
                                                                    style="border-bottom:1px solid var(--cc-border-light);padding-bottom:12px;margin-bottom:12px;">
                                                                    <div
                                                                        style="display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:8px;">
                                                                        <span
                                                                            style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:var(--cc-text-2);">
                                                                            API Credentials</span>
                                                                        @if ($gw === 'fluidpay')
                                                                            <button type="button"
                                                                                class="button fluidpay-test-creds"
                                                                                data-test-url="{{ route('inbound.clients.fluidpay-test-credentials', $client->pms_client_id) }}"
                                                                                data-route-type="{{ $routeType }}" data-fund-type="{{ $fundType }}"
                                                                                data-mid-input="mid-identifier-{{ $idx }}"
                                                                                data-api-input="cred-{{ $idx }}-api_key"
                                                                                data-public-input="cred-{{ $idx }}-public_key"
                                                                                data-result="cred-test-result-{{ $idx }}"
                                                                                style="font-size:12px;padding:5px 12px;">
                                                                                Test credentials
                                                                            </button>
                                                                        @endif
                                                                    </div>
                                                                    <div
                                                                        style="display:grid;grid-template-columns:repeat({{ min(count($credFields), 2) }},1fr);gap:10px;">
                                                                        @foreach ($credFields as $cf)
                                                                            @php
                                                                                $isConfigured = !empty(
                                                                                    $creds[$cf['key']] ?? null
                                                                                );
                                                                                $placeholder = $isConfigured
                                                                                    ? 'Configured — leave blank to keep'
                                                                                    : '';
                                                                            @endphp
                                                                            <div class="cc-field" style="margin:0;">
                                                                                <label>
                                                                                    {{ $cf['label'] }}
                                                                                    @if ($isConfigured)
                                                                                        <span
                                                                                            style="font-size:11px;font-weight:600;color:#16a34a;margin-left:6px;">✓
                                                                                            Configured</span>
                                                                                    @endif
                                                                                </label>
                                                                                <input type="{{ $cf['type'] }}"
                                                                                    id="cred-{{ $idx }}-{{ $cf['key'] }}"
                                                                                    name="routes[{{ $idx }}][credentials][{{ $cf['key'] }}]"
                                                                                    value=""
                                                                                    autocomplete="{{ $cf['type'] === 'password' ? 'new-password' : 'off' }}" data-lpignore="true" data-1p-ignore
                                                                                    placeholder="{{ $placeholder }}">
                                                                            </div>
                                                                        @endforeach
                                                                    </div>
                                                                    @if ($gw === 'fluidpay')
                                                                        <div id="cred-test-result-{{ $idx }}"
                                                                            role="status" aria-live="polite"
                                                                            style="display:none;margin-top:10px;"></div>
                                                                    @endif
                                                                </div>
                                                                <div
                                                                    style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:10px;">
                                                                    <div class="cc-field" style="margin:0;">
                                                                        <label for="mid-identifier-{{ $idx }}">MID Identifier</label>
                                                                        @php $currentMid = old("routes.$idx.mid_identifier", $existing?->mid_identifier); @endphp
                                                                        @if ($gw === 'fluidpay')
                                                                            {{-- Filled from FluidPay with the MIDs this row's Private Key can act for. --}}
                                                                            <select
                                                                                id="mid-identifier-{{ $idx }}"
                                                                                class="fluidpay-mid-select"
                                                                                name="routes[{{ $idx }}][mid_identifier]"
                                                                                data-route-type="{{ $routeType }}" data-fund-type="{{ $fundType }}"
                                                                                data-api-input="cred-{{ $idx }}-api_key"
                                                                                data-status="mid-status-{{ $idx }}"
                                                                                data-current="{{ $currentMid }}">
                                                                                <option value="">Select MID…</option>
                                                                                @if ($currentMid)
                                                                                    <option value="{{ $currentMid }}" selected>{{ $currentMid }} (saved)</option>
                                                                                @endif
                                                                            </select>
                                                                            <div id="mid-status-{{ $idx }}" role="status" aria-live="polite"
                                                                                style="font-size:11px;color:var(--cc-text-2);margin-top:4px;"></div>
                                                                        @else
                                                                            <input type="text"
                                                                                id="mid-identifier-{{ $idx }}"
                                                                                name="routes[{{ $idx }}][mid_identifier]"
                                                                                value="{{ $currentMid }}"
                                                                                placeholder="e.g. MID_001">
                                                                        @endif
                                                                    </div>
                                                                    <div class="cc-field" style="margin:0;">
                                                                        <label>MID Label <span
                                                                                style="font-weight:400;color:var(--cc-text-3);">(optional)</span></label>
                                                                        <input type="text"
                                                                            name="routes[{{ $idx }}][mid_label]"
                                                                            value="{{ old("routes.$idx.mid_label", $existing?->mid_label) }}"
                                                                            placeholder="e.g. {{ $gwUp }} Cash Discount">
                                                                    </div>
                                                                </div>
                                                                @if ($gw === 'fluidpay')
                                                                    <div class="cc-field" style="margin:0 0 10px;">
                                                                        <label>Processor ID</label>
                                                                        @php $currentProcessorId = old("routes.$idx.processor_id", $existing?->processor_id); @endphp
                                                                        <select
                                                                            class="fluidpay-processor-select"
                                                                            data-mid-input="mid-identifier-{{ $idx }}"
                                                                            data-route-type="{{ $routeType }}" data-fund-type="{{ $fundType }}"
                                                                            data-api-input="cred-{{ $idx }}-api_key"
                                                                            data-current="{{ $currentProcessorId }}"
                                                                            name="routes[{{ $idx }}][processor_id]">
                                                                            <option value="">Select processor…</option>
                                                                            @if ($currentProcessorId)
                                                                                <option value="{{ $currentProcessorId }}" selected>{{ $currentProcessorId }} (saved)</option>
                                                                            @endif
                                                                        </select>
                                                                    </div>
                                                                @endif
                                                                @php
                                                                    $gwEnv = $gwCredsAll['environment'] ?? 'sandbox';
                                                                    $gwEnvLabel =
                                                                        $gwEnv === 'production'
                                                                            ? 'Production'
                                                                            : 'Sandbox';
                                                                @endphp
                                                                <input type="hidden"
                                                                    name="routes[{{ $idx }}][environment]"
                                                                    value="{{ $gwEnv }}">
                                                                <div
                                                                    style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:10px;">
                                                                    <div class="cc-field" style="margin:0;">
                                                                        <label>Rate (%)</label>
                                                                        <input type="number"
                                                                            name="routes[{{ $idx }}][rate_percent]"
                                                                            step="0.00001" min="0"
                                                                            max="99.99999" placeholder="0.00000"
                                                                            value="{{ old("routes.$idx.rate_percent", $existing?->rate_percent) }}">
                                                                    </div>
                                                                    <div class="cc-field" style="margin:0;">
                                                                        <label>Environment</label>
                                                                        <div
                                                                            style="padding:8px 12px;border:1px solid rgba(19,34,56,.1);border-radius:8px;font-size:13px;background:#f3f4f6;color:#374151;display:flex;align-items:center;gap:6px;">
                                                                            <span
                                                                                style="width:8px;height:8px;border-radius:50%;background:{{ $gwEnv === 'production' ? '#16a34a' : '#f59e0b' }};flex-shrink:0;"></span>
                                                                            {{ $gwEnvLabel }}
                                                                            <span
                                                                                style="font-size:11px;color:#9ca3af;margin-left:4px;">(from
                                                                                Gateway Credentials)</span>
                                                                        </div>
                                                                    </div>
                                                                </div>
                                                            </div>{{-- end mid-fields-{{ $idx }} --}}
                                                        </div>
                                                    @endforeach
                                                @else
                                                    <div style="font-size:13px;color:var(--cc-text-2);padding:8px 0;">
                                                        No gateways configured. Add gateways in the Gateways tab first.
                                                    </div>
                                                @endif
                                            </div>
                                        </div>
                                    @endforeach
                                    </div>{{-- end qb-mid-panel --}}
                                    @endforeach

                                </div>{{-- end qb-mid-section --}}

                                <button type="submit" class="button primary"
                                    style="font-size:13px;margin-top:14px;">Save MID routes</button>
                            </form>

                            {{-- Also update qb_multi_mid_enabled when saving MID routes --}}
                            <script>
                                document.getElementById('mid-routes-form').addEventListener('submit', function() {
                                    // sync the hidden field from the toggle
                                    this.querySelector('input[name=qb_multi_mid_enabled]').value =
                                        document.getElementById('qb-mid-val').value;
                                });
                            </script>

                            {{-- FluidPay rows: fill MID Identifier with the MIDs the row's Private Key can act
                                 for, then fill Processor ID with the selected MID's processors (MID = Merchant
                                 ID = FluidPay's merchant_id). Both use the key typed in the row, else the saved one. --}}
                            <script>
                                (function() {
                                    var form = document.getElementById('mid-routes-form');
                                    var midSelects = document.querySelectorAll('.fluidpay-mid-select');
                                    var processorSelects = document.querySelectorAll('.fluidpay-processor-select');
                                    if (!form || (!midSelects.length && !processorSelects.length)) return;

                                    var merchantsUrl =
                                        '{{ route('inbound.clients.fluidpay-merchants', $client->pms_client_id) }}';
                                    var processorsUrl =
                                        '{{ route('inbound.clients.fluidpay-processors', $client->pms_client_id) }}';
                                    var csrf = form.querySelector('input[name=_token]');
                                    var processorCache = {};

                                    function typedKey(el) {
                                        var input = document.getElementById(el.dataset.apiInput);
                                        return input ? input.value.trim() : '';
                                    }

                                    function post(url, body) {
                                        return fetch(url, {
                                            method: 'POST',
                                            headers: {
                                                'Accept': 'application/json',
                                                'Content-Type': 'application/json',
                                                'X-CSRF-TOKEN': csrf ? csrf.value : '',
                                            },
                                            body: JSON.stringify(body),
                                        }).then(function(r) {
                                            return r.json();
                                        });
                                    }

                                    function addOption(select, value, text, selected) {
                                        var opt = document.createElement('option');
                                        opt.value = value;
                                        opt.textContent = text;
                                        opt.selected = !!selected;
                                        select.appendChild(opt);
                                    }

                                    // ── MID Identifier ──

                                    function setStatus(select, message, isError) {
                                        var box = document.getElementById(select.dataset.status);
                                        if (!box) return;
                                        box.textContent = message || '';
                                        box.style.color = isError ? '#dc2626' : 'var(--cc-text-2)';
                                        if (isError) {
                                            var link = document.createElement('button');
                                            link.type = 'button';
                                            link.className = 'button';
                                            link.style.cssText = 'font-size:11px;padding:2px 8px;margin-left:6px;';
                                            link.textContent = 'Enter MID manually';
                                            link.addEventListener('click', function() {
                                                switchToManual(select);
                                            });
                                            box.appendChild(link);
                                        }
                                    }

                                    // Lookup failed (e.g. a partner key) — swap the dropdown for a text box with
                                    // the same id/name, so saving and the processor picker keep working.
                                    function switchToManual(select) {
                                        var input = document.createElement('input');
                                        input.type = 'text';
                                        input.id = select.id;
                                        input.name = select.name;
                                        input.value = select.value || select.dataset.current || '';
                                        input.placeholder = 'FluidPay merchant ID';
                                        select.parentNode.replaceChild(input, select);
                                        setStatus(select, '');
                                        input.focus();
                                    }

                                    function loadMerchants(select) {
                                        setStatus(select, 'Fetching MIDs from FluidPay…');
                                        post(merchantsUrl, {
                                                route_type: select.dataset.routeType,
                                                fund_type: select.dataset.fundType || null,
                                                api_key: typedKey(select) || null,
                                            })
                                            .then(function(data) {
                                                if (!document.body.contains(select)) return;
                                                if (!data.success) {
                                                    setStatus(select, data.message || 'Could not fetch MIDs from FluidPay.', true);
                                                    return;
                                                }
                                                renderMerchants(select, data.merchants || []);
                                            })
                                            .catch(function() {
                                                setStatus(select, 'Could not fetch MIDs from FluidPay.', true);
                                            });
                                    }

                                    function renderMerchants(select, merchants) {
                                        var current = select.value || select.dataset.current || '';
                                        var found = false;

                                        select.innerHTML = '';
                                        addOption(select, '', 'Select MID…', false);
                                        merchants.forEach(function(m) {
                                            if (m.id === current) found = true;
                                            addOption(select, m.id, m.id, m.id === current);
                                        });

                                        // Keep an already-saved MID selectable even if this key can't see it,
                                        // so saving again doesn't silently drop it.
                                        if (current && !found) {
                                            addOption(select, current, current + ' (saved — not on this key)', true);
                                        }

                                        // One MID and nothing chosen yet: pick it, which loads its processors.
                                        if (!current && merchants.length === 1) {
                                            select.value = merchants[0].id;
                                            select.dispatchEvent(new Event('change', {
                                                bubbles: true
                                            }));
                                        }

                                        setStatus(select, merchants.length === 1 ?
                                            '1 MID found for this key.' :
                                            merchants.length + ' MIDs found for this key.');
                                    }

                                    midSelects.forEach(function(select) {
                                        var apiInput = document.getElementById(select.dataset.apiInput);
                                        if (apiInput) {
                                            var timer = null;
                                            apiInput.addEventListener('input', function() {
                                                clearTimeout(timer);
                                                var v = apiInput.value.trim();
                                                // Wait for something shaped like a full key (or a cleared field).
                                                if (v !== '' && (v.indexOf('api_') !== 0 || v.length < 12)) return;
                                                timer = setTimeout(function() {
                                                    var current = document.getElementById(select.id);
                                                    if (current && current.tagName === 'SELECT') loadMerchants(current);
                                                }, 600);
                                            });
                                        }
                                        loadMerchants(select);
                                    });

                                    // ── Processor ID ──

                                    function loadProcessors(select) {
                                        var midInput = document.getElementById(select.dataset.midInput);
                                        var merchantId = midInput ? midInput.value.trim() : '';
                                        if (!merchantId) return;

                                        var key = typedKey(select);
                                        var cacheKey = merchantId + '|' + key;
                                        if (processorCache[cacheKey]) {
                                            renderProcessors(select, processorCache[cacheKey]);
                                            return;
                                        }

                                        post(processorsUrl, {
                                                merchant_id: merchantId,
                                                route_type: select.dataset.routeType,
                                                fund_type: select.dataset.fundType || null,
                                                api_key: key || null,
                                            })
                                            .then(function(data) {
                                                if (!data.success) {
                                                    console.warn('FluidPay processors: ' + (data.message ||
                                                        'unknown error'));
                                                    return;
                                                }
                                                processorCache[cacheKey] = data.processors || [];
                                                renderProcessors(select, processorCache[cacheKey]);
                                            })
                                            .catch(function(err) {
                                                console.warn('FluidPay processors fetch failed', err);
                                            });
                                    }

                                    function renderProcessors(select, processors) {
                                        var current = select.dataset.current || '';
                                        var found = false;

                                        select.innerHTML = '';
                                        addOption(select, '', 'Select processor…', false);

                                        processors.forEach(function(p) {
                                            if (p.id === current) found = true;
                                            addOption(select, p.id, p.name + (p.status ? ' (' + p.status + ')' : ''),
                                                p.id === current);
                                        });

                                        // Keep an already-saved processor_id selectable even if it's not in
                                        // the current processor list, so saving again doesn't silently drop it.
                                        if (current && !found) {
                                            addOption(select, current, current + ' (saved)', true);
                                        }
                                    }

                                    // Delegated, so it keeps working after a MID dropdown is swapped for a text box.
                                    function onMidChanged(e, delay) {
                                        processorSelects.forEach(function(select) {
                                            if (select.dataset.midInput !== e.target.id) return;
                                            clearTimeout(select._loadTimer);
                                            select._loadTimer = setTimeout(function() {
                                                loadProcessors(select);
                                            }, delay);
                                        });
                                    }
                                    form.addEventListener('change', function(e) {
                                        onMidChanged(e, 0);
                                    });
                                    form.addEventListener('input', function(e) {
                                        if (e.target.tagName === 'INPUT') onMidChanged(e, 400);
                                    });

                                    processorSelects.forEach(function(select) {
                                        var midInput = document.getElementById(select.dataset.midInput);
                                        if (midInput && midInput.value.trim()) loadProcessors(select);
                                    });
                                })();
                            </script>

                            @include('inbound::components.fluidpay-credential-test-script')
                        </div>
                    </div>

                    <script>
                        function toggleCollapse(bodyId, chevId) {
                            const body = document.getElementById(bodyId);
                            const chev = document.getElementById(chevId);
                            const open = body.style.display !== 'none';
                            body.style.display = open ? 'none' : '';
                            chev.innerHTML = open ? '&#9654;' : '&#9660;';
                        }

                        function qbToggle(valId, onId, offId, on, sectionId) {
                            document.getElementById(valId).value = on ? '1' : '0';
                            document.getElementById(onId).style.background = on ? '#132238' : '#fff';
                            document.getElementById(onId).style.color = on ? '#fff' : '#9ca3af';
                            document.getElementById(offId).style.background = on ? '#fff' : '#f1f5f9';
                            document.getElementById(offId).style.color = on ? '#9ca3af' : '#374151';
                            if (sectionId) document.getElementById(sectionId).style.display = on ? '' : 'none';
                        }

                        function qbRtsMode(mode) {
                            document.getElementById('qb-rts-trigger-section').style.display = mode === 'trigger' ? '' : 'none';
                        }

                        function qbRtsUseOverride(on) {
                            var input = document.getElementById('qb-rts-field');
                            input.value = on ? input.dataset.override : input.dataset.own;
                            input.readOnly = on;
                            input.style.background = on ? '#f1f5f9' : '';
                            input.style.color = on ? 'var(--cc-text-2)' : '';
                            document.getElementById('qb-rts-help-own').style.display = on ? 'none' : '';
                            document.getElementById('qb-rts-help-shared').style.display = on ? '' : 'none';
                        }

                        function qbSurchargeToggle() {
                            var inp = document.getElementById('qb-surcharge-enabled-val');
                            var btn = document.getElementById('qb-surcharge-btn');
                            var current = inp.value === '1';
                            var next = !current;
                            inp.value = next ? '1' : '0';
                            btn.textContent = next ? 'ON' : 'OFF';
                            btn.className = next ? 'button primary' : 'button secondary';
                            document.getElementById('qb-surcharge-toggle-form').submit();
                        }

                    </script>
                @endif

            </div>

            {{-- ── Webhooks tab ── --}}
            <div id="cc-panel-webhooks" class="cc-tab-panel">

                @if (!empty($webhook_instructions))
                    {{-- Manual webhook setup (Zoho) --}}
                    <div class="cc-card">
                        <div class="cc-card-title">Webhook Setup</div>
                        <div class="cc-card-desc">Configure {{ $providerLabel }} to send invoice events to this
                            middleware.</div>

                        @if (!empty($webhook_instructions['demo_video_url']))
                            <div
                                style="margin-bottom:16px;padding:12px 14px;background:var(--cc-info-bg,#eff6ff);border:1px solid var(--cc-info-border,#bfdbfe);border-radius:var(--cc-r-md);">
                                <div
                                    style="font-weight:600;color:var(--cc-info-text,#1e40af);margin-bottom:6px;font-size:13px;">
                                    Need a walkthrough?</div>
                                <a href="{{ $webhook_instructions['demo_video_url'] }}" target="_blank"
                                    rel="noopener noreferrer" class="button primary" style="font-size:13px;">View
                                    setup demo</a>
                            </div>
                        @endif

                        <ol
                            style="margin:0 0 16px 20px;padding:0;color:var(--cc-text-2);line-height:1.7;font-size:14px;">
                            @foreach ($webhook_instructions['steps'] as $index => $instruction)
                                <li style="margin-bottom:8px;">{!! $instruction !!}</li>
                                @if ($index === 2)
                                    <div
                                        style="background:#f9fafb;border:1px solid var(--cc-border);border-radius:var(--cc-r-md);padding:14px;margin:12px 0;font-size:13px;">
                                        <div style="margin-bottom:6px;"><strong>Name:</strong> Invoice Create
                                            &nbsp;·&nbsp; <strong>Module:</strong> Invoices</div>
                                        <div class="cc-field" style="margin-bottom:10px;">
                                            <label>URL to Notify</label>
                                            <div class="cc-copy-row">
                                                <input type="text" id="wh-url-input"
                                                    value="{{ $webhook_instructions['url'] }}" readonly
                                                    style="flex:1;padding:8px 10px;border:1px solid var(--cc-border);border-radius:var(--cc-r-sm);font:inherit;font-size:13px;background:#f3f4f6;color:var(--cc-text);">
                                                <button class="cc-copy-btn"
                                                    onclick="whCopy('wh-url-input',this)">Copy</button>
                                            </div>
                                        </div>
                                        <div class="cc-field">
                                            <label>Body (Raw JSON)</label>
                                            <div style="position:relative;">
                                                <textarea id="wh-json-input" rows="6" readonly
                                                    style="width:100%;padding:10px;border:1px solid var(--cc-border);border-radius:var(--cc-r-sm);background:#1e293b;color:#e2e8f0;font-family:ui-monospace,monospace;font-size:12px;box-sizing:border-box;resize:none;">{{ @$webhook_instructions['json'] }}</textarea>
                                                <button class="cc-copy-btn" onclick="whCopy('wh-json-input',this)"
                                                    style="position:absolute;top:8px;right:8px;background:rgba(255,255,255,.15);font-size:11px;">Copy
                                                    JSON</button>
                                            </div>
                                        </div>
                                    </div>
                                @endif
                            @endforeach
                        </ol>
                    </div>
                    <script>
                        function whCopy(id, btn) {
                            const el = document.getElementById(id);
                            el.select();
                            el.setSelectionRange(0, 99999);
                            navigator.clipboard.writeText(el.value);
                            const orig = btn.textContent;
                            btn.textContent = 'Copied!';
                            btn.style.background = '#059669';
                            setTimeout(() => {
                                btn.textContent = orig;
                                btn.style.background = '';
                            }, 1500);
                        }
                    </script>
                @elseif($provider === 'zoho' && $connection && ($webhook_auto_setup_status ?? null))
                    {{-- Zoho auto-setup result --}}
                    @if (($webhook_auto_setup_status ?? null) === 'success')
                        <div class="cc-card" style="background:#f0fdf4;border-color:#bbf7d0;">
                            <div style="display:flex;align-items:flex-start;gap:12px;">
                                <div
                                    style="width:32px;height:32px;border-radius:50%;background:#dcfce7;display:flex;align-items:center;justify-content:center;font-size:16px;color:#15803d;flex-shrink:0;">
                                    &#10003;</div>
                                <div>
                                    <div class="cc-card-title" style="color:#15803d;">Webhook configured automatically
                                    </div>
                                    <div style="font-size:13px;color:#166534;margin-top:4px;">
                                        Zoho Books is configured to notify this middleware when invoices are created.
                                        @if (!empty($webhook_id))
                                            &nbsp;·&nbsp; Webhook <code
                                                style="background:#dcfce7;padding:1px 5px;border-radius:4px;">{{ $webhook_id }}</code>
                                        @endif
                                        @if (!empty($workflow_id))
                                            &nbsp;·&nbsp; Workflow <code
                                                style="background:#dcfce7;padding:1px 5px;border-radius:4px;">{{ $workflow_id }}</code>
                                        @endif
                                    </div>
                                </div>
                            </div>
                        </div>
                    @else
                        <div class="cc-card" style="background:#fef2f2;border-color:#fecaca;">
                            <div style="display:flex;align-items:flex-start;gap:12px;">
                                <div
                                    style="width:32px;height:32px;border-radius:50%;background:#fecaca;display:flex;align-items:center;justify-content:center;font-size:16px;color:#dc2626;flex-shrink:0;">
                                    &#x21;</div>
                                <div>
                                    <div class="cc-card-title" style="color:#dc2626;">Automatic webhook setup failed
                                    </div>
                                    @if (!empty($webhook_auto_setup_error))
                                        <div style="font-size:13px;color:#991b1b;margin-top:4px;">
                                            {{ $webhook_auto_setup_error }}</div>
                                    @endif
                                    <div style="font-size:13px;color:#7f1d1d;margin-top:4px;">Reconnect
                                        {{ $providerLabel }} to retry, or configure the webhook manually.</div>
                                </div>
                            </div>
                        </div>
                    @endif
                @else
                    {{-- All other PMS — webhooks are automatic --}}
                    <div class="cc-card">
                        <div class="cc-card-title">Webhooks</div>
                        <div class="cc-card-desc">{{ $providerLabel }} webhooks are configured automatically when the
                            OAuth connection is complete.</div>
                        <div
                            style="display:flex;align-items:center;gap:10px;padding:12px 14px;background:#f0fdf4;border:1px solid #bbf7d0;border-radius:var(--cc-r-md);font-size:13px;color:#15803d;">
                            <span style="font-size:18px;">&#10003;</span>
                            No manual webhook setup required. Invoice events are received automatically.
                        </div>
                    </div>
                @endif

            </div>

            {{-- ── Email Settings tab ── --}}
            @php $emailConfig = $client->emailConfiguration; @endphp
            <div id="cc-panel-email" class="cc-tab-panel">

                @if ($provider === 'quickbooks')
                    {{-- From Name (read-only, derived from QB company) --}}
                    <div class="cc-card" style="background:var(--cc-bg-2,#f9fafb);border:1px solid var(--cc-border);">
                        <div class="cc-card-title">From Name</div>
                        <div class="cc-card-desc">Payment link emails are sent with this name in the
                            <strong>From</strong> field — pulled automatically from your QuickBooks company name.
                        </div>
                        <div style="display:flex;align-items:center;gap:10px;margin-top:8px;flex-wrap:wrap;">
                            @if (!empty($company_name))
                                <input type="text" name ="company_name" value="{{ $company_name }}" disabled
                                    style="flex:1;max-width:320px;background:var(--cc-bg,#fff);color:var(--cc-text-2,#6b7280);cursor:not-allowed;opacity:.85;">
                                <span style="font-size:12px;color:var(--cc-text-3,#9ca3af);">Not editable — synced from
                                    QuickBooks</span>
                            @else
                                <span style="font-size:13px;color:var(--cc-text-3,#9ca3af);font-style:italic;">
                                    Company name not yet synced.
                                </span>
                            @endif

                            <form method="POST" action="{{ route('inbound.quickbooks.refresh-company-name') }}"
                                style="margin:0;">
                                @csrf
                                <input type="hidden" name="pms_client_id" value="{{ $client->pms_client_id }}">
                                <button type="submit" class="button"
                                    style="font-size:12px;padding:6px 14px;display:inline-flex;align-items:center;gap:6px;">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13"
                                        viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"
                                        stroke-linecap="round" stroke-linejoin="round">
                                        <polyline points="23 4 23 10 17 10"></polyline>
                                        <path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"></path>
                                    </svg>
                                    Refresh from QuickBooks
                                </button>
                            </form>
                        </div>
                    </div>
                @endif

                <form method="POST"
                    action="{{ route('inbound.clients.update-email-config', $client->pms_client_id) }}">
                    @csrf

                    {{-- Subject lines --}}
                    <div class="cc-card">
                        <div class="cc-card-title">Email Subject Lines</div>
                        <div class="cc-card-desc">
                            Customise the subject line for the initial payment link email and for resend emails when an
                            invoice amount changes.
                            Use <code
                                style="background:#f3f4f6;padding:1px 5px;border-radius:3px;font-size:12px;">{invoice_number}</code>,
                            <code
                                style="background:#f3f4f6;padding:1px 5px;border-radius:3px;font-size:12px;">{amount}</code>
                            as variables.
                        </div>

                        <div class="cc-field">
                            <label>Initial email subject</label>
                            <input type="text" name="subject_template" maxlength="500"
                                value="{{ old('subject_template', $emailConfig?->subject_template ?? 'Invoice #{invoice_number} – Payment Required') }}"
                                placeholder="Invoice #{invoice_number} – Payment Required">
                        </div>

                        <div class="cc-field" style="margin-bottom:0;">
                            <label>Resend / updated invoice subject</label>
                            <input type="text" name="subject_template_updated" maxlength="500"
                                value="{{ old('subject_template_updated', $emailConfig?->subject_template_updated ?? 'Updated: Invoice #{invoice_number} – Payment Required') }}"
                                placeholder="Updated: Invoice #{invoice_number} – Payment Required">
                        </div>
                    </div>

                    {{-- Brand colour --}}
                    <div class="cc-card">
                        <div class="cc-card-title">Brand Colour</div>
                        <div class="cc-card-desc">Used for the "Pay Now" button in payment link emails. Your company
                            logo is taken from the <strong>Company Logo</strong> section in the Connection tab.</div>

                        <div style="display:flex;align-items:center;gap:12px;">
                            <input type="color" id="primary-color-picker"
                                value="{{ old('primary_color', $emailConfig?->primary_color ?? '#2196F3') }}"
                                style="width:44px;height:36px;padding:2px;border:1px solid var(--cc-border);border-radius:var(--cc-r-sm);cursor:pointer;background:#fff;"
                                oninput="document.getElementById('primary-color-text').value=this.value">
                            <input type="text" id="primary-color-text" name="primary_color" maxlength="7"
                                value="{{ old('primary_color', $emailConfig?->primary_color ?? '#2196F3') }}"
                                placeholder="#2196F3" pattern="^#[0-9a-fA-F]{6}$" style="width:110px;"
                                oninput="if(/^#[0-9a-fA-F]{6}$/.test(this.value))document.getElementById('primary-color-picker').value=this.value">
                            <div id="color-preview"
                                style="width:80px;height:36px;border-radius:var(--cc-r-sm);border:1px solid var(--cc-border);background:{{ $emailConfig?->primary_color ?? '#2196F3' }};transition:background .2s;">
                            </div>
                            <span style="font-size:12px;color:var(--cc-text-3);">Preview</span>
                        </div>
                        <script>
                            document.getElementById('primary-color-text').addEventListener('input', function() {
                                if (/^#[0-9a-fA-F]{6}$/.test(this.value)) {
                                    document.getElementById('color-preview').style.background = this.value;
                                }
                            });
                            document.getElementById('primary-color-picker').addEventListener('input', function() {
                                document.getElementById('color-preview').style.background = this.value;
                            });
                        </script>
                    </div>

                    @if ($provider !== 'quickbooks')
                        {{-- From name --}}
                        <div class="cc-card">
                            <div class="cc-card-title">Sender Name</div>
                            <div class="cc-card-desc">The name customers see as the sender of payment emails
                                (e.g. "{{ $client?->client_name }}"). Leave blank to use the system default.</div>

                            <div class="cc-field" style="margin-bottom:0;">
                                <label>From name</label>
                                <input type="text" name="from_name" maxlength="255"
                                    value="{{ old('from_name', $emailConfig?->from_name ?? '') }}"
                                    placeholder="{{ $client?->client_name ?? 'Your Company Name' }}">
                            </div>
                        </div>
                    @endif

                    {{-- Reply-to --}}
                    <div class="cc-card">
                        <div class="cc-card-title">Reply-To Address</div>
                        <div class="cc-card-desc">When customers reply to payment emails, their reply goes to this
                            address. Leave blank to use the system default.</div>

                        <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;">
                            <div class="cc-field" style="margin-bottom:0;">
                                <label>Reply-to email</label>
                                <input type="email" name="reply_to_email" maxlength="255"
                                    value="{{ old('reply_to_email', $emailConfig?->reply_to_email ?? '') }}"
                                    placeholder="billing@yourfirm.com">
                            </div>
                            <div class="cc-field" style="margin-bottom:0;">
                                <label>Reply-to name <span
                                        style="font-weight:400;color:var(--cc-text-3);">(optional)</span></label>
                                <input type="text" name="reply_to_name" maxlength="255"
                                    value="{{ old('reply_to_name', $emailConfig?->reply_to_name ?? '') }}"
                                    placeholder="Billing Team">
                            </div>
                        </div>
                    </div>

                    {{-- Body header / footer --}}
                    <div class="cc-card">
                        <div class="cc-card-title">Email Body Content</div>
                        <div class="cc-card-desc">
                            Optional text shown above and below the invoice summary in the email.
                            Available variables:
                            @foreach (['{merchant_name}', '{customer_name}', '{invoice_number}', '{amount}', '{due_date}', '{merchant_email}'] as $v)
                                <code
                                    style="background:#f3f4f6;padding:1px 5px;border-radius:3px;font-size:11px;">{{ $v }}</code>{{ !$loop->last ? '' : '' }}
                            @endforeach
                        </div>

                        <div class="cc-field">
                            <label>Header text <span style="font-weight:400;color:var(--cc-text-3);">(appears above
                                    invoice summary)</span></label>
                            <textarea name="body_header" rows="3" maxlength="5000"
                                style="width:100%;padding:8px 12px;border:1px solid var(--cc-border);border-radius:var(--cc-r-sm);font-size:13px;font-family:inherit;resize:vertical;background:#fafafa;"
                                placeholder="Dear {customer_name}, please find your invoice below.">{{ old('body_header', $emailConfig?->body_header ?? '') }}</textarea>
                        </div>

                        <div class="cc-field" style="margin-bottom:0;">
                            <label>Footer text <span style="font-weight:400;color:var(--cc-text-3);">(appears below
                                    invoice summary)</span></label>
                            <textarea name="body_footer" rows="3" maxlength="5000"
                                style="width:100%;padding:8px 12px;border:1px solid var(--cc-border);border-radius:var(--cc-r-sm);font-size:13px;font-family:inherit;resize:vertical;background:#fafafa;"
                                placeholder="Thank you for your business. Contact us at {merchant_email} with any questions.">{{ old('body_footer', $emailConfig?->body_footer ?? '') }}</textarea>
                        </div>
                    </div>

                    {{-- Per-trigger templates (law firms): the subject/body above is the base every
                         template starts from; billable hours invoices, flat fee invoices and Trust
                         Requests (retainer requests) each get their own. --}}
                    @if ($client->requiresIoltaMid())
                        @php
                            $emailTemplates = (array) ($emailConfig?->templates ?? []);
                            $templateTabs = [
                                \Modules\Payment\Services\PaymentEmailTemplate::BILLABLE => [
                                    'label'   => 'Billable hours invoice',
                                    'desc'    => 'Clio invoices on an hourly matter, and Lawcus invoices with time entries or expenses. Blank fields use the email settings above.',
                                    'subject' => $emailConfig?->subject_template ?? 'Invoice #{invoice_number} – Payment Required',
                                    'updated' => $emailConfig?->subject_template_updated ?? 'Updated: Invoice #{invoice_number} – Payment Required',
                                    'reminder' => $client->reminder_subject_template ?? 'Reminder: Invoice {invoice_number} is awaiting payment',
                                ],
                                \Modules\Payment\Services\PaymentEmailTemplate::FLAT_FEE => [
                                    'label'   => 'Flat fee invoice',
                                    'desc'    => 'Clio invoices on a flat fee matter, and Lawcus invoices whose lines are all flat fees. Blank fields use the email settings above.',
                                    'subject' => $emailConfig?->subject_template ?? 'Invoice #{invoice_number} – Payment Required',
                                    'updated' => $emailConfig?->subject_template_updated ?? 'Updated: Invoice #{invoice_number} – Payment Required',
                                    'reminder' => $client->reminder_subject_template ?? 'Reminder: Invoice {invoice_number} is awaiting payment',
                                ],
                                \Modules\Payment\Services\PaymentEmailTemplate::RETAINER => [
                                    'label'   => 'Retainer request',
                                    'desc'    => 'Trust Requests. The email reads as a retainer deposit request ("Deposit Amount", not "Invoice"). Put the firm\'s payment methods here — this replaces the separate payment methods email.',
                                    'subject' => \Modules\Payment\Services\PaymentEmailTemplate::RETAINER_SUBJECT,
                                    'updated' => \Modules\Payment\Services\PaymentEmailTemplate::RETAINER_SUBJECT_UPDATED,
                                    'reminder' => \Modules\Payment\Services\PaymentEmailTemplate::RETAINER_REMINDER_SUBJECT,
                                ],
                            ];
                            if (($provider ?? null) === 'lawcus') {
                                $templateTabs[\Modules\Payment\Services\PaymentEmailTemplate::RECORDING_FEE] = [
                                    'label'   => 'Recording fee',
                                    'desc'    => 'Lawcus invoices with an expense in the "'.\Modules\Payment\Services\PaymentEmailTemplate::RECORDING_FEE_ACTIVITY.'" activity category — the matter\'s last invoice. Invoices paid from trust ($0 due) are never emailed. Blank fields use the email settings above.',
                                    'subject' => $emailConfig?->subject_template ?? 'Invoice #{invoice_number} – Payment Required',
                                    'updated' => $emailConfig?->subject_template_updated ?? 'Updated: Invoice #{invoice_number} – Payment Required',
                                    'reminder' => $client->reminder_subject_template ?? 'Reminder: Invoice {invoice_number} is awaiting payment',
                                ];
                            }
                        @endphp
                        <div class="cc-card">
                            <div class="cc-card-title">Templates by Trigger</div>
                            <div class="cc-card-desc">
                                The email is picked automatically: Trust Requests use the retainer request template,
                                flat fee invoices the flat fee template, and every other invoice the billable hours
                                template. A field left blank uses the email settings above. The same variables work here.
                            </div>

                            <div role="tablist" aria-label="Email template" id="email-tpl-tabs"
                                style="display:flex;gap:4px;border-bottom:1px solid var(--cc-border);margin-bottom:14px;">
                                @foreach ($templateTabs as $kind => $tab)
                                    <button type="button" role="tab" id="email-tpl-tab-{{ $kind }}"
                                        aria-controls="email-tpl-panel-{{ $kind }}"
                                        aria-selected="{{ $loop->first ? 'true' : 'false' }}" tabindex="{{ $loop->first ? '0' : '-1' }}"
                                        style="padding:8px 14px;border:none;background:none;cursor:pointer;font:inherit;font-size:13px;font-weight:600;margin-bottom:-1px;border-bottom:2px solid {{ $loop->first ? '#132238' : 'transparent' }};color:{{ $loop->first ? '#132238' : '#6b7c93' }};">
                                        {{ $tab['label'] }}
                                    </button>
                                @endforeach
                            </div>

                            @foreach ($templateTabs as $kind => $tab)
                                @php $tpl = (array) ($emailTemplates[$kind] ?? []); @endphp
                                <div id="email-tpl-panel-{{ $kind }}" role="tabpanel"
                                    aria-labelledby="email-tpl-tab-{{ $kind }}" tabindex="0" @unless ($loop->first) hidden @endunless>
                                    <p style="font-size:12px;color:var(--cc-text-2);margin:0 0 12px;">{{ $tab['desc'] }}</p>

                                    <div class="cc-field">
                                        <label for="email-tpl-{{ $kind }}-subject">Initial email subject</label>
                                        <input type="text" id="email-tpl-{{ $kind }}-subject" name="templates[{{ $kind }}][subject]" maxlength="500"
                                            value="{{ old("templates.$kind.subject", $tpl['subject'] ?? '') }}"
                                            placeholder="{{ $tab['subject'] }}">
                                    </div>
                                    <div class="cc-field">
                                        <label for="email-tpl-{{ $kind }}-updated">Resend / updated subject</label>
                                        <input type="text" id="email-tpl-{{ $kind }}-updated" name="templates[{{ $kind }}][subject_updated]" maxlength="500"
                                            value="{{ old("templates.$kind.subject_updated", $tpl['subject_updated'] ?? '') }}"
                                            placeholder="{{ $tab['updated'] }}">
                                    </div>
                                    <div class="cc-field">
                                        <label for="email-tpl-{{ $kind }}-reminder">Reminder subject</label>
                                        <input type="text" id="email-tpl-{{ $kind }}-reminder" name="templates[{{ $kind }}][reminder_subject]" maxlength="500"
                                            value="{{ old("templates.$kind.reminder_subject", $tpl['reminder_subject'] ?? '') }}"
                                            placeholder="{{ $tab['reminder'] }}">
                                    </div>
                                    <div class="cc-field">
                                        <label for="email-tpl-{{ $kind }}-header">Header text</label>
                                        <textarea id="email-tpl-{{ $kind }}-header" name="templates[{{ $kind }}][body_header]" rows="3" maxlength="5000"
                                            style="width:100%;padding:8px 12px;border:1px solid var(--cc-border);border-radius:var(--cc-r-sm);font-size:13px;font-family:inherit;resize:vertical;background:#fafafa;">{{ old("templates.$kind.body_header", $tpl['body_header'] ?? '') }}</textarea>
                                    </div>
                                    <div class="cc-field">
                                        <label for="email-tpl-{{ $kind }}-footer">Footer text</label>
                                        <textarea id="email-tpl-{{ $kind }}-footer" name="templates[{{ $kind }}][body_footer]" rows="3" maxlength="5000"
                                            style="width:100%;padding:8px 12px;border:1px solid var(--cc-border);border-radius:var(--cc-r-sm);font-size:13px;font-family:inherit;resize:vertical;background:#fafafa;">{{ old("templates.$kind.body_footer", $tpl['body_footer'] ?? '') }}</textarea>
                                    </div>
                                    @php
                                        // Invoice templates follow the base PDF setting until saved; a retainer request has no invoice PDF by default.
                                        $tplPdf = (bool) ($tpl['attach_pdf'] ?? ($kind !== \Modules\Payment\Services\PaymentEmailTemplate::RETAINER ? ($emailConfig ? $emailConfig->attach_pdf : true) : false));
                                    @endphp
                                    <label style="display:flex;align-items:center;gap:8px;font-size:13px;margin:0;">
                                        <input type="hidden" name="templates[{{ $kind }}][attach_pdf]" value="0">
                                        <input type="checkbox" name="templates[{{ $kind }}][attach_pdf]" value="1" @checked(old("templates.$kind.attach_pdf", $tplPdf ? '1' : '0') === '1')>
                                        Attach the PDF to this email
                                    </label>
                                </div>
                            @endforeach

                            <script>
                                (function() {
                                    var tabs = Array.prototype.slice.call(document.querySelectorAll('#email-tpl-tabs [role=tab]'));

                                    function select(tab) {
                                        tabs.forEach(function(t) {
                                            var on = t === tab;
                                            t.setAttribute('aria-selected', on ? 'true' : 'false');
                                            t.tabIndex = on ? 0 : -1;
                                            t.style.borderBottomColor = on ? '#132238' : 'transparent';
                                            t.style.color = on ? '#132238' : '#6b7c93';
                                            document.getElementById(t.getAttribute('aria-controls')).hidden = !on;
                                        });
                                    }

                                    tabs.forEach(function(tab, i) {
                                        tab.addEventListener('click', function() { select(tab); });
                                        // Arrow keys move between tabs (WAI-ARIA tabs pattern).
                                        tab.addEventListener('keydown', function(e) {
                                            var step = e.key === 'ArrowRight' ? 1 : e.key === 'ArrowLeft' ? -1 : 0;
                                            if (!step) return;
                                            e.preventDefault();
                                            var next = tabs[(i + step + tabs.length) % tabs.length];
                                            select(next);
                                            next.focus();
                                        });
                                    });
                                })();
                            </script>
                        </div>
                    @endif

                    {{-- PDF attachment toggle — QuickBooks uses the merged Disabled/QB PDF/SimpHub PDF
                         selector on the Connection tab instead, since "disabled" there needs to set
                         this same attach_pdf flag alongside qb_use_native_pdf. --}}
                    @if ($provider !== 'quickbooks')
                        <div class="cc-card">
                            <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;">
                                <div>
                                    <div class="cc-card-title" style="margin-bottom:2px;">Attach Invoice PDF</div>
                                    <div style="font-size:13px;color:var(--cc-text-2);">When enabled, the invoice PDF is
                                        attached to the payment link email.</div>
                                </div>
                                @php $attachPdf = $emailConfig ? $emailConfig->attach_pdf : true; @endphp
                                <div
                                    style="display:flex;border:1px solid rgba(19,34,56,.15);border-radius:8px;overflow:hidden;font-size:12px;font-weight:700;">
                                    <input type="hidden" name="attach_pdf" id="attach-pdf-val"
                                        value="{{ $attachPdf ? '1' : '0' }}">
                                    <button type="button" id="attach-pdf-on"
                                        onclick="emailToggle('attach-pdf-val','attach-pdf-on','attach-pdf-off',true)"
                                        style="padding:5px 14px;border:none;cursor:pointer;font-family:inherit;{{ $attachPdf ? 'background:#132238;color:#fff;' : 'background:#fff;color:#9ca3af;' }}">ON</button>
                                    <button type="button" id="attach-pdf-off"
                                        onclick="emailToggle('attach-pdf-val','attach-pdf-on','attach-pdf-off',false)"
                                        style="padding:5px 14px;border:none;border-left:1px solid rgba(19,34,56,.15);cursor:pointer;font-family:inherit;{{ $attachPdf ? 'background:#fff;color:#9ca3af;' : 'background:#f1f5f9;color:#374151;' }}">OFF</button>
                                </div>
                            </div>
                        </div>
                    @endif

                    {{-- <div style="display:flex;justify-content:flex-end;">
                        <button type="submit" class="button primary" style="font-size:13px;padding:9px 24px;">Save
                            email settings</button>
                    </div> --}}
                    <div class="cc-action-bar">

                        <button type="button" id="previewEmailBtn" class="button button-light">

                            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"
                                viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z" />
                                <circle cx="12" cy="12" r="3" />
                            </svg>

                            Preview Email

                        </button>

                        <button type="submit" class="button primary">

                            Save Email Settings

                        </button>

                    </div>

                    @error('primary_color')
                        <p style="font-size:12px;color:#dc2626;margin-top:6px;">{{ $message }}</p>
                    @enderror
                    @error('reply_to_email')
                        <p style="font-size:12px;color:#dc2626;margin-top:6px;">{{ $message }}</p>
                    @enderror
                </form>

                <script>
                    function emailToggle(valId, onId, offId, on) {
                        document.getElementById(valId).value = on ? '1' : '0';
                        document.getElementById(onId).style.background = on ? '#132238' : '#fff';
                        document.getElementById(onId).style.color = on ? '#fff' : '#9ca3af';
                        document.getElementById(offId).style.background = on ? '#fff' : '#f1f5f9';
                        document.getElementById(offId).style.color = on ? '#9ca3af' : '#374151';
                    }
                </script>



            </div>{{-- end cc-panel-email --}}

            {{-- Email Preview Modal --}}
            <div id="emailPreviewModal" class="cc-preview-overlay">

                <div class="cc-preview-modal">

                    <div class="cc-preview-header">

                        <div class="cc-preview-title">
                            Email Preview
                        </div>

                        @if ($client->requiresIoltaMid())
                            {{-- Law firms: preview each trigger's template (see Templates by Trigger). --}}
                            <label style="display:flex;align-items:center;gap:6px;font-size:13px;margin-left:auto;margin-right:12px;">
                                Template
                                <select id="previewTemplate" style="font:inherit;font-size:13px;padding:4px 8px;">
                                    <option value="{{ \Modules\Payment\Services\PaymentEmailTemplate::BILLABLE }}">Billable hours invoice</option>
                                    <option value="{{ \Modules\Payment\Services\PaymentEmailTemplate::FLAT_FEE }}">Flat fee invoice</option>
                                    <option value="{{ \Modules\Payment\Services\PaymentEmailTemplate::RETAINER }}">Retainer request</option>
                                    @if (($provider ?? null) === 'lawcus')
                                        <option value="{{ \Modules\Payment\Services\PaymentEmailTemplate::RECORDING_FEE }}">Recording fee</option>
                                    @endif
                                </select>
                            </label>
                        @endif

                        <button type="button" id="closePreview" class="cc-preview-close">

                            ✕

                        </button>

                    </div>


                    <div id="emailPreviewContent" class="cc-preview-body">

                        <div style="background:#fff;padding:35px;border-radius:8px;">

                            <div id="previewCompanyName"
                                style="font-size:18px;font-weight:600;margin-bottom:15px;color:#333;">
                            </div>

                            <h2 id="previewSubject"></h2>

                            <p id="previewHeader"></p>

                            <table width="100%" cellspacing="0" cellpadding="12"
                                style="border-collapse:collapse;border:1px solid #ddd;margin:25px 0;">

                                <tr>
                                    <td><strong id="previewNumberLabel">Invoice Number</strong></td>
                                    <td>#1234</td>
                                </tr>

                                <tr>
                                    <td><strong id="previewAmountLabel">Amount Due</strong></td>
                                    <td>USD 00.00</td>
                                </tr>

                                <tr>
                                    <td><strong>Due Date</strong></td>
                                    <td>{{ now()->format('Y-m-d') }}</td>
                                </tr>

                            </table>

                            <button id="previewPayButton"
                                style="padding:12px 30px;color:#fff;border:none;border-radius:6px;cursor:pointer;">

                                Pay Now

                            </button>

                            <br><br>

                            <div id="previewFooter"></div>

                        </div>

                    </div>

                    <div class="cc-preview-footer">

                        <button type="button" id="closePreviewBottom" class="button">

                            Close

                        </button>

                    </div>

                </div>

            </div>


            {{-- ── Invoices tab ── --}}
            <div id="cc-panel-invoices" class="cc-tab-panel">

                <div class="cc-card">

                    <div class="cc-card-title">
                        Invoice List
                    </div>

                    <div class="cc-card-desc">
                        All invoices for this account.
                    </div>

                    @if ($invoices->count())

                        <table class="cc-table">
                            <thead>
                                <tr>
                                    <th>Invoice No.</th>
                                    <th>Recipient Email</th>
                                    <th>Amount</th>
                                    <th>Invoice Created Date</th>
                                    <th>Email Status</th>
                                    <th>Payment Status</th>
                                    <th>Action</th>
                                </tr>
                            </thead>

                            <tbody>
                                @forelse ($invoices as $invoice)
                                    <tr>

                                        <td>
                                            {{ $invoice->invoice_number ? '#' . $invoice->invoice_number : '-' }}
                                            @if ($invoice->fund_type === 'TRUST')
                                                <span style="display:inline-block;margin-left:6px;padding:1px 7px;border-radius:999px;background:#ede9fe;color:#5b21b6;font-size:11px;font-weight:600;">Trust</span>
                                            @endif
                                        </td>
                                        <td class="ia-email">{{ $invoice->recipient_email_list ?: '-' }}</td>

                                        <td>
                                            {{ !is_null($invoice->amount_cents) ? number_format($invoice->amount_cents / 100, 2) : '-' }}
                                        </td>

                                        <td>
                                            @if ($invoice->created_at)
                                                <time class="js-local-time" data-format="date" datetime="{{ $invoice->created_at->copy()->utc()->toIso8601String() }}">{{ $invoice->created_at->format('Y-m-d') }}</time>
                                            @else
                                                -
                                            @endif
                                        </td>

                                        @foreach ([$invoice->email_status, $invoice->payment_status] as $listStatus)
                                            @php
                                                $tone = [
                                                    'success' => 'background:#dcfce7;color:#166534;',
                                                    'danger'  => 'background:#fee2e2;color:#991b1b;',
                                                    'warning' => 'background:#fef3c7;color:#92400e;',
                                                    'info'    => 'background:#dbeafe;color:#1e40af;',
                                                    'neutral' => 'background:#f3f4f6;color:#374151;',
                                                ][$listStatus['tone']] ?? '';
                                            @endphp
                                            <td>
                                                <span style="display:inline-block;padding:2px 9px;border-radius:999px;font-size:12px;font-weight:600;{{ $tone }}"
                                                    @if ($listStatus['detail']) title="{{ $listStatus['detail'] }}" @endif>
                                                    {{ $listStatus['label'] }}
                                                </span>
                                                @if ($listStatus['at'])
                                                    <div style="font-size:12px;color:#4b5563;margin-top:3px;">
                                                        <time class="js-local-time" datetime="{{ $listStatus['at']->copy()->utc()->toIso8601String() }}">{{ $listStatus['at']->copy()->utc()->format('M j, Y g:i A') }} UTC</time>
                                                    </div>
                                                @endif
                                                @if ($listStatus['detail'])
                                                    <div style="font-size:12px;color:#4b5563;margin-top:2px;max-width:240px;">
                                                        {{ \Illuminate\Support\Str::limit($listStatus['detail'], 180) }}
                                                    </div>
                                                @endif
                                            </td>
                                        @endforeach
                                        <td class="ia-cell">
                                            @php
                                                $linkFor = $invoice->invoice_number ? 'invoice #' . $invoice->invoice_number : 'this invoice';
                                                $canSend = !empty($invoice->recipient_emails) && $invoice->has_payment_link;
                                                // Every invoice has at least its PDF under "More".
                                                $hasMore = true;
                                            @endphp
                                            {{-- One compact row: the main action, History, and the rest under "More". --}}
                                            <div class="ia-actions">
                                                @if ($canSend)
                                                    <form action="{{ route('inbound.clients.resend-invoice', ['pms_client_id' => $client->pms_client_id, 'invoice' => $invoice->id]) }}" method="POST">
                                                        @csrf
                                                        <input type="hidden" name="provider" value="{{ $provider }}">
                                                        <button type="submit" class="ia-btn ia-primary"
                                                            aria-label="{{ $invoice->has_been_sent ? 'Resend' : 'Send' }} {{ $linkFor }}">
                                                            {{ $invoice->has_been_sent ? 'Resend' : 'Send' }}
                                                        </button>
                                                    </form>
                                                @endif

                                                {{-- Pay on terminal: the customer taps their card on the merchant's N96 (TerminalHub). --}}
                                                @if ($cardPresent && isset($cardPresent['quotes'][$invoice->id]))
                                                    @php $quote = $cardPresent['quotes'][$invoice->id]; @endphp
                                                    <details class="ia-more">
                                                        <summary class="ia-btn" aria-label="Pay {{ $linkFor }} on a card terminal">Pay on terminal <span aria-hidden="true">&#9662;</span></summary>
                                                        <div class="ia-menu" style="min-width:260px;padding:12px;">
                                                            @if ($cardPresent['terminals'] === [])
                                                                <p style="margin:0;font-size:13px;color:#4b5563;">{{ $cardPresent['terminals_error'] ?? 'No active terminal. Ask your SimpHub admin to approve one.' }}</p>
                                                            @else
                                                                <form action="{{ route('inbound.clients.terminal-pay', ['pms_client_id' => $client->pms_client_id, 'invoice' => $invoice->id]) }}" method="POST">
                                                                    @csrf
                                                                    <dl style="margin:0 0 10px;font-size:13px;display:grid;grid-template-columns:auto auto;gap:2px 12px;">
                                                                        <dt>Invoice</dt><dd style="margin:0;text-align:right;">${{ number_format($quote['amount_cents'] / 100, 2) }}</dd>
                                                                        <dt>Card fee</dt><dd style="margin:0;text-align:right;">${{ number_format($quote['fee_cents'] / 100, 2) }}</dd>
                                                                        <dt style="font-weight:700;">Customer pays</dt><dd style="margin:0;text-align:right;font-weight:700;">${{ number_format($quote['total_cents'] / 100, 2) }}</dd>
                                                                    </dl>
                                                                    <label for="pos-{{ $invoice->id }}" style="display:block;font-size:12px;font-weight:600;margin-bottom:4px;">Terminal</label>
                                                                    <select id="pos-{{ $invoice->id }}" name="pos" style="width:100%;padding:6px 8px;border:1px solid #d6dce5;border-radius:6px;font-size:13px;margin-bottom:10px;">
                                                                        @foreach ($cardPresent['terminals'] as $terminal)
                                                                            <option value="{{ $terminal['pos_terminal_id'] }}">{{ $terminal['label'] ?? 'Terminal' }}{{ ($terminal['online'] ?? false) ? '' : ' (offline: it waits until the terminal is back)' }}</option>
                                                                        @endforeach
                                                                        @if (count($cardPresent['terminals']) > 1)
                                                                            <option value="">Every terminal</option>
                                                                        @endif
                                                                    </select>
                                                                    <button type="submit" class="ia-btn ia-primary" style="width:100%;justify-content:center;">Send ${{ number_format($quote['total_cents'] / 100, 2) }} to terminal</button>
                                                                </form>
                                                            @endif
                                                        </div>
                                                    </details>
                                                @endif

                                                {{-- Everything that has happened to this invoice so far, in plain words. --}}
                                                <button type="button" class="ia-btn js-invoice-history"
                                                    data-url="{{ route('inbound.clients.invoice-history', ['pms_client_id' => $client->pms_client_id, 'invoice' => $invoice->id]) }}"
                                                    aria-haspopup="dialog"
                                                    aria-label="Show the history of {{ $linkFor }}">History</button>

                                                @if ($hasMore)
                                                    <details class="ia-more">
                                                        <summary class="ia-btn" aria-label="More actions for {{ $linkFor }}">More <span aria-hidden="true">&#9662;</span></summary>
                                                        <div class="ia-menu">
                                                            {{-- The customer's own link: opening it sends nothing, and the visit is logged as staff. --}}
                                                            @if ($invoice->payment_url)
                                                                <a href="{{ $invoice->staff_view_url ?? $invoice->payment_url }}" target="_blank" rel="noopener noreferrer"
                                                                    class="ia-item"
                                                                    aria-label="Open the payment link for {{ $linkFor }} (opens in a new tab)">Open payment link</a>
                                                                <button type="button" class="ia-item js-copy-payment-link"
                                                                    data-url="{{ $invoice->payment_url }}"
                                                                    aria-label="Copy the payment link for {{ $linkFor }}">Copy payment link</button>
                                                            @endif

                                                            {{-- The merchant's copy of the invoice, made on request. --}}
                                                            @php $pdfRoute = route('inbound.clients.invoice-pdf', ['pms_client_id' => $client->pms_client_id, 'invoice' => $invoice->id]); @endphp
                                                            <a href="{{ $pdfRoute }}" target="_blank" rel="noopener noreferrer" class="ia-item"
                                                                aria-label="View the PDF of {{ $linkFor }} (opens in a new tab)">View invoice PDF</a>
                                                            <a href="{{ $pdfRoute }}?download=1" class="ia-item" download
                                                                aria-label="Download the PDF of {{ $linkFor }}">Download invoice PDF</a>

                                                            {{-- Pause stops this invoice's reminders (e.g. a check is in the mail);
                                                                 Resume sends one now and restarts the reminder schedule. --}}
                                                            @if ($invoice->can_pause_reminders)
                                                                <form action="{{ route('inbound.clients.invoice-reminders', ['pms_client_id' => $client->pms_client_id, 'invoice' => $invoice->id]) }}" method="POST">
                                                                    @csrf
                                                                    <input type="hidden" name="action" value="{{ $invoice->reminders_paused ? 'resume' : 'pause' }}">
                                                                    <button type="submit" class="ia-item"
                                                                        aria-label="{{ $invoice->reminders_paused ? 'Resume reminders for ' : 'Pause reminders for ' }}{{ $linkFor }}">
                                                                        {{ $invoice->reminders_paused ? 'Resume reminders' : 'Pause reminders' }}
                                                                    </button>
                                                                </form>
                                                            @endif
                                                        </div>
                                                    </details>
                                                @endif
                                            </div>

                                            {{-- Terminal payment status, kept current while one is open. --}}
                                            @php $terminalStatus = $cardPresent['statuses'][$invoice->id] ?? null; @endphp
                                            @if ($cardPresent && $terminalStatus)
                                                @php
                                                    $terminalTone = [
                                                        'success' => 'background:#dcfce7;color:#166534;',
                                                        'warning' => 'background:#fef3c7;color:#92400e;',
                                                        'info'    => 'background:#dbeafe;color:#1e40af;',
                                                        'neutral' => 'background:#f3f4f6;color:#374151;',
                                                    ][$terminalStatus['tone']] ?? '';
                                                @endphp
                                                <div class="js-terminal-status" data-invoice="{{ $invoice->id }}" data-version="{{ $terminalStatus['version'] }}"
                                                    data-open="{{ $terminalStatus['open'] ? '1' : '0' }}" style="margin-top:8px;" aria-live="polite">
                                                    <span style="display:inline-block;padding:2px 9px;border-radius:999px;font-size:12px;font-weight:600;{{ $terminalTone }}">{{ $terminalStatus['label'] }}</span>
                                                    @if ($terminalStatus['detail'])
                                                        <div style="font-size:12px;color:#4b5563;margin-top:2px;max-width:240px;">{{ $terminalStatus['detail'] }}</div>
                                                    @endif
                                                    @if ($terminalStatus['can_withdraw'])
                                                        <form action="{{ route('inbound.clients.terminal-withdraw', ['pms_client_id' => $client->pms_client_id, 'invoice' => $invoice->id]) }}" method="POST" style="display:inline;"
                                                            onsubmit="return confirm('Withdraw this payment from the terminal?');">
                                                            @csrf
                                                            <button type="submit" class="ia-btn" style="margin-top:4px;" aria-label="Withdraw the terminal payment for {{ $linkFor }}">Withdraw</button>
                                                        </form>
                                                    @endif
                                                    @if ($terminalStatus['retry_request_id'])
                                                        <form action="{{ route('inbound.clients.terminal-retry', ['pms_client_id' => $client->pms_client_id, 'invoice' => $invoice->id]) }}" method="POST" style="display:inline;">
                                                            @csrf
                                                            <button type="submit" class="ia-btn" style="margin-top:4px;" aria-label="Check the terminal payment for {{ $linkFor }} again">Check again</button>
                                                        </form>
                                                    @endif
                                                </div>
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="7" class="text-center">
                                            No invoices found.
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>

                        </table>

                        <div id="payment-link-copy-status" class="sr-only" role="status" aria-live="polite"
                            style="position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0,0,0,0);"></div>
                        <script>
                            document.addEventListener('click', function (e) {
                                var btn = e.target.closest('.js-copy-payment-link');
                                if (!btn) { return; }
                                var status = document.getElementById('payment-link-copy-status');
                                var done = function (ok) {
                                    var original = btn.dataset.label || btn.textContent;
                                    btn.dataset.label = original;
                                    btn.textContent = ok ? 'Copied' : 'Copy failed';
                                    if (status) { status.textContent = ok ? 'Payment link copied.' : 'Could not copy the payment link.'; }
                                    setTimeout(function () { btn.textContent = original; }, 2000);
                                };
                                if (navigator.clipboard && window.isSecureContext) {
                                    navigator.clipboard.writeText(btn.dataset.url).then(function () { done(true); }, function () { done(false); });
                                } else {
                                    window.prompt('Copy the payment link:', btn.dataset.url);
                                }
                            });
                        </script>
                        @if ($cardPresent)
                            {{-- While a terminal payment is open, ask every 5 seconds whether it moved on
                                 (on the terminal, paying, paid...) and reload the list when it did. --}}
                            <script>
                                (function () {
                                    var url = @json(route('inbound.clients.terminal-status', ['pms_client_id' => $client->pms_client_id]));
                                    var tick = function () {
                                        var open = Array.prototype.slice.call(document.querySelectorAll('.js-terminal-status[data-open="1"]'));
                                        if (!open.length) { return; }
                                        var query = open.map(function (el) { return 'ids[]=' + encodeURIComponent(el.dataset.invoice); }).join('&');
                                        fetch(url + '?' + query, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
                                            .then(function (r) { return r.ok ? r.json() : null; })
                                            .then(function (data) {
                                                if (!data) { setTimeout(tick, 15000); return; }
                                                var changed = open.some(function (el) {
                                                    var s = data.statuses[el.dataset.invoice];
                                                    return !s || s.version !== el.dataset.version;
                                                });
                                                if (changed) { window.location.reload(); } else { setTimeout(tick, 5000); }
                                            })
                                            .catch(function () { setTimeout(tick, 15000); });
                                    };
                                    setTimeout(tick, 5000);
                                })();
                            </script>
                        @endif

                        {{-- Invoice history: filled from the audit log when "History" is clicked. --}}
                        <style>
                            #invoice-history-dialog { width: min(640px, calc(100vw - 32px)); max-height: 80vh; padding: 0; border: 1px solid #e5e7eb; border-radius: 10px; box-shadow: 0 20px 40px rgba(0,0,0,.18); color: #111827; background: #fff; }
                            #invoice-history-dialog::backdrop { background: rgba(17,24,39,.45); }
                            #invoice-history-dialog .ih-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 14px 18px; border-bottom: 1px solid #e5e7eb; position: sticky; top: 0; background: #fff; }
                            #invoice-history-dialog h2 { margin: 0; font-size: 16px; font-weight: 600; }
                            #invoice-history-dialog .ih-body { padding: 8px 18px 18px; overflow-y: auto; max-height: calc(80vh - 56px); }
                            #invoice-history-dialog .ih-note { font-size: 12px; color: #4b5563; margin: 8px 0 4px; }
                            #invoice-history-dialog ol { list-style: none; margin: 0; padding: 0; }
                            #invoice-history-dialog li { display: grid; grid-template-columns: 12px 1fr; gap: 10px; padding: 10px 0; border-bottom: 1px solid #f3f4f6; }
                            #invoice-history-dialog li:last-child { border-bottom: 0; }
                            #invoice-history-dialog .ih-dot { width: 10px; height: 10px; border-radius: 50%; margin-top: 5px; background: #9ca3af; }
                            #invoice-history-dialog .ih-dot.success { background: #16a34a; }
                            #invoice-history-dialog .ih-dot.danger { background: #dc2626; }
                            #invoice-history-dialog .ih-dot.warning { background: #d97706; }
                            #invoice-history-dialog .ih-dot.info { background: #2563eb; }
                            #invoice-history-dialog .ih-title { font-size: 14px; font-weight: 600; }
                            #invoice-history-dialog .ih-detail { font-size: 13px; color: #374151; margin-top: 2px; overflow-wrap: anywhere; }
                            #invoice-history-dialog .ih-meta { font-size: 12px; color: #4b5563; margin-top: 2px; }
                        </style>
                        <dialog id="invoice-history-dialog" aria-labelledby="invoice-history-title">
                            <div class="ih-head">
                                <h2 id="invoice-history-title">Invoice history</h2>
                                <button type="button" class="button secondary js-invoice-history-close">Close</button>
                            </div>
                            <div class="ih-body">
                                <p class="ih-note">Newest first. Times are shown in your local time.</p>
                                <div id="invoice-history-content" role="status" aria-live="polite"></div>
                            </div>
                        </dialog>
                        <script>
                            // Invoice list times arrive in UTC; show them in the viewer's own timezone.
                            // The server-rendered text (UTC, labelled) stays if the browser can't convert.
                            document.querySelectorAll('time.js-local-time').forEach(function (node) {
                                var d = new Date(node.getAttribute('datetime'));
                                if (isNaN(d)) { return; }
                                if (node.dataset.format === 'date') {
                                    var p = function (n) { return (n < 10 ? '0' : '') + n; };
                                    node.textContent = d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate());
                                } else {
                                    node.textContent = d.toLocaleString(undefined, { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit', timeZoneName: 'short' });
                                }
                                node.title = d.toUTCString();
                            });

                            (function () {
                                var dialog = document.getElementById('invoice-history-dialog');
                                var content = document.getElementById('invoice-history-content');
                                var title = document.getElementById('invoice-history-title');
                                var opener = null;
                                if (!dialog) { return; }

                                var when = function (iso) {
                                    var d = new Date(iso);
                                    return isNaN(d) ? '' : d.toLocaleString(undefined, { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit', timeZoneName: 'short' });
                                };
                                var el = function (tag, cls, text) {
                                    var n = document.createElement(tag);
                                    if (cls) { n.className = cls; }
                                    if (text) { n.textContent = text; }
                                    return n;
                                };
                                var message = function (text) {
                                    content.replaceChildren(el('p', 'ih-note', text));
                                };

                                var render = function (data) {
                                    title.textContent = 'History of invoice ' + data.invoice;
                                    if (!data.entries.length) { message('Nothing has been recorded for this invoice yet.'); return; }

                                    var list = el('ol');
                                    data.entries.forEach(function (entry) {
                                        var item = el('li');
                                        var dot = el('span', 'ih-dot ' + entry.tone);
                                        dot.setAttribute('aria-hidden', 'true');
                                        var body = el('div');
                                        body.appendChild(el('div', 'ih-title', entry.title));
                                        if (entry.detail) { body.appendChild(el('div', 'ih-detail', entry.detail)); }
                                        var meta = entry.last_at ? when(entry.at) + ' to ' + when(entry.last_at) : when(entry.at);
                                        if (entry.who) { meta += ' · ' + entry.who; }
                                        body.appendChild(el('div', 'ih-meta', meta));
                                        item.appendChild(dot);
                                        item.appendChild(body);
                                        list.appendChild(item);
                                    });
                                    content.replaceChildren(list);
                                };

                                document.addEventListener('click', function (e) {
                                    if (e.target.closest('.js-invoice-history-close')) { dialog.close(); return; }

                                    var btn = e.target.closest('.js-invoice-history');
                                    if (!btn) { return; }

                                    opener = btn;
                                    title.textContent = 'Invoice history';
                                    message('Loading…');
                                    dialog.showModal();

                                    fetch(btn.dataset.url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
                                        .then(function (r) { if (!r.ok) { throw new Error(r.status); } return r.json(); })
                                        .then(render)
                                        .catch(function () { message('Could not load the history. Please try again.'); });
                                });

                                // "More" menus: one open at a time; outside click or Esc closes them.
                                var closeMenus = function (except) {
                                    document.querySelectorAll('details.ia-more[open]').forEach(function (d) { if (d !== except) { d.open = false; } });
                                };
                                document.addEventListener('toggle', function (e) {
                                    if (e.target.matches && e.target.matches('details.ia-more') && e.target.open) { closeMenus(e.target); }
                                }, true);
                                document.addEventListener('click', function (e) {
                                    if (!e.target.closest('details.ia-more')) { closeMenus(null); }
                                    if (e.target.closest('.ia-menu a, .js-invoice-history')) { closeMenus(null); }
                                });
                                document.addEventListener('keydown', function (e) {
                                    if (e.key !== 'Escape') { return; }
                                    var open = document.querySelector('details.ia-more[open]');
                                    if (open) { open.open = false; open.querySelector('summary').focus(); }
                                });

                                // Clicking the dimmed background closes it too.
                                dialog.addEventListener('click', function (e) { if (e.target === dialog) { dialog.close(); } });
                                dialog.addEventListener('close', function () { if (opener) { opener.focus(); } });
                            })();
                        </script>
                    @else
                        <div class="alert alert-info">
                            No invoices found.
                        </div>

                    @endif

                </div>

            </div>

            <script>
                document.addEventListener("DOMContentLoaded", function() {

                    const previewModal = document.getElementById("emailPreviewModal");

                    const previewBtn = document.getElementById("previewEmailBtn");

                    const closeBtn = document.getElementById("closePreview");

                    const closeBottomBtn = document.getElementById("closePreviewBottom");


                    //==========================
                    // Open Preview
                    //==========================

                    const previewTemplate = document.getElementById("previewTemplate");

                    if (previewTemplate) {
                        previewTemplate.addEventListener("change", loadEmailPreview);
                    }

                    previewBtn.addEventListener("click", function() {

                        loadEmailPreview();

                        previewModal.style.display = "flex";

                    });


                    //==========================
                    // Close Preview
                    //==========================

                    closeBtn.addEventListener("click", function() {

                        previewModal.style.display = "none";

                    });

                    closeBottomBtn.addEventListener("click", function() {

                        previewModal.style.display = "none";

                    });

                    window.addEventListener("click", function(e) {

                        if (e.target === previewModal) {

                            previewModal.style.display = "none";

                        }

                    });


                    //==========================
                    // Load Preview
                    //==========================

                    function loadEmailPreview() {

                        // Same fallbacks as PaymentEmailTemplate: a blank billable hours or flat fee
                        // field uses the base email settings; a retainer request never falls back
                        // to invoice wording. Without per-trigger templates only the base applies.
                        const kind = previewTemplate ? previewTemplate.value : @json(\Modules\Payment\Services\PaymentEmailTemplate::BILLABLE);
                        const isRetainer = kind === @json(\Modules\Payment\Services\PaymentEmailTemplate::RETAINER);
                        const base = function(name) {
                            return document.querySelector('[name="' + name + '"]').value;
                        };
                        const own = function(name) {
                            const el = document.querySelector('[name="templates[' + kind + '][' + name + ']"]');
                            return el ? el.value : "";
                        };
                        const pick = function(name, baseName, retainerDefault) {
                            return own(name) || (isRetainer ? retainerDefault : base(baseName));
                        };

                        const subject = pick("subject", "subject_template", @json(\Modules\Payment\Services\PaymentEmailTemplate::RETAINER_SUBJECT));

                        const header = pick("body_header", "body_header", "");

                        const footer = pick("body_footer", "body_footer", "");

                        document.getElementById("previewNumberLabel").textContent = isRetainer ? "Request Number" : "Invoice Number";

                        document.getElementById("previewAmountLabel").textContent = isRetainer ? "Deposit Amount" : "Amount Due";

                        const replyEmail = document.querySelector('[name="reply_to_email"]').value;

                        const brandColor = document.querySelector('[name="primary_color"]').value;

                        const companyName = @json($company_name ?? '');

                        document.getElementById("previewCompanyName").textContent = companyName;

                        document.getElementById("previewSubject").textContent = subject;

                        // Escaped like the real email (nl2br(e(...))), so the preview shows what's sent.
                        const asHtml = function(text) {
                            const div = document.createElement("div");
                            div.textContent = text;
                            return div.innerHTML.replace(/\n/g, "<br>");
                        };

                        document.getElementById("previewHeader").innerHTML = asHtml(header);

                        document.getElementById("previewFooter").innerHTML = asHtml(footer);
                        document.getElementById("previewPayButton").style.background =
                            brandColor;
                    }


                    //==========================
                    // Replace Variables
                    //==========================

                    function replaceVariables(text, data) {

                        if (!text) return "";

                        return text

                            .replaceAll("{customer_name}", data.customer_name)

                            .replaceAll("{invoice_number}", data.invoice_number)

                            .replaceAll("{amount}", data.amount)

                            .replaceAll("{due_date}", data.due_date)

                            .replaceAll("{merchant_name}", data.merchant_name)

                            .replaceAll("{merchant_email}", data.merchant_email);

                    }

                });
            </script>

        </x-inbound::client-config-layout>
    @else
        {{-- No client selected — show a minimal prompt --}}
        <div class="shell">
            <section class="panel">
                <p class="eyebrow">{{ $providerLabel }} Configuration</p>
                <h2>No client selected</h2>
                <p class="copy">Add a <code>pms_client_id</code> query parameter to manage a client.</p>
            </section>
        </div>
    @endif

</x-inbound::layouts.master>
