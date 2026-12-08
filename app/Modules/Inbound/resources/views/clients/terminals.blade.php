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

        .field label { display: block; font-weight: 600; font-size: 12px; text-transform: uppercase; letter-spacing: .06em; color: #4b5563; margin: 0 0 6px; }
        .field label .req { color: #b91c1c; }
        .field input { width: 100%; padding: 10px 12px; border: 1px solid #d1d5db; border-radius: 8px; font: inherit; font-size: 14px; box-sizing: border-box; background: #fff; color: #111827; }
        .field input:focus { outline: none; border-color: #2563eb; box-shadow: 0 0 0 3px rgba(37, 99, 235, .15); }
        .field input[aria-invalid="true"] { border-color: #dc2626; }
        .field .error { color: #b91c1c; font-size: 12px; margin-top: 4px; }
        .field .hint { color: #6b7280; font-size: 12px; margin-top: 4px; }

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
        .muted { color: #6b7280; }
        h2.section-title { font-size: 15px; color: #111827; margin: 32px 0 12px; }
    </style>

    @php
        $oldTerminals = old('terminals', [['terminalNo' => '', 'sn' => '']]);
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

        <form method="POST" action="{{ route('inbound.clients.terminals.provision', $client->id) }}" id="provision-form" novalidate>
            @csrf
            <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">

            {{-- Merchant --}}
            <div class="section-box">
                <span class="section-legend">Merchant</span>
                <p class="section-note">
                    Filled in from this client's details{{ $provisionings->contains('status', 'success') ? ' and its last provisioning' : '' }}.
                    Check them against the merchant's VAR sheet before provisioning.
                </p>

                <div class="field-grid">
                    <div class="field">
                        <label for="merchantNo">Merchant ID (MID) <span class="req" aria-hidden="true">*</span></label>
                        <input type="text" id="merchantNo" name="merchant[merchantNo]" value="{{ $m('merchantNo') }}" required inputmode="numeric" autocomplete="off" aria-invalid="{{ $invalid('merchant.merchantNo') }}" @error('merchant.merchantNo') aria-describedby="merchantNo-error" @enderror>
                        @error('merchant.merchantNo') <div class="error" id="merchantNo-error">{{ $message }}</div> @enderror
                    </div>
                    <div class="field">
                        <label for="merchantName">Merchant name <span class="req" aria-hidden="true">*</span></label>
                        <input type="text" id="merchantName" name="merchant[name]" value="{{ $m('name') }}" required autocomplete="off" aria-invalid="{{ $invalid('merchant.name') }}" @error('merchant.name') aria-describedby="merchantName-error" @enderror>
                        @error('merchant.name') <div class="error" id="merchantName-error">{{ $message }}</div> @enderror
                    </div>
                    <div class="field">
                        <label for="contactName">Contact name</label>
                        <input type="text" id="contactName" name="merchant[contactName]" value="{{ $m('contactName') }}" autocomplete="off" aria-invalid="{{ $invalid('merchant.contactName') }}">
                        @error('merchant.contactName') <div class="error">{{ $message }}</div> @enderror
                    </div>
                    <div class="field">
                        <label for="contactPhone">Contact phone</label>
                        <input type="text" id="contactPhone" name="merchant[contactPhone]" value="{{ $m('contactPhone') }}" inputmode="tel" autocomplete="off" aria-invalid="{{ $invalid('merchant.contactPhone') }}">
                        @error('merchant.contactPhone') <div class="error">{{ $message }}</div> @enderror
                    </div>
                    <div class="field">
                        <label for="merchantEmail">Email</label>
                        <input type="email" id="merchantEmail" name="merchant[email]" value="{{ $m('email') }}" autocomplete="off" aria-invalid="{{ $invalid('merchant.email') }}" @error('merchant.email') aria-describedby="merchantEmail-error" @enderror>
                        @error('merchant.email') <div class="error" id="merchantEmail-error">{{ $message }}</div> @enderror
                    </div>
                    <div class="field">
                        <label for="city">City</label>
                        <input type="text" id="city" name="merchant[city]" value="{{ $m('city') }}" autocomplete="off" aria-invalid="{{ $invalid('merchant.city') }}">
                        @error('merchant.city') <div class="error">{{ $message }}</div> @enderror
                    </div>
                    <div class="field">
                        <label for="postCode">Postal code</label>
                        <input type="text" id="postCode" name="merchant[postCode]" value="{{ $m('postCode') }}" autocomplete="off" aria-invalid="{{ $invalid('merchant.postCode') }}">
                        @error('merchant.postCode') <div class="error">{{ $message }}</div> @enderror
                    </div>
                    <div class="field">
                        <label for="address">Address</label>
                        <input type="text" id="address" name="merchant[address]" value="{{ $m('address') }}" autocomplete="off" aria-invalid="{{ $invalid('merchant.address') }}">
                        @error('merchant.address') <div class="error">{{ $message }}</div> @enderror
                    </div>
                    <div class="field full">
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
                <p class="section-note">Enter each terminal's number (TID). Add the device serial number if the device is in hand; a terminal can be provisioned without one.</p>

                <div id="terminal-rows">
                    @foreach ($oldTerminals as $i => $terminal)
                        <div class="terminal-row">
                            <div class="field">
                                <label for="terminalNo-{{ $i }}">Terminal number (TID) <span class="req" aria-hidden="true">*</span></label>
                                <input type="text" id="terminalNo-{{ $i }}" name="terminals[{{ $i }}][terminalNo]" value="{{ $terminal['terminalNo'] ?? '' }}" required autocomplete="off" aria-invalid="{{ $invalid("terminals.$i.terminalNo") }}">
                                @error("terminals.$i.terminalNo") <div class="error">{{ $message }}</div> @enderror
                            </div>
                            <div class="field">
                                <label for="sn-{{ $i }}">Serial number (SN)</label>
                                <input type="text" id="sn-{{ $i }}" name="terminals[{{ $i }}][sn]" value="{{ $terminal['sn'] ?? '' }}" autocomplete="off" aria-invalid="{{ $invalid("terminals.$i.sn") }}">
                                @error("terminals.$i.sn") <div class="error">{{ $message }}</div> @enderror
                            </div>
                            <button type="button" class="action-btn remove" onclick="removeTerminal(this)" aria-label="Remove this terminal">Remove</button>
                        </div>
                    @endforeach
                </div>
                @error('terminals') <div class="field"><div class="error">{{ $message }}</div></div> @enderror

                <button type="button" class="action-btn" style="margin-top:14px;" onclick="addTerminal()">+ Add terminal</button>
            </div>

            <div class="form-footer">
                <span class="endpoint mono">POST {{ $baseUrl }}/v1/provisioning</span>
                <button type="submit" class="btn-primary" id="provision-btn" @disabled(! $configured)>Provision</button>
            </div>
        </form>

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
                                    @if ($row->succeeded())
                                        <span class="pill pill-success">Provisioned</span>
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
    </div>

    <template id="terminal-row-template">
        <div class="terminal-row">
            <div class="field">
                <label data-for="terminalNo">Terminal number (TID) <span class="req" aria-hidden="true">*</span></label>
                <input type="text" data-name="terminalNo" required autocomplete="off">
            </div>
            <div class="field">
                <label data-for="sn">Serial number (SN)</label>
                <input type="text" data-name="sn" autocomplete="off">
            </div>
            <button type="button" class="action-btn remove" onclick="removeTerminal(this)" aria-label="Remove this terminal">Remove</button>
        </div>
    </template>

    <script>
        let terminalIndex = {{ count($oldTerminals) }};

        function addTerminal() {
            const row = document.getElementById('terminal-row-template').content.firstElementChild.cloneNode(true);
            const i = terminalIndex++;
            row.querySelectorAll('input[data-name]').forEach(function (input) {
                const field = input.dataset.name;
                input.id = field + '-' + i;
                input.name = 'terminals[' + i + '][' + field + ']';
            });
            row.querySelectorAll('label[data-for]').forEach(function (label) {
                label.htmlFor = label.dataset.for + '-' + i;
            });
            document.getElementById('terminal-rows').appendChild(row);
            row.querySelector('input').focus();
        }

        function removeTerminal(button) {
            const rows = document.querySelectorAll('#terminal-rows .terminal-row');
            if (rows.length <= 1) {
                rows[0].querySelectorAll('input').forEach(function (input) { input.value = ''; });
                return;
            }
            button.closest('.terminal-row').remove();
        }

        // One click, one request: the button stays disabled while TerminalHub answers.
        document.getElementById('provision-form').addEventListener('submit', function () {
            const btn = document.getElementById('provision-btn');
            btn.disabled = true;
            btn.textContent = 'Provisioning…';
        });
    </script>
</x-inbound::layouts.master>
