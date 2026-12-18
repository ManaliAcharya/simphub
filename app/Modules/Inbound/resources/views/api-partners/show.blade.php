<x-inbound::layouts.master>
    @include('inbound::api-partners._styles')

    <div class="page-header">
        <div>
            <h1>{{ $partner->name }} <span class="pill {{ $partner->status }}" style="vertical-align:3px; margin-left:6px;">{{ ucfirst($partner->status) }}</span></h1>
            <div class="sub">Client id <span class="mono">{{ $partner->client_id }}</span></div>
        </div>
        <a href="{{ route('inbound.api-partners.index') }}" class="back">← API Partners</a>
    </div>

    <div class="page-body">
        @include('inbound::api-partners._flash')
        @include('inbound::api-partners._credentials')

        {{-- Access --}}
        <form method="POST" action="{{ route('inbound.api-partners.update', $partner) }}" class="section-box">
            @csrf
            @method('PUT')
            <span class="section-legend">Access</span>
            @include('inbound::api-partners._access-fields', ['partner' => $partner])
            <div style="margin-top:16px;"><button type="submit" class="btn-primary">Save access</button></div>
        </form>

        {{-- Time zones of granted clients --}}
        <div class="section-box">
            <span class="section-legend">Client time zones</span>
            <p class="section-note">Periods such as <code>month=2026-11</code> are read in each client's time zone. Clients with none use {{ $defaultTz }}. This is a client setting: it applies to every partner.</p>
            @if ($partner->clients->isEmpty())
                <p class="muted" style="margin:0;">No clients granted yet.</p>
            @else
                <div class="table-wrap">
                    <table class="grid">
                        <thead><tr><th scope="col">Client</th><th scope="col">Time zone</th></tr></thead>
                        <tbody>
                            @foreach ($partner->clients as $client)
                                <tr>
                                    <td>{{ $client->client_name }}<div class="mono muted">{{ $client->id }}</div></td>
                                    <td>
                                        <form method="POST" action="{{ route('inbound.api-partners.clients.timezone', [$partner, $client->id]) }}" class="row-actions">
                                            @csrf
                                            <label for="tz-{{ $client->id }}" style="position:absolute; left:-9999px;">Time zone for {{ $client->client_name }}</label>
                                            <select id="tz-{{ $client->id }}" name="timezone" style="padding:6px 8px; border:1px solid #9ca3af; border-radius:7px; font:inherit; font-size:13px;">
                                                <option value="" @selected(! $client->timezone)>Default ({{ $defaultTz }})</option>
                                                @foreach (array_unique(array_merge($timezones, $client->timezone ? [$client->timezone] : [])) as $tz)
                                                    <option value="{{ $tz }}" @selected($client->timezone === $tz)>{{ $tz }}</option>
                                                @endforeach
                                            </select>
                                            <button type="submit" class="btn">Save</button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        {{-- Secrets --}}
        <div class="section-box">
            <span class="section-legend">Client secrets</span>
            <p class="section-note">At most two can be active, so the partner can switch without downtime: create a new one, wait for the partner to switch, then revoke the old one.</p>
            <div class="table-wrap">
                <table class="grid">
                    <thead><tr><th scope="col">Ends in</th><th scope="col">Created</th><th scope="col">Last used</th><th scope="col">State</th><th scope="col"><span style="position:absolute; left:-9999px;">Actions</span></th></tr></thead>
                    <tbody>
                        @foreach ($secrets as $secret)
                            <tr>
                                <td class="mono">…{{ $secret->hint }}</td>
                                <td>{{ $secret->created_at?->format('Y-m-d H:i') }} UTC</td>
                                <td>{{ $secret->last_used_at ? $secret->last_used_at->format('Y-m-d H:i').' UTC' : 'Never' }}</td>
                                <td>{{ $secret->revoked_at ? 'Revoked '.$secret->revoked_at->format('Y-m-d') : 'Active' }}</td>
                                <td>
                                    @unless ($secret->revoked_at)
                                        <form method="POST" action="{{ route('inbound.api-partners.secrets.revoke', [$partner, $secret]) }}" onsubmit="return confirm('Revoke the secret ending in {{ $secret->hint }}? The partner can no longer get tokens with it.');">
                                            @csrf
                                            <button type="submit" class="btn btn-danger">Revoke<span style="position:absolute; left:-9999px;"> secret ending in {{ $secret->hint }}</span></button>
                                        </form>
                                    @endunless
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($partner->status !== 'revoked')
                <form method="POST" action="{{ route('inbound.api-partners.secrets.rotate', $partner) }}" style="margin-top:12px;">
                    @csrf
                    <button type="submit" class="btn">Create a new secret</button>
                </form>
            @endif
        </div>

        {{-- Keys --}}
        <div class="section-box">
            <span class="section-legend">Partner signing keys</span>
            <p class="section-note">SimpHub checks each request's signature against the partner's public key named in <code>X-SH-Key-Id</code>. For production the partner makes its own ECDSA P-256 key pair and sends only the public key.</p>
            @if ($keys->isNotEmpty())
                <div class="table-wrap">
                    <table class="grid">
                        <thead><tr><th scope="col">Key id</th><th scope="col">Kind</th><th scope="col">Last used</th><th scope="col">State</th><th scope="col"><span style="position:absolute; left:-9999px;">Actions</span></th></tr></thead>
                        <tbody>
                            @foreach ($keys as $key)
                                <tr>
                                    <td class="mono">{{ $key->key_id }}</td>
                                    <td>{{ $key->sandbox ? 'Sandbox (made by SimpHub)' : 'Partner\'s own' }}</td>
                                    <td>{{ $key->last_used_at ? $key->last_used_at->format('Y-m-d H:i').' UTC' : 'Never' }}</td>
                                    <td>{{ $key->revoked_at ? 'Revoked '.$key->revoked_at->format('Y-m-d') : 'Active' }}</td>
                                    <td>
                                        @unless ($key->revoked_at)
                                            <form method="POST" action="{{ route('inbound.api-partners.keys.revoke', [$partner, $key]) }}" onsubmit="return confirm('Revoke key {{ $key->key_id }}? Requests signed with it will be refused.');">
                                                @csrf
                                                <button type="submit" class="btn btn-danger">Revoke<span style="position:absolute; left:-9999px;"> key {{ $key->key_id }}</span></button>
                                            </form>
                                        @endunless
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            @if ($partner->status !== 'revoked')
                <form method="POST" action="{{ route('inbound.api-partners.keys.add', $partner) }}" style="margin-top:16px;">
                    @csrf
                    <div class="field-grid">
                        <div class="fld">
                            <label for="key_id">Key id</label>
                            <input type="text" id="key_id" name="key_id" maxlength="64" placeholder="ptk_2027a" value="{{ old('key_id') }}" @error('key_id') aria-invalid="true" @enderror>
                            @error('key_id')<div class="error">{{ $message }}</div>@enderror
                        </div>
                        <div class="fld full">
                            <label for="public_key">Partner's public key (PEM)</label>
                            <textarea id="public_key" name="public_key" placeholder="-----BEGIN PUBLIC KEY-----" @error('public_key') aria-invalid="true" @enderror>{{ old('public_key') }}</textarea>
                            @error('public_key')<div class="error">{{ $message }}</div>@enderror
                        </div>
                    </div>
                    <div class="row-actions" style="margin-top:12px;">
                        <button type="submit" class="btn-primary">Add public key</button>
                    </div>
                </form>
                <form method="POST" action="{{ route('inbound.api-partners.keys.sandbox', $partner) }}" style="margin-top:10px;">
                    @csrf
                    <button type="submit" class="btn">Make a sandbox key pair instead</button>
                </form>
            @endif
        </div>

        {{-- Status --}}
        <div class="section-box">
            <span class="section-legend">Status</span>
            @if ($partner->status === 'revoked')
                <p class="section-note" style="margin:0;">Revoked {{ $partner->revoked_at?->format('Y-m-d') }}. Its secrets, keys and tokens no longer work. Create a new partner to give access again.</p>
            @else
                <p class="section-note">Suspending stops live tokens at once and can be undone. Revoking also ends every secret and key, and cannot be undone.</p>
                <div class="row-actions">
                    @if ($partner->status === 'active')
                        <form method="POST" action="{{ route('inbound.api-partners.status', $partner) }}" onsubmit="return confirm('Suspend {{ addslashes($partner->name) }}? Its live tokens stop now.');">
                            @csrf <input type="hidden" name="status" value="suspended">
                            <button type="submit" class="btn">Suspend</button>
                        </form>
                    @else
                        <form method="POST" action="{{ route('inbound.api-partners.status', $partner) }}">
                            @csrf <input type="hidden" name="status" value="active">
                            <button type="submit" class="btn">Reactivate</button>
                        </form>
                    @endif
                    <form method="POST" action="{{ route('inbound.api-partners.status', $partner) }}" onsubmit="return confirm('Revoke {{ addslashes($partner->name) }} for good? This cannot be undone.');">
                        @csrf <input type="hidden" name="status" value="revoked">
                        <button type="submit" class="btn btn-danger">Revoke partner</button>
                    </form>
                </div>
            @endif
        </div>

        {{-- Usage log --}}
        <div class="section-box">
            <span class="section-legend">Usage log (last 100 calls)</span>
            @if ($logs->isEmpty())
                <p class="muted" style="margin:0;">No calls yet.</p>
            @else
                <div class="table-wrap">
                    <table class="grid">
                        <thead><tr><th scope="col">Time (UTC)</th><th scope="col">Call</th><th scope="col">Client</th><th scope="col">Status</th><th scope="col">ms</th><th scope="col">Request id</th></tr></thead>
                        <tbody>
                            @foreach ($logs as $log)
                                <tr>
                                    <td>{{ $log->created_at?->format('Y-m-d H:i:s') }}</td>
                                    <td class="mono">{{ $log->method }} {{ $log->path }}</td>
                                    <td class="mono">{{ $log->client_id ? \Illuminate\Support\Str::limit($log->client_id, 8, '…') : '' }}</td>
                                    <td>{{ $log->status }}@if ($log->error_code) <span class="mono muted">{{ $log->error_code }}</span>@endif</td>
                                    <td>{{ $log->duration_ms }}</td>
                                    <td class="mono">{{ $log->request_id }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        @include('inbound::api-partners._signing')
    </div>
</x-inbound::layouts.master>
