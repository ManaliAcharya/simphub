<?php

namespace Modules\Payment\Http\Controllers;

use App\Support\UsState;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Billing\Models\PaymentSession;
use Modules\Outbound\Services\PayaAccountFormService;
use Modules\Outbound\Services\PayaTokenizerService;
use Modules\Routing\Models\RoutingRule;
use Modules\Payment\Services\CheckoutAuditTrail;
use Modules\Payment\Services\PaymentCheckoutService;
use RuntimeException;

class PaymentSessionController extends Controller
{
    public function __construct(
        private readonly CheckoutAuditTrail $audit,
    ) {}

    public function show(string $session, PaymentCheckoutService $checkout): JsonResponse
    {
        $paymentSession = PaymentSession::query()
            ->where('hosted_url_token', $session)
            ->firstOrFail();

        try {
            $details = $checkout->details($paymentSession);
        } catch (RuntimeException $exception) {
            $this->audit->record($paymentSession, 'CHECKOUT_LOAD_FAILED', [
                'message' => $exception->getMessage(),
            ]);

            return response()->json([
                'message' => $exception->getMessage(),
            ], 422);
        }

        $this->audit->record($paymentSession, 'CHECKOUT_LOADED', [
            'payment_options' => collect($details['payment_options'])
                ->map(fn (array $option) => [
                    'gateway'         => $option['gateway'],
                    'payment_method'  => $option['payment_method'],
                    'routing_rule_id' => $option['routing_rule_id'],
                    'total_cents'     => $option['total_cents'],
                ])
                ->all(),
        ]);

        return response()->json($details);
    }

    public function payaFormUrl(string $session, PayaAccountFormService $accountForm): JsonResponse
    {
        $paymentSession = PaymentSession::query()
            ->where('hosted_url_token', $session)
            ->firstOrFail();

        // No hosted form set up: the page uses SimpHub's bank form. Not a failure, so not logged.
        // (Current pages don't ask at all; this covers a page opened before that change.)
        if (! PayaAccountFormService::isConfigured()) {
            return response()->json(['url' => null]);
        }

        if (! in_array($paymentSession->status, ['PENDING', 'AWAITING_PAYMENT', 'FAILED'], true)) {
            return $this->payaFormUnavailable($paymentSession, 'Payment session is not in a payable state.');
        }

        // Find active Paya routing rule to get mid credentials
        $rule = RoutingRule::query()
            ->where('gateway', 'paya')
            ->where('is_active', true)
            ->first();

        if (! $rule) {
            return $this->payaFormUnavailable($paymentSession, 'No active Paya routing rule found.');
        }

        try {
            $midCredentials = (array) ($rule->mid_credentials ?? []);
        } catch (\Illuminate\Contracts\Encryption\DecryptException) {
            return $this->payaFormUnavailable($paymentSession, 'Routing rule credentials are corrupted. Please re-save the routing rule.');
        }

        // Optional invoice metadata for the form title
        $invoice = $paymentSession->invoice;
        $invoiceMeta = [
            'invoice_number' => $invoice?->invoice_number ?: $invoice?->external_invoice_id,
            'customer_name'  => null,
        ];

        try {
            $url = $accountForm->generateUrl($midCredentials, $invoiceMeta);
        } catch (\RuntimeException $e) {
            return $this->payaFormUnavailable($paymentSession, $e->getMessage());
        }

        $this->audit->record($paymentSession, 'PAYA_FORM_ISSUED', ['routing_rule_id' => $rule->id]);

        return response()->json(['url' => $url]);
    }

    public function tokenize(Request $request, string $session, PayaTokenizerService $tokenizer): JsonResponse
    {
        $paymentSession = PaymentSession::query()
            ->where('hosted_url_token', $session)
            ->firstOrFail();

        if (! in_array($paymentSession->status, ['PENDING', 'AWAITING_PAYMENT', 'FAILED'], true)) {
            $this->audit->record($paymentSession, 'BANK_DETAILS_REJECTED', [
                'message' => 'Payment session is not in a payable state.',
            ]);

            return response()->json(['message' => 'Payment session is not in a payable state.'], 422);
        }

        try {
            $validated = $request->validate([
                'routing_number' => ['required', 'string', 'regex:/^\d{9}$/'],
                'account_number' => ['required', 'string', 'regex:/^\d{4,17}$/'],
                'account_type'   => ['nullable', 'string', 'in:checking,savings'],
                'first_name'     => ['nullable', 'string', 'max:100'],
                'last_name'      => ['nullable', 'string', 'max:100'],
                'address1'       => ['nullable', 'string', 'max:255'],
                'city'           => ['nullable', 'string', 'max:100'],
                'state'          => ['nullable', 'string', 'size:2'],
                'zip'            => ['nullable', 'string', 'max:10'],
                'phone_number'   => ['nullable', 'string', 'max:20'],
            ]);
        } catch (ValidationException $exception) {
            $this->audit->record($paymentSession, 'BANK_DETAILS_REJECTED', [
                'invalid_fields' => array_keys($exception->errors()),
            ]);

            throw $exception;
        }

        $token = $tokenizer->tokenize($validated);

        $this->audit->record($paymentSession, 'BANK_DETAILS_SECURED', [
            'account_type' => strtolower($validated['account_type'] ?? 'checking'),
            'last4'        => substr($validated['account_number'], -4),
        ]);

        return response()->json([
            'token'        => $token,
            'account_type' => strtolower($validated['account_type'] ?? 'checking'),
            'last4'        => substr($validated['account_number'], -4),
        ]);
    }

