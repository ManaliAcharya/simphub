<x-inbound::layouts.master>
    <style>
        body { font-family: -apple-system, Segoe UI, Roboto, sans-serif; background: #f7f8fa; margin: 0; }

        .page-header { background: #1a1a2e; padding: 20px 32px; display: flex; align-items: center; justify-content: space-between; gap: 16px; flex-wrap: wrap; }
        .page-header h1 { color: #fff; font-size: 18px; font-weight: 700; margin: 0; }
        .page-header .sub { color: rgba(255, 255, 255, .65); font-size: 13px; margin-top: 2px; }
        .page-header a.back { color: rgba(255, 255, 255, .8); font-size: 13px; text-decoration: none; }
        .page-header a.back:hover { color: #fff; text-decoration: underline; }

        .page-body { padding: 28px 32px; max-width: 1000px; margin: 0 auto; }
        @media (max-width: 640px) { .page-body, .page-header { padding-left: 16px; padding-right: 16px; } }

        .section-box { border: 1.5px solid #e5e7eb; border-radius: 12px; padding: 22px 24px 24px; margin-top: 24px; background: #fff; position: relative; }
        .section-legend { position: absolute; top: -11px; left: 16px; background: #fff; padding: 0 8px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .08em; color: #6b7280; }
        .section-note { font-size: 13px; color: #6b7280; margin: 0 0 16px; line-height: 1.5; }

        .field-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 16px 20px; }
        .field-grid .full { grid-column: 1 / -1; }
        @media (max-width: 640px) { .field-grid { grid-template-columns: 1fr; } }

        .th-field { min-width: 0; }
        .th-field label { display: block; font-weight: 600; font-size: 12px; text-transform: uppercase; letter-spacing: .06em; color: #4b5563; margin: 0 0 6px; }
        .th-field label .req { display: inline; color: #b91c1c; margin-left: 2px; }
        .th-field input { width: 100%; padding: 10px 12px; border: 1px solid #d1d5db; border-radius: 8px; font: inherit; font-size: 14px; box-sizing: border-box; background: #fff; color: #111827; }
        .th-field input:focus { outline: none; border-color: #2563eb; box-shadow: 0 0 0 3px rgba(37, 99, 235, .15); }
        .th-field input[aria-invalid="true"] { border-color: #dc2626; }
        .th-field input[readonly] { background: #f3f4f6; color: #374151; cursor: default; }
        .th-field .error { color: #b91c1c; font-size: 12px; margin-top: 4px; }
        .th-field .hint { color: #6b7280; font-size: 12px; margin-top: 4px; }

        .terminal-row { display: grid; grid-template-columns: 1fr 1fr auto; gap: 12px; align-items: end; padding: 12px 0; border-bottom: 1px solid #f1f5f9; }
        .terminal-row:first-of-type { padding-top: 0; }
        @media (max-width: 640px) { .terminal-row { grid-template-columns: 1fr; } }

        .btn-primary { display: inline-flex; align-items: center; gap: 7px; background: #2563eb; color: #fff; border: none; border-radius: 9px; padding: 10px 20px; font: inherit; font-size: 13px; font-weight: 600; cursor: pointer; text-decoration: none; }
        .btn-primary:hover { background: #1d4ed8; }
        .btn-primary:disabled { background: #93c5fd; cursor: not-allowed; }
        .action-btn { padding: 8px 14px; border-radius: 7px; font: inherit; font-size: 12px; font-weight: 600; cursor: pointer; border: 1.5px solid #d1d5db; background: #fff; color: #374151; }
        .action-btn:hover { border-color: #2563eb; color: #2563eb; background: #eff6ff; }
        .action-btn.remove:hover { border-color: #fecaca; color: #b91c1c; background: #fef2f2; }

        .form-footer { display: flex; justify-content: space-between; align-items: center; gap: 16px; margin-top: 24px; flex-wrap: wrap; }
        .form-footer .endpoint { font-size: 12px; color: #6b7280; word-break: break-all; }

        .alert { border-radius: 10px; padding: 12px 16px; font-size: 14px; margin-bottom: 4px; line-height: 1.5; }
        .alert-error { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; }
        .alert-success { background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; }
        .alert-warn { background: #fffbeb; border: 1px solid #fde68a; color: #92400e; }

        .history-wrap { border: 1px solid #e5e7eb; border-radius: 12px; overflow-x: auto; background: #fff; }
        .history { width: 100%; border-collapse: collapse; }
        .history th { background: #f1f5f9; color: #374151; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .06em; padding: 10px 14px; text-align: left; white-space: nowrap; }
        .history td { padding: 12px 14px; border-top: 1px solid #f1f5f9; font-size: 13px; color: #374151; vertical-align: top; }
        .mono { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 12px; }
        .pill { display: inline-block; padding: 2px 9px; border-radius: 999px; font-size: 12px; font-weight: 600; }
        .pill-success { background: #dcfce7; color: #166534; }
        .pill-failed { background: #fee2e2; color: #991b1b; }
        .pill-warn { background: #fef3c7; color: #92400e; }
        .pill-muted { background: #f1f5f9; color: #475569; }
        .section-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; }
        .section-head .section-title { margin-bottom: 12px; }
        .sr-only { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0, 0, 0, 0); white-space: nowrap; border: 0; }

        .mode-tabs { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 12px; margin-top: 8px; }
        @media (max-width: 640px) { .mode-tabs { grid-template-columns: 1fr; } }
        .test-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 0 20px; }
        @media (max-width: 800px) { .test-grid { grid-template-columns: 1fr; } }
        .test-call { border: 1px solid #e5e7eb; border-radius: 10px; padding: 14px 16px; margin-top: 16px; background: #fafbfc; }
        .test-call.current { border-color: #93c5fd; background: #f5f9ff; }
        .test-call h3 { font-size: 14px; margin: 0 0 4px; color: #111827; }
        .test-call .endpoint { font-size: 12px; color: #6b7280; margin-bottom: 10px; word-break: break-all; }
        .test-fields { display: grid; grid-template-columns: 1fr 1fr; gap: 10px 12px; margin-bottom: 12px; }
        .test-fields .th-field input, .test-fields .th-field select { padding: 8px 10px; font-size: 13px; }
        .mode-tab { display: block; text-align: center; padding: 12px 16px; border-radius: 10px; border: 1.5px solid #e5e7eb; background: #fff; color: #374151; font-size: 14px; font-weight: 600; text-decoration: none; }
        .mode-tab:hover { border-color: #2563eb; color: #2563eb; }
        .mode-tab:focus-visible { outline: 3px solid rgba(37, 99, 235, .35); outline-offset: 2px; }
        .mode-tab[aria-current="page"] { background: #eff6ff; border-color: #93c5fd; color: #1d4ed8; }

        .th-field select { width: 100%; padding: 10px 12px; border: 1px solid #d1d5db; border-radius: 8px; font: inherit; font-size: 14px; box-sizing: border-box; background: #fff; color: #111827; }
        .th-field select:focus { outline: none; border-color: #2563eb; box-shadow: 0 0 0 3px rgba(37, 99, 235, .15); }
        .th-field select[aria-invalid="true"] { border-color: #dc2626; }
        .device-count { font-size: 13px; color: #374151; margin: 0 0 12px; }
        .device-count a { color: #2563eb; margin-left: 6px; }

        .lookup-form { display: flex; gap: 12px; align-items: flex-end; flex-wrap: wrap; }
        .device-summary { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 14px 20px; margin: 0; }
        .device-summary dt { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .06em; color: #6b7280; margin-bottom: 4px; }
        .device-summary dd { margin: 0; font-size: 14px; color: #111827; word-break: break-all; }
        .device-details { margin-top: 18px; }
        .log-pair { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-top: 10px; }
        @media (max-width: 800px) { .log-pair { grid-template-columns: 1fr; } }
        .log-label { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .06em; color: #6b7280; margin-bottom: 4px; }
        .log-pre { margin: 0; padding: 10px 12px; background: #f8fafc; border: 1px solid #e5e7eb; border-radius: 8px; white-space: pre-wrap; word-break: break-word; max-height: 360px; overflow: auto; }
        .device-details summary { cursor: pointer; font-size: 13px; font-weight: 600; color: #2563eb; }
        .action-btn:disabled { opacity: .5; cursor: not-allowed; }
        .muted { color: #6b7280; }
        h2.section-title { font-size: 15px; color: #111827; margin: 32px 0 12px; }
    </style>

    @php
        $oldTerminals = old('terminals', [['terminalNo' => '', 'sn' => $prefillSn]]);
        $m = fn (string $key) => old("merchant.$key", $merchant[$key] ?? '');
        $invalid = fn (string $key) => $errors->has($key) ? 'true' : 'false';
    @endphp

    <div class="page-header">
        <div>
            <h1>Manage Terminals</h1>
            <div class="sub">{{ $client->client_name }} · {{ $client->pms_client_id }}</div>
        </div>
        <a href="{{ route('inbound.clients.index') }}" class="back">← Back to clients</a>
    </div>

    <div class="page-body">

        @if (session('success'))
            <div class="alert alert-success" role="status">{{ session('success') }}</div>
        @endif
        @if (session('warning'))
            <div class="alert alert-warn" role="alert"><strong>Not confirmed yet.</strong> {{ session('warning') }}</div>
        @endif
        @if (session('error'))
            <div class="alert alert-error" role="alert">{{ session('error') }}</div>
        @endif
        @if (! $configured)
            <div class="alert alert-warn" role="alert">
                TerminalHub is not set up for this environment. Add <span class="mono">TERMINALHUB_BASE_URL</span>,
                <span class="mono">TERMINALHUB_CLIENT_ID</span> and <span class="mono">TERMINALHUB_CLIENT_SECRET</span> to the environment before provisioning.
            </div>
        @endif
        @if ($errors->any())
            <div class="alert alert-error" role="alert">Please fix the highlighted fields below.</div>
        @endif

        <nav class="mode-tabs" aria-label="How to add a terminal">
            <a href="{{ route('inbound.clients.terminals', $client->id) }}" class="mode-tab" @if ($tab === 'new') aria-current="page" @endif>Provision new</a>
            <a href="{{ route('inbound.clients.terminals.device', $client->id) }}" class="mode-tab" @if ($tab === 'link') aria-current="page" @endif>Link existing</a>
            <a href="{{ route('inbound.clients.terminals.api-test', $client->id) }}" class="mode-tab" @if ($tab === 'test') aria-current="page" @endif>API test</a>
            @unless (auth()->user()?->isAgent())
                <a href="{{ route('inbound.clients.terminals.card', $client->id) }}" class="mode-tab" @if ($tab === 'card') aria-current="page" @endif>Card payments</a>
            @endunless
        </nav>

        @if ($tab === 'link')
            {{-- Link existing: look up a device already in the distributor's TerminalHub inventory --}}
            <div class="section-box">
                <span class="section-legend">Find device</span>
                <p class="section-note">Enter the serial number (SN) from the device label. SimpHub asks TerminalHub what it knows about the device; nothing is changed.</p>

                <form method="GET" action="{{ route('inbound.clients.terminals.device', $client->id) }}" class="lookup-form" role="search">
                    <div class="th-field" style="flex:1;">
                        <label for="lookup-sn">Serial number (SN) <span class="req" aria-hidden="true">*</span></label>
                        <input type="text" id="lookup-sn" name="sn" value="{{ $lookup['sn'] }}" required maxlength="20" autocomplete="off" spellcheck="false"
                            aria-invalid="{{ $lookup['error'] && ! $lookup['result'] && $lookup['sn'] === '' ? 'true' : 'false' }}"
                            @if ($lookup['error']) aria-describedby="lookup-error" @endif>
                    </div>
                    <button type="submit" class="btn-primary" @disabled(! $configured)>Look up device</button>
                </form>

                @if ($lookup['error'])
                    <div class="alert alert-error" id="lookup-error" role="alert" style="margin-top:16px;">{{ $lookup['error'] }}</div>
                @endif

                <div class="form-footer" style="margin-top:16px;">
                    <span class="endpoint mono">GET {{ $baseUrl }}/v1/devices/{sn}</span>
                </div>
            </div>

            @if ($result = $lookup['result'])
                <div class="section-box" aria-live="polite">
                    <span class="section-legend">Device</span>

                    <dl class="device-summary">
                        @foreach ($result['summary'] as $label => $value)
                            <div>
                                <dt>{{ $label }}</dt>
                                <dd class="{{ $label === 'State' ? '' : 'mono' }}">
                                    @if ($label === 'State')
                                        <span class="pill {{ $result['bound'] ? 'pill-warn' : 'pill-success' }}">{{ $value }}</span>
                                    @else
                                        {{ $value }}
                                    @endif
                                </dd>
                            </div>
                        @endforeach
                    </dl>

                    @if ($result['bound'])
                        <div class="alert alert-warn" style="margin-top:16px;">
                            This device is already bound to a terminal. TerminalHub refuses to bind a device that is bound elsewhere, so unbind it first if it should move to this merchant.
                        </div>
                    @else
                        <div class="form-footer" style="margin-top:16px;">
                            <span class="muted" style="font-size:13px;">This device is not bound to a terminal yet.</span>
                            <a href="{{ route('inbound.clients.terminals', ['client_id' => $client->id, 'sn' => $result['sn'] ?? $lookup['sn']]) }}" class="btn-primary">Provision a terminal with this device →</a>
                        </div>
                    @endif

                    <details class="device-details">
                        <summary>Everything TerminalHub returned</summary>
                        <table class="history" style="margin-top:10px;">
                            <tbody>
                                @foreach ($result['details'] as $key => $value)
                                    <tr>
                                        <th scope="row" class="mono" style="background:none;text-transform:none;letter-spacing:0;font-weight:600;">{{ $key }}</th>
                                        <td><pre class="mono" style="margin:0;white-space:pre-wrap;word-break:break-word;">{{ $value }}</pre></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </details>
                </div>
            @endif
        @elseif ($tab === 'test')
            @include('inbound::clients.partials.terminal-api-test')
        @elseif ($tab === 'card')
            @include('inbound::clients.partials.terminal-card-payments')
        @else
        <form method="POST" action="{{ route('inbound.clients.terminals.provision', $client->id) }}" id="provision-form" novalidate>
            @csrf
            <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">

            {{-- Merchant --}}
            <div class="section-box">
                <span class="section-legend">Merchant</span>
                <p class="section-note">
                    Filled in from this client's details{{ $provisionings->contains('status', 'success') ? ' and its last provisioning' : '' }}.
                    Check them against the merchant's VAR sheet before provisioning.
                    TerminalHub takes plain text only: "&amp;" is sent as "and", and accented letters or " \ &lt; &gt; = ' are not accepted.
                </p>

                <div class="field-grid">
                    <div class="th-field">
                        <label for="merchantNo">Merchant ID (MID) <span class="req" aria-hidden="true">*</span></label>
                        <input type="text" id="merchantNo" name="merchant[merchantNo]" value="{{ $m('merchantNo') }}" required autocomplete="off" spellcheck="false"
                            aria-describedby="merchantNo-hint{{ $errors->has('merchant.merchantNo') ? ' merchantNo-error' : '' }}" aria-invalid="{{ $invalid('merchant.merchantNo') }}">
                        <div class="hint" id="merchantNo-hint">From the merchant's VAR sheet.</div>
                        @error('merchant.merchantNo') <div class="error" id="merchantNo-error">{{ $message }}</div> @enderror
                    </div>
                    <div class="th-field">
                        <label for="merchantName">Merchant name <span class="req" aria-hidden="true">*</span></label>
                        <input type="text" id="merchantName" name="merchant[name]" value="{{ $m('name') }}" required autocomplete="off" aria-invalid="{{ $invalid('merchant.name') }}" @error('merchant.name') aria-describedby="merchantName-error" @enderror>
                        @error('merchant.name') <div class="error" id="merchantName-error">{{ $message }}</div> @enderror
                    </div>
                    <div class="th-field">
                        <label for="contactName">Contact name</label>
                        <input type="text" id="contactName" name="merchant[contactName]" value="{{ $m('contactName') }}" autocomplete="off" aria-invalid="{{ $invalid('merchant.contactName') }}">
                        @error('merchant.contactName') <div class="error">{{ $message }}</div> @enderror
                    </div>
                    <div class="th-field">
                        <label for="contactPhone">Contact phone</label>
                        <input type="text" id="contactPhone" name="merchant[contactPhone]" value="{{ $m('contactPhone') }}" inputmode="tel" autocomplete="off" aria-invalid="{{ $invalid('merchant.contactPhone') }}">
                        @error('merchant.contactPhone') <div class="error">{{ $message }}</div> @enderror
                    </div>
                    <div class="th-field">
                        <label for="merchantEmail">Email</label>
                        <input type="email" id="merchantEmail" name="merchant[email]" value="{{ $m('email') }}" autocomplete="off" aria-invalid="{{ $invalid('merchant.email') }}" @error('merchant.email') aria-describedby="merchantEmail-error" @enderror>
                        @error('merchant.email') <div class="error" id="merchantEmail-error">{{ $message }}</div> @enderror
                    </div>
                    <div class="th-field">
                        <label for="city">City</label>
                        <input type="text" id="city" name="merchant[city]" value="{{ $m('city') }}" autocomplete="off" aria-invalid="{{ $invalid('merchant.city') }}">
                        @error('merchant.city') <div class="error">{{ $message }}</div> @enderror
                    </div>
                    <div class="th-field">
                        <label for="postCode">Postal code</label>
                        <input type="text" id="postCode" name="merchant[postCode]" value="{{ $m('postCode') }}" autocomplete="off" aria-invalid="{{ $invalid('merchant.postCode') }}">
                        @error('merchant.postCode') <div class="error">{{ $message }}</div> @enderror
                    </div>
                    <div class="th-field">
                        <label for="address">Address</label>
                        <input type="text" id="address" name="merchant[address]" value="{{ $m('address') }}" autocomplete="off" aria-invalid="{{ $invalid('merchant.address') }}">
                        @error('merchant.address') <div class="error">{{ $message }}</div> @enderror
                    </div>
                    <div class="th-field full">
                        <label for="registerAddress">Registered address</label>
                        <input type="text" id="registerAddress" name="merchant[registerAddress]" value="{{ $m('registerAddress') }}" autocomplete="off" aria-describedby="registerAddress-hint" aria-invalid="{{ $invalid('merchant.registerAddress') }}">
                        <div class="hint" id="registerAddress-hint">Leave blank to use the address above.</div>
                        @error('merchant.registerAddress') <div class="error">{{ $message }}</div> @enderror
                    </div>
                </div>
            </div>

            {{-- Terminals --}}
            <div class="section-box">
                <span class="section-legend">Terminals</span>
                <p class="section-note">Enter each terminal's number (TID: up to 10 letters, digits, - or _) and pick its device. Only devices that are in your TerminalHub distributor account and not bound to a terminal are listed; a terminal can also be provisioned with no device. Up to {{ $maxTerminals }} terminals per request.</p>

                @php
                    // Free devices from TerminalHub (GET /v1/devices, terminalNo empty).
                    $deviceList = $devices['ok'] ? $devices['devices'] : [];
                    $snOptions = function (?string $selected) use ($deviceList): string {
                        $html  = '<option value="">— No device —</option>';
                        $found = false;
                        foreach ($deviceList as $d) {
                            $isSelected = $selected !== null && strcasecmp($selected, $d['sn']) === 0;
                            $found = $found || $isSelected;
                            $label = $d['sn'].($d['model'] ? ' · '.$d['model'] : '').($d['online'] === null ? '' : ($d['online'] ? ' · online' : ' · offline'));
                            $html .= '<option value="'.e($d['sn']).'"'.($isSelected ? ' selected' : '').'>'.e($label).'</option>';
                        }
                        // Keep a value the admin already chose even if it is no longer listed.
                        if ($selected !== null && $selected !== '' && ! $found) {
                            $html .= '<option value="'.e($selected).'" selected>'.e($selected.' · not in the free device list').'</option>';
                        }

                        return $html;
                    };
                @endphp

                @if ($devices['ok'])
                    <p class="device-count" role="status">
                        {{ count($deviceList) }} free {{ \Illuminate\Support\Str::plural('device', count($deviceList)) }} in your TerminalHub account{{ $devices['truncated'] ? ' (first '.(20 * 100).' devices checked)' : '' }}.
                        <a href="{{ route('inbound.clients.terminals', ['client_id' => $client->id, 'refresh' => 1]) }}">Refresh list</a>
                    </p>
                @elseif ($devices['error'])
                    <div class="alert alert-warn" role="alert" style="margin-bottom:12px;">
                        {{ $devices['error'] }} You can still type a serial number, but TerminalHub only accepts devices in your distributor account.
                        <a href="{{ route('inbound.clients.terminals', ['client_id' => $client->id, 'refresh' => 1]) }}">Try again</a>
                    </div>
                @endif

                <div id="terminal-rows">
                    @foreach ($oldTerminals as $i => $terminal)
                        <div class="terminal-row">
                            <div class="th-field">
                                <label for="terminalNo-{{ $i }}">Terminal number (TID) <span class="req" aria-hidden="true">*</span></label>
                                <input type="text" id="terminalNo-{{ $i }}" name="terminals[{{ $i }}][terminalNo]" value="{{ $terminal['terminalNo'] ?? '' }}" required autocomplete="off" aria-invalid="{{ $invalid("terminals.$i.terminalNo") }}">
                                @error("terminals.$i.terminalNo") <div class="error">{{ $message }}</div> @enderror
                            </div>
                            <div class="th-field">
                                <label for="sn-{{ $i }}">Device serial number (SN)</label>
                                @if ($devices['ok'])
                                    <select id="sn-{{ $i }}" name="terminals[{{ $i }}][sn]" aria-invalid="{{ $invalid("terminals.$i.sn") }}">{!! $snOptions($terminal['sn'] ?? null) !!}</select>
                                @else
                                    <input type="text" id="sn-{{ $i }}" name="terminals[{{ $i }}][sn]" value="{{ $terminal['sn'] ?? '' }}" maxlength="20" autocomplete="off" spellcheck="false" aria-invalid="{{ $invalid("terminals.$i.sn") }}">
                                @endif
                                @error("terminals.$i.sn") <div class="error">{{ $message }}</div> @enderror
                            </div>
                            <button type="button" class="action-btn remove" onclick="removeTerminal(this)" aria-label="Remove this terminal">Remove</button>
                        </div>
                    @endforeach
                </div>
                @error('terminals') <div class="th-field"><div class="error">{{ $message }}</div></div> @enderror

                <button type="button" class="action-btn" id="add-terminal-btn" style="margin-top:14px;" onclick="addTerminal()" @disabled(count($oldTerminals) >= $maxTerminals)>+ Add terminal</button>
            </div>

            <div class="form-footer">
                <span class="endpoint mono">POST {{ $baseUrl }}/v1/provisioning</span>
                <button type="submit" class="btn-primary" id="provision-btn" @disabled(! $configured)>Provision</button>
            </div>
        </form>
        @endif

        {{-- Live terminals: what TerminalHub has now for this client's MIDs --}}
        <div class="section-head">
            <h2 class="section-title">Provisioned terminals</h2>
            @if ($liveTerminals['mids'] !== [] && $configured)
                <a href="{{ request()->fullUrlWithQuery(['refresh' => 1]) }}" class="action-btn">Refresh from TerminalHub</a>
            @endif
        </div>
        <p class="muted" style="font-size:13px;margin-top:-6px;">
            As TerminalHub has them now{{ $liveTerminals['mids'] !== [] ? ', for MID '.implode(', ', $liveTerminals['mids']) : '' }}.
        </p>

        @foreach ($liveTerminals['errors'] as $mid => $message)
            <div class="alert alert-warn" role="alert" style="margin-bottom:10px;">Could not load the terminals for MID {{ $mid }}: {{ $message }}</div>
        @endforeach

        @if ($liveTerminals['mids'] === [])
            <p class="muted" style="font-size:13px;">No terminals have been provisioned for this client yet.</p>
        @elseif ($liveTerminals['terminals'] === [] && $liveTerminals['errors'] === [])
            <p class="muted" style="font-size:13px;">TerminalHub has no terminals under {{ count($liveTerminals['mids']) === 1 ? 'this MID' : 'these MIDs' }}.</p>
        @elseif ($liveTerminals['terminals'] !== [])
            <div class="history-wrap">
                <table class="history">
                    <caption class="sr-only">Terminals in TerminalHub for {{ $client->client_name }}</caption>
                    <thead>
                        <tr>
                            <th scope="col">Terminal (TID)</th>
                            <th scope="col">Device (SN)</th>
                            <th scope="col">Model</th>
                            <th scope="col">Device status</th>
                            <th scope="col">State</th>
                            @if (count($liveTerminals['mids']) > 1)
                                <th scope="col">MID</th>
                            @endif
                            <th scope="col">Since</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($liveTerminals['terminals'] as $t)
                            <tr>
                                <td class="mono">{{ $t['terminalNo'] }}</td>
                                <td class="mono">{{ $t['sn'] ?? '— none —' }}</td>
                                <td>{{ $t['model'] ?? '—' }}</td>
                                <td>
                                    @if ($t['online'] === true)
                                        <span class="pill pill-success">Online</span>
                                    @elseif ($t['online'] === false)
                                        <span class="pill pill-muted">Offline</span>
                                        @if ($t['lastOnlineAt'])
                                            <div class="muted" style="font-size:12px;margin-top:4px;">Last seen {{ \Illuminate\Support\Carbon::parse($t['lastOnlineAt'])->utc()->format('M j, Y g:i A') }} UTC</div>
                                        @endif
                                    @else
                                        <span class="muted">—</span>
                                    @endif
                                </td>
                                <td>
                                    @if ($t['state'] === 'bound')
                                        <span class="pill pill-success">Bound</span>
                                    @elseif ($t['state'] === 'unbound')
                                        <span class="pill pill-warn">No device</span>
                                    @else
                                        {{ $t['state'] ?? '—' }}
                                    @endif
                                </td>
                                @if (count($liveTerminals['mids']) > 1)
                                    <td class="mono">{{ $t['merchantNo'] }}</td>
                                @endif
                                <td style="white-space:nowrap;">
                                    @php $since = $t['changedAt'] ?? $t['createdAt']; @endphp
                                    {{ $since ? \Illuminate\Support\Carbon::parse($since)->utc()->format('M j, Y') : '—' }}
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        {{-- History --}}
        <h2 class="section-title">Provisioning history</h2>
        @if ($provisionings->isEmpty())
            <p class="muted" style="font-size:13px;">No terminals have been provisioned for this client yet.</p>
        @else
            <div class="history-wrap">
                <table class="history">
                    <thead>
                        <tr>
                            <th scope="col">Date</th>
                            <th scope="col">Terminals (TID / SN)</th>
                            <th scope="col">MID</th>
                            <th scope="col">Result</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($provisionings as $row)
                            <tr>
                                <td style="white-space:nowrap;">
                                    <time datetime="{{ $row->created_at->copy()->utc()->toIso8601String() }}">{{ $row->created_at->copy()->utc()->format('M j, Y g:i A') }} UTC</time>
                                </td>
                                <td class="mono">
                                    @foreach ((array) $row->terminals as $t)
                                        <div>{{ $t['terminalNo'] ?? '' }} / {{ $t['sn'] ?? '—' }}</div>
                                    @endforeach
                                </td>
                                <td class="mono">{{ $row->merchant['merchantNo'] ?? '' }}</td>
                                <td>
                                    @php
                                        $resp = (array) $row->response;
                                        $nexgoMerchantId = $resp['merchant']['nexgoMerchantId'] ?? $resp['nexgoMerchantId'] ?? null;
                                    @endphp
                                    @if ($row->succeeded())
                                        <span class="pill pill-success">Provisioned</span>
                                        @if (is_scalar($nexgoMerchantId) && $nexgoMerchantId !== '')
                                            <div class="muted mono" style="margin-top:4px;">NEXGO merchant {{ $nexgoMerchantId }}</div>
                                        @endif
                                    @elseif ($row->unconfirmed())
                                        <span class="pill pill-warn">Not confirmed</span>
                                        <div class="muted" style="font-size:12px;margin-top:4px;max-width:320px;">
                                            {{ \Illuminate\Support\Str::limit((string) $row->error, 200) }}
                                            Entering the same details again and clicking Provision finishes this request; it will not provision twice.
                                        </div>
                                    @else
                                        <span class="pill pill-failed">Failed</span>
                                        <div class="muted" style="font-size:12px;margin-top:4px;max-width:320px;">{{ \Illuminate\Support\Str::limit((string) $row->error, 200) }}</div>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        {{-- API log: every call SimpHub made to TerminalHub for this client, and the answer --}}
        <h2 class="section-title">TerminalHub API log</h2>
        <p class="muted" style="font-size:13px;margin-top:-6px;">The last {{ $apiLogs->count() < 50 ? '' : '50 ' }}calls SimpHub made to TerminalHub for this client: what was sent and exactly what TerminalHub answered. Secrets and tokens are never stored.</p>
        @if ($apiLogs->isEmpty())
            <p class="muted" style="font-size:13px;">No calls yet.</p>
        @else
            <div class="history-wrap">
                <table class="history">
                    <thead>
                        <tr>
                            <th scope="col">Date</th>
                            <th scope="col">Call</th>
                            <th scope="col">Result</th>
                            <th scope="col">Time</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($apiLogs as $log)
                            <tr>
                                <td style="white-space:nowrap;">
                                    <time datetime="{{ $log->created_at->copy()->utc()->toIso8601String() }}">{{ $log->created_at->copy()->utc()->format('M j, Y g:i:s A') }} UTC</time>
                                </td>
                                <td>
                                    <div class="mono">{{ $log->method }} {{ \Illuminate\Support\Str::after($log->url, $baseUrl) ?: $log->url }}</div>
                                    <details class="device-details" style="margin-top:6px;">
                                        <summary>Request and response</summary>
                                        <div class="log-pair">
                                            <div>
                                                <div class="log-label">Sent by SimpHub</div>
                                                <pre class="mono log-pre">{{ $log->method }} {{ $log->url }}
@foreach ((array) $log->request_headers as $name => $value){{ $name }}: {{ $value }}
@endforeach
@if ($log->request_body !== null)

{{ json_encode($log->request_body, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}@endif</pre>
                                            </div>
                                            <div>
                                                <div class="log-label">Answered by TerminalHub</div>
                                                <pre class="mono log-pre">@if ($log->response_status !== null)HTTP {{ $log->response_status }}
@foreach ((array) $log->response_headers as $name => $value){{ $name }}: {{ $value }}
@endforeach

{{ $log->prettyResponse() }}@else(no answer) {{ $log->error }}@endif</pre>
                                            </div>
                                        </div>
                                    </details>
                                </td>
                                <td>
                                    @if ($log->response_status === null)
                                        <span class="pill pill-warn">No answer</span>
                                    @elseif ($log->succeeded())
                                        <span class="pill pill-success">{{ $log->response_status }}</span>
                                    @else
                                        <span class="pill pill-failed">{{ $log->response_status }}</span>
                                    @endif
                                </td>
                                <td class="muted" style="white-space:nowrap;">{{ number_format((int) $log->duration_ms) }} ms</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    <template id="terminal-row-template">
        <div class="terminal-row">
            <div class="th-field">
                <label data-for="terminalNo">Terminal number (TID) <span class="req" aria-hidden="true">*</span></label>
                <input type="text" data-name="terminalNo" required autocomplete="off">
            </div>
            <div class="th-field">
                <label data-for="sn">Device serial number (SN)</label>
                @if ($devices['ok'])
                    <select data-name="sn">{!! $snOptions(null) !!}</select>
                @else
                    <input type="text" data-name="sn" maxlength="20" autocomplete="off" spellcheck="false">
                @endif
            </div>
            <button type="button" class="action-btn remove" onclick="removeTerminal(this)" aria-label="Remove this terminal">Remove</button>
        </div>
    </template>

    <script>
        let terminalIndex = {{ count($oldTerminals) }};
        const maxTerminals = {{ (int) $maxTerminals }};

        // TerminalHub takes at most this many terminals per request.
        function updateAddButton() {
            document.getElementById('add-terminal-btn').disabled =
                document.querySelectorAll('#terminal-rows .terminal-row').length >= maxTerminals;
        }

        function addTerminal() {
            if (document.querySelectorAll('#terminal-rows .terminal-row').length >= maxTerminals) {
                return;
            }
            const row = document.getElementById('terminal-row-template').content.firstElementChild.cloneNode(true);
            const i = terminalIndex++;
            row.querySelectorAll('[data-name]').forEach(function (input) {
                const field = input.dataset.name;
                input.id = field + '-' + i;
                input.name = 'terminals[' + i + '][' + field + ']';
            });
            row.querySelectorAll('label[data-for]').forEach(function (label) {
                label.htmlFor = label.dataset.for + '-' + i;
            });
            document.getElementById('terminal-rows').appendChild(row);
            row.querySelector('input').focus();
            updateAddButton();
        }

        function removeTerminal(button) {
            const rows = document.querySelectorAll('#terminal-rows .terminal-row');
            if (rows.length <= 1) {
                rows[0].querySelectorAll('input, select').forEach(function (field) { field.value = ''; });
                return;
            }
            button.closest('.terminal-row').remove();
            updateAddButton();
        }

        // One click, one request: the button stays disabled while TerminalHub answers.
        // (Only on the "Provision new" tab.)
        document.getElementById('provision-form')?.addEventListener('submit', function () {
            const btn = document.getElementById('provision-btn');
            btn.disabled = true;
            btn.textContent = 'Provisioning…';
        });
    </script>
</x-inbound::layouts.master>
