{{--
    Card setup for a Zoho CRM subscription on card auto-pay. Expects $subscription, $terms
    (SubscriptionAutopayService::terms()), $hasTermsDoc, $termsUrl, $submitUrl, $hostedFields
    (FluidPay tokenizer config) and the client branding ($clientName, $logoUrl, $brandColor).
--}}
@php
    $money = fn (int $cents) => '$' . number_format($cents / 100, 2);
    $merchant = $terms['merchant_name'];
@endphp
<x-payment::layouts.master :title="!empty($clientName) ? $clientName . ' - Monthly payments' : null" :accent="$brandColor ?? null">
    @if (!empty($logoUrl))
        <div style="background:#ffffff;border-bottom:1px solid #e5e7eb;padding:14px 24px;text-align:center;">
            <img src="{{ $logoUrl }}" alt="{{ $clientName }}" style="max-height:56px;max-width:220px;object-fit:contain;">
        </div>
    @endif

    <style>
        .setup-grid { display:grid; gap:12px; }
        .setup-row { display:grid; grid-template-columns:1fr 1fr; gap:12px; }
        .setup-field label { display:block; font-size:13px; font-weight:600; color:#374151; margin-bottom:6px; }
        .setup-field input, .setup-field select { width:100%; box-sizing:border-box; padding:12px 14px; border:1px solid rgba(16,33,58,0.18); border-radius:12px; font:inherit; font-size:16px; background:#fff; }
        .setup-field input:focus-visible, .setup-field select:focus-visible, .setup-agree input:focus-visible, .setup-terms a:focus-visible { outline:2px solid var(--accent); outline-offset:2px; }
        .setup-field input[aria-invalid="true"], .setup-field select[aria-invalid="true"] { border-color:#b91c1c; }
        .setup-summary { width:100%; border-collapse:collapse; font-size:14px; margin:0 0 20px; }
        .setup-summary th { text-align:left; font-weight:400; color:#4b5563; padding:9px 0; border-bottom:1px solid #f3f4f6; }
        .setup-summary td { text-align:right; font-weight:600; color:#111827; padding:9px 0; border-bottom:1px solid #f3f4f6; }
        .setup-terms { border:1px solid #e5e7eb; border-radius:14px; padding:14px 16px; margin:20px 0; font-size:14px; line-height:1.55; color:#374151; }
        .setup-agree { display:flex; gap:10px; align-items:flex-start; margin-top:12px; cursor:pointer; }
        .setup-agree input { margin-top:3px; width:18px; height:18px; flex:none; }
        .setup-error { color:#b91c1c; font-size:13px; margin-top:4px; }
        @media (max-width: 560px) { .setup-row { grid-template-columns:1fr; } }
    </style>

    <main class="shell" style="max-width:620px;margin:0 auto;">
        <section class="panel" style="padding:1.75rem;" id="setup-panel">
            <h1 style="margin:0 0 6px;font-size:24px;">Set up your monthly payments</h1>
            <p class="muted" style="margin:0 0 20px;">
                {{ $subscription->customer_name ? $subscription->customer_name . ', add' : 'Add' }} the card you'd like {{ $merchant }} to charge each month.
            </p>

            <table class="setup-summary">
                <caption class="sr-only" style="position:absolute;left:-9999px;">Subscription summary</caption>
                <tr><th scope="row">Monthly amount</th><td>{{ $money($terms['monthly_amount_cents']) }}</td></tr>
                @if ($terms['monthly_fee_cents'] > 0)
                    <tr><th scope="row">Includes card processing fee</th><td>{{ $money($terms['monthly_fee_cents']) }}</td></tr>
                @endif
                <tr><th scope="row">Charged on</th><td>The {{ $terms['billing_day_label'] }} of each month</td></tr>
                <tr><th scope="row">First charge</th><td>{{ $terms['first_charge_label'] }}</td></tr>
                <tr><th scope="row">Charged today</th><td>Nothing ({{ $money($terms['verify_amount_cents']) }} card check, released right away)</td></tr>
            </table>

            <form id="setup-form" novalidate>
                <fieldset style="border:none;padding:0;margin:0;" class="setup-grid">
                    <legend style="font-weight:600;font-size:15px;margin-bottom:10px;">Cardholder</legend>
                    <div class="setup-row">
                        <div class="setup-field"><label for="first_name">First name</label><input id="first_name" name="first_name" autocomplete="cc-given-name" required></div>
                        <div class="setup-field"><label for="last_name">Last name</label><input id="last_name" name="last_name" autocomplete="cc-family-name" required></div>
                    </div>
                    <div class="setup-field"><label for="address1">Billing address</label><input id="address1" name="billing_address.address1" autocomplete="billing address-line1" required></div>
                    <div class="setup-row">
                        <div class="setup-field"><label for="city">City</label><input id="city" name="billing_address.city" autocomplete="billing address-level2" required></div>
                        <div class="setup-row" style="gap:12px;">
                            <div class="setup-field">
                                <label for="state">State</label>
                                <select id="state" name="billing_address.state" autocomplete="billing address-level1" required>
                                    <option value="">Select</option>
                                    @foreach (\App\Support\UsState::groups() as $group => $states)
                                        <optgroup label="{{ $group }}">
                                            @foreach ($states as $code => $name)
                                                <option value="{{ $code }}">{{ $name }}</option>
                                            @endforeach
                                        </optgroup>
                                    @endforeach
                                </select>
                            </div>
                            <div class="setup-field"><label for="zip">ZIP</label><input id="zip" name="billing_address.zip" inputmode="numeric" maxlength="10" autocomplete="billing postal-code" required></div>
                        </div>
                    </div>
                </fieldset>

                <div class="setup-field" style="margin-top:16px;">
                    <span id="card-label" style="display:block;font-size:13px;font-weight:600;color:#374151;margin-bottom:6px;">Card details</span>
                    <div id="fluidpay-payment-form" role="group" aria-labelledby="card-label"></div>
                    <p id="card-unavailable" class="setup-error" hidden>The secure card form could not load. Please refresh the page or try again later.</p>
                </div>

                <div class="setup-terms">
                    <p style="margin:0 0 6px;font-weight:600;color:#111827;">Terms and authorization</p>
                    @if ($hasTermsDoc)
                        <p style="margin:0 0 8px;">
                            Please read {{ $merchant }}'s
                            <a href="{{ $termsUrl }}" target="_blank" rel="noopener">Terms and Conditions<span class="sr-only" style="position:absolute;left:-9999px;"> (opens in a new tab)</span></a>
                            ({{ $terms['terms_document_name'] }}).
                        </p>
                    @endif
                    <p style="margin:0;" id="authorization-text">{{ $terms['authorization'] }}</p>
                    <label class="setup-agree" for="agree">
                        <input id="agree" type="checkbox" name="agree" value="1" aria-describedby="authorization-text" required>
                        <span>I Agree{{ $hasTermsDoc ? ' to the Terms and Conditions and' : ' to' }} the authorization above.</span>
                    </label>
                </div>

                <div class="actions">
                    <button id="setup-button" class="primary-button" type="submit" disabled>Verify card and set up</button>
                    <p id="setup-status" class="muted" role="status" aria-live="polite" style="margin:10px 0 0;"></p>
                </div>
            </form>
        </section>

        <section class="panel" id="done-panel" hidden style="padding:1.75rem;text-align:center;">
            <h1 style="margin:0 0 10px;font-size:22px;" tabindex="-1" id="done-title">You're all set</h1>
            <p class="muted" id="done-message" style="margin:0;"></p>
        </section>
    </main>

    <script>
        (function () {
            const hosted = @json($hostedFields);
            const submitUrl = @json($submitUrl);
            const form = document.getElementById('setup-form');
            const button = document.getElementById('setup-button');
            const statusEl = document.getElementById('setup-status');
            const agree = document.getElementById('agree');
            const accent = getComputedStyle(document.documentElement).getPropertyValue('--accent').trim() || '#111827';
            let tokenizer = null;
            let busy = false;

            const inputs = {
                first_name: document.getElementById('first_name'),
                last_name: document.getElementById('last_name'),
                'billing_address.address1': document.getElementById('address1'),
                'billing_address.city': document.getElementById('city'),
                'billing_address.state': document.getElementById('state'),
                'billing_address.zip': document.getElementById('zip'),
            };

            function setStatus(text) { statusEl.textContent = text; }
            function setBusy(on, text) { busy = on; button.disabled = on || !tokenizer; if (text !== undefined) setStatus(text); }

            function loadScript(src, attempt = 1) {
                return new Promise((resolve, reject) => {
                    const s = document.createElement('script');
                    s.src = src; s.async = true;
                    s.onload = () => resolve();
                    s.onerror = () => {
                        s.remove();
                        // One retry: a single failed fetch on a mobile connection is common.
                        if (attempt < 2) setTimeout(() => loadScript(src, attempt + 1).then(resolve, reject), 1200);
                        else reject(new Error('script_load_failed'));
                    };
                    document.head.appendChild(s);
                });
            }

            async function initCardForm() {
                const fields = hosted.fields || {};
                const meta = hosted.metadata || {};
                if (!fields.script_url || !meta.public_key) { return unavailable(); }
                try { await loadScript(fields.script_url); } catch (e) { return unavailable(); }
                if (typeof window.Tokenizer !== 'function') { return unavailable(); }

                tokenizer = new window.Tokenizer({
                    url: meta.base_url,
                    apikey: meta.public_key,
                    container: '#fluidpay-payment-form',
                    submission: onTokenized,
                    settings: {
                        payment: { types: ['card'], card: { requireCVV: true, mask_number: false } },
                        styles: {
                            body: { color: '#10213a' },
                            input: { border: '1px solid rgba(16, 33, 58, 0.18)', 'border-radius': '12px', padding: '12px 14px', 'font-size': '16px' },
                            'input:focus': { border: `1px solid ${accent}`, outline: 'none' },
                        },
                    },
                });
                button.disabled = false;
            }

            function unavailable() {
                document.getElementById('card-unavailable').hidden = false;
                button.disabled = true;
            }

            function clearErrors() {
                Object.values(inputs).forEach((el) => {
                    el.removeAttribute('aria-invalid');
                    const err = document.getElementById(el.id + '-error');
                    if (err) err.remove();
                });
            }

            function showErrors(errors) {
                let first = null;
                Object.entries(errors || {}).forEach(([key, messages]) => {
                    const el = inputs[key];
                    if (!el) return;
                    el.setAttribute('aria-invalid', 'true');
                    const p = document.createElement('p');
                    p.className = 'setup-error'; p.id = el.id + '-error';
                    p.textContent = (messages && messages[0]) || 'Please check this field.';
                    el.setAttribute('aria-describedby', p.id);
                    el.insertAdjacentElement('afterend', p);
                    first = first || el;
                });
                if (first) first.focus();
            }

            function payerFromForm() {
                return {
                    first_name: inputs.first_name.value.trim(),
                    last_name: inputs.last_name.value.trim(),
                    billing_address: {
                        address1: inputs['billing_address.address1'].value.trim(),
                        city: inputs['billing_address.city'].value.trim(),
                        state: inputs['billing_address.state'].value.trim(),
                        zip: inputs['billing_address.zip'].value.trim(),
                    },
                };
            }

            form.addEventListener('submit', (event) => {
                event.preventDefault();
                if (busy || !tokenizer) return;
                clearErrors();

                const missing = {};
                Object.entries(inputs).forEach(([key, el]) => { if (!el.value.trim()) missing[key] = ['This field is required.']; });
                if (Object.keys(missing).length) { showErrors(missing); setStatus('Please complete the highlighted fields.'); return; }
                if (!agree.checked) { setStatus('Please tick "I Agree" to continue.'); agree.focus(); return; }

                setBusy(true, 'Securing your card…');
                tokenizer.submit();
            });

            function onTokenized(resp) {
                if (!resp || resp.status !== 'success' || !resp.token) {
                    const labels = { cc: 'card number', exp: 'expiration date', cvv: 'security code' };
                    const invalid = resp && Array.isArray(resp.invalid) ? resp.invalid.map((k) => labels[k] || k) : [];
                    setBusy(false, invalid.length ? `Please check the ${invalid.join(', ')}.` : ((resp && resp.msg) || 'The card details could not be read. Please check them and try again.'));
                    return;
                }
                sendSetup(resp.token);
            }

            async function sendSetup(cardToken) {
                setBusy(true, 'Verifying your card…');
                let response, data = {};
                try {
                    response = await fetch(submitUrl, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                        },
                        body: JSON.stringify({ card_token: cardToken, agree: agree.checked, ...payerFromForm() }),
                    });
                    data = await response.json().catch(() => ({}));
                } catch (e) {
                    setBusy(false, 'Network error. Please check your connection and try again.');
                    return;
                }

                if (response.ok) {
                    document.getElementById('setup-panel').hidden = true;
                    document.getElementById('done-message').textContent = data.message || 'Your card is saved for your monthly payments.';
                    document.getElementById('done-panel').hidden = false;
                    document.getElementById('done-title').focus();
                    return;
                }

                if (response.status === 422 && data.errors) {
                    showErrors(data.errors);
                    if (data.errors.agree) agree.focus();
                }
                // The card token is used up after a submit: the card must be entered again.
                setBusy(false, data.message || 'Your card could not be set up. Please try again.');
            }

            initCardForm();
        })();
    </script>
</x-payment::layouts.master>
