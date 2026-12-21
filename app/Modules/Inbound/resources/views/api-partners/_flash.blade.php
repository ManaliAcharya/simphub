@if (session('status'))
    <div class="alert alert-success" role="status">{{ session('status') }}</div>
@endif
@if ($errors->any())
    <div class="alert alert-error" role="alert">
        @foreach ($errors->all() as $error)
            <div>{{ $error }}</div>
        @endforeach
    </div>
@endif
@if ($signing['problems'])
    <div class="alert alert-warn" role="note">
        <strong>The Public API is not answering yet.</strong> Set these on the server, then restart PHP:
        <ul style="margin:6px 0 0; padding-left:20px;">
            @foreach ($signing['problems'] as $problem)
                <li>{{ $problem }}</li>
            @endforeach
        </ul>
    </div>
@endif
