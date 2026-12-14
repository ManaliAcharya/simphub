<?php

namespace Modules\Inbound\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Inbound\Models\Client;
use Modules\Inbound\Models\TerminalHubMerchant;
use Modules\Inbound\Models\TerminalHubPayment;
use Modules\Inbound\Models\TerminalHubRequest;
use Modules\Inbound\Services\CardPresent\CardPresentActor;
use Modules\Inbound\Services\CardPresent\CardPresentPayments;
use Modules\Inbound\Services\TerminalHubClient;

/**
 * Manage Terminals > Card payments: the admin actions of TerminalHub's card-present flow
 * (developer guide section 8). Admins only: agents never void, refund or resolve.
 */
class CardPaymentsAdminController extends Controller
{
    public const ACTIONS = [
        'merchant-on', 'merchant-off', 'settings',
        'terminal-approve', 'terminal-rename', 'terminal-revoke',
        'withdraw', 'void', 'refund-request', 'refund-approve', 'refund-cancel', 'retry',
        'resolve', 'acknowledge',
    ];

    private const POS_PATTERN = '/^pos_[A-Za-z0-9]{1,60}$/';

    private const PAYMENT_PATTERN = '/^pay_[A-Za-z0-9]{1,60}$/';

    public function __construct(private readonly CardPresentPayments $payments) {}

    public function handle(Request $request, string $clientId, string $action): RedirectResponse
    {
        abort_if(auth()->user()?->isAgent() ?? true, 403);
        $client = Client::query()->visibleTo(auth()->user())->whereKey($clientId)->firstOrFail();
        $actor  = (string) CardPresentActor::current();

        $result = match ($action) {
            'merchant-on'      => $this->merchantOn($request, $client, $actor),
            'merchant-off'     => $this->payments->disable($client, $actor),
            'settings'         => $this->settings($request, $client, $actor),
            'terminal-approve' => $this->terminalApprove($request, $client, $actor),
            'terminal-rename'  => $this->terminalRename($request, $client, $actor),
            'terminal-revoke'  => $this->terminalRevoke($request, $client, $actor),
            'withdraw'         => $this->payments->withdraw($client, $this->payment($request, $client), $this->text($request, 'reason', 'Withdrawn by staff'), $actor),
            'void'             => $this->payments->void($client, $this->payment($request, $client), $this->text($request, 'reason', '', true), $actor),
            'refund-request'   => $this->refundRequest($request, $client, $actor),
            'refund-approve'   => $this->payments->approveRefund($client, $this->request($request, $client), $actor),
            'refund-cancel'    => $this->payments->cancelRefund($client, $this->request($request, $client), $actor),
            'retry'            => $this->payments->retry($this->request($request, $client)),
            'resolve'          => $this->resolve($request, $client, $actor),
            'acknowledge'      => $this->payments->acknowledge($client, $this->payment($request, $client), $this->text($request, 'note', '', true), $actor),
        };

        return redirect()->route('inbound.clients.terminals.card', $client->id)
            ->with($result['ok'] ? 'success' : (($result['unknown'] ?? false) ? 'warning' : 'error'), $result['message']);
    }

    private function merchantOn(Request $request, Client $client, string $actor): array
    {
        $data = $request->validate(['mid' => ['required', 'string', 'regex:'.TerminalHubClient::MID_PATTERN]], [
            'mid.regex' => 'The MID can be up to 20 letters, digits, - or _ (no spaces).',
        ]);

        return $this->payments->enable($client, trim($data['mid']), $actor);
    }

    private function settings(Request $request, Client $client, string $actor): array
    {
        $merchant = $this->merchant($client);
        $data     = $request->validate([
            'adhoc_enabled'          => ['required', 'boolean'],
            'adhoc_max_dollars'      => ['required', 'numeric', 'min:0', 'max:1000000'],
            'payment_expiry_minutes' => ['required', 'integer', 'min:1', 'max:1440'],
            'max_attempts'           => ['required', 'integer', 'min:1', 'max:20'],
            'daily_refund_cap_dollars' => ['required', 'numeric', 'min:0', 'max:1000000'],
        ]);

        return $this->payments->updateSettings($client, $merchant, [
            'adhoc_enabled'          => (bool) $data['adhoc_enabled'],
            'adhoc_max_cents'        => self::cents($data['adhoc_max_dollars']),
            'payment_expiry_minutes' => (int) $data['payment_expiry_minutes'],
            'max_attempts'           => (int) $data['max_attempts'],
            'daily_refund_cap_cents' => self::cents($data['daily_refund_cap_dollars']),
        ], $actor);
    }