    public function submit(Request $request, string $session, PaymentCheckoutService $checkout): JsonResponse
    {
        $paymentSession = PaymentSession::query()
            ->where('hosted_url_token', $session)
            ->firstOrFail();

        // Recorded before anything can reject it, so every press of "Submit payment"
        // that reaches us is on record — whatever happens next.
        $this->audit->record($paymentSession, 'PAYMENT_SUBMITTED', [
            'payment_method'  => (string) ($request->input('payment_method') ?: 'CARD'),
            'routing_rule_id' => (string) $request->input('routing_rule_id'),
            'has_token'       => $request->filled('token'),
            'has_bank_token'  => $request->filled('paya_bank_token'),
        ]);

        // Reset a previously failed session so the state machine stays consistent:
        // FAILED → AWAITING_PAYMENT → PROCESSING (set by PaymentCheckoutService)
        if ($paymentSession->status === 'FAILED') {
            $paymentSession->forceFill(['status' => 'AWAITING_PAYMENT'])->save();
        }

        $receivedState = $this->normaliseBillingState($request);

        try {
            $request->validate([
                'token'                  => ['required', 'string'],
                'payment_method'         => ['nullable', 'string'],
                'routing_rule_id'        => ['required', 'string'],
                'paya_bank_token'        => ['nullable', 'string'],
                ...self::billingRules(),
                // "All outstanding" on a Lawcus invoice, with the amount the payer saw.
                'pay_scope'              => ['nullable', 'in:invoice,'.PaymentCheckoutService::SCOPE_OUTSTANDING],
                'expected_amount_cents'  => ['nullable', 'integer', 'min:0'],
            ], self::BILLING_MESSAGES);
        } catch (ValidationException $exception) {
            $this->audit->record($paymentSession, 'PAYMENT_ATTEMPT_FAILED', [
                'stage' => 'validation',
                ...$this->rejectedFieldsDetail($exception, $receivedState),
            ]);

            throw $exception;
        }

        $extraBilling = [];
        if ($request->filled('paya_bank_token')) {
            $extraBilling = ['paya_bank_token' => (string) $request->input('paya_bank_token')];
        }

        if ($request->filled('first_name') || $request->filled('last_name')) {
            $extraBilling['first_name'] = (string) $request->input('first_name', '');
            $extraBilling['last_name']  = (string) $request->input('last_name', '');
            $extraBilling['billing_address'] = array_filter(
                (array) $request->input('billing_address', []),
                fn ($v) => $v !== null && trim((string) $v) !== ''
            );
        }

        try {
            $transaction = $checkout->submit(
                session: $paymentSession,
                token: (string) $request->string('token'),
                paymentMethod: (string) ($request->input('payment_method') ?: 'CARD'),
                routingRuleId: (string) $request->string('routing_rule_id'),
                extraBilling: $extraBilling,
                payScope: $request->input('pay_scope'),
                expectedBaseCents: $request->filled('expected_amount_cents') ? (int) $request->input('expected_amount_cents') : null,
            );
        } catch (RuntimeException $exception) {
            // The exact message the payer was shown.
            $this->audit->record($paymentSession->refresh(), 'PAYMENT_ATTEMPT_FAILED', [
                'stage'   => 'processing',
                'message' => $exception->getMessage(),
            ]);

            return response()->json([
                'message' => $exception->getMessage(),
            ], 422);
        } catch (\Throwable $exception) {
            // Anything unexpected reaches the payer as a server error.
            $this->audit->record($paymentSession, 'PAYMENT_ATTEMPT_FAILED', [
                'stage'     => 'server_error',
                'exception' => get_class($exception),
                'message'   => $exception->getMessage(),
            ]);

            throw $exception;
        }

        $this->audit->record($paymentSession->refresh(), 'PAYMENT_ATTEMPT_SUCCEEDED', [
            'transaction_id' => $transaction->id,
            'amount_cents'   => $transaction->amount_cents,
            'fee_cents'      => $transaction->fee_cents,
        ]);

        $invoice = $paymentSession->invoice()->first();

        return response()->json([
            'status'         => 'APPROVED',
            'transaction_id' => $transaction->id,
            'gateway_txn_id' => $transaction->gateway_txn_id,
            'invoice_status' => optional($invoice)->status,
            'redirect_url'   => optional($invoice)->success_redirect_url ?: null,
            // The actual charged amounts, straight from the completed transaction — the
            // confirmation page must display these, not recompute an estimate client-side,
            // since the real fee calculation (incl. any per-client exact-cent rounding) only
            // happens server-side and can diverge from a naive percent×amount guess.
            'amount_cents'   => $transaction->amount_cents,
            'fee_cents'      => $transaction->fee_cents,
            'covered_invoices' => array_map(
                fn (array $covered) => ['invoice_number' => $covered['invoice_number'] ?? null, 'amount_cents' => $covered['amount_cents'] ?? 0],
                (array) $transaction->covered_invoices,
            ),
        ]);
    }

