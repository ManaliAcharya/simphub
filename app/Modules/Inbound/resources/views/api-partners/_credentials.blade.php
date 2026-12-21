{{-- Shown once, right after a create, rotate or sandbox key. Nothing here is stored by SimpHub. --}}
@php
    $creds = session('partner_credentials');
@endphp
@if ($creds)
    <div class="section-box" style="border-color:#f59e0b; background:#fffbeb;" role="region" aria-labelledby="creds-title">
        <span class="section-legend" style="background:#fffbeb;">Shown once</span>
        <h2 id="creds-title" style="font-size:15px; margin:0 0 6px;">Copy these now: SimpHub cannot show them again</h2>
        <p class="section-note">Send them to the partner over a secure channel (not plain email or chat). SimpHub keeps only a hash of the secret and never keeps the private key.</p>
        <div class="field-grid">
            <div class="fld">
                <span class="lbl">Client id</span>
                <div class="mono">{{ $creds['client_id'] }}</div>
            </div>
            @if (! empty($creds['client_secret']))
                <div class="fld">
                    <span class="lbl">Client secret</span>
                    <div class="mono">{{ $creds['client_secret'] }}</div>
                </div>
            @endif
            @if (! empty($creds['key_id']))
                <div class="fld full">
                    <span class="lbl">Sandbox signing key id</span>
                    <div class="mono">{{ $creds['key_id'] }}</div>
                </div>
                <div class="fld full">
                    <span class="lbl">Sandbox signing private key (the partner's)</span>
                    <pre class="pem">{{ $creds['private_key'] }}</pre>
                    <div class="hint">Sandbox only. For production the partner makes its own key pair and sends you only the public key.</div>
                </div>
            @endif
        </div>
        <div style="margin-top:14px;">
            <button type="button" class="btn-primary" id="download-creds">Download credentials file</button>
        </div>
        @php
            $credsJson = json_encode([
                'base_url' => $signing['base_url'],
                'token_url' => $signing['token_url'],
                'openapi_url' => url('/api/v1/openapi.json'),
                'client_id' => $creds['client_id'],
                'client_secret' => $creds['client_secret'] ?? null,
                'signing_key_id' => $creds['key_id'] ?? null,
                'signing_private_key' => $creds['private_key'] ?? null,
                'simphub_public_keys' => $signing['public_key'] ? [$signing['key_id'] => $signing['public_key']] : new \stdClass(),
            ], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        @endphp
        {{-- JSON_HEX_* keeps the payload inert inside the script tag. --}}
        <script type="application/json" id="creds-data">{!! $credsJson !!}</script>
        <script>
            document.getElementById('download-creds').addEventListener('click', function () {
                var data = JSON.parse(document.getElementById('creds-data').textContent);
                Object.keys(data).forEach(function (k) { if (data[k] === null) { delete data[k]; } });
                var blob = new Blob([JSON.stringify(data, null, 2)], { type: 'application/json' });
                var a = document.createElement('a');
                a.href = URL.createObjectURL(blob);
                a.download = 'simphub-api-credentials-' + data.client_id + '.json';
                document.body.appendChild(a); a.click(); a.remove();
                setTimeout(function () { URL.revokeObjectURL(a.href); }, 1000);
            });
        </script>
    </div>
@endif
