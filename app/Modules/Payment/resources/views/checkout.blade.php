<x-payment::layouts.master :title="!empty($clientName) ? $clientName . ' - Secure Payment' : null" :accent="$brandColor ?? null">
    @if(!empty($logoUrl))
    <div style="background:#ffffff;border-bottom:1px solid #e5e7eb;padding:14px 24px;text-align:center;">
        <img src="{{ $logoUrl }}" alt="Company Logo"
             style="max-height:56px;max-width:220px;object-fit:contain;display:inline-block;">
    </div>
    @endif
    <div class="shell">
        <section class="panel hero">
            <p class="eyebrow">Secure Invoice Payment</p>
            <h2 id="invoice-title">Loading invoice...</h2>
            <p id="invoice-copy">We are preparing your secure payment session.</p>
            <div class="summary">
                <div>
                    <span>Amount due</span>
                    <strong id="invoice-amount">--</strong>
                </div>
                <div>
                    <span>Status</span>
                    <strong id="session-status">--</strong>
                </div>
            </div>
        </section>

        <section class="panel checkout">
            {{-- Lawcus "show outstanding invoices": pay this invoice or everything the client owes (filled by JS). --}}
            <fieldset id="pay-scope" class="hidden" style="border:1px solid #e5e7eb;border-radius:14px;padding:10px 16px 12px;margin:0 0 20px;">
                <legend style="padding:0 6px;font-size:14px;font-weight:600;color:#10213a;">What would you like to pay?</legend>
                <label style="display:flex;justify-content:space-between;align-items:center;gap:12px;padding:8px 0;cursor:pointer;font-size:14px;">
                    <span><input type="radio" name="pay_scope" value="invoice" checked> This invoice</span>
                    <strong id="pay-scope-invoice-amount">--</strong>
                </label>
                <label style="display:flex;justify-content:space-between;align-items:center;gap:12px;padding:8px 0;cursor:pointer;font-size:14px;border-top:1px solid #f3f4f6;">
                    <span><input type="radio" name="pay_scope" value="outstanding"> All outstanding invoices <span id="pay-scope-count" style="color:#60708a;"></span></span>
                    <strong id="pay-scope-outstanding-amount">--</strong>
                </label>
                <ul id="pay-scope-list" style="margin:2px 0 0;padding-left:26px;font-size:13px;color:#60708a;line-height:1.6;"></ul>
            </fieldset>

            <h2 style="margin:0 0 16px;">How would you like to pay?</h2>

            {{-- Payment option tiles (rendered by JS) --}}
            <div id="gateway-options" style="display:flex;gap:10px;flex-wrap:wrap;"></div>

            {{-- Disclosure text --}}
            <p id="fee-disclosure-text" style="display:none;margin:12px 0 0;font-size:12px;color:#6b7280;line-height:1.5;"></p>

            <div id="card-panel" class="card-panel hidden">
                <!-- <h3>Enter card details in the secure gateway fields</h3> -->
                <!-- <p id="gateway-mode" class="muted"></p> -->

                <div id="cardholder-fields" class="hidden" style="margin-bottom:14px;">
                    <div class="field-row">
                        <div class="field-plain">
                            <label for="cardholder-first-name">First name</label>
                            <input id="cardholder-first-name" name="billing_first_name" type="text" autocomplete="billing given-name" />
                        </div>
                        <div class="field-plain">
                            <label for="cardholder-last-name">Last name</label>
                            <input id="cardholder-last-name" name="billing_last_name" type="text" autocomplete="billing family-name" />
                        </div>
                    </div>
                    <div style="margin-top:8px;">
                        <div class="field-plain">
                            <label for="cardholder-address1">Billing address</label>
                            <input id="cardholder-address1" name="billing_address1" type="text" autocomplete="billing address-line1" required />
                        </div>
                        <div class="field-row" style="margin-top:8px;">
                            <div class="field-plain">
                                <label for="cardholder-city">City</label>
                                <input id="cardholder-city" name="billing_city" type="text" autocomplete="billing address-level2" required />
                            </div>
                            <div class="field-plain">
                                <label for="cardholder-state">State</label>
                                {{-- Code as the value, full name as the text: Chrome's autofill matches either. --}}
                                <select id="cardholder-state" name="billing_state" autocomplete="billing address-level1" required>
                                    <option value="">Select a state</option>
                                    @foreach (\App\Support\UsState::groups() as $group => $states)
                                        <optgroup label="{{ $group }}">
                                            @foreach ($states as $code => $name)
                                                <option value="{{ $code }}">{{ $name }}</option>
                                            @endforeach
                                        </optgroup>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                        <div class="field-plain" style="margin-top:8px;">
                            <label for="cardholder-zip">ZIP</label>
                            <input id="cardholder-zip" name="billing_zip" type="text" inputmode="numeric" maxlength="10" autocomplete="billing postal-code" required />
                        </div>
                    </div>
                </div>

                <div id="hosted-fields" class="hosted-fields hidden">
                    <div class="field">
                        <label>Card number</label>
                        <div id="ccnumber"></div>
                    </div>
                    <div class="field-row">
                        <div class="field">
                            <label>Expiry</label>
                            <div id="ccexp"></div>
                        </div>
                        <div class="field">
                            <label>CVV</label>
                            <div id="cvv"></div>
                        </div>
                    </div>
                    <button id="tokenize-button" class="primary-button" type="button">Securely tokenize card</button>
                </div>

                <div id="fluidpay-panel" class="hidden">
                    <div class="field">
                        <label>Card details</label>
                        <div id="fluidpay-payment-form"></div>
                    </div>
                </div>

                <div id="mock-token-panel" class="mock-panel hidden">
                    <label for="token-input">Gateway token</label>
                    <input id="token-input" type="text" placeholder="tok_demo_123" />
                    <p class="muted">A hosted tokenizer is not configured in this environment, so a gateway token can be entered directly for testing.</p>
                </div>

                <div id="paya-ach-panel" class="hidden">
                    {{-- Custom bank entry form (default — shown when no Paya developer ID) --}}
                    <div id="paya-custom-form">
                        <p class="muted" style="margin-bottom:16px;">Enter your bank account details to complete payment.</p>
                        <div class="field">
                            <label>Routing Number</label>
                            <input id="paya-routing" type="text" inputmode="numeric" maxlength="9" placeholder="9-digit routing number" />
                        </div>
                        <div class="field">
                            <label>Account Number</label>
                            <input id="paya-account" type="text" inputmode="numeric" placeholder="Account number" />
                        </div>
                        <div class="field">
                            <label>Account Type</label>
                            <select id="paya-account-type" style="width:100%;padding:12px 14px;border-radius:12px;border:1px solid rgba(16,33,58,.12);font:inherit;background:#fff;">
                                <option value="checking">Checking</option>
                                <option value="savings">Savings</option>
                            </select>
                        </div>
                    </div>

                    {{-- Paya-hosted AccountForm iframe (shown when PAYA_DEVELOPER_ID is configured) --}}
                    <div id="paya-iframe-wrap" style="display:none;border:1px solid rgba(16,33,58,.1);border-radius:14px;overflow:hidden;min-height:320px;background:#f8f9fb;align-items:center;justify-content:center;">
                        <p class="muted" id="paya-iframe-loading">Loading secure bank entry form…</p>
                        <iframe id="paya-accountform-iframe"
                                style="display:none;width:100%;border:none;min-height:320px;"
                                allowfullscreen></iframe>
                    </div>
                </div>

                <!-- <div id="direct-pay-panel" class="mock-panel hidden">
                    <p class="muted">This gateway charges the invoice amount directly in sandbox mode when you submit the payment.</p>
                </div> -->

            </div>

            {{-- Cash payment details panel (shown when cash tile is selected) --}}
            <div id="cash-details-panel" class="card-panel hidden" style="padding-top:16px;">
                <div id="cash-details-content" style="font-size:14px;color:#374151;display:grid;gap:8px;"></div>
            </div>

            {{-- Submit button — always visible below card/cash panels --}}
            <div class="actions" style="margin-top:16px;">
                <button id="submit-button" class="primary-button" type="button" disabled>Submit payment</button>
                <span id="submit-status" class="muted" role="status" aria-live="polite"></span>
            </div>
        </section>
        {{-- Cash / check instructions page --}}
        <section id="cash-instructions-page" style="display:none;max-width:520px;margin:0 auto;">
            <div class="panel" style="padding:1.75rem;">

                <h2 style="margin:0 0 10px;font-size:20px;">Pay by cash or check</h2>
                <p style="margin:0 0 1.25rem;font-size:14px;color:var(--muted);line-height:1.6;">You've chosen to pay offline. Please follow the instructions below to complete your payment.</p>

                {{-- Invoice amount --}}
                <div style="background:rgba(16,33,58,.04);border-radius:14px;padding:13px 16px;margin-bottom:1.25rem;display:flex;justify-content:space-between;align-items:baseline;">
                    <span style="font-size:13px;color:var(--muted);">Invoice amount</span>
                    <span id="ci-amount" style="font-size:20px;font-weight:600;color:#10213a;">--</span>
                </div>

                {{-- Savings --}}
                <div id="ci-savings" style="display:none;border-radius:14px;padding:13px 16px;margin-bottom:1.25rem;background:rgba(34,197,94,.1);border:1px solid rgba(34,197,94,.2);">
                    <p style="margin:0 0 8px;font-size:13px;font-weight:600;color:#15803d;">Your savings by paying offline</p>
                    <div id="ci-savings-rows" style="color:#15803d;"></div>
                </div>

                {{-- Payment instructions --}}
                <div style="border-top:1px solid rgba(16,33,58,.1);padding-top:1.25rem;margin-bottom:1.25rem;">
                    <p style="margin:0 0 14px;font-size:14px;font-weight:600;color:#10213a;">To complete your payment</p>
                    <div style="display:grid;gap:14px;font-size:14px;">
                        <div id="ci-payable-row" style="display:none;">
                            <p style="margin:0;font-size:12px;color:var(--muted);">Make your check payable to</p>
                            <p id="ci-payable" style="margin:3px 0 0;font-weight:600;"></p>
                        </div>
                        <div id="ci-address-row" style="display:none;">
                            <p style="margin:0;font-size:12px;color:var(--muted);">Mail to</p>
                            <p id="ci-address" style="margin:3px 0 0;line-height:1.6;"></p>
                        </div>
                        <div id="ci-zelle-row" style="display:none;">
                            <p style="margin:0;font-size:12px;color:var(--muted);">Pay with Zelle to</p>
                            <p id="ci-zelle" style="margin:3px 0 0;font-weight:600;overflow-wrap:anywhere;"></p>
                        </div>
                        <div>
                            <p style="margin:0;font-size:12px;color:var(--muted);">Reference / Invoice</p>
                            <p id="ci-reference" style="margin:3px 0 0;font-family:ui-monospace,monospace;font-weight:600;"></p>
                        </div>
                    </div>
                    <div id="ci-instructions" style="display:none;margin-top:14px;background:rgba(37,99,235,.08);border-radius:10px;padding:11px 14px;font-size:13px;color:#1e40af;line-height:1.55;">
                        &#9432; <span id="ci-instructions-text" style="white-space:pre-line;overflow-wrap:anywhere;"></span>
                    </div>
                </div>

                {{-- Contact --}}
                <div id="ci-contact" style="display:none;border-top:1px solid rgba(16,33,58,.1);padding-top:1.25rem;margin-bottom:1.25rem;">
                    <p id="ci-contact-label" style="margin:0 0 10px;font-size:13px;color:var(--muted);"></p>
                    <div id="ci-contact-details"></div>
                </div>

                <p style="margin:0 0 1.25rem;font-size:12px;color:var(--muted);text-align:center;line-height:1.55;">Once your payment is received, your invoice will be marked as paid.</p>

                <button onclick="window.location.reload();"
                        class="primary-button" style="width:100%;background:rgba(16,33,58,.07);color:#10213a;">
                    &#8592; Back to payment options
                </button>

            </div>
        </section>

        {{-- Payment confirmation screen (shown after successful submit) --}}
        <section id="payment-confirmation" style="display:none;max-width:520px;margin:0 auto;">
            <div class="panel" style="text-align:center;padding:2rem 1.75rem 1.5rem;">

                {{-- Icon --}}
                <div id="conf-icon" style="width:56px;height:56px;border-radius:50%;margin:0 auto 14px;display:flex;align-items:center;justify-content:center;font-size:26px;"></div>
                <h2 id="conf-title" style="margin:0 0 6px;font-size:22px;"></h2>
                <p id="conf-subtitle" style="margin:0 0 1.5rem;font-size:13px;color:var(--muted);"></p>

                {{-- Details table --}}
                <div style="border-top:1px solid rgba(16,33,58,.1);padding-top:1.25rem;margin-bottom:1.25rem;text-align:left;">
                    <table id="conf-details" style="width:100%;font-size:14px;border-collapse:collapse;"></table>
                </div>

                {{-- Amount breakdown --}}
                <div id="conf-breakdown" style="display:none;background:rgba(16,33,58,.04);border-radius:14px;padding:14px 16px;margin-bottom:1.25rem;text-align:left;"></div>

                {{-- ACH notice: what happens next, in the customer's words (same text as the ACH confirmation email) --}}
                <div id="conf-ach-notice" style="display:none;border-radius:12px;padding:12px 14px;margin-bottom:1.25rem;font-size:13px;line-height:1.55;text-align:left;background:rgba(34,197,94,.1);color:#166534;">
                    &#9432; {{ \Modules\Payment\Mail\PaymentConfirmationMail::ACH_NOTICE }}
                </div>

                {{-- Buttons --}}
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
                    <button id="conf-download" class="primary-button" style="background:rgba(16,33,58,.08);color:#10213a;">&#8681; Download receipt</button>
                    <button id="conf-return"   class="primary-button" style="display:none;">Return to merchant &#8250;</button>
                </div>

            </div>
        </section>

        <div style="text-align:center;padding:20px 0 4px;display:inline-flex;align-items:center;gap:6px;justify-content:center;width:100%;color:var(--muted);font-size:12px;">
            Powered by
            <img src="{{ asset('images/logo/simphub-favicon.jpeg') }}" alt="SimpHub" width="16" height="16" style="height:16px;width:16px;border-radius:3px;vertical-align:middle;">
            <strong style="color:var(--muted);font-weight:600;">SimpHub</strong>
        </div>
    </div>

    <script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js" defer></script>
    <script>
        window.paymentSessionToken = @json($sessionToken);
        window.feeConfig = @json($feeConfig);
        window.checkoutVisitId = @json($visitId);
    </script>
    <script>
        const sessionToken = window.paymentSessionToken;
        const visitId = window.checkoutVisitId;
        // Merchant brand color (Email Settings), resolved by the layout.
        const accentColor = getComputedStyle(document.documentElement).getPropertyValue('--accent').trim() || '#ef8354';

        // Status text with dots that appear one at a time, so the payer can see the payment
        // is still processing. Any later textContent update replaces the dots.
        function setBusyStatus(text) {
            els.submitStatus.textContent = text;
            const dots = document.createElement('span');
            dots.className = 'busy-dots';
            dots.setAttribute('aria-hidden', 'true');
            dots.innerHTML = '<span>.</span><span>.</span><span>.</span>';
            els.submitStatus.appendChild(dots);
        }
        const state = {
            details: null,
            token: '',
            selectedOption: null,
            cashSelected: false,
            fluidpayTokenizer: null,
            currentScript: null,
            autoSelecting: false,
            // 'invoice', or 'outstanding' when paying all the client's outstanding invoices.
            payScope: 'invoice',
            lastStep: 'page_opened',
            finished: false,
            closeReported: false,
            errorsReported: 0,
        };

        // Reports a checkout step to the audit log (see CheckoutAuditTrail::BROWSER_EVENTS).
        // Never sends card or bank numbers, and never lets a tracking failure break checkout.
        function track(event, detail = {}) {
            if (event !== 'page_closed' && event !== 'page_error') state.lastStep = event;
            const url = `/api/v1/payment/sessions/${sessionToken}/events`;
            const body = JSON.stringify({ event, detail, visit_id: visitId });
            try {
                if (event === 'page_closed' && navigator.sendBeacon) {
                    navigator.sendBeacon(url, new Blob([body], { type: 'application/json' }));
                    return;
                }
                fetch(url, {
                    method: 'POST',
                    keepalive: true,
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    body,
                }).catch(() => {});
            } catch (e) {
                // ignore
            }
        }

        function optionDetail(option) {
            if (!option) return {};
            return {
                gateway: option.gateway,
                payment_method: option.payment_method || (option.hosted_fields && option.hosted_fields.metadata && option.hosted_fields.metadata.payment_method) || 'CARD',
                routing_rule_id: option.routing_rule_id,
                mode: option.hosted_fields && option.hosted_fields.metadata ? option.hosted_fields.metadata.mode : null,
            };
        }

        window.addEventListener('error', (event) => {
            if (state.errorsReported >= 5) return;
            state.errorsReported++;
            track('page_error', { message: event.message || 'Script error', step: state.lastStep });
        });

        window.addEventListener('unhandledrejection', (event) => {
            if (state.errorsReported >= 5) return;
            state.errorsReported++;
            const reason = event.reason && event.reason.message ? event.reason.message : String(event.reason || 'Unhandled rejection');
            track('page_error', { message: reason, step: state.lastStep });
        });

        // Payer left without paying — records how far they got.
        window.addEventListener('pagehide', () => {
            if (state.finished || state.closeReported) return;
            state.closeReported = true;
            track('page_closed', { last_step: state.lastStep });
        });
        const els = {
            title: document.getElementById('invoice-title'),
            copy: document.getElementById('invoice-copy'),
            amount: document.getElementById('invoice-amount'),
            status: document.getElementById('session-status'),
            gatewayOptions: document.getElementById('gateway-options'),
            cardPanel: document.getElementById('card-panel'),
            cardholderFields: document.getElementById('cardholder-fields'),
            cardholderFirstName: document.getElementById('cardholder-first-name'),
            cardholderLastName: document.getElementById('cardholder-last-name'),
            cardholderAddress1: document.getElementById('cardholder-address1'),
            cardholderCity: document.getElementById('cardholder-city'),
            cardholderState: document.getElementById('cardholder-state'),
            cardholderZip: document.getElementById('cardholder-zip'),
            cashDetailsPanel: document.getElementById('cash-details-panel'),
            cashDetailsContent: document.getElementById('cash-details-content'),
            hostedFields: document.getElementById('hosted-fields'),
            fluidpayPanel: document.getElementById('fluidpay-panel'),
            fluidpayForm: document.getElementById('fluidpay-payment-form'),
            mockTokenPanel: document.getElementById('mock-token-panel'),
            payaAchPanel: document.getElementById('paya-ach-panel'),
            payaCustomForm: document.getElementById('paya-custom-form'),
            payaIframeWrap: document.getElementById('paya-iframe-wrap'),
            payaIframe: document.getElementById('paya-accountform-iframe'),
            payaIframeLoading: document.getElementById('paya-iframe-loading'),
            payaRouting: document.getElementById('paya-routing'),
            payaAccount: document.getElementById('paya-account'),
            payaAccountType: document.getElementById('paya-account-type'),
            tokenInput: document.getElementById('token-input'),
            submitButton: document.getElementById('submit-button'),
            submitStatus: document.getElementById('submit-status'),
            tokenizeButton: document.getElementById('tokenize-button'),
        };

        async function loadPayaAccountForm(hostedFormEnabled) {
            // Default: show the custom bank entry form and enable the submit button
            if (els.payaCustomForm) els.payaCustomForm.style.display = 'block';
            if (els.payaIframeWrap) els.payaIframeWrap.style.display = 'none';
            els.submitButton.disabled = false;
            els.submitStatus.textContent = 'Enter your bank details and click Submit payment.';

            // Paya's hosted form isn't set up: SimpHub's bank form is the form, nothing to fetch.
            if (!hostedFormEnabled) {
                track('payment_form_ready', { gateway: 'paya', mode: 'bank_form' });
                return;
            }

            // Try to load Paya-hosted AccountForm — only available when PAYA_DEVELOPER_ID is set
            try {
                const res = await fetch(`/api/v1/payment/sessions/${sessionToken}/paya-form-url`, {
                    headers: { 'Accept': 'application/json', 'X-Checkout-Visit': visitId },
                });
                const data = await res.json();
                if (!res.ok || !data.url) {
                    // Developer ID not configured — custom form already shown, button enabled
                    track('payment_form_ready', { gateway: 'paya', mode: 'bank_form' });
                    return;
                }
                // Developer ID configured — switch to hosted iframe, disable button until token received
                if (els.payaCustomForm) els.payaCustomForm.style.display = 'none';
                if (els.payaIframeWrap) els.payaIframeWrap.style.display = 'flex';
                els.submitButton.disabled = true;
                els.submitStatus.textContent = 'Complete the bank details form above to continue.';
                els.payaIframe.src = data.url;
                els.payaIframe.style.display = 'block';
                if (els.payaIframeLoading) els.payaIframeLoading.style.display = 'none';
                track('payment_form_ready', { gateway: 'paya', mode: 'paya_iframe' });
            } catch (e) {
                // Network error — custom form shown, button already enabled
                track('request_failed', { step: 'paya_form_url', message: e && e.message });
            }
        }

        // Listen for Paya AccountForm postMessage (vault token)
        window.addEventListener('message', function(event) {
            if (!event.data || typeof event.data !== 'object') return;

            // Paya sends back account_vault_id or token on success
            const vaultId = event.data.account_vault_id || event.data.id || null;
            if (!vaultId) return;

            state.payaBankToken = vaultId;
            state.token = '__paya_ach__';

            // Shrink iframe, show ready state
            if (els.payaIframe) {
                els.payaIframe.style.minHeight = '60px';
                els.payaIframe.style.opacity   = '0.5';
                els.payaIframe.style.pointerEvents = 'none';
            }
            els.submitButton.disabled = false;
            els.submitStatus.textContent = 'Bank account secured. Click Submit payment to continue.';
            track('bank_account_secured', { gateway: 'paya', mode: 'paya_iframe' });
        });

        // ── Paying this invoice, or all the client's outstanding invoices ──────────
        // Every amount on the page goes through these, so the chosen scope is shown
        // everywhere. The server computed both fees; nothing is recomputed here.
        function payingOutstanding() {
            return state.payScope === 'outstanding' && !!(state.details && state.details.outstanding);
        }

        function baseAmountCents() {
            return payingOutstanding() ? state.details.outstanding.total_cents : state.details.invoice.amount_cents;
        }

        // Fee rates can carry five decimals (e.g. 3.48753% so IOLTA deposits net to the penny).
        // Labels show at most two (3.49%); every amount still comes from the full rate server-side.
        function displayFeePercent(percent) {
            return Math.round((parseFloat(percent) || 0) * 100) / 100;
        }

        function optionFeeCents(option) {
            return (payingOutstanding() ? option.outstanding_fee_cents : option.fee_cents) ?? 0;
        }

        function optionTotalCents(option) {
            const total = payingOutstanding() ? option.outstanding_total_cents : option.total_cents;
            return total ?? (baseAmountCents() + optionFeeCents(option));
        }

        function escapeHtml(value) {
            const div = document.createElement('div');
            div.textContent = value == null ? '' : String(value);
            return div.innerHTML;
        }

        function renderPayScope() {
            const outstanding = state.details.outstanding;
            const fieldset = document.getElementById('pay-scope');
            if (!outstanding || !fieldset) return;

            const fmt = (cents) => '$' + (cents / 100).toFixed(2);
            const others = outstanding.invoices || [];
            document.getElementById('pay-scope-invoice-amount').textContent = fmt(state.details.invoice.amount_cents);
            document.getElementById('pay-scope-outstanding-amount').textContent = fmt(outstanding.total_cents);
            document.getElementById('pay-scope-count').textContent = '(' + (others.length + 1) + ' invoices)';

            const list = document.getElementById('pay-scope-list');
            list.innerHTML = '';
            others.forEach((other) => {
                const item = document.createElement('li');
                item.textContent = 'Invoice #' + (other.invoice_number || other.external_invoice_id)
                    + ' · ' + fmt(other.amount_cents)
                    + (other.due_date ? ' · due ' + other.due_date : '');
                list.appendChild(item);
            });

            fieldset.querySelectorAll('input[name="pay_scope"]').forEach((radio) => {
                radio.addEventListener('change', () => {
                    if (!radio.checked) return;
                    state.payScope = radio.value;
                    track('pay_scope_changed', { scope: radio.value, base_cents: baseAmountCents() });
                    refreshAmounts();
                });
            });

            fieldset.classList.remove('hidden');
        }

        // Updates the shown amounts in place, so card details already entered are kept.
        function refreshAmounts() {
            const fmt = (cents) => '$' + (cents / 100).toFixed(2);
            els.amount.textContent = `${(baseAmountCents() / 100).toFixed(2)} ${state.details.invoice.currency}`;

            document.querySelectorAll('.pay-tile').forEach((tile) => {
                const amountEl = tile.querySelector('.pay-tile-amount');
                if (!amountEl) return;
                amountEl.textContent = tile.payOption ? fmt(optionTotalCents(tile.payOption)) : fmt(baseAmountCents());
            });

            if (state.selectedOption && !state.cashSelected) updateDisclosure();
        }

        function showConfirmation(payload) {
            // Hide hero + checkout panels, show confirmation
            document.querySelectorAll('.shell > section.panel, .shell > section.panel.hero, .shell > section.panel.checkout')
                .forEach(function(s) { s.style.display = 'none'; });
            const conf = document.getElementById('payment-confirmation');
            if (!conf) return;
            conf.style.display = 'block';

            const config    = window.feeConfig || {};
            const invoice   = state.details ? state.details.invoice : {};
            const option    = state.selectedOption || {};
            const isAch     = (option.payment_method || '').toUpperCase() === 'ACH';
            const fmt       = function(cents) { return '$' + (cents / 100).toFixed(2); };

            // Amounts actually charged — from the completed transaction (payload), never
            // recomputed here. The real fee calculation (incl. any per-client exact-cent
            // rounding) happens server-side only; re-deriving it client-side can silently
            // drift from what was actually charged.
            const totalCents = payload.amount_cents ?? (invoice.amount_cents || 0);
            const feeCents   = payload.fee_cents ?? 0;
            const baseCents  = totalCents - feeCents;
            // feePercent here is cosmetic only (the "(x%)" label) — the dollar figures above
            // never depend on it.
            const feePercent = feeCents > 0
                ? parseFloat(isAch ? (config.ach_fee_percent || 0) : (config.cc_fee_percent || 0))
                : 0;

            // Icon + title
            const icon = document.getElementById('conf-icon');
            const title = document.getElementById('conf-title');
            const subtitle = document.getElementById('conf-subtitle');
            icon.style.background = 'rgba(34,197,94,.15)';
            icon.style.color = '#15803d';
            icon.innerHTML = '&#10003;';
            if (isAch) {
                title.textContent = 'Payment submitted';
                subtitle.textContent = @json(\Modules\Payment\Mail\PaymentConfirmationMail::ACH_SUBTITLE);
                document.getElementById('conf-ach-notice').style.display = 'block';
            } else {
                title.textContent = 'Payment successful';
                subtitle.textContent = 'Your payment has been processed.';
            }

            // Details table
            const invoiceRef = invoice.invoice_number
                ? '#' + invoice.invoice_number
                : (invoice.external_invoice_id || '--');
            const alsoPaid = (payload.covered_invoices || [])
                .map(function(c) { return '#' + c.invoice_number; })
                .join(', ');
            const rows = [
                ['Invoice',        escapeHtml(invoiceRef)],
                alsoPaid ? ['Also paid', escapeHtml(alsoPaid)] : null,
                config.client_name ? ['Paid to', config.client_name] : null,
                ['Payment via',    (option.display_name || option.gateway || '--').toString().toUpperCase() + ' · ' + (isAch ? 'ACH' : 'Card')],
                ['Transaction ID', payload.gateway_txn_id || '--'],
            ].filter(Boolean);

            const table = document.getElementById('conf-details');
            table.innerHTML = rows.map(function(r) {
                return '<tr>'
                    + '<td style="color:#60708a;padding:5px 0;font-size:14px;">' + r[0] + '</td>'
                    + '<td style="text-align:right;padding:5px 0;font-size:14px;font-weight:500;'
                    + (r[0] === 'Transaction ID' ? 'font-family:ui-monospace,monospace;font-size:12px;' : '')
                    + '">' + r[1] + '</td>'
                    + '</tr>';
            }).join('');

            // Amount breakdown (only if fee applied)
            const breakdown = document.getElementById('conf-breakdown');
            if (feeCents > 0) {
                breakdown.style.display = 'block';
                breakdown.innerHTML = [
                    '<div style="display:flex;justify-content:space-between;font-size:13px;padding:3px 0;">',
                    '<span style="color:#60708a;">' + (alsoPaid ? 'Invoices amount' : 'Invoice amount') + '</span><span>' + fmt(baseCents) + '</span></div>',
                    '<div style="display:flex;justify-content:space-between;font-size:13px;padding:3px 0;">',
                    '<span style="color:#60708a;">Processing fee (' + displayFeePercent(feePercent) + '%)</span><span>+' + fmt(feeCents) + '</span></div>',
                    '<div style="display:flex;justify-content:space-between;padding:8px 0 0;margin-top:6px;',
                    'border-top:1px solid rgba(16,33,58,.1);font-weight:600;">',
                    '<span>Total charged</span><span>' + fmt(totalCents) + '</span></div>',
                ].join('');
            }

            // Return to merchant button
            const returnBtn = document.getElementById('conf-return');
            const redirectUrl = payload.redirect_url || invoice.success_redirect_url;
            if (redirectUrl) {
                returnBtn.style.display = 'block';
                returnBtn.addEventListener('click', function() { window.location.href = redirectUrl; });
            }

            // Download receipt as PDF
            document.getElementById('conf-download').addEventListener('click', function() {
                var btn = this;
                btn.disabled = true;
                btn.textContent = 'Generating…';

                var panel = document.querySelector('#payment-confirmation .panel');
                if (!panel || typeof html2pdf === 'undefined') {
                    window.print();
                    btn.disabled = false;
                    btn.innerHTML = '&#8681; Download receipt';
                    return;
                }

                // Clone panel so we can add print-only styles without affecting the live page
                var clone = panel.cloneNode(true);
                clone.style.cssText = 'max-width:600px;margin:0;padding:28px;font-family:-apple-system,Segoe UI,Roboto,sans-serif;';

                // Remove interactive buttons from PDF
                clone.querySelectorAll('button').forEach(function(b) { b.remove(); });

                var invoiceRef = document.getElementById('ci-reference')
                    ? document.getElementById('ci-reference').textContent.trim()
                    : 'receipt';
                var filename = 'payment-' + invoiceRef.replace(/[^a-z0-9]/gi, '-') + '.pdf';

                html2pdf()
                    .set({
                        margin:       10,
                        filename:     filename,
                        html2canvas:  { scale: 2, useCORS: true, logging: false },
                        jsPDF:        { unit: 'mm', format: 'a4', orientation: 'portrait' },
                    })
                    .from(clone)
                    .save()
                    .then(function() {
                        btn.disabled = false;
                        btn.innerHTML = '&#8681; Download receipt';
                    });
            });
        }

        function showCashInstructions() {
            document.querySelectorAll('.shell > section').forEach(function(s) { s.style.display = 'none'; });
            const page = document.getElementById('cash-instructions-page');
            if (!page) return;
            page.style.display = 'block';

            const config  = window.feeConfig || {};
            const invoice = state.details ? state.details.invoice : {};
            const cd      = (config.cash_discount_details) || {};
            const options = state.details ? (state.details.payment_options || []) : [];
            const fmt     = function(cents) { return '$' + (cents / 100).toFixed(2); };
            const baseCents = baseAmountCents() || 0;
            let invoiceRef = invoice.invoice_number
                ? '#' + invoice.invoice_number
                : (invoice.external_invoice_id || '--');
            if (payingOutstanding()) {
                invoiceRef += ', ' + state.details.outstanding.invoices
                    .map(function(o) { return '#' + (o.invoice_number || o.external_invoice_id); })
                    .join(', ');
            }

            // Invoice amount
            document.getElementById('ci-amount').textContent = fmt(baseCents);

            // Savings vs each gateway
            const savingsWrap = document.getElementById('ci-savings-rows');
            const feeEnabled  = config.fee_surcharge_enabled;
            if (feeEnabled && options.length) {
                const rows = [];
                options.filter(function(o) { return o.is_available !== false; }).forEach(function(o) {
                    const pm  = (o.payment_method || (o.hosted_fields && o.hosted_fields.metadata && o.hosted_fields.metadata.payment_method) || 'CARD').toUpperCase();
                    const gw  = (o.gateway || '').toLowerCase();
                    // Label percent only (cosmetic) — the dollar figure below always comes from
                    // the server-computed o.fee_cents, never recomputed from a flat percentage.
                    const pct = parseFloat(
                        (config.gateway_rates && config.gateway_rates[gw] !== undefined)
                            ? (config.gateway_rates[gw] || 0)
                            : (pm === 'ACH' ? (config.ach_fee_percent || 0) : (config.cc_fee_percent || 0))
                    );
                    const saving = optionFeeCents(o) || 0;
                    if (saving > 0) {
                        rows.push('<div style="display:flex;justify-content:space-between;font-size:13px;padding:3px 0;">'
                            + '<span>' + (o.display_name || o.gateway.toUpperCase()) + ' (' + displayFeePercent(pct) + '%)</span>'
                            + '<span style="font-weight:600;">' + fmt(saving) + '</span></div>');
                    }
                });
                if (rows.length) {
                    document.getElementById('ci-savings').style.display = 'block';
                    savingsWrap.innerHTML = rows.join('');
                }
            }

            // Payment instructions
            if (cd.business_name) document.getElementById('ci-payable-row').style.display = 'grid';
            document.getElementById('ci-payable').textContent = cd.business_name || '';

            const addrParts = [cd.address, [cd.city, [cd.state, cd.zip].filter(Boolean).join(' ')].filter(Boolean).join(', ')].filter(Boolean);
            if (addrParts.length) {
                document.getElementById('ci-address-row').style.display = 'grid';
                document.getElementById('ci-address').innerHTML = addrParts.map(escapeHtml).join('<br>');
            }

            if (cd.zelle_id) {
                document.getElementById('ci-zelle-row').style.display = 'grid';
                document.getElementById('ci-zelle').textContent = cd.zelle_id;
            }

            document.getElementById('ci-reference').textContent = invoiceRef;

            if (cd.instructions) {
                document.getElementById('ci-instructions').style.display = 'block';
                document.getElementById('ci-instructions-text').textContent = cd.instructions;
            }

            // Contact
            const hasContact = cd.phone || cd.email;
            if (hasContact) {
                document.getElementById('ci-contact').style.display = 'block';
                document.getElementById('ci-contact-label').textContent = 'Questions? Contact ' + (config.client_name || 'the merchant');
                const lines = [];
                if (cd.phone) lines.push('&#9990; ' + escapeHtml(cd.phone));
                if (cd.email) lines.push('&#9993; <a href="mailto:' + escapeHtml(cd.email) + '" style="color:#10213a;">' + escapeHtml(cd.email) + '</a>');
                document.getElementById('ci-contact-details').innerHTML = lines.map(function(l) {
                    return '<div style="font-size:14px;padding:3px 0;">' + l + '</div>';
                }).join('');
            }
        }

        async function loadDetails() {
            const response = await fetch(`/api/v1/payment/sessions/${sessionToken}`, {
                headers: { 'Accept': 'application/json', 'X-Checkout-Visit': visitId },
            });
            const details = await response.json();
            if (!response.ok) {
                els.title.textContent = details.message || 'This payment link is no longer available.';
                els.copy.textContent = '';
                return;
            }
            state.details = details;

            // Prefill the (editable) billing address from the invoice's billing
            // address on file, if any — a customer's card billing address won't
            // always match, so this is a starting point, not a lock.
            const billingAddress = details.invoice.billing_address || {};
            if (els.cardholderAddress1 && !els.cardholderAddress1.value) els.cardholderAddress1.value = billingAddress.address1 || '';
            if (els.cardholderCity && !els.cardholderCity.value) els.cardholderCity.value = billingAddress.city || '';
            if (els.cardholderState && !els.cardholderState.value) selectState(billingAddress.state);
            if (els.cardholderZip && !els.cardholderZip.value) els.cardholderZip.value = billingAddress.zip || '';

            const amount = (details.invoice.amount_cents / 100).toFixed(2);
            els.title.textContent = details.invoice.invoice_number
                ? `Invoice #${details.invoice.invoice_number}`
                : `Invoice ${details.invoice.external_invoice_id}`;
            els.copy.textContent = 'Review the invoice details below and continue to the secure card form.';
            els.amount.textContent = `${amount} ${details.invoice.currency}`;
            els.status.textContent = details.session.status;
            renderPayScope();
            renderOptions(details.payment_options || []);
        }

        // Preselect the state from the invoice by code ("FL") or name ("Florida");
        // anything else leaves "Select a state" for the payer to choose.
        function selectState(value) {
            const wanted = String(value || '').trim().toLowerCase();
            if (!wanted) return;
            const match = Array.from(els.cardholderState.options)
                .find((o) => o.value && (o.value.toLowerCase() === wanted || o.text.toLowerCase() === wanted));
            if (match) els.cardholderState.value = match.value;
        }

        // Server field name → input, for pointing the payer at what to fix.
        const billingInputs = {
            'first_name': els.cardholderFirstName,
            'last_name': els.cardholderLastName,
            'billing_address.address1': els.cardholderAddress1,
            'billing_address.city': els.cardholderCity,
            'billing_address.state': els.cardholderState,
            'billing_address.zip': els.cardholderZip,
        };

        function clearBillingErrors() {
            Object.values(billingInputs).forEach((input) => {
                if (input) input.removeAttribute('aria-invalid');
            });
        }

        Object.values(billingInputs).forEach((input) => {
            if (!input) return;
            const clear = () => input.removeAttribute('aria-invalid');
            input.addEventListener('input', clear);
            input.addEventListener('change', clear);
        });

        // True when every rejected field is a name/address field the payer can fix on
        // the page — the card itself was never sent to the gateway.
        function onlyBillingErrors(errors) {
            const keys = Object.keys(errors || {});
            return keys.length > 0 && keys.every((key) => key === 'billing_address' || key in billingInputs);
        }

        // Marks the rejected fields, focuses the first, and returns its message.
        function showBillingErrors(errors) {
            clearBillingErrors();
            let first = null;
            let message = '';
            Object.keys(errors || {}).forEach((key) => {
                const input = billingInputs[key];
                if (!input) return;
                input.setAttribute('aria-invalid', 'true');
                if (!first) {
                    first = input;
                    message = (errors[key] && errors[key][0]) || '';
                }
            });
            if (first) first.focus();
            return message || 'Please check the billing details and try again.';
        }

        // Checks name and billing address before the card goes to the gateway, so a
        // wrong address never costs the payer their card details.
        async function checkBillingDetails() {
            let response;
            try {
                response = await fetch(`/api/v1/payment/sessions/${sessionToken}/validate-billing`, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                        'X-Checkout-Visit': visitId,
                    },
                    body: JSON.stringify(state.cardholder),
                });
            } catch (e) {
                els.submitStatus.textContent = 'Network error. Please check your connection and try again.';
                track('request_failed', { ...optionDetail(state.selectedOption), step: 'validate_billing', message: e && e.message });
                return false;
            }

            let payload = {};
            try { payload = await response.json(); } catch (e) { payload = {}; }

            if (response.status === 422 && payload.errors) {
                els.submitStatus.textContent = showBillingErrors(payload.errors);
                track('submit_blocked', {
                    ...optionDetail(state.selectedOption),
                    reason: 'invalid_billing_details',
                    message: els.submitStatus.textContent,
                    invalid_fields: Object.keys(payload.errors).join(','),
                });
                return false;
            }

            if (!response.ok) {
                // Not an address problem — let the submit report the real error.
                return true;
            }

            clearBillingErrors();
            if (payload.billing_address) {
                state.cardholder.billing_address = { ...state.cardholder.billing_address, ...payload.billing_address };
            }
            return true;
        }

        function resetToken(message = '') {
            state.token = '';
            state.cardTokenReusable = false;
            els.submitButton.disabled = true;
            els.submitStatus.textContent = message;
        }

        function enableSubmit(token) {
            state.token = token;
            els.submitButton.disabled = !token || !state.selectedOption;
            els.submitStatus.textContent = token ? 'Gateway token ready.' : '';
        }

        function renderOptions(options) {
            els.gatewayOptions.innerHTML = '';
            const config = window.feeConfig || {};
            const feeEnabled = config.fee_surcharge_enabled;
            const baseCents = baseAmountCents();
            const currency  = state.details.invoice.currency || 'USD';
            const fmt = (cents) => '$' + (cents / 100).toFixed(2);

            const availableOptions = options.filter((o) => o.is_available !== false);

            options.forEach((option) => {
                const available = option.is_available !== false;
                const payMethod = (
                    option.payment_method ||
                    (option.hosted_fields && option.hosted_fields.metadata && option.hosted_fields.metadata.payment_method) ||
                    'CARD'
                ).toUpperCase();

                const isAch = payMethod === 'ACH';
                const gwLower = option.gateway.toLowerCase();
                // Dollar amounts come straight from the server (details() computed the real
                // fee, incl. any per-client exact-cent rounding) — never recomputed here.
                const totalCents = optionTotalCents(option);
                // feePercent is cosmetic only — the "(x%)" label text below, not used for money.
                let feePercent = 0;
                if (feeEnabled) {
                    if (config.gateway_rates && config.gateway_rates[gwLower] !== undefined) {
                        feePercent = parseFloat(config.gateway_rates[gwLower] || 0);
                    } else {
                        feePercent = parseFloat(isAch ? (config.ach_fee_percent || 0) : (config.cc_fee_percent || 0));
                    }
                }

                const tile = document.createElement('div');
                tile.className = 'pay-tile' + (available ? '' : ' pay-tile-disabled');
                tile.dataset.routingRuleId = option.routing_rule_id;
                tile.payOption = option;
                tile.style.cssText = [
                    'display:flex;justify-content:space-between;align-items:center',
                    'padding:14px 16px;border:1px solid #e5e7eb;border-radius:14px',
                    'cursor:' + (available ? 'pointer' : 'default'),
                    'background:#fff;transition:border-color .15s',
                    'flex:1;min-width:180px',
                    available ? '' : 'opacity:0.45',
                ].join(';');

                tile.innerHTML = [
                    '<div>',
                    `  <p style="margin:0;font-size:14px;font-weight:600;color:#10213a;">${(option.display_name || option.gateway.toUpperCase())} <span style="font-size:12px;font-weight:500;color:#60708a;">(${isAch ? 'ACH' : 'CC'})</span></p>`,
                    available
                        ? (feeEnabled && feePercent > 0
                            ? `  <p style="margin:3px 0 0;font-size:12px;color:#6b7c93;">Includes ${displayFeePercent(feePercent)}% processing fee</p>`
                            : `  <p style="margin:3px 0 0;font-size:12px;color:#6b7c93;">${describeOption(option)}</p>`)
                        : `  <p style="margin:3px 0 0;font-size:12px;color:#e24b4a;">${option.unavailable_reason || 'Unavailable'}</p>`,
                    '</div>',
                    `<div style="text-align:right;">`,
                    `  <p class="pay-tile-amount" style="margin:0;font-size:17px;font-weight:600;color:#10213a;">${fmt(totalCents)}</p>`,
                    `</div>`,
                ].join('');

                if (available) {
                    tile.addEventListener('click', () => selectOption(option, tile));
                    tile.addEventListener('mouseenter', () => { if (!tile.classList.contains('pay-tile-selected')) { tile.style.borderColor = 'rgba(var(--accent-rgb),0.5)'; tile.style.transform = 'translateY(-1px)'; } });
                    tile.addEventListener('mouseleave', () => { if (!tile.classList.contains('pay-tile-selected')) { tile.style.borderColor = '#e5e7eb'; tile.style.transform = ''; } });
                }

                els.gatewayOptions.appendChild(tile);
            });

            // Cash / check tile — show whenever cash details are configured
            const cd = (config && config.cash_discount_details) || {};
            const hasCashDetails = Object.values(cd).some(function(v) { return v && String(v).trim() !== ''; });
            if (hasCashDetails) {
                const cashTile = document.createElement('div');
                cashTile.className = 'pay-tile pay-tile-cash';
                cashTile.style.cssText = 'display:flex;justify-content:space-between;align-items:center;padding:14px 16px;border:1px solid #e5e7eb;border-radius:14px;cursor:pointer;background:#fff;transition:border-color .15s,box-shadow .15s,background .15s;flex:1;min-width:180px;';
                cashTile.innerHTML = [
                    '<div>',
                    '  <p style="margin:0;font-size:14px;font-weight:600;color:#10213a;">Pay by Cash / Check</p>',
                    '  <p style="margin:3px 0 0;font-size:12px;color:#60708a;">No processing fee</p>',
                    '</div>',
                    `<div><p class="pay-tile-amount" style="margin:0;font-size:17px;font-weight:600;color:#10213a;">${fmt(baseCents)}</p></div>`,
                ].join('');
                cashTile.addEventListener('click', () => selectCashOption(cashTile));
                cashTile.addEventListener('mouseenter', () => { if (!cashTile.classList.contains('pay-tile-selected')) { cashTile.style.borderColor = 'rgba(var(--accent-rgb),0.5)'; cashTile.style.transform = 'translateY(-1px)'; } });
                cashTile.addEventListener('mouseleave', () => { if (!cashTile.classList.contains('pay-tile-selected')) { cashTile.style.borderColor = '#e5e7eb'; cashTile.style.transform = ''; } });
                els.gatewayOptions.appendChild(cashTile);
            }

            // Disclosure text is set dynamically per tile in selectOption() / selectCashOption()

            // Auto-select first available gateway tile
            if (availableOptions.length > 0) {
                const firstTile = els.gatewayOptions.querySelector('.pay-tile:not(.pay-tile-cash)');
                state.autoSelecting = true;
                if (firstTile) firstTile.click();
                state.autoSelecting = false;
            } else {
                els.submitButton.disabled = true;
                els.submitStatus.textContent = 'Payment cannot be done because required bank details are missing from invoice custom fields.';
            }
        }

        function selectCashOption(tile) {
            // Always hide the gateway fee disclosure when cash is selected
            const discEl = document.getElementById('fee-disclosure-text');
            if (discEl) discEl.style.display = 'none';

            // Deselect all tiles
            document.querySelectorAll('.pay-tile').forEach((t) => {
                t.classList.remove('pay-tile-selected');
                t.style.borderColor = '#e5e7eb';
                t.style.boxShadow = '';
                t.style.background = '#fff';
                t.style.transform = '';
            });
            tile.classList.add('pay-tile-selected');
            tile.style.borderColor = 'rgba(var(--accent-rgb),0.8)';
            tile.style.boxShadow  = '0 0 0 3px rgba(var(--accent-rgb),0.18)';
            tile.style.background = 'var(--accent-tint)';

            // Hide gateway card panel, show cash details
            els.cardPanel.classList.add('hidden');
            if (els.cashDetailsPanel) {
                const cd = (window.feeConfig && window.feeConfig.cash_discount_details) || {};
                const rows = [];
                if (cd.business_name) rows.push(`<strong>Make check payable to:</strong> ${escapeHtml(cd.business_name)}`);
                const addr = [cd.address, cd.city, [cd.state, cd.zip].filter(Boolean).join(' ')].filter(Boolean).join(', ');
                if (addr)         rows.push(`<strong>Mail to:</strong> ${escapeHtml(addr)}`);
                if (cd.phone)     rows.push(`<strong>Phone:</strong> ${escapeHtml(cd.phone)}`);
                if (cd.email)     rows.push(`<strong>Email:</strong> <a href="mailto:${escapeHtml(cd.email)}" style="color:#10213a;">${escapeHtml(cd.email)}</a>`);
                if (cd.zelle_id)  rows.push(`<strong>Zelle ID:</strong> ${escapeHtml(cd.zelle_id)}`);
                // Same style as the rows above; keeps the merchant's line breaks (e.g. wire details).
                if (cd.instructions) rows.push(`<span style="white-space:pre-line;overflow-wrap:anywhere;">${escapeHtml(cd.instructions)}</span>`);

                const detailRows = rows.length
                    ? rows.map((r) => `<div style="padding:4px 0;border-bottom:1px solid #f3f4f6;font-size:13px;">${r}</div>`).join('')
                    : '<p style="color:#6b7c93;font-size:13px;">Contact the merchant for offline payment details.</p>';
                const cdDisclosure = cd.disclosure
                    ? `<p style="margin:10px 0 0;font-size:12px;color:#6b7280;line-height:1.5;">${escapeHtml(cd.disclosure)}</p>`
                    : '';
                els.cashDetailsContent.innerHTML = detailRows + cdDisclosure;

                els.cashDetailsPanel.classList.remove('hidden');
            }

            state.selectedOption = null;
            state.cashSelected   = true;
            track('cash_option_selected');
            els.submitButton.disabled = false;
            els.submitButton.textContent = 'Submit payment';
            els.submitStatus.textContent = '';
        }

        function describeOption(option) {
            const paymentMethod = option.payment_method || option.hosted_fields.metadata.payment_method || 'CARD';

            if (option.hosted_fields.metadata.mode === 'direct') {
                return `${paymentMethod} sandbox payment`;
            }

            return `${paymentMethod} secure tokenization`;
        }

        function selectOption(option, tile) {
            state.selectedOption = option;
            track('option_selected', { ...optionDetail(option), reason: state.autoSelecting ? 'auto_selected' : 'payer_selected' });

            // Deselect all tiles
            document.querySelectorAll('.pay-tile').forEach((t) => {
                t.classList.remove('pay-tile-selected');
                t.style.borderColor = '#e5e7eb';
                t.style.boxShadow = '';
                t.style.background = '#fff';
                t.style.transform = '';
            });
            if (tile) {
                tile.classList.add('pay-tile-selected');
                tile.style.borderColor = 'rgba(var(--accent-rgb),0.8)';
                tile.style.boxShadow  = '0 0 0 3px rgba(var(--accent-rgb),0.18)';
                tile.style.background = 'var(--accent-tint)';
            }

            state.cashSelected = false;
            updateDisclosure();
            els.submitButton.textContent = 'Submit payment';

            // Hide cash panel, show card entry
            if (els.cashDetailsPanel) els.cashDetailsPanel.classList.add('hidden');
            resetToken('');
            setupCardEntry();
        }

        // Show the selected option's disclosure text.
        function updateDisclosure() {
            const disclosureEl = document.getElementById('fee-disclosure-text');
            if (!disclosureEl) return;
            const config = window.feeConfig || {};
            const noFee = config.disclose_only_with_fee
                && !((state.selectedOption && optionFeeCents(state.selectedOption)) > 0);
            const text = noFee ? '' : config.fee_disclosure;
            disclosureEl.textContent = text || '';
            disclosureEl.style.display = text ? 'block' : 'none';
        }

        function loadScriptOnce(src) {
            return new Promise((resolve, reject) => {
                const existing = document.querySelector(`script[data-payment-script="${src}"]`);
                if (existing && existing.dataset.loaded === '1') {
                    resolve();
                    return;
                }
                if (existing) {
                    // Still loading (the payer switched options quickly): wait for it.
                    existing.addEventListener('load', () => resolve(), { once: true });
                    existing.addEventListener('error', (error) => reject(error), { once: true });
                    return;
                }

                const script = document.createElement('script');
                script.src = src;
                script.async = true;
                script.dataset.paymentScript = src;
                script.onload = () => {
                    script.dataset.loaded = '1';
                    resolve();
                };
                script.onerror = (error) => {
                    // Drop the failed tag so a retry really fetches the script again.
                    script.remove();
                    reject(error);
                };
                document.head.appendChild(script);
            });
        }

        // A phone on a slow or switching connection sometimes fails the first fetch of the
        // gateway's card script and gets it a moment later (Casari #1012, 2026-12-18: an
        // iPhone failed, then loaded fine 30s later). Retry once before reporting the form
        // as unavailable, so only a real failure reaches the merchant's history.
        async function loadScript(src) {
            try {
                await loadScriptOnce(src);
            } catch (error) {
                await new Promise((resolve) => setTimeout(resolve, 1500));
                await loadScriptOnce(src);
            }
        }

        function describeMode(option) {
            const mode = option.hosted_fields.metadata.mode;

            if (mode === 'tokenizer') {
                return 'FluidPay secure tokenizer fields are ready. Card data stays inside FluidPay and only a short-lived token returns to us.';
            }

            const label = option.display_name || option.gateway.toUpperCase();

            if (mode === 'collectjs') {
                return `Gateway-hosted Collect.js fields are ready for ${label}.`;
            }

            if (mode === 'direct') {
                return `${label} will run a direct sandbox charge for the invoice amount when you confirm.`;
            }

            return `${label} is in test mode, so a gateway token can be entered directly.`;
        }

        function hideAllEntryModes() {
            els.hostedFields.classList.add('hidden');
            els.fluidpayPanel.classList.add('hidden');
            els.mockTokenPanel.classList.add('hidden');
            if (els.payaAchPanel) els.payaAchPanel.classList.add('hidden');
            //els.directPayPanel.classList.add('hidden');
            els.tokenInput.value = '';
            els.tokenizeButton.disabled = false;
        }

        function handleTokenizerResponse(resp) {
            const gateway = state.selectedOption ? state.selectedOption.gateway : null;

            if (!resp || typeof resp !== 'object') {
                els.submitButton.disabled = false;
                els.submitStatus.textContent = 'Unable to read the gateway response.';
                track('card_tokenize_failed', { gateway, status: 'unreadable_response', message: els.submitStatus.textContent });
                return;
            }

            switch (resp.status) {
                case 'success':
                    state.token = resp.token || '';
                    state.cardTokenReusable = false;
                    track('card_tokenized', { gateway });
                    submitPayment();
                    return;
                case 'validation': {
                    // FluidPay lists the fields it flagged, e.g. ['cc', 'exp', 'cvv'].
                    const invalid = Array.isArray(resp.invalid) ? resp.invalid.map(String) : [];
                    const labels = { cc: 'card number', exp: 'expiration date', cvv: 'security code' };
                    const named = invalid.map((key) => labels[key] || key);
                    els.submitButton.disabled = false;
                    els.submitStatus.textContent = named.length
                        ? `Please check the ${named.join(', ')} and try again.`
                        : 'Please complete the highlighted gateway fields before continuing.';
                    track('card_tokenize_failed', { gateway, status: 'validation', message: els.submitStatus.textContent, invalid_fields: invalid.join(',') });
                    return;
                }
                default:
                    els.submitButton.disabled = false;
                    els.submitStatus.textContent = resp.msg || 'The gateway could not tokenize this card.';
                    track('card_tokenize_failed', { gateway, status: resp.status || 'error', message: els.submitStatus.textContent });
            }
        }

        async function initializeFluidPay(option) {
            const fields = option.hosted_fields.fields || {};
            const metadata = option.hosted_fields.metadata || {};

            if (!fields.script_url || !metadata.public_key) {
                // No public key resolved for this MID — the card form cannot be shown.
                track('payment_form_unavailable', { gateway: option.gateway, mode: 'tokenizer', reason: !metadata.public_key ? 'missing_public_key' : 'missing_script_url' });
                els.mockTokenPanel.classList.remove('hidden');
                return;
            }

            try {
                await loadScript(fields.script_url);
            } catch (error) {
                resetToken('Unable to load the FluidPay tokenizer library.');
                track('payment_form_unavailable', { gateway: option.gateway, mode: 'tokenizer', reason: 'script_load_failed' });
                els.mockTokenPanel.classList.remove('hidden');
                return;
            }

            if (typeof window.Tokenizer !== 'function') {
                resetToken('FluidPay tokenizer is not available on this page.');
                track('payment_form_unavailable', { gateway: option.gateway, mode: 'tokenizer', reason: 'tokenizer_missing' });
                els.mockTokenPanel.classList.remove('hidden');
                return;
            }

            els.fluidpayForm.innerHTML = '';
            state.fluidpayTokenizer = new window.Tokenizer({
                url: metadata.base_url,
                apikey: metadata.public_key,
                container: fields.container || '#fluidpay-payment-form',
                submission: handleTokenizerResponse,
                settings: {
                    payment: {
                        types: ['card'],
                        card: {
                            requireCVV: true,
                            mask_number: false,
                        },
                    },
                    styles: {
                        body: {
                            color: '#10213a',
                            'font-family': '"Space Grotesk", sans-serif',
                        },
                        input: {
                            border: '1px solid rgba(16, 33, 58, 0.12)',
                            'border-radius': '12px',
                            padding: '12px 14px',
                            'font-size': '16px',
                        },
                        'input:focus': {
                            border: `1px solid ${accentColor}`,
                            outline: 'none',
                        },
                    },
                },
            });

            els.fluidpayPanel.classList.remove('hidden');
            els.submitButton.disabled = false;
            els.submitStatus.textContent = 'Enter your card details and click Submit payment.';
            track('payment_form_ready', { gateway: option.gateway, mode: 'tokenizer' });
        }

        async function setupCardEntry() {
            els.cardPanel.classList.remove('hidden');
            if (!state.selectedOption) {
                return;
            }

            const option = state.selectedOption;
            const mode = option.hosted_fields.metadata.mode;
            hideAllEntryModes();
            //els.gatewayMode.textContent = describeMode(option);

            if (els.cardholderFields) {
                els.cardholderFields.classList.remove('hidden');
            }

            if (mode === 'tokenizer') {
                await initializeFluidPay(option);
                return;
            }

            if (mode === 'direct') {
                //els.directPayPanel.classList.remove('hidden');
                state.token = '__DIRECT_PAY__';
                els.submitButton.disabled = false;
                els.submitStatus.textContent = 'Ready to submit the invoice amount.';
                track('payment_form_ready', { gateway: option.gateway, mode });
                return;
            }

            if (mode === 'collectjs' && option.hosted_fields.fields.script_url) {
                try {
                    await loadScript(option.hosted_fields.fields.script_url);
                } catch (error) {
                    resetToken('Unable to load the hosted card library. Enter a gateway token to continue testing.');
                    track('payment_form_unavailable', { gateway: option.gateway, mode, reason: 'script_load_failed' });
                    els.mockTokenPanel.classList.remove('hidden');
                    return;
                }
            }

            if (mode === 'collectjs' && window.CollectJS) {
                els.hostedFields.classList.remove('hidden');
                track('payment_form_ready', { gateway: option.gateway, mode });
                return;
            }

            if (mode === 'paya_ach') {
                if (els.payaAchPanel) els.payaAchPanel.classList.remove('hidden');
                els.submitButton.disabled = true;
                els.submitStatus.textContent = 'Complete the bank details form above to continue.';
                loadPayaAccountForm(option.hosted_fields.metadata && option.hosted_fields.metadata.hosted_form === true);
                return;
            }

            // No real payment form for this option — only the test token box is left.
            track('payment_form_unavailable', { gateway: option.gateway, mode, reason: 'no_hosted_fields' });
            els.mockTokenPanel.classList.remove('hidden');
        }

        els.tokenInput.addEventListener('input', (event) => {
            enableSubmit(event.target.value.trim());
        });

        els.tokenizeButton.addEventListener('click', () => {
            if (window.CollectJS && typeof window.CollectJS.startPaymentRequest === 'function') {
                window.CollectJS.startPaymentRequest();
            }
        });

        async function submitPayment() {
            els.submitButton.disabled = true;
            const isDirect = state.selectedOption.hosted_fields.metadata.mode === 'direct';
            setBusyStatus(isDirect
                ? `Submitting ${state.selectedOption.gateway.toUpperCase()} sandbox payment`
                : 'Submitting payment');

            let response;
            let payload = {};
            try {
                response = await fetch(`/api/v1/payment/sessions/${sessionToken}/submit`, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                        'X-Checkout-Visit': visitId,
                    },
                    body: JSON.stringify({
                        token: state.token,
                        routing_rule_id: state.selectedOption.routing_rule_id,
                        payment_method: state.selectedOption.payment_method || state.selectedOption.hosted_fields.metadata.payment_method || 'CARD',
                        ...(state.payaBankToken ? { paya_bank_token: state.payaBankToken } : {}),
                        ...(state.cardholder ? state.cardholder : {}),
                        // The server re-checks the amount the payer saw against the PMS (Lawcus
                        // outstanding total, Clio live balance) before charging.
                        ...(payingOutstanding() ? { pay_scope: 'outstanding' } : {}),
                        expected_amount_cents: baseAmountCents(),
                    }),
                });
            } catch (e) {
                // The request never reached us — the server has no record of this attempt.
                els.submitStatus.textContent = 'Network error. Please check your connection and try again.';
                els.submitButton.disabled = false;
                track('request_failed', { ...optionDetail(state.selectedOption), step: 'submit', message: e && e.message });
                return;
            }

            try {
                payload = await response.json();
            } catch (e) {
                payload = {};
            }

            if (!response.ok && response.status === 422 && onlyBillingErrors(payload.errors)) {
                // Rejected before any charge was attempted, so the secured card (or bank)
                // token is still good: keep it, and the next Submit reuses it instead of
                // asking for the card again. No redirect — the payer just fixes the field.
                els.submitStatus.textContent = showBillingErrors(payload.errors)
                    + (state.selectedOption.hosted_fields.metadata.mode === 'tokenizer' ? ' Your card details are kept.' : '');
                state.cardTokenReusable = !!state.token;
                els.submitButton.disabled = false;
                track('payment_failed_shown', {
                    ...optionDetail(state.selectedOption),
                    status: String(response.status),
                    message: els.submitStatus.textContent,
                    invalid_fields: Object.keys(payload.errors).join(','),
                });
                return;
            }

            if (!response.ok) {
                els.submitStatus.textContent = payload.message || 'Payment failed.';
                els.submitButton.disabled = false;
                state.cardTokenReusable = false;
                track('payment_failed_shown', { ...optionDetail(state.selectedOption), status: String(response.status), message: els.submitStatus.textContent });
                const cancelUrl = state.details?.invoice?.cancel_redirect_url;
                if (cancelUrl) {
                    els.submitStatus.textContent += ' Redirecting you back...';
                    setTimeout(() => {
                        state.finished = true;
                        track('redirected_to_cancel_url');
                        window.location.href = cancelUrl;
                    }, 3000);
                }
                return;
            }

            state.finished = true;
            track('confirmation_shown', { ...optionDetail(state.selectedOption), status: String(response.status) });
            showConfirmation(payload);
        }

        els.submitButton.addEventListener('click', async () => {
            if (state.cashSelected) {
                state.finished = true;
                track('cash_instructions_shown');
                showCashInstructions();
                return;
            }
            if (!state.selectedOption) {
                track('submit_blocked', { reason: 'no_option_selected' });
                return;
            }

            const mode = state.selectedOption.hosted_fields.metadata.mode;
            const blocked = (reason) => track('submit_blocked', { ...optionDetail(state.selectedOption), reason, message: els.submitStatus.textContent });
            track('submit_clicked', optionDetail(state.selectedOption));

            {
                const firstName = els.cardholderFirstName ? els.cardholderFirstName.value.trim() : '';
                const lastName  = els.cardholderLastName  ? els.cardholderLastName.value.trim()  : '';
                if (!firstName || !lastName) {
                    showBillingErrors(Object.fromEntries([['first_name', firstName], ['last_name', lastName]].filter(([, v]) => !v).map(([k]) => [k, []])));
                    els.submitStatus.textContent = "Please enter the payer's first and last name.";
                    blocked('missing_name');
                    return;
                }

                const address1 = els.cardholderAddress1 ? els.cardholderAddress1.value.trim() : '';
                const city     = els.cardholderCity      ? els.cardholderCity.value.trim()      : '';
                const stateAbbr = els.cardholderState    ? els.cardholderState.value.trim()     : '';
                const zip      = els.cardholderZip       ? els.cardholderZip.value.trim()       : '';
                const missing = { 'billing_address.address1': address1, 'billing_address.city': city, 'billing_address.state': stateAbbr, 'billing_address.zip': zip };
                const missingKeys = Object.keys(missing).filter((key) => !missing[key]);
                if (missingKeys.length) {
                    showBillingErrors(Object.fromEntries(missingKeys.map((key) => [key, []])));
                    els.submitStatus.textContent = 'Please enter the full billing address.';
                    blocked('missing_billing_address');
                    return;
                }

                state.cardholder = {
                    first_name: firstName,
                    last_name: lastName,
                    billing_address: {
                        address1: address1,
                        city:     city,
                        state:    stateAbbr,
                        zip:      zip,
                    },
                };
            }

            // Address first: if it needs fixing, the card is still in the secure fields
            // and has not been sent anywhere.
            els.submitButton.disabled = true;
            els.submitStatus.textContent = 'Checking billing details...';
            const billingOk = await checkBillingDetails();
            els.submitButton.disabled = false;
            if (!billingOk) {
                return;
            }
            els.submitStatus.textContent = '';

            // Paya ACH: token from iframe postMessage OR tokenise custom form inputs
            if (mode === 'paya_ach') {
                if (state.payaBankToken) {
                    // Token already received from Paya AccountForm iframe
                    state.token = '__paya_ach__';
                    await submitPayment();
                    return;
                }

                // Custom form — read inputs and tokenise via our endpoint
                const routing = els.payaRouting ? els.payaRouting.value.trim() : '';
                const account = els.payaAccount ? els.payaAccount.value.trim() : '';
                if (!routing || routing.length !== 9) {
                    els.submitStatus.textContent = 'Please enter a valid 9-digit routing number.';
                    blocked('invalid_routing_number');
                    return;
                }
                if (!account || account.length < 4) {
                    els.submitStatus.textContent = 'Please enter a valid account number.';
                    blocked('invalid_account_number');
                    return;
                }
                els.submitButton.disabled = true;
                setBusyStatus('Securing bank details');
                try {
                    const tokenRes = await fetch(`/api/v1/payment/sessions/${sessionToken}/tokenize`, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                            'X-Checkout-Visit': visitId,
                        },
                        body: JSON.stringify({
                            routing_number: routing,
                            account_number: account,
                            account_type: els.payaAccountType ? els.payaAccountType.value : 'checking',
                        }),
                    });
                    const tokenData = await tokenRes.json();
                    if (!tokenRes.ok) {
                        els.submitStatus.textContent = tokenData.message || 'Could not secure bank details. Please check your routing and account numbers.';
                        els.submitButton.disabled = false;
                        return;
                    }
                    state.payaBankToken = tokenData.token;
                    state.token = '__paya_ach__';
                    await submitPayment();
                } catch (e) {
                    els.submitStatus.textContent = 'Network error. Please try again.';
                    els.submitButton.disabled = false;
                    track('request_failed', { ...optionDetail(state.selectedOption), step: 'tokenize_bank', message: e && e.message });
                }
                return;
            }

            if (mode === 'tokenizer') {
                // The card was already secured and only the address was rejected: reuse
                // that token rather than making the payer enter the card again.
                if (state.cardTokenReusable && state.token) {
                    state.cardTokenReusable = false;
                    await submitPayment();
                    return;
                }
                if (!state.fluidpayTokenizer || typeof state.fluidpayTokenizer.submit !== 'function') {
                    els.submitStatus.textContent = 'FluidPay tokenizer is not ready yet.';
                    blocked('tokenizer_not_ready');
                    return;
                }
                els.submitButton.disabled = true;
                setBusyStatus('Securing card details');
                state.fluidpayTokenizer.submit();
                return;
            }

            if (!state.token) {
                blocked('no_payment_token');
                return;
            }
            await submitPayment();
        });

        loadDetails().catch((e) => {
            track('request_failed', { step: 'load_details', message: e && e.message });
            els.title.textContent = 'Unable to load payment session';
            els.copy.textContent = 'Please contact support or request a new payment link.';
        });
    </script>
</x-payment::layouts.master>