    /**
     * Checks the payer's name and billing address before the card goes to the gateway, so
     * an address problem is fixed while the card details are still in the secure fields.
     * Returns the address as it will be charged (state as its 2-letter code).
     */
    public function validateBilling(Request $request, string $session): JsonResponse
    {
        $paymentSession = PaymentSession::query()
            ->where('hosted_url_token', $session)
            ->firstOrFail();

        $receivedState = $this->normaliseBillingState($request);

        try {
            $validated = $request->validate(self::billingRules(), self::BILLING_MESSAGES);
        } catch (ValidationException $exception) {
            $this->audit->record($paymentSession, 'BILLING_DETAILS_REJECTED', $this->rejectedFieldsDetail($exception, $receivedState));

            throw $exception;
        }

        return response()->json(['billing_address' => $validated['billing_address']]);
    }

    private const BILLING_MESSAGES = [
        'first_name.required'               => "Please enter the payer's first name.",
        'last_name.required'                => "Please enter the payer's last name.",
        'billing_address.address1.required' => 'Please enter the billing street address.',
        'billing_address.city.required'     => 'Please enter the billing city.',
        'billing_address.state.required'    => 'Please choose the billing state.',
        'billing_address.state.in'          => 'Please choose the billing state from the list.',
        'billing_address.zip.required'      => 'Please enter the billing ZIP code.',
        'billing_address.zip.regex'         => 'Please enter a valid 5-digit ZIP code.',
    ];

    /** Name and billing address rules, shared by the early check and the submit. */
    private static function billingRules(): array
    {
        return [
            'first_name'               => ['required', 'string', 'max:100'],
            'last_name'                => ['required', 'string', 'max:100'],
            'billing_address'          => ['required', 'array'],
            'billing_address.address1' => ['required', 'string', 'max:255'],
            'billing_address.city'     => ['required', 'string', 'max:100'],
            'billing_address.state'    => ['required', 'string', 'in:'.implode(',', UsState::codes())],
            'billing_address.zip'      => ['required', 'string', 'regex:/^\d{5}(-?\d{4})?$/'],
        ];
    }

    /**
     * Turns "Florida", "Fla." or "fl" into "FL" before validation, so older links and
     * integrations keep working. Returns the state exactly as it was received.
     */
    private function normaliseBillingState(Request $request): ?string
    {
        $address = $request->input('billing_address');

        if (! is_array($address)) {
            return null;
        }

        $received = isset($address['state']) && is_scalar($address['state']) ? (string) $address['state'] : null;
        $address['state'] = UsState::toCode($received);

        if (isset($address['zip']) && is_scalar($address['zip'])) {
            $address['zip'] = trim((string) $address['zip']);
        }

        $request->merge(['billing_address' => $address]);

        return $received;
    }

    /**
     * Which fields were rejected and, for the state, what was sent — so a case like
     * "State was 'Fla.'" can be read straight off the invoice history.
     */
    private function rejectedFieldsDetail(ValidationException $exception, ?string $receivedState): array
    {
        $invalid = array_keys($exception->errors());
        $detail  = ['invalid_fields' => $invalid];

        if (in_array('billing_address.state', $invalid, true)) {
            $detail['state_received'] = Str::limit((string) $receivedState, 40, '');
        }

        return $detail;
    }

    /**
     * Steps the checkout page reports from the payer's browser (see CheckoutAuditTrail).
     */
    public function event(Request $request, string $session): Response
    {
        $paymentSession = PaymentSession::query()
            ->where('hosted_url_token', $session)
            ->firstOrFail();

        $validated = $request->validate([
            'event'  => ['required', 'string', 'max:50'],
            'detail' => ['nullable', 'array'],
        ]);

        $this->audit->recordBrowserEvent($paymentSession, $validated['event'], (array) ($validated['detail'] ?? []));

        return response()->noContent();
    }

    private function payaFormUnavailable(PaymentSession $session, string $message): JsonResponse
    {
        $this->audit->record($session, 'PAYA_FORM_UNAVAILABLE', ['message' => $message]);

        return response()->json(['message' => $message], 422);
    }
}
