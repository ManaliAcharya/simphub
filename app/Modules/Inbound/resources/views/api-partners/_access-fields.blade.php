{{-- Name, contact, scopes, clients and IP allowlist; $partner is null when creating. --}}
@php
    $chosenScopes  = old('scopes', $partner?->scopeList() ?? array_keys($scopes));
    $chosenClients = old('clients', $partner ? $partner->clients->pluck('id')->all() : []);
    $ipText        = old('ip_allowlist', implode("\n", (array) ($partner?->ip_allowlist ?? [])));
@endphp
<div class="field-grid">
    <div class="fld">
        <label for="name">Partner name</label>
        <input type="text" id="name" name="name" required maxlength="120" value="{{ old('name', $partner?->name) }}" @error('name') aria-invalid="true" aria-describedby="name-err" @enderror>
        @error('name')<div class="error" id="name-err">{{ $message }}</div>@enderror
    </div>
    <div class="fld">
        <label for="contact_email">Technical contact email</label>
        <input type="email" id="contact_email" name="contact_email" maxlength="190" value="{{ old('contact_email', $partner?->contact_email) }}" @error('contact_email') aria-invalid="true" @enderror>
        @error('contact_email')<div class="error">{{ $message }}</div>@enderror
    </div>

    <fieldset class="fld full" style="border:0; padding:0; margin:0;">
        <legend class="lbl">Scopes</legend>
        <div class="checks">
            @foreach ($scopes as $scope => $what)
                <label><input type="checkbox" name="scopes[]" value="{{ $scope }}" @checked(in_array($scope, $chosenScopes, true))> <span><code>{{ $scope }}</code> · {{ $what }}</span></label>
            @endforeach
        </div>
        @error('scopes')<div class="error">{{ $message }}</div>@enderror
    </fieldset>

    <fieldset class="fld full" style="border:0; padding:0; margin:0;">
        <legend class="lbl">Clients this partner may read</legend>
        <label for="client-filter" class="hint" style="text-transform:none; letter-spacing:0; font-weight:400;">Filter the list</label>
        <input type="text" id="client-filter" placeholder="Type part of a client name" style="margin-bottom:8px;">
        <div class="client-pick checks" id="client-pick">
            @forelse ($clients as $client)
                <label data-name="{{ strtolower($client->client_name) }}"><input type="checkbox" name="clients[]" value="{{ $client->id }}" @checked(in_array($client->id, $chosenClients, true))> {{ $client->client_name }}</label>
            @empty
                <span class="muted">No clients yet.</span>
            @endforelse
        </div>
        <div class="hint">Only the ticked clients are visible to the partner. There is no "all clients" option.</div>
        @error('clients')<div class="error">{{ $message }}</div>@enderror
        @error('clients.*')<div class="error">{{ $message }}</div>@enderror
    </fieldset>

    <div class="fld full">
        <label for="ip_allowlist">IP allowlist (optional)</label>
        <textarea id="ip_allowlist" name="ip_allowlist" aria-describedby="ip-hint">{{ $ipText }}</textarea>
        <div class="hint" id="ip-hint">One IP address or CIDR range per line, e.g. 203.0.113.10 or 203.0.113.0/24. Empty means any address.</div>
        @error('ip_allowlist')<div class="error">{{ $message }}</div>@enderror
    </div>
</div>
<script>
    (function () {
        var input = document.getElementById('client-filter');
        if (!input) { return; }
        input.addEventListener('input', function () {
            var q = input.value.trim().toLowerCase();
            document.querySelectorAll('#client-pick label[data-name]').forEach(function (row) {
                row.style.display = !q || row.getAttribute('data-name').indexOf(q) !== -1 ? '' : 'none';
            });
        });
    })();
</script>
