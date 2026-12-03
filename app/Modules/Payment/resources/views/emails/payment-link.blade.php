<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ !empty($isRetainer) ? 'Retainer Deposit Request' : 'Invoice Payment Link' }}</title>
</head>
<body style="font-family: Arial, sans-serif; color: #14213d; line-height: 1.5; margin: 0; padding: 0; background: #f5f5f5;">
    <div style="max-width: 600px; margin: 32px auto; background: #ffffff; border-radius: 8px; overflow: hidden; box-shadow: 0 2px 8px rgba(0,0,0,0.07);">

        <div style="padding: 32px 32px 24px;">

            @if(!empty($logoUrl))
            <div style="margin-bottom: 24px; text-align: center;">
                <img src="{{ $logoUrl }}" alt="Company Logo"
                     style="max-height: 60px; max-width: 200px; object-fit: contain; display: inline-block;">
            </div>
            @endif

            @if(!empty($bodyHeader))
            <div style="margin-bottom: 20px; color: #374151; font-size: 14px;">{!! nl2br(e($bodyHeader)) !!}</div>
            @endif

            <h2 style="color: #14213d; margin: 0 0 16px; font-size: 20px;">{{ !empty($isRetainer) ? 'Retainer deposit request' : 'Invoice ready for payment' }}</h2>

            @php
                // The firm's own header usually greets the customer ("Hello {customer_name},"):
                // then ours would say hello twice.
                $headerText    = trim((string) ($bodyHeader ?? ''));
                $headerGreets  = $headerText !== '' && (
                    (! empty($customerName) && mb_stripos($headerText, (string) $customerName) !== false)
                    || preg_match('/^(hello|hi|hey|dear|good\s+(morning|afternoon|evening))\b/i', $headerText)
                );
            @endphp
            @if(!empty($customerName) && ! $headerGreets)
            <p style="margin: 0 0 16px;">Hello <strong>{{ $customerName }}</strong>,</p>
            @endif

            <table style="width: 100%; border-collapse: collapse; margin: 16px 0 24px; font-size: 14px;">
                <tr>
                    <td style="padding: 10px 14px; background: #f9fafb; border: 1px solid #e5e7eb; font-weight: bold; width: 40%; color: #374151;">{{ !empty($isRetainer) ? 'Request Number' : 'Invoice Number' }}</td>
                    <td style="padding: 10px 14px; border: 1px solid #e5e7eb;">#{{ $invoice->invoice_number ?? $invoice->external_invoice_id }}</td>
                </tr>
                <tr>
                    <td style="padding: 10px 14px; background: #f9fafb; border: 1px solid #e5e7eb; font-weight: bold; color: #374151;">{{ !empty($isRetainer) ? 'Deposit Amount' : 'Amount Due' }}</td>
                    <td style="padding: 10px 14px; border: 1px solid #e5e7eb;"><strong>{{ $invoice->currency }} {{ number_format($invoice->amount_cents / 100, 2) }}</strong></td>
                </tr>
                @if(!empty($trustBalance))
                <tr>
                    <td style="padding: 10px 14px; background: #f9fafb; border: 1px solid #e5e7eb; font-weight: bold; color: #374151;">Available Trust Balance</td>
                    <td style="padding: 10px 14px; border: 1px solid #e5e7eb;">{{ $invoice->currency }} {{ $trustBalance }}</td>
                </tr>
                @endif
                @if(!empty($dueDate))
                <tr>
                    <td style="padding: 10px 14px; background: #f9fafb; border: 1px solid #e5e7eb; font-weight: bold; color: #374151;">Due Date</td>
                    <td style="padding: 10px 14px; border: 1px solid #e5e7eb;">{{ $dueDate }}</td>
                </tr>
                @endif
            </table>

            <p style="margin: 0 0 16px;">
                <a href="{{ $paymentUrl }}"
                   style="display: inline-block; padding: 14px 28px; background: {{ $primaryColor ?? '#2196F3' }}; color: #ffffff; text-decoration: none; border-radius: 8px; font-weight: bold; font-size: 15px;">
                    Pay Now
                </a>
            </p>

            <p style="color: #6b7280; font-size: 12px; margin: 0 0 16px;">If the button does not work, copy this link into your browser:<br>{{ $paymentUrl }}</p>

            @if(!empty($bodyFooter))
            <div style="margin-top: 20px; color: #6b7280; font-size: 13px; border-top: 1px solid #e5e7eb; padding-top: 16px;">{!! nl2br(e($bodyFooter)) !!}</div>
            @endif

            @if(!empty($merchantName))
            {{-- <p style="margin-top: 24px; color: #6b7280; font-size: 13px;">Thank you,<br><strong>{{ $merchantName }}</strong></p> --}}
            @endif

        </div>

        <div style="background: #f9fafb; padding: 14px 32px; text-align: center; font-size: 11px; color: #9ca3af; border-top: 1px solid #e5e7eb;">
            This email was sent by {{ $merchantName ?? 'your merchant' }}. Please do not reply to this email directly.
            <div style="margin-top: 8px;">
                Powered by <img src="{{ rtrim(config('app.url'), '/') }}/images/logo/simphub-favicon.jpeg" alt="SimpHub" width="16" height="16" style="height: 16px; width: 16px; border-radius: 3px; vertical-align: middle;"> <strong>SimpHub</strong>
            </div>
        </div>

    </div>
</body>
</html>
