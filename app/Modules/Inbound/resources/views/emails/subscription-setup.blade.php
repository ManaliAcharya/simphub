<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Set up your monthly payments</title>
</head>
<body style="margin:0;padding:0;background:#f5f5f5;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;">
<div style="max-width:600px;margin:32px auto;background:#ffffff;border-radius:8px;box-shadow:0 2px 8px rgba(0,0,0,0.08);overflow:hidden;">
    @if ($logoUrl)
        <div style="padding:28px 32px 0;text-align:center;">
            <img src="{{ $logoUrl }}" alt="{{ $merchantName }}" style="max-height:60px;max-width:200px;object-fit:contain;display:inline-block;">
        </div>
    @endif

    <div style="padding:28px 32px 32px;color:#111827;font-size:15px;line-height:1.6;">
        <h1 style="margin:0 0 16px;font-size:22px;font-weight:700;">Set up your monthly payments</h1>

        <p style="margin:0 0 14px;">Hi {{ $customerName ?: 'there' }},</p>
        <p style="margin:0 0 14px;">
            Thank you for subscribing with {{ $merchantName }}. To start your subscription, please review the terms and add the card
            you would like to pay with. Your card will be charged automatically each month.
        </p>

        <table role="presentation" style="width:100%;border-collapse:collapse;font-size:14px;margin:0 0 20px;">
            <tr>
                <td style="padding:8px 0;color:#6b7280;border-bottom:1px solid #f3f4f6;">Monthly amount</td>
                <td style="padding:8px 0;text-align:right;font-weight:600;border-bottom:1px solid #f3f4f6;">${{ number_format($terms['monthly_amount_cents'] / 100, 2) }}</td>
            </tr>
            <tr>
                <td style="padding:8px 0;color:#6b7280;border-bottom:1px solid #f3f4f6;">Charged on</td>
                <td style="padding:8px 0;text-align:right;border-bottom:1px solid #f3f4f6;">The {{ $terms['billing_day_label'] }} of each month</td>
            </tr>
            <tr>
                <td style="padding:8px 0;color:#6b7280;">First charge</td>
                <td style="padding:8px 0;text-align:right;">{{ $terms['first_charge_label'] }} (if you set up your card today)</td>
            </tr>
        </table>

        <p style="margin:0 0 24px;text-align:center;">
            <a href="{{ $setupUrl }}" style="display:inline-block;background:{{ $brandColor }};color:#ffffff;text-decoration:none;font-weight:600;padding:12px 24px;border-radius:8px;">Review terms and add card</a>
        </p>

        <p style="margin:0 0 8px;font-size:13px;color:#6b7280;">
            Nothing is charged when you add your card except a ${{ number_format($terms['verify_amount_cents'] / 100, 2) }} authorization
            that checks the card works. It is released right away.
        </p>
        <p style="margin:0;font-size:13px;color:#6b7280;word-break:break-all;">If the button doesn't work, copy this link into your browser: {{ $setupUrl }}</p>
    </div>
</div>
</body>
</html>
