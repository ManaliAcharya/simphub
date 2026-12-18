<div class="section-box">
    <span class="section-legend">SimpHub's signing key (public)</span>
    <p class="section-note">Partners check every SimpHub answer with this key. Put it in the partner guide or the credentials file. It is public, not a secret.</p>
    @if ($signing['public_key'])
        <div class="fld"><span class="lbl">Key id</span><div class="mono">{{ $signing['key_id'] }}</div></div>
        <pre class="pem">{{ $signing['public_key'] }}</pre>
    @else
        <p class="muted" style="margin:0;">Not configured yet.</p>
    @endif
    <p class="section-note" style="margin:10px 0 0;">Token URL <span class="mono">{{ $signing['token_url'] }}</span> · API base <span class="mono">{{ $signing['base_url'] }}</span> · Contract <a href="{{ url('/api/v1/openapi.json') }}" class="mono">/api/v1/openapi.json</a></p>
</div>
