<x-inbound::layouts.master>
    @include('inbound::api-partners._styles')

    <div class="page-header">
        <div>
            <h1>API Partners</h1>
            <div class="sub">Third parties allowed to read SimpHub data through the Public API</div>
        </div>
        <a href="{{ route('inbound.clients.index') }}" class="back">← Clients</a>
    </div>

    <div class="page-body">
        @include('inbound::api-partners._flash')

        <div class="section-box">
            <span class="section-legend">Partners</span>
            @if ($partners->isEmpty())
                <p class="section-note" style="margin:0;">No partners yet. Create one below.</p>
            @else
                <div class="table-wrap">
                    <table class="grid">
                        <thead><tr><th scope="col">Name</th><th scope="col">Client id</th><th scope="col">Status</th><th scope="col">Scopes</th><th scope="col">Clients</th><th scope="col"><span class="sr-only" style="position:absolute; left:-9999px;">Open</span></th></tr></thead>
                        <tbody>
                            @foreach ($partners as $p)
                                <tr>
                                    <td>{{ $p->name }}</td>
                                    <td class="mono">{{ $p->client_id }}</td>
                                    <td><span class="pill {{ $p->status }}">{{ ucfirst($p->status) }}</span></td>
                                    <td class="mono">{{ implode(' ', $p->scopeList()) }}</td>
                                    <td>{{ $p->clients_count }}</td>
                                    <td><a class="btn" href="{{ route('inbound.api-partners.show', $p) }}">Manage<span style="position:absolute; left:-9999px;"> {{ $p->name }}</span></a></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        <form method="POST" action="{{ route('inbound.api-partners.store') }}" class="section-box">
            @csrf
            <span class="section-legend">New partner</span>
            <p class="section-note">Create a partner only after it has signed the data-sharing agreement. The client secret is shown once on the next page.</p>
            @include('inbound::api-partners._access-fields', ['partner' => null])
            <div class="checks" style="margin-top:14px;">
                <label><input type="checkbox" name="sandbox_key" value="1" @checked(old('sandbox_key', '1'))> Also make a sandbox signing key pair for the partner (shown once; for testing only)</label>
            </div>
            <div style="margin-top:16px;"><button type="submit" class="btn-primary">Create partner</button></div>
        </form>

        @include('inbound::api-partners._signing')
    </div>
</x-inbound::layouts.master>
