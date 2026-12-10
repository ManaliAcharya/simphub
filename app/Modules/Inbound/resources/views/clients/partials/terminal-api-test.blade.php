{{--
    "API test" tab of Manage Terminals: runs TerminalHub's read-only Parameters GETs and shows
    exactly what TerminalHub answered. Every call is also in the API log below.
    Needs: $test, $testCalls, $knownMids, $knownTids, $configured, $baseUrl, $client.
--}}
@php
    $fieldDefs = [
        'merchantNo'   => ['label' => 'Merchant (MID)', 'req' => true, 'max' => 20, 'list' => 'known-mids'],
        'terminalNo'   => ['label' => 'Terminal (TID)', 'req' => true, 'max' => 10, 'list' => 'known-tids'],
        'scope'        => ['label' => 'Scope', 'req' => true],
        'keyword'      => ['label' => 'Keyword', 'req' => false, 'max' => 100],
        'sn'           => ['label' => 'Serial number (SN)', 'req' => false, 'max' => 20],
        'merchantName' => ['label' => 'Merchant name', 'req' => false, 'max' => 100],
        'page'         => ['label' => 'Page', 'req' => false, 'type' => 'number', 'min' => 1, 'maxNum' => 100000],
        'pageSize'     => ['label' => 'Page size', 'req' => false, 'type' => 'number', 'min' => 1, 'maxNum' => 100],
    ];
    // Keep what was typed in one form in the others too (same MID across calls).
    $val = fn (string $name) => $test['input'][$name] ?? '';
    $result = $test['result'];
    $json = is_array($result['json'] ?? null) ? $result['json'] : null;
    // Template lists: GET /v1/parameter-templates returns items[], the parameters calls return templates[].
    $templates = $json ? ($test['call'] === 'parameter-templates' ? ($json['items'] ?? null) : ($json['templates'] ?? null)) : null;
@endphp

<div class="section-box">
    <span class="section-legend">Parameters API test</span>
    <p class="section-note">
        Runs TerminalHub's read-only Parameters calls and shows exactly what TerminalHub answered. Nothing is changed in TerminalHub.
        To find a <span class="mono">templateId</span> and <span class="mono">templateItemId</span>, run <strong>parameter templates</strong> with scope merchant or terminal.
        Every call is also recorded in the API log at the bottom of this page.
    </p>

    <datalist id="known-mids">
        @foreach ($knownMids as $mid)
            <option value="{{ $mid }}"></option>
        @endforeach
    </datalist>
    <datalist id="known-tids">
        @foreach ($knownTids as $tid)
            <option value="{{ $tid }}"></option>
        @endforeach
    </datalist>

    <div class="test-grid">
        @foreach ($testCalls as $key => $def)
            <form method="GET" action="{{ route('inbound.clients.terminals.api-test', $client->id) }}" class="test-call {{ $test['call'] === $key ? 'current' : '' }}">
                <input type="hidden" name="call" value="{{ $key }}">
                <h3>{{ $def['label'] }}</h3>
                <div class="endpoint mono">GET {{ $def['path'] }}</div>

                <div class="test-fields">
                    @foreach ($def['inputs'] as $name)
                        @php $f = $fieldDefs[$name]; $id = $key.'-'.$name; @endphp
                        <div class="th-field">
                            <label for="{{ $id }}">{{ $f['label'] }}@if ($f['req'])<span class="req" aria-hidden="true">*</span>@endif</label>
                            @if ($name === 'scope')
                                <select id="{{ $id }}" name="scope" required>
                                    <option value="merchant" @selected($val('scope') !== 'terminal')>merchant</option>
                                    <option value="terminal" @selected($val('scope') === 'terminal')>terminal</option>
                                </select>
                            @elseif (($f['type'] ?? 'text') === 'number')
                                <input type="number" id="{{ $id }}" name="{{ $name }}" value="{{ $val($name) }}" min="{{ $f['min'] }}" max="{{ $f['maxNum'] }}" inputmode="numeric">
                            @else
                                <input type="text" id="{{ $id }}" name="{{ $name }}" value="{{ $val($name) }}" maxlength="{{ $f['max'] }}"
                                    autocomplete="off" spellcheck="false" @if ($f['req']) required @endif
                                    @if (isset($f['list'])) list="{{ $f['list'] }}" @endif>
                            @endif
                        </div>
                    @endforeach
                </div>

                <button type="submit" class="btn-primary" @disabled(! $configured)>Send GET</button>
            </form>
        @endforeach
    </div>