    private function terminalApprove(Request $request, Client $client, string $actor): array
    {
        $data = $request->validate([
            'pos'               => ['required', 'string', 'regex:'.self::POS_PATTERN],
            'confirmation_code' => ['required', 'string', 'regex:/^[A-Za-z0-9]{4}-?[A-Za-z0-9]{4}-?[A-Za-z0-9]{4}$/'],
            'label'             => ['required', 'string', 'max:60'],
        ], ['confirmation_code.regex' => 'Type the code exactly as the terminal shows it, like 2FB2-7E7E-8752.']);

        $code = strtoupper(str_replace('-', '', $data['confirmation_code']));
        $code = substr($code, 0, 4).'-'.substr($code, 4, 4).'-'.substr($code, 8, 4);

        return $this->payments->approveTerminal($this->merchant($client), $data['pos'], $code, trim($data['label']), $actor);
    }

    private function terminalRename(Request $request, Client $client, string $actor): array
    {
        $data = $request->validate([
            'pos'   => ['required', 'string', 'regex:'.self::POS_PATTERN],
            'label' => ['required', 'string', 'max:60'],
        ]);

        return $this->payments->renameTerminal($this->merchant($client), $data['pos'], trim($data['label']), $actor);
    }

    private function terminalRevoke(Request $request, Client $client, string $actor): array
    {
        $data = $request->validate([
            'pos'    => ['required', 'string', 'regex:'.self::POS_PATTERN],
            'reason' => ['required', 'in:lost,stolen,replaced,other'],
        ]);

        return $this->payments->revokeTerminal($this->merchant($client), $data['pos'], $data['reason'], $actor);
    }

    private function refundRequest(Request $request, Client $client, string $actor): array
    {
        $sale = $this->payment($request, $client);
        $data = $request->validate([
            'refund_dollars' => ['required', 'numeric', 'min:0.01', 'max:1000000'],
            'pos'            => ['nullable', 'string', 'regex:'.self::POS_PATTERN],
            'reason'         => ['required', 'string', 'max:200'],
        ]);

        return $this->payments->requestRefund($client, $sale, self::cents($data['refund_dollars']), $data['pos'] ?? null, trim($data['reason']), $actor);
    }

    private function resolve(Request $request, Client $client, string $actor): array
    {
        $payment = $this->payment($request, $client);
        $data    = $request->validate([
            'outcome'         => ['required', 'in:approved,not_charged'],
            'charged_dollars' => ['required_if:outcome,approved', 'nullable', 'numeric', 'min:0.01', 'max:1000000'],
            'card_last4'      => ['required_if:outcome,approved', 'nullable', 'digits:4'],
            'auth_code'       => ['required_if:outcome,approved', 'nullable', 'string', 'regex:/^[A-Za-z0-9]{1,12}$/'],
            'note'            => ['required', 'string', 'max:200'],
        ]);

        $charged = $data['outcome'] === 'approved'
            ? ['amount_charged_cents' => self::cents($data['charged_dollars']), 'card_last4' => $data['card_last4'], 'auth_code' => $data['auth_code']]
            : null;

        return $this->payments->resolve($client, $payment, $charged, trim($data['note']), $actor);
    }

    private function merchant(Client $client): TerminalHubMerchant
    {
        $merchant = TerminalHubMerchant::activeFor($client->id);
        abort_unless($merchant !== null, 409, 'Card payments are not on for this merchant.');

        return $merchant;
    }

    private function payment(Request $request, Client $client): TerminalHubPayment
    {
        $id = (string) $request->input('payment_id');
        abort_unless(preg_match(self::PAYMENT_PATTERN, $id) === 1, 404);

        return TerminalHubPayment::query()->where('payment_id', $id)->where('client_id', $client->id)->firstOrFail();
    }

    private function request(Request $request, Client $client): TerminalHubRequest
    {
        return TerminalHubRequest::query()->whereKey((int) $request->input('request_id'))->where('client_id', $client->id)->firstOrFail();
    }

    private function text(Request $request, string $field, string $default, bool $required = false): string
    {
        $value = $request->validate([$field => [$required ? 'required' : 'nullable', 'string', 'max:200']])[$field] ?? null;
        $value = trim((string) $value);

        return $value !== '' ? $value : $default;
    }

    /** Dollars typed on the form to whole cents, without float rounding surprises. */
    public static function cents(string|int|float $dollars): int
    {
        [$whole, $fraction] = array_pad(explode('.', trim((string) $dollars), 2), 2, '');

        return ((int) ($whole === '' ? '0' : $whole)) * 100 + (int) str_pad(substr($fraction, 0, 2), 2, '0');
    }
}
