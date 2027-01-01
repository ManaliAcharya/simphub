<x-payment::layouts.master :title="!empty($clientName) ? $clientName . ' - Monthly payments' : null" :accent="$brandColor ?? null">
    @if (!empty($logoUrl))
        <div style="background:#ffffff;border-bottom:1px solid #e5e7eb;padding:14px 24px;text-align:center;">
            <img src="{{ $logoUrl }}" alt="{{ $clientName }}" style="max-height:56px;max-width:220px;object-fit:contain;">
        </div>
    @endif
    <main class="shell" style="max-width:560px;margin:0 auto;">
        <section class="panel" style="padding:1.75rem;text-align:center;">
            <h1 style="margin:0 0 10px;font-size:22px;">{{ $title }}</h1>
            <p class="muted" style="margin:0;">{{ $message }}</p>
        </section>
    </main>
</x-payment::layouts.master>
