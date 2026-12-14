{{--
    "Card payments" tab of Manage Terminals (admins only): TerminalHub card-present setup,
    turning card payments on and off, settings, terminals, voids and refunds, the Needs
    checking list, the two URLs to send ITL, signed test calls, and the events and payments
    received. Needs: $card, $client.
--}}
@php
    $result = $card['result'];
    $money = fn ($cents) => '$'.number_format(((int) $cents) / 100, 2);
    $dollars = fn ($cents) => number_format(((int) $cents) / 100, 2, '.', '');
    $merchant = $card['merchant'];
    $active = $merchant?->isActive() ?? false;
    $settings = (array) ($merchant?->settings ?? []);
    $action = fn (string $name) => route('inbound.clients.terminals.card.action', [$client->id, $name]);
    $ready = $card['problems'] === [];
    $when = fn ($iso) => $iso ? \Illuminate\Support\Carbon::parse($iso)->format('M j, Y g:i A') : '—';
    $statusPill = fn (string $status) => ['approved' => 'pill-success', 'pending_review' => 'pill-warn', 'expired' => 'pill-muted', 'withdrawn' => 'pill-muted'][$status] ?? 'pill-muted';
@endphp

<style>
    .card-form { display: flex; flex-wrap: wrap; gap: 10px; align-items: flex-end; }
    .card-form .th-field { flex: 1 1 160px; }
    .th-field select, .th-field textarea { width: 100%; padding: 10px 12px; border: 1px solid #d1d5db; border-radius: 8px; font: inherit; font-size: 14px; box-sizing: border-box; background: #fff; color: #111827; }
    .th-field select:focus, .th-field textarea:focus { outline: none; border-color: #2563eb; box-shadow: 0 0 0 3px rgba(37, 99, 235, .15); }
    .card-item { border: 1px solid #e5e7eb; border-radius: 10px; padding: 14px 16px; margin-top: 12px; background: #fafbfc; }
    .card-item h3 { margin: 0 0 6px; font-size: 14px; color: #111827; }
    .card-item details { margin-top: 10px; }
    .card-item summary { cursor: pointer; font-size: 13px; font-weight: 600; color: #1d4ed8; }
    .card-item summary:focus-visible, .action-btn:focus-visible { outline: 2px solid #2563eb; outline-offset: 2px; }
    .danger-btn { border-color: #fca5a5; color: #991b1b; }
</style>

{{-- ── Card payments on / off ─────────────────────────────────────────────── --}}
<div class="section-box">
    <span class="section-legend">Card payments for this merchant</span>
    @if (! $ready)
        <div class="alert alert-warn" role="alert">
            <strong>Card payments are not set up in this environment.</strong>
            <ul style="margin: 6px 0 0; padding-left: 20px;">
                @foreach ($card['problems'] as $problem)
                    <li>{{ $problem }}</li>
                @endforeach
            </ul>
        </div>
    @elseif ($active)
        <p class="section-note" style="margin-bottom: 12px;">
            <span class="pill pill-success">On</span>
            MID ending <span class="mono">{{ $merchant->mid_last4 ?? substr($merchant->mid, -4) }}</span>
            · since {{ $merchant->enabled_at?->format('M j, Y g:i A') }}.
            Staff can use “Pay on terminal” on this client’s invoices.
        </p>
        <form method="POST" action="{{ $action('merchant-off') }}"
            onsubmit="return confirm('Turn card payments off? TerminalHub revokes all of this merchant’s terminals. Payments history stays.');">
            @csrf
            <button type="submit" class="action-btn danger-btn">Turn card payments off</button>
        </form>
    @else
        <p class="section-note">
            @if ($merchant)
                <span class="pill pill-muted">Off</span> since {{ $merchant->disabled_at?->format('M j, Y g:i A') ?? '—' }}.
            @endif
            Turning card payments on tells TerminalHub which MID this merchant’s N96 terminals belong to.
            The MID must already have terminals set up in TerminalHub.
        </p>
        <form method="POST" action="{{ $action('merchant-on') }}" class="card-form">
            @csrf
            <div class="th-field">
                <label for="cp-mid">Merchant ID (MID) <span class="req" aria-hidden="true">*</span></label>
                <input type="text" id="cp-mid" name="mid" value="{{ old('mid', $merchant?->mid ?? ($card['knownMids'][0] ?? '')) }}" required maxlength="20"
                    autocomplete="off" spellcheck="false" list="cp-known-mids">
                <datalist id="cp-known-mids">
                    @foreach ($card['knownMids'] as $mid)
                        <option value="{{ $mid }}">
                    @endforeach
                </datalist>
            </div>
            <button type="submit" class="btn-primary">Turn card payments on</button>
        </form>
    @endif
</div>

@if ($active)
    {{-- ── Settings ────────────────────────────────────────────────────────── --}}
    <div class="section-box">
        <span class="section-legend">Settings</span>
        <p class="section-note">Values must stay within ITL’s maximums. Terminals get a change at once.</p>
        <form method="POST" action="{{ $action('settings') }}">
            @csrf
            <div class="field-grid">
                <div class="th-field">
                    <label for="cp-adhoc">{{ $card['settingLabels']['adhoc_enabled'] }}</label>
                    <select id="cp-adhoc" name="adhoc_enabled" aria-describedby="cp-adhoc-hint">
                        <option value="0" @selected(! ($settings['adhoc_enabled'] ?? false))>Off</option>
                        <option value="1" @selected($settings['adhoc_enabled'] ?? false)>On</option>
                    </select>
                    <div class="hint" id="cp-adhoc-hint">When on, staff can type an invoice number and amount on the terminal. SimpHub accepts it only for one unpaid invoice at its full amount.</div>
                </div>
                <div class="th-field">
                    <label for="cp-adhoc-max">{{ $card['settingLabels']['adhoc_max_cents'] }} ($)</label>
                    <input type="number" id="cp-adhoc-max" name="adhoc_max_dollars" min="0" step="0.01" required value="{{ $dollars($settings['adhoc_max_cents'] ?? 0) }}">
                </div>
                <div class="th-field">
                    <label for="cp-expiry">{{ $card['settingLabels']['payment_expiry_minutes'] }}</label>
                    <input type="number" id="cp-expiry" name="payment_expiry_minutes" min="1" step="1" required value="{{ (int) ($settings['payment_expiry_minutes'] ?? 30) }}">
                </div>
                <div class="th-field">
                    <label for="cp-attempts">{{ $card['settingLabels']['max_attempts'] }}</label>
                    <input type="number" id="cp-attempts" name="max_attempts" min="1" step="1" required value="{{ (int) ($settings['max_attempts'] ?? 5) }}">
                </div>
                <div class="th-field">
                    <label for="cp-refund-cap">{{ $card['settingLabels']['daily_refund_cap_cents'] }} ($)</label>
                    <input type="number" id="cp-refund-cap" name="daily_refund_cap_dollars" min="0" step="0.01" required value="{{ $dollars($settings['daily_refund_cap_cents'] ?? 0) }}">
                </div>
            </div>
            <div class="form-footer"><span></span><button type="submit" class="btn-primary">Save settings</button></div>
        </form>
    </div>

    {{-- ── Terminals ───────────────────────────────────────────────────────── --}}
    <div class="section-box">
        <span class="section-legend">Terminals</span>
        <div class="section-head">
            <p class="section-note" style="margin: 0;">A new N96 shows a code on its screen. Type that code here to approve it.</p>
            <a class="action-btn" href="{{ route('inbound.clients.terminals.card', [$client->id, 'refresh' => 1]) }}">Refresh</a>
        </div>
        @if ($card['terminals']['error'])
            <div class="alert alert-error" role="alert" style="margin-top: 12px;">{{ $card['terminals']['error'] }}</div>
        @endif

        @foreach ($card['waiting'] as $t)
            <div class="card-item">
                <h3>New terminal waiting: enter the code shown on it</h3>
                <div class="muted" style="font-size: 13px;">Serial <span class="mono">{{ $t['serial'] ?? '—' }}</span> · TID <span class="mono">{{ $t['tid'] ?? '—' }}</span> · last seen {{ $when($t['last_seen_at'] ?? null) }}</div>
                <form method="POST" action="{{ $action('terminal-approve') }}" class="card-form" style="margin-top: 10px;">
                    @csrf
                    <input type="hidden" name="pos" value="{{ $t['pos_terminal_id'] }}">
                    <div class="th-field">
                        <label for="code-{{ $loop->index }}">Code on the terminal</label>
                        <input type="text" id="code-{{ $loop->index }}" name="confirmation_code" required placeholder="2FB2-7E7E-8752" autocomplete="off" spellcheck="false" maxlength="14">
                    </div>
                    <div class="th-field">
                        <label for="label-{{ $loop->index }}">Name</label>
                        <input type="text" id="label-{{ $loop->index }}" name="label" required maxlength="60" placeholder="Front desk 1">
                    </div>
                    <button type="submit" class="btn-primary">Approve</button>
                </form>
            </div>
        @endforeach

        @forelse ($card['active'] as $t)
            <div class="card-item">
                <h3>{{ $t['label'] ?? 'Terminal' }}
                    @if ($t['online'] ?? false)
                        <span class="pill pill-success">Online</span>
                    @else
                        <span class="pill pill-muted">Offline</span>
                    @endif
                </h3>
                <div class="muted" style="font-size: 13px;">
                    Serial <span class="mono">{{ $t['serial'] ?? '—' }}</span> · TID <span class="mono">{{ $t['tid'] ?? '—' }}</span>
                    · last seen {{ $when($t['last_seen_at'] ?? null) }} · approved {{ $when($t['approved_at'] ?? null) }}
                </div>
                <details>
                    <summary>Rename or revoke</summary>
                    <form method="POST" action="{{ $action('terminal-rename') }}" class="card-form" style="margin-top: 10px;">
                        @csrf
                        <input type="hidden" name="pos" value="{{ $t['pos_terminal_id'] }}">
                        <div class="th-field">
                            <label for="rename-{{ $loop->index }}">New name</label>
                            <input type="text" id="rename-{{ $loop->index }}" name="label" required maxlength="60" value="{{ $t['label'] ?? '' }}">
                        </div>
                        <button type="submit" class="action-btn">Rename</button>
                    </form>
                    <form method="POST" action="{{ $action('terminal-revoke') }}" class="card-form" style="margin-top: 10px;"
                        onsubmit="return confirm('Revoke this terminal? It stops at once and must be paired and approved again to be used.');">
                        @csrf
                        <input type="hidden" name="pos" value="{{ $t['pos_terminal_id'] }}">
                        <div class="th-field">
                            <label for="revoke-{{ $loop->index }}">Why</label>
                            <select id="revoke-{{ $loop->index }}" name="reason" required>
                                <option value="lost">Lost</option>
                                <option value="stolen">Stolen</option>
                                <option value="replaced">Replaced</option>
                                <option value="other">Other</option>
                            </select>
                        </div>
                        <button type="submit" class="action-btn danger-btn">Revoke</button>
                    </form>
                </details>
            </div>
        @empty
            @if ($card['waiting'] === [] && ! $card['terminals']['error'])
                <p class="muted" style="margin-top: 12px;">No active terminals yet. Power on the N96 and it will show up here waiting for its code.</p>
            @endif
        @endforelse

        @if ($card['revoked'] !== [])
            <p class="muted" style="font-size: 13px; margin-top: 12px;">Revoked: {{ collect($card['revoked'])->map(fn ($t) => ($t['label'] ?? 'Terminal').' ('.($t['serial'] ?? '—').')')->implode(', ') }}</p>
        @endif
    </div>
@endif

{{-- ── Needs checking ─────────────────────────────────────────────────────── --}}
@if ($card['needsChecking']->isNotEmpty())
    <div class="section-box" style="border-color: #fcd34d;">
        <span class="section-legend">Needs checking</span>
        <p class="section-note">These payments are held: nothing is recorded in SimpHub or the PMS until a person checks them.</p>
        @foreach ($card['needsChecking'] as $p)
            @php $data = $p->payment(); @endphp
            <div class="card-item">
                <h3>{{ $money($p->total_cents) }} · {{ $data['description'] ?? $p->type }}
                    <span class="pill {{ $statusPill($p->status) }}">{{ $p->status === 'pending_review' ? 'Result unknown' : 'Flagged' }}</span>
                </h3>
                <div class="muted" style="font-size: 13px;">
                    <span class="mono">{{ $p->payment_id }}</span> · {{ $p->type }} · {{ $data['terminal_label'] ?? '—' }} · updated {{ $p->updated_at?->format('M j, Y g:i A') }}
                    @if ($p->needs_review)
                        · flags: <strong>{{ implode(', ', (array) $p->review_flags) }}</strong>
                    @endif
                </div>

                @if ($p->status === 'pending_review')
                    <details>
                        <summary>Resolve: check the terminal’s report first</summary>
                        <form method="POST" action="{{ $action('resolve') }}" style="margin-top: 10px;">
                            @csrf
                            <input type="hidden" name="payment_id" value="{{ $p->payment_id }}">
                            <fieldset style="border: 0; padding: 0; margin: 0 0 10px;">
                                <legend class="sr-only">Was the card charged?</legend>
                                <label style="margin-right: 16px;"><input type="radio" name="outcome" value="approved" required> It was charged</label>
                                <label><input type="radio" name="outcome" value="not_charged"> Not charged</label>
                            </fieldset>
                            <div class="card-form">
                                <div class="th-field">
                                    <label for="charged-{{ $p->id }}">Amount charged ($), if charged</label>
                                    <input type="number" id="charged-{{ $p->id }}" name="charged_dollars" min="0.01" step="0.01" value="{{ $dollars($p->total_cents) }}">
                                </div>
                                <div class="th-field">
                                    <label for="last4-{{ $p->id }}">Card last 4, if charged</label>
                                    <input type="text" id="last4-{{ $p->id }}" name="card_last4" inputmode="numeric" maxlength="4" pattern="\d{4}" autocomplete="off">
                                </div>
                                <div class="th-field">
                                    <label for="auth-{{ $p->id }}">Auth code, if charged</label>
                                    <input type="text" id="auth-{{ $p->id }}" name="auth_code" maxlength="12" autocomplete="off">
                                </div>
                                <div class="th-field" style="flex-basis: 100%;">
                                    <label for="note-{{ $p->id }}">Note</label>
                                    <input type="text" id="note-{{ $p->id }}" name="note" required maxlength="200" placeholder="Found in terminal report">
                                </div>
                                <button type="submit" class="btn-primary">Resolve</button>
                            </div>
                        </form>
                    </details>
                @elseif ($p->needs_review)
                    <form method="POST" action="{{ $action('acknowledge') }}" class="card-form" style="margin-top: 10px;">
                        @csrf
                        <input type="hidden" name="payment_id" value="{{ $p->payment_id }}">
                        <div class="th-field">
                            <label for="ack-{{ $p->id }}">Note</label>
                            <input type="text" id="ack-{{ $p->id }}" name="note" required maxlength="200" placeholder="Checked with customer">
                        </div>
                        <button type="submit" class="btn-primary">Acknowledge {{ implode(', ', (array) $p->review_flags) }}</button>
                    </form>
                @endif
            </div>
        @endforeach
    </div>
@endif

{{-- ── Waiting for a second person / not confirmed ────────────────────────── --}}
@if ($card['requests']->isNotEmpty())
    <div class="section-box">
        <span class="section-legend">Waiting</span>
        @foreach ($card['requests'] as $r)
            <div class="card-item">
                @if ($r->status === 'awaiting_approval')
                    <h3>Refund of {{ $money($r->total_cents) }} waiting for approval</h3>
                    <div class="muted" style="font-size: 13px;">
                        Sale <span class="mono">{{ $r->original_payment_id }}</span> · asked by {{ \Modules\Inbound\Services\CardPresent\CardPresentActor::label($r->requested_by) }}
                        · {{ $r->created_at?->format('M j, Y g:i A') }} · reason: {{ $r->reason }}
                    </div>
                    <div class="card-form" style="margin-top: 10px;">
                        @if ($r->requested_by !== $card['actor'])
                            <form method="POST" action="{{ $action('refund-approve') }}">
                                @csrf
                                <input type="hidden" name="request_id" value="{{ $r->id }}">
                                <button type="submit" class="btn-primary">Approve and send refund</button>
                            </form>
                        @else
                            <span class="muted" style="font-size: 13px;">You asked for this refund, so someone else must approve it.</span>
                        @endif
                        <form method="POST" action="{{ $action('refund-cancel') }}">
                            @csrf
                            <input type="hidden" name="request_id" value="{{ $r->id }}">
                            <button type="submit" class="action-btn">Cancel</button>
                        </form>
                    </div>
                @else
                    <h3>{{ ucfirst($r->kind) }} of {{ $money($r->total_cents) }} not confirmed</h3>
                    <div class="muted" style="font-size: 13px;">{{ $r->error }}</div>
                    <form method="POST" action="{{ $action('retry') }}" style="margin-top: 10px;">
                        @csrf
                        <input type="hidden" name="request_id" value="{{ $r->id }}">
                        <button type="submit" class="btn-primary">Check again</button>
                        <span class="muted" style="font-size: 12px; margin-left: 8px;">Sends the same request again; it can’t run twice.</span>
                    </form>
                @endif
            </div>
        @endforeach
    </div>
@endif

{{-- ── Approved sales: void or refund ─────────────────────────────────────── --}}
@if ($card['sales']->isNotEmpty())
    <div class="section-box">
        <span class="section-legend">Paid on terminal</span>
        <p class="section-note">Void cancels a sale the same day, on the terminal that took it. A refund needs a second person to approve it, and the customer taps the same card.</p>
        @foreach ($card['sales'] as $s)
            @php $data = $s->payment(); $left = $card['refundable'][$s->payment_id] ?? 0; @endphp
            <div class="card-item">
                <h3>{{ $money($s->amount_charged_cents ?? $s->total_cents) }} · {{ $data['description'] ?? 'Sale' }}
                    @if ($s->voided) <span class="pill pill-muted">Voided</span>
                    @elseif ($s->refunded_cents > 0) <span class="pill pill-warn">Refunded {{ $money($s->refunded_cents) }}</span>
                    @endif
                    @if ($s->transaction_id) <span class="pill pill-success">Recorded</span> @endif
                </h3>
                <div class="muted" style="font-size: 13px;">
                    {{ trim(($data['approved']['card_brand'] ?? '').' ••••'.($data['approved']['card_last4'] ?? '')) }}
                    · {{ $data['terminal_label'] ?? '—' }} · {{ $when($data['approved']['completed_at'] ?? null) }} · <span class="mono">{{ $s->payment_id }}</span>
                </div>
                @if (! $s->voided && $left > 0)
                    <details>
                        <summary>Void or refund</summary>
                        @if ($s->refunded_cents === 0)
                            <form method="POST" action="{{ $action('void') }}" class="card-form" style="margin-top: 10px;"
                                onsubmit="return confirm('Void this sale on the terminal that took it?');">
                                @csrf
                                <input type="hidden" name="payment_id" value="{{ $s->payment_id }}">
                                <div class="th-field">
                                    <label for="void-{{ $s->id }}">Reason for the void</label>
                                    <input type="text" id="void-{{ $s->id }}" name="reason" required maxlength="200">
                                </div>
                                <button type="submit" class="action-btn danger-btn">Void (same day)</button>
                            </form>
                        @endif
                        <form method="POST" action="{{ $action('refund-request') }}" class="card-form" style="margin-top: 10px;">
                            @csrf
                            <input type="hidden" name="payment_id" value="{{ $s->payment_id }}">
                            <div class="th-field">
                                <label for="refund-{{ $s->id }}">Refund to the card ($, up to {{ $money($left) }})</label>
                                <input type="number" id="refund-{{ $s->id }}" name="refund_dollars" min="0.01" max="{{ $dollars($left) }}" step="0.01" required value="{{ $dollars($left) }}">
                            </div>
                            @if ($card['active'] !== [])
                                <div class="th-field">
                                    <label for="refund-pos-{{ $s->id }}">Terminal</label>
                                    <select id="refund-pos-{{ $s->id }}" name="pos">
                                        <option value="">The one that took the sale</option>
                                        @foreach ($card['active'] as $t)
                                            <option value="{{ $t['pos_terminal_id'] }}">{{ $t['label'] ?? $t['pos_terminal_id'] }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            @endif
                            <div class="th-field">
                                <label for="refund-reason-{{ $s->id }}">Reason</label>
                                <input type="text" id="refund-reason-{{ $s->id }}" name="reason" required maxlength="200">
                            </div>
                            <button type="submit" class="action-btn">Ask for refund</button>
                        </form>
                    </details>
                @endif
            </div>
        @endforeach
    </div>
@endif

{{-- ── Setup for ITL ──────────────────────────────────────────────────────── --}}
<div class="section-box">
    <span class="section-legend">Setup</span>
    @if ($ready)
        <div class="alert alert-success" role="status">
            Signed calls are set up{{ $card['sandbox'] ? ' for the TerminalHub sandbox' : '' }}.
            SimpHub signs with key <span class="mono">{{ $card['keyId'] }}</span> and trusts TerminalHub key(s)
            <span class="mono">{{ implode(', ', $card['publicKids']) }}</span>.
        </div>
    @endif

    <dl class="device-summary" style="margin-top: 16px;">
        <div>
            <dt>This client's merchant id</dt>
            <dd class="mono">{{ $card['smid'] }}</dd>
        </div>
        <div>
            <dt>Webhook URL (send to ITL)</dt>
            <dd class="mono">{{ $card['webhookUrl'] }}</dd>
            @unless ($card['webhookOk'])
                <dd class="muted" style="font-size: 12px;">ITL can register only a public https URL on port 443 with a DNS name, so use the staging or production address.</dd>
            @endunless
        </div>
        <div>
            <dt>Price URL (send to ITL)</dt>
            <dd class="mono">{{ $card['priceUrl'] }}</dd>
            <dd class="muted" style="font-size: 12px;">Used only for sales typed on the terminal.</dd>
        </div>
    </dl>
</div>

<div class="section-box">
    <span class="section-legend">Signed test calls</span>
    <p class="section-note">
        Each call is signed with SimpHub's key, and SimpHub checks TerminalHub's signature on the answer.
        Every call is also recorded in the API log at the bottom of this page.
    </p>
    <div style="display: flex; flex-wrap: wrap; gap: 10px;">
        @foreach ($card['calls'] as $key => $def)
            <form method="POST" action="{{ route('inbound.clients.terminals.card.run', $client->id) }}">
                @csrf
                <input type="hidden" name="call" value="{{ $key }}">
                <button type="submit" class="action-btn" @disabled(! $ready)>{{ $def['label'] }}</button>
            </form>
        @endforeach
    </div>

    @if ($result)
        <div class="test-call current" aria-live="polite">
            <h3>{{ $result['label'] }}</h3>
            <div class="endpoint">
                @if ($result['status'] !== null)
                    HTTP {{ $result['status'] }} · {{ $result['ms'] }} ms ·
                @endif
                @if ($result['verified'])
                    <span class="pill pill-success">Answer signature verified</span>
                @else
                    <span class="pill pill-failed">Answer not verified</span>
                @endif
            </div>
            @if ($result['error'])
                <div class="alert {{ $result['verified'] ? 'alert-warn' : 'alert-error' }}" role="alert">{{ $result['error'] }}</div>
            @endif
            @if ($result['body'] !== '')
                <pre class="log-pre mono">{{ $result['body'] }}</pre>
            @endif
        </div>
    @endif
</div>

<h2 class="section-title">Events received</h2>
@if ($card['events']->isEmpty())
    <p class="muted">No TerminalHub events yet. Events arrive by webhook once ITL registers the webhook URL, and every 5 minutes by catch-up.</p>
@else
    <div class="history-wrap">
        <table class="history">
            <thead>
                <tr><th scope="col">Received</th><th scope="col">Event</th><th scope="col">Payment</th><th scope="col">Via</th><th scope="col">Handled</th></tr>
            </thead>
            <tbody>
                @foreach ($card['events'] as $event)
                    <tr>
                        <td>{{ $event->created_at?->format('M j, Y g:i:s A') }}</td>
                        <td class="mono">{{ $event->type }}<br><span class="muted">{{ $event->event_id }}</span></td>
                        <td class="mono">{{ $event->payment_id ?? '—' }}</td>
                        <td>{{ $event->source }}</td>
                        <td>
                            @php $pill = ['processed' => 'pill-success', 'failed' => 'pill-failed'][$event->status] ?? 'pill-muted'; @endphp
                            <span class="pill {{ $pill }}">{{ $event->status }}</span>
                            @if ($event->error)
                                <div class="muted" style="font-size: 12px; margin-top: 4px;">{{ $event->error }}</div>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif

<h2 class="section-title">All card payments (as read back from TerminalHub)</h2>
@if ($card['payments']->isEmpty())
    <p class="muted">No card payments for this merchant yet.</p>
@else
    <div class="history-wrap">
        <table class="history">
            <thead>
                <tr><th scope="col">Updated</th><th scope="col">Payment</th><th scope="col">Type</th><th scope="col">Status</th><th scope="col">Total</th><th scope="col">Recorded</th></tr>
            </thead>
            <tbody>
                @foreach ($card['payments'] as $payment)
                    <tr>
                        <td>{{ $payment->updated_at?->format('M j, Y g:i:s A') }}</td>
                        <td class="mono">{{ $payment->payment_id }}</td>
                        <td>{{ $payment->type }}{{ $payment->origin === 'terminal' ? ' (typed on terminal)' : '' }}</td>
                        <td>
                            <span class="pill {{ $statusPill($payment->status) }}">{{ $payment->status }}</span>{{ $payment->status_reason ? ' ('.$payment->status_reason.')' : '' }}
                            @if ($payment->needs_review)
                                <span class="pill pill-warn">Needs review: {{ implode(', ', (array) $payment->review_flags) }}</span>
                            @endif
                        </td>
                        <td>{{ $money($payment->amount_charged_cents ?? $payment->total_cents) }}</td>
                        <td>{{ $payment->recorded_at?->format('M j, Y g:i A') ?? '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