</div>

@if ($test['error'] && ! $result)
    <div class="alert alert-error" role="alert" style="margin-top:16px;">{{ $test['error'] }}</div>
@endif

@if ($result)
    <div class="section-box" aria-live="polite">
        <span class="section-legend">Response</span>

        <div class="section-head" style="margin-bottom:10px;">
            <div class="mono" style="word-break:break-all;">GET {{ $test['url'] }}</div>
            <div>
                @if ($result['status'] === null)
                    <span class="pill pill-warn">No answer</span>
                @elseif ($result['ok'])
                    <span class="pill pill-success">HTTP {{ $result['status'] }}</span>
                @else
                    <span class="pill pill-failed">HTTP {{ $result['status'] }}</span>
                @endif
                <span class="muted" style="font-size:12px;margin-left:6px;">{{ number_format($result['ms']) }} ms</span>
            </div>
        </div>

        @if ($result['error'])
            <div class="alert alert-error" role="alert" style="margin-bottom:12px;">{{ $result['error'] }}</div>
        @endif

        @if ($result['ok'] && is_array($templates))
            @if ($templates === [])
                <p class="muted" style="font-size:13px;">
                    {{ $test['call'] === 'parameter-templates' ? 'TerminalHub has no templates for this scope.' : 'No templates are attached yet.' }}
                </p>
            @else
                <div class="history-wrap" style="margin-bottom:14px;">
                    <table class="history">
                        <caption class="sr-only">Templates and their items</caption>
                        <thead>
                            <tr>
                                <th scope="col">templateId</th>
                                <th scope="col">Template</th>
                                <th scope="col">templateItemId</th>
                                @if ($test['call'] !== 'parameter-templates')<th scope="col">parameterId</th>@endif
                                <th scope="col">Key / name</th>
                                <th scope="col">Type</th>
                                <th scope="col">{{ $test['call'] === 'parameter-templates' ? 'Default' : 'Value' }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($templates as $t)
                                @php $items = is_array($t['items'] ?? null) && $t['items'] !== [] ? $t['items'] : [[]]; @endphp
                                @foreach ($items as $item)
                                    <tr>
                                        <td class="mono">{{ $loop->first ? ($t['templateId'] ?? '—') : '' }}</td>
                                        <td>{{ $loop->first ? ($t['templateName'] ?? '') : '' }}</td>
                                        <td class="mono">{{ $item['templateItemId'] ?? '—' }}</td>
                                        @if ($test['call'] !== 'parameter-templates')<td class="mono">{{ $item['parameterId'] ?? '—' }}</td>@endif
                                        <td>
                                            <span class="mono">{{ $item['key'] ?? '' }}</span>
                                            @if (! empty($item['name']))<div class="muted" style="font-size:12px;">{{ $item['name'] }}</div>@endif
                                        </td>
                                        <td class="mono">
                                            {{ $item['valueType'] ?? '' }}
                                            @if (isset($item['minLength']) || isset($item['maxLength']))
                                                <div class="muted">{{ $item['minLength'] ?? '?' }}–{{ $item['maxLength'] ?? '?' }} chars</div>
                                            @endif
                                            @if (! empty($item['options']))
                                                <div class="muted">options: {{ is_array($item['options']) ? json_encode($item['options'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : $item['options'] }}</div>
                                            @endif
                                        </td>
                                        <td class="mono">{{ $test['call'] === 'parameter-templates' ? ($item['defaultValue'] ?? '') : ($item['value'] ?? '') }}</td>
                                    </tr>
                                @endforeach
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        @endif

        @if ($result['ok'] && is_array($json) && isset($json['totalPages']))
            <p class="muted" style="font-size:13px;">
                Page {{ $json['page'] ?? '?' }} of {{ $json['totalPages'] }} · {{ $json['total'] ?? '?' }} in total.
            </p>
        @endif

        <div class="log-label">Body</div>
        <pre class="mono log-pre">{{ $json !== null ? json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : ($result['raw'] ?? '(empty)') }}</pre>
    </div>
@endif
