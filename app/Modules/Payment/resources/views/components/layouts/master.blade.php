<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <title>{{ $title ?? 'Payment Module - ' . config('app.name', 'Laravel') }}</title>
    <meta name="description" content="{{ $description ?? '' }}">
    <meta name="keywords" content="{{ $keywords ?? '' }}">
    <meta name="author" content="{{ $author ?? '' }}">
    <link rel="icon" type="image/jpeg" href="{{ asset('images/logo/simphub-favicon.jpeg') }}">
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=space-grotesk:400,500,600,700&display=swap" rel="stylesheet" />
    @php
        // The merchant's brand color (Email Settings) tints the page; without one the
        // original SimpHub orange stays. Tints are mixed with white here, so only valid
        // #rrggbb values ever reach the CSS.
        $accentHex = is_string($accent ?? null) && preg_match('/^#[0-9a-fA-F]{6}$/', $accent) ? strtolower($accent) : '#ef8354';
        $accentRgb = array_map('hexdec', str_split(substr($accentHex, 1), 2));
        $mix = fn (float $towards, int $target) => implode(', ', array_map(fn ($c) => (int) round($c + ($target - $c) * $towards), $accentRgb));
        $isDefaultAccent = $accentHex === '#ef8354';
    @endphp
    <style>
        :root {
            --ink: #10213a;
            --muted: #60708a;
            --card: rgba(255,255,255,0.92);
            --accent: {{ $accentHex }};
            --accent-rgb: {{ implode(', ', $accentRgb) }};
            --accent-dark: {{ $isDefaultAccent ? '#d96b3b' : 'rgb('.$mix(0.18, 0).')' }};
            --accent-tint: {{ $isDefaultAccent ? 'rgba(255, 245, 239, 0.96)' : 'rgb('.$mix(0.93, 255).')' }};
            --page-top: {{ $isDefaultAccent ? '#f8efe6' : 'rgb('.$mix(0.92, 255).')' }};
            --page-mid: {{ $isDefaultAccent ? '#fbf8f4' : 'rgb('.$mix(0.97, 255).')' }};
            --line: rgba(16, 33, 58, 0.12);
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            font-family: "Space Grotesk", sans-serif;
            color: var(--ink);
            background:
                radial-gradient(circle at top left, rgba(var(--accent-rgb), 0.28), transparent 34%),
                radial-gradient(circle at top right, rgba(16, 33, 58, 0.16), transparent 30%),
                linear-gradient(180deg, var(--page-top) 0%, var(--page-mid) 54%, #f3f6fb 100%);
            min-height: 100vh;
        }
        .shell {
            max-width: 980px;
            margin: 0 auto;
            padding: 32px 20px 48px;
        }
        .panel {
            background: var(--card);
            border: 1px solid var(--line);
            border-radius: 28px;
            box-shadow: 0 18px 48px rgba(16, 33, 58, 0.08);
            backdrop-filter: blur(10px);
        }
        .hero, .checkout { padding: 28px; }
        .hero { margin-bottom: 20px; }
        .eyebrow, .step {
            margin: 0 0 10px;
            text-transform: uppercase;
            letter-spacing: 0.16em;
            font-size: 12px;
            color: var(--muted);
        }
        h1, h2, h3 { margin: 0; }
        h1 { font-size: clamp(2rem, 5vw, 3.4rem); line-height: 0.98; max-width: 10ch; }
        h2 { font-size: clamp(1.4rem, 3vw, 2rem); }
        h3 { font-size: 1.2rem; margin-bottom: 10px; }
        .summary {
            margin-top: 22px;
            display: grid;
            gap: 12px;
            grid-template-columns: repeat(auto-fit, minmax(140px, 1fr));
        }
        .summary div, .field, .mock-panel {
            border: 1px solid var(--line);
            border-radius: 18px;
            padding: 14px 16px;
            background: rgba(255,255,255,0.82);
        }
        .summary span, .muted, label { color: var(--muted); font-size: 0.95rem; }
        .summary strong { display: block; margin-top: 8px; font-size: 1.15rem; }
        .checkout-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 16px;
            flex-wrap: wrap;
        }
        .gateway-options {
            display: grid;
            gap: 12px;
            width: 100%;
            grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
        }
        .gateway-choice {
            display: flex;
            align-items: flex-start;
            gap: 12px;
            padding: 14px 16px;
            border: 1px solid var(--line);
            border-radius: 18px;
            background: rgba(255,255,255,0.82);
            cursor: pointer;
            transition: border-color 0.18s ease, box-shadow 0.18s ease, transform 0.18s ease;
        }
        .gateway-choice:hover {
            transform: translateY(-1px);
            border-color: rgba(var(--accent-rgb), 0.5);
        }
        .gateway-choice input {
            width: 18px;
            height: 18px;
            margin: 2px 0 0;
            accent-color: var(--accent);
            flex: 0 0 auto;
        }
        .gateway-choice-copy {
            display: grid;
            gap: 4px;
        }
        .gateway-choice-copy strong {
            font-size: 1rem;
        }
        .gateway-choice-copy small {
            color: var(--muted);
            font-size: 0.88rem;
        }
        .primary-button {
            border: 0;
            border-radius: 999px;
            background: var(--ink);
            color: white;
            padding: 14px 20px;
            font: inherit;
            cursor: pointer;
        }
        .primary-button:hover { background: var(--accent-dark); }
        .primary-button:disabled { opacity: 0.55; cursor: not-allowed; }
        .gateway-choice.is-selected {
            border-color: rgba(var(--accent-rgb), 0.8);
            box-shadow: 0 0 0 3px rgba(var(--accent-rgb), 0.18);
            background: var(--accent-tint);
        }
        .gateway-choice.is-disabled {
            opacity: 0.62;
            cursor: not-allowed;
            background: rgba(241, 244, 248, 0.92);
        }
        .gateway-choice.is-disabled:hover {
            transform: none;
            border-color: var(--line);
        }
        .card-panel { margin-top: 22px; }
        .hidden { display: none; }
        /* Just enough for the one-line card row FluidPay draws; the 220px it used to
           reserve left a large blank space under the card fields. */
        #fluidpay-payment-form {
            min-height: 48px;
        }
        /* "Submitting payment..." dots appear one at a time while the payment processes. */
        .busy-dots span {
            opacity: 0;
            animation: busy-dot 1.2s infinite;
        }
        .busy-dots span:nth-child(2) { animation-delay: 0.2s; }
        .busy-dots span:nth-child(3) { animation-delay: 0.4s; }
        @keyframes busy-dot {
            0%, 15% { opacity: 0; }
            30%, 85% { opacity: 1; }
            100% { opacity: 0; }
        }
        @media (prefers-reduced-motion: reduce) {
            .busy-dots span { animation: none; opacity: 1; }
        }
        .field-row {
            display: grid;
            gap: 12px;
            grid-template-columns: repeat(2, minmax(0, 1fr));
        }
        .field-plain {
            display: flex;
            flex-direction: column;
            gap: 5px;
        }
        .field-plain label { font-size: 0.85rem; }
        .field-plain input { margin-top: 0; }
        .actions {
            margin-top: 18px;
            display: flex;
            gap: 14px;
            align-items: center;
            flex-wrap: wrap;
        }
        .field-plain select {
            width: 100%;
            padding: 12px 14px;
            border-radius: 12px;
            border: 1px solid var(--line);
            font: inherit;
            background: #fff;
            color: inherit;
        }
        .field-plain [aria-invalid="true"] {
            border-color: #b91c1c;
            box-shadow: 0 0 0 3px rgba(185, 28, 28, 0.15);
        }
        input {
            width: 100%;
            margin-top: 10px;
            padding: 12px 14px;
            border-radius: 12px;
            border: 1px solid var(--line);
            font: inherit;
        }
        @media (max-width: 700px) {
            .shell { padding: 20px 14px 32px; }
            .hero, .checkout { padding: 20px; border-radius: 22px; }
            .field-row { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>
    {{ $slot }}
</body>
</html>
