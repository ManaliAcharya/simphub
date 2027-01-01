<?php

namespace Modules\Inbound\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Audit\Services\AuditLogger;
use Modules\Billing\Models\Invoice;
use Modules\Billing\Models\Transaction;
use Modules\Inbound\Exceptions\SubscriptionException;
use Modules\Inbound\Mail\SubscriptionSetupMail;
use Modules\Inbound\Models\Client;
use Modules\Inbound\Models\EmailConfiguration;
use Modules\Inbound\Models\Subscription;
use Modules\Outbound\Adapters\FluidPayAdapter;
use Modules\Outbound\Services\FluidPayRecurringClient;
use Modules\Payment\Events\PaymentApproved;
use Modules\Payment\Services\PaymentCheckoutService;
use Modules\Payment\Services\PaymentLinkClosure;
use Modules\Routing\DTOs\RoutingContext;
use Modules\Routing\Models\RoutingRule;
use Modules\Routing\Services\RoutingEngine;
use RuntimeException;

/**
 * FluidPay card auto-pay for Zoho CRM subscriptions (client setting "Card auto-pay").
 *
 * 1. Subscribe: instead of a payment link the customer is emailed a card setup link.
 * 2. Setup page: the customer reads the client's Terms and Conditions (if attached),
 *    ticks "I agree", and enters their card. The card is saved in FluidPay's vault and
 *    checked with a $1.00 authorization that is voided at once. Nothing else is charged.
 * 3. FluidPay recurring billing charges the saved card on the client's billing day, from
 *    the next one after setup: the subscription amount plus the client's card fee.
 * 4. Each FluidPay charge is recorded as that month's paid invoice (reconcile(), run by the
 *    FluidPay webhook and hourly by subscriptions:fluidpay-sync), so history, receipts and
 *    the Zoho CRM / Zoho Books sync work as for a link payment.
 * 5. A declined month emails that month's payment link. If FluidPay stops retrying (its
 *    subscription "failed"), auto-pay ends and monthly payment links resume.
 */
class SubscriptionAutopayService
{
    public const GATEWAY = 'fluidpay';

    public const VERIFY_AMOUNT_CENTS = 100;

    /** How far back a sync looks before the last successful one, for late webhooks. */
    private const SYNC_OVERLAP_DAYS = 3;

    public const NO_LONGER_OFFERED = 'Card auto-pay is no longer offered for this subscription. You will receive a payment link by email each month instead.';

    public const UNAVAILABLE_MESSAGE = 'Card setup is not available right now. Please contact the merchant.';

    public function __construct(
        private readonly FluidPayRecurringClient $fluidpay,
        private readonly FluidPayAdapter $adapter,
        private readonly RoutingEngine $routing,
    ) {}

    // ---- Setup link ---------------------------------------------------------------------------

    public function enabledFor(Client $client): bool
    {
        return (bool) $client->subscription_autopay_enabled;
    }

    public function setupUrl(Subscription $subscription): string
    {
        return url(route('subscription.setup.show', ['token' => $subscription->setup_token], false));
    }

    /**
     * Emails the customer their card setup link (creating it on first use). A link already
     * completed or a cancelled subscription is refused.
     */
    public function sendSetupLink(Subscription $subscription): string
    {
        if ($subscription->isCancelled() || $subscription->isAutopayActive()) {
            throw new SubscriptionException('This subscription does not need card setup.', 409);
        }

        if (! $subscription->setup_token || $subscription->setup_completed_at) {
            $subscription->forceFill([
                'setup_token'        => Str::random(48),
                'setup_completed_at' => null,
            ])->save();
        }

        $url    = $this->setupUrl($subscription);
        $client = $this->client($subscription);

        try {
            $config = EmailConfiguration::query()->where('client_id', $client->id)->first();
            Mail::to($subscription->customer_email)->send(new SubscriptionSetupMail($subscription, $client, $url, $this->terms($subscription), $config));

            $subscription->forceFill(['setup_sent_at' => now()])->save();
            $this->audit('SUBSCRIPTION_SETUP_LINK_SENT', $subscription, ['email' => $subscription->customer_email]);
        } catch (\Throwable $e) {
            // The link exists (copyable from the Subscriptions tab); a mail failure must not undo it.
            Log::error('Subscription setup link email failed', ['subscription_id' => $subscription->id, 'error' => $e->getMessage()]);
            $this->audit('SUBSCRIPTION_SETUP_LINK_FAILED', $subscription, ['error' => $e->getMessage()]);
        }

        return $url;
    }

    /** The open subscription behind a setup link, or null. */
    public function subscriptionForToken(string $token): ?Subscription
    {
        if (strlen($token) < 20) {
            return null;
        }

        return Subscription::query()->where('setup_token', $token)->first();
    }

    /**
     * The FluidPay card option this client pays through, as checkout would pick it:
     * routing rule credentials with the client's FluidPay Gateway Credentials on top.
     *
     * @return array{routing_rule_id: string, mid: string, credentials: array, hosted_fields: array}
     *
     * @throws RuntimeException when the client has no usable FluidPay card option
     */
    public function gateway(Subscription $subscription): array
    {
        $client  = $this->client($subscription);
        $paused  = array_map('strtolower', (array) ($client->paused_payment_gateways ?? []));
        $allowed = array_map('strtolower', (array) ($client->allowed_payment_gateways ?? []));

        if (in_array(self::GATEWAY, $paused, true) || ($allowed !== [] && ! in_array(self::GATEWAY, $allowed, true))) {
            throw new RuntimeException(self::UNAVAILABLE_MESSAGE);
        }

        $decision = $this->routing->candidates(new RoutingContext(
            'default',
            max(self::VERIFY_AMOUNT_CENTS, (int) $subscription->amount_cents),
            'CARD',
            'OPERATING',
            'subscription-'.$subscription->id,
            (string) ($subscription->currency ?: 'USD'),
            [],
        ))->first(fn ($d) => strtolower((string) $d->gateway) === self::GATEWAY);

        if (! $decision) {
            throw new RuntimeException(self::UNAVAILABLE_MESSAGE);
        }

        $clientCredentials = $client->gatewayCredentialsFor(self::GATEWAY, 'OPERATING');
        $credentials       = array_merge($decision->midCredentials, $clientCredentials);
        $mid               = (string) (($clientCredentials['mid_identifier'] ?? '') ?: $decision->mid);

        if (trim((string) $this->adapter->resolveCredentials($credentials)['api_key']) === '') {
            throw new RuntimeException(self::UNAVAILABLE_MESSAGE);
        }

        $hosted = $this->adapter->hostedFieldsConfig($mid, $credentials);

        return [
            'routing_rule_id' => (string) $decision->routingRuleId,
            'mid'             => $mid,
            'credentials'     => $credentials,
            'hosted_fields'   => ['fields' => $hosted->fields, 'metadata' => $hosted->metadata],
        ];
    }

    /** What the customer agrees to on the setup page (and sees in the email). */
    public function terms(Subscription $subscription): array
    {
        $client   = $this->client($subscription);
        $schedule = $this->schedule($subscription);
        $day      = $schedule['billing_day'];
        $first    = CarbonImmutable::parse($schedule['next_bill_date']);
        $merchant = $client->client_name ?: 'the merchant';

        return [
            'merchant_name'        => $merchant,
            'amount_cents'         => (int) $subscription->amount_cents,
            'monthly_amount_cents' => $schedule['amount_cents'],
            'monthly_fee_cents'    => $schedule['fee_cents'],
            'verify_amount_cents'  => self::VERIFY_AMOUNT_CENTS,
            'billing_day'          => $day,
            'billing_day_label'    => self::ordinal($day).($day >= 29 ? ' (or the last day of shorter months)' : ''),
            'first_charge_on'      => $first->toDateString(),
            'first_charge_label'   => $first->format('F j, Y'),
            'terms_document_name'  => $this->termsDocument($client)['name'] ?? null,
            'authorization'        => sprintf(
                'I authorize %s to save this card and charge it $%s on the %s of each month%s, starting %s, until I cancel my subscription. '
                .'I understand a $%s authorization will be placed now to verify the card and released right away.',
                $merchant,
                number_format($schedule['amount_cents'] / 100, 2),
                self::ordinal($day),
                $day >= 29 ? ' (the last day in shorter months)' : '',
                $first->format('F j, Y'),
                number_format(self::VERIFY_AMOUNT_CENTS / 100, 2),
            ),
        ];
    }

    /** @return array{path: string, name: string}|null the client's Terms and Conditions document */
    public function termsDocument(Client $client): ?array
    {
        $path = (string) $client->subscription_terms_path;

        if ($path === '' || ! Storage::disk('local')->exists($path)) {
            return null;
        }

        return ['path' => $path, 'name' => (string) ($client->subscription_terms_name ?: basename($path))];
    }

    /**
     * The setup page's submit: saves the card in FluidPay's vault, checks it with a $1.00
     * authorization (voided at once) and starts FluidPay's monthly charges from the next
     * billing day. All or nothing: on any failure the saved card is removed.
     *
     * @param  array  $payer  first_name, last_name, billing_address (address1, city, state, zip)
     *
     * @throws RuntimeException with a message for the customer
     */
    public function completeSetup(Subscription $subscription, string $token, array $payer, ?string $ip): Subscription
    {
        return Cache::lock('subscription-autopay:'.$subscription->id, 120)->block(30, function () use ($subscription, $token, $payer, $ip) {
            $subscription = $subscription->fresh();

            if ($subscription->isCancelled()) {
                throw new RuntimeException('This subscription has been cancelled.');
            }
            if ($subscription->setup_completed_at || $subscription->isAutopayActive()) {
                throw new RuntimeException('Your card is already set up for this subscription.');
            }

            $client = $this->client($subscription);

            // Auto-pay switched off for the client (setup link closed) while the page was open.
            if (! $this->enabledFor($client) || ! $subscription->setup_token) {
                throw new RuntimeException(self::NO_LONGER_OFFERED);
            }

            $gateway = $this->gateway($subscription);
            $terms   = $this->termsDocument($client);
            $setup   = $this->saveAndVerifyCard($subscription, $gateway['credentials'], $token, $payer);

            $schedule = $this->schedule($subscription);

            try {
                $created = $this->fluidpay->createSubscription($gateway['credentials'], $schedule + [
                    'description'       => 'SimpHub '.$subscription->reference_id,
                    'customer_id'       => $setup['customer_id'],
                    'payment_method_id' => $setup['payment_method_id'],
                ]);
            } catch (\Throwable $e) {
                $this->discard($gateway['credentials'], $setup);
                $this->audit('SUBSCRIPTION_AUTOPAY_START_FAILED', $subscription, ['error' => $e->getMessage()]);
                throw new RuntimeException('Your card was verified but monthly payments could not be set up. Nothing was charged. Please try again later.', 0, $e);
            }

            $subscription->forceFill([
                'status'                    => Subscription::STATUS_ACTIVE,
                'activated_at'              => $subscription->activated_at ?? now(),
                'next_billing_on'           => $schedule['next_bill_date'],
                'autopay_gateway'           => self::GATEWAY,
                'autopay_status'            => Subscription::AUTOPAY_ACTIVE,
                'autopay_routing_rule_id'   => $gateway['routing_rule_id'],
                'gateway_customer_id'       => $setup['customer_id'],
                'gateway_payment_method_id' => $setup['payment_method_id'],
                'gateway_subscription_id'   => (string) ($created['id'] ?? ''),
                'autopay_amount_cents'      => $schedule['amount_cents'],
                'autopay_fee_cents'         => $schedule['fee_cents'],
                'card_brand'                => $setup['card_brand'],
                'card_last4'                => $setup['card_last4'],
                'autopay_consented_at'      => now(),
                'autopay_consent_ip'        => $ip,
                'autopay_started_at'        => now(),
                'autopay_synced_at'         => now(),
                'autopay_last_error'        => null,
                'setup_completed_at'        => now(),
                'terms_agreed_at'           => now(),
                'terms_document_name'       => $terms['name'] ?? null,
                'terms_document_sha256'     => $terms ? hash('sha256', (string) Storage::disk('local')->get($terms['path'])) : null,
            ])->save();

            $this->audit('SUBSCRIPTION_AUTOPAY_STARTED', $subscription, [
                'gateway_subscription_id'     => $subscription->gateway_subscription_id,
                'amount_cents'                => $schedule['amount_cents'],
                'fee_cents'                   => $schedule['fee_cents'],
                'first_charge_on'             => $schedule['next_bill_date'],
                'card'                        => $subscription->cardLabel(),
                'verification_transaction_id' => $setup['verification_transaction_id'],
                'terms_document'              => $terms['name'] ?? null,
                'ip'                          => $ip,
            ]);

            return $subscription->fresh();
        });
    }

    /**
     * Vault + $1.00 check. On failure nothing stays saved.
     *
     * @return array{customer_id: string, payment_method_id: string, card_brand: ?string, card_last4: ?string, verification_transaction_id: string}
     */
    private function saveAndVerifyCard(Subscription $subscription, array $credentials, string $token, array $payer): array
    {
        try {
            $saved = $this->fluidpay->createCustomer($credentials, $token, [
                'description' => 'SimpHub '.$subscription->reference_id,
                'first_name'  => $payer['first_name'] ?? null,
                'last_name'   => $payer['last_name'] ?? null,
                'email'       => $subscription->customer_email,
                'address'     => (array) ($payer['billing_address'] ?? []),
            ]);
        } catch (\Throwable $e) {
            $this->audit('SUBSCRIPTION_AUTOPAY_CARD_NOT_SAVED', $subscription, ['error' => $e->getMessage()]);
            throw new RuntimeException('Your card could not be saved. Please check the card details and try again.', 0, $e);
        }

        try {
            $verification = $this->fluidpay->verifyCard($credentials, $saved['customer_id'], $saved['payment_method_id'], self::VERIFY_AMOUNT_CENTS);
        } catch (\Throwable $e) {
            $this->discard($credentials, $saved);
            $this->audit('SUBSCRIPTION_AUTOPAY_CARD_DECLINED', $subscription, ['error' => $e->getMessage()]);
            throw new RuntimeException(str_starts_with($e->getMessage(), 'Your card')
                ? $e->getMessage().' Please use another card.'
                : 'Your card could not be verified. Please try again or use another card.', 0, $e);
        }

        $this->audit('SUBSCRIPTION_AUTOPAY_CARD_VERIFIED', $subscription, [
            'card'                        => trim(($saved['card_brand'] ?? '').' '.($saved['card_last4'] ?? '')),
            'verification_transaction_id' => $verification,
        ]);

        return $saved + ['verification_transaction_id' => $verification];
    }

    /** Removes a card saved in FluidPay's vault when setup does not complete. */
    private function discard(array $credentials, array $setup): void
    {
        try {
            $this->fluidpay->deleteCustomer($credentials, (string) $setup['customer_id']);
        } catch (\Throwable $e) {
            Log::warning('FluidPay vault customer could not be removed', ['customer_id' => $setup['customer_id'] ?? null, 'error' => $e->getMessage()]);
        }
    }

    // ---- Changes from the CRM / settings ------------------------------------------------------

    /**
     * New monthly amount (before fee) at FluidPay. Throws SubscriptionException (502) if
     * FluidPay refuses, so the caller keeps the old amount.
     */
    public function changeAmount(Subscription $subscription, int $newAmountCents): void
    {
        $subscription->amount_cents = $newAmountCents; // not saved here; the caller saves on success

        $this->pushSchedule($subscription, quiet: false);
    }

    /**
     * Sends the current amount + fee, billing day and next date to FluidPay.
     * quiet: keep the error on the subscription instead of throwing.
     */
    public function pushSchedule(Subscription $subscription, bool $quiet): bool
    {
        try {
            $schedule = $this->schedule($subscription);

            $this->fluidpay->updateSubscription($this->credentials($subscription), (string) $subscription->gateway_subscription_id, $schedule + [
                'customer_id'       => $subscription->gateway_customer_id,
                'payment_method_id' => $subscription->gateway_payment_method_id,
            ]);
        } catch (\Throwable $e) {
            $this->audit('SUBSCRIPTION_AUTOPAY_UPDATE_FAILED', $subscription, ['error' => $e->getMessage()]);

            if (! $quiet) {
                throw new SubscriptionException('The saved-card schedule could not be updated at FluidPay. Nothing was changed; please try again.', 502);
            }

            Subscription::query()->whereKey($subscription->id)->update(['autopay_last_error' => mb_substr('Schedule update failed: '.$e->getMessage(), 0, 1000)]);

            return false;
        }

        Subscription::query()->whereKey($subscription->id)->update([
            'autopay_amount_cents' => $schedule['amount_cents'],
            'autopay_fee_cents'    => $schedule['fee_cents'],
            'autopay_last_error'   => null,
        ]);

        $this->audit('SUBSCRIPTION_AUTOPAY_UPDATED', $subscription, [
            'amount_cents'   => $schedule['amount_cents'],
            'fee_cents'      => $schedule['fee_cents'],
            'billing_day'    => $schedule['billing_day'],
            'next_bill_date' => $schedule['next_bill_date'],
        ]);

        return true;
    }

    /** Stops FluidPay charging. Throws SubscriptionException (502) if FluidPay can't be told. */
    public function cancel(Subscription $subscription): void
    {
        try {
            $this->fluidpay->setSubscriptionStatus($this->credentials($subscription), (string) $subscription->gateway_subscription_id, 'cancelled');
        } catch (\Throwable $e) {
            $this->audit('SUBSCRIPTION_AUTOPAY_CANCEL_FAILED', $subscription, ['error' => $e->getMessage()]);
            throw new SubscriptionException('The saved-card charges could not be stopped at FluidPay, so the subscription was not cancelled. Please try again.', 502);
        }

        $subscription->forceFill(['autopay_status' => Subscription::AUTOPAY_CANCELLED])->save();
        $this->audit('SUBSCRIPTION_AUTOPAY_CANCELLED', $subscription, ['gateway_subscription_id' => $subscription->gateway_subscription_id]);
    }

    // ---- Recording FluidPay's monthly charges -------------------------------------------------

    /**
     * Records every FluidPay charge on this subscription not yet in SimpHub, then mirrors
     * FluidPay's schedule (next date; "failed" ends auto-pay so links resume).
     *
     * @return array{approved: int, declined: int}
     */
    public function reconcile(Subscription $subscription): array
    {
        $counts = ['approved' => 0, 'declined' => 0];

        if (! $subscription->gateway_subscription_id) {
            return $counts;
        }

        return Cache::lock('subscription-autopay:'.$subscription->id, 120)->block(30, function () use ($subscription, $counts) {
            $subscription = $subscription->fresh();
            $credentials  = $this->credentials($subscription);
            $since        = ($subscription->autopay_synced_at ?? $subscription->autopay_started_at ?? now())
                ->copy()->subDays(self::SYNC_OVERLAP_DAYS);
            $syncStarted  = now();

            $charges = collect($this->fluidpay->customerTransactions($credentials, (string) $subscription->gateway_customer_id, $since))
                ->filter(fn (array $t) => ($t['subscription_id'] ?? '') === $subscription->gateway_subscription_id
                    && ($t['type'] ?? '') === 'sale')
                ->sortBy('created_at');

            foreach ($charges as $charge) {
                $result = FluidPayRecurringClient::approved($charge)
                    ? $this->recordApproved($subscription, $charge, $credentials)
                    : $this->recordDeclined($subscription, $charge);

                if ($result) {
                    $counts[$result]++;
                }
            }

            $this->mirrorSchedule($subscription->fresh(), $credentials);

            Subscription::query()->whereKey($subscription->id)->update(['autopay_synced_at' => $syncStarted]);

            return $counts;
        });
    }

    private function recordApproved(Subscription $subscription, array $charge, array $credentials): ?string
    {
        $chargeId = (string) ($charge['id'] ?? '');
        if ($chargeId === '' || in_array((string) ($charge['status'] ?? ''), ['voided', 'failed', 'unknown'], true)) {
            return null;
        }

        $transaction = DB::transaction(function () use ($subscription, $charge, $chargeId, $credentials) {
            if (Transaction::query()->where('gateway', self::GATEWAY)->where('gateway_txn_id', $chargeId)->exists()) {
                return null;
            }

            $locked = Subscription::query()->whereKey($subscription->id)->lockForUpdate()->first();
            [$invoice, $session] = app(SubscriptionService::class)->invoiceForPeriod($locked, self::periodOf($charge));

            $alreadyPaid = $invoice->status === 'PAID';
            $amount      = (int) ($charge['amount'] ?? 0);
            $fee         = $amount === (int) $locked->autopay_amount_cents
                ? (int) $locked->autopay_fee_cents
                : max(0, $amount - (int) $invoice->amount_cents);

            $transaction = Transaction::query()->create([
                'payment_session_id' => $session->id,
                'invoice_id'         => $invoice->id,
                'routing_rule_id'    => $locked->autopay_routing_rule_id,
                'gateway'            => self::GATEWAY,
                'mid'                => (string) (($credentials['mid_identifier'] ?? '') ?: ($credentials['__rule_mid'] ?? '')),
                'processor_id'       => ($charge['processor_id'] ?? '') ?: null,
                'gateway_txn_id'     => $chargeId,
                'gateway_token'      => (string) $locked->gateway_customer_id,
                'status'             => 'CAPTURED',
                'transaction_type'   => 'debit',
                'fund_type'          => $invoice->fund_type ?: 'OPERATING',
                'amount_cents'       => $amount,
                'fee_cents'          => min($fee, $amount),
                'currency'           => strtoupper((string) ($charge['currency'] ?? $invoice->currency ?: 'USD')),
                'gateway_response'   => self::cardSafe($charge),
                'cardholder_first_name' => data_get($charge, 'billing_address.first_name') ?: null,
                'cardholder_last_name'  => data_get($charge, 'billing_address.last_name') ?: null,
            ]);

            if ($alreadyPaid) {
                // The customer had already paid this month another way: keep the charge on
                // record for the merchant to refund, without a second "paid" sync or receipt.
                $this->audit('SUBSCRIPTION_AUTOPAY_DUPLICATE_CHARGE', $locked, [
                    'invoice_id' => $invoice->id, 'transaction_id' => $transaction->id, 'gateway_txn_id' => $chargeId,
                ]);

                return null;
            }

            $invoice->forceFill([
                'status'          => 'PAID',
                'pms_sync_status' => 'SYNCED',
                'metadata'        => array_merge((array) $invoice->metadata, ['paid_by_autopay' => true]),
            ])->save();
            $session->forceFill(['status' => 'COMPLETED', 'completed_at' => now()])->save();
            PaymentLinkClosure::close($session, PaymentLinkClosure::PAID_VIA_SIMPHUB);

            AuditLogger::log('PAYMENT_APPROVED', 'transaction', $transaction->id, [
                'source'          => 'fluidpay_recurring',
                'subscription_id' => $locked->id,
                'invoice_id'      => $invoice->id,
                'gateway_txn_id'  => $chargeId,
                'amount_cents'    => $amount,
            ]);

            return $transaction;
        });

        if (! $transaction) {
            return null;
        }

        // After commit: receipts, Zoho CRM / Books sync.
        event(new PaymentApproved((string) $transaction->id, [
            'invoice_id'         => $transaction->invoice_id,
            'payment_session_id' => $transaction->payment_session_id,
        ]));

        return 'approved';
    }

    private function recordDeclined(Subscription $subscription, array $charge): ?string
    {
        $chargeId = (string) ($charge['id'] ?? '');
        if ($chargeId === '') {
            return null;
        }

        $result = DB::transaction(function () use ($subscription, $charge, $chargeId) {
            $locked = Subscription::query()->whereKey($subscription->id)->lockForUpdate()->first();
            [$invoice, $session] = app(SubscriptionService::class)->invoiceForPeriod($locked, self::periodOf($charge));

            $declines = (array) data_get($invoice->metadata, 'autopay_declines', []);
            if ($invoice->status === 'PAID' || collect($declines)->contains('id', $chargeId)) {
                return null;
            }

            $declines[] = ['id' => $chargeId, 'at' => (string) ($charge['created_at'] ?? now()->toIso8601String()), 'response' => (string) ($charge['response'] ?? '')];
            $invoice->forceFill(['metadata' => array_merge((array) $invoice->metadata, ['autopay_declines' => $declines])])->save();

            $this->audit('SUBSCRIPTION_AUTOPAY_DECLINED', $locked, [
                'invoice_id' => $invoice->id, 'gateway_txn_id' => $chargeId, 'response' => $charge['response'] ?? null,
            ]);

            return [$invoice, $session, $locked];
        });

        if (! $result) {
            return null;
        }

        // The customer can still pay this month with any card from the usual link.
        [$invoice, $session, $locked] = $result;
        app(SubscriptionService::class)->sendPeriodLink($invoice, $session, $locked);

        return 'declined';
    }

    /** Copies FluidPay's next date; a FluidPay subscription that stopped ends auto-pay. */
    private function mirrorSchedule(Subscription $subscription, array $credentials): void
    {
        $remote = $this->fluidpay->getSubscription($credentials, (string) $subscription->gateway_subscription_id);
        $status = (string) ($remote['status'] ?? '');
        $next   = (string) ($remote['next_bill_date'] ?? '');

        $updates = [];
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $next)) {
            $updates['next_billing_on'] = $next;
        }

        if (in_array($status, ['failed', 'cancelled', 'completed'], true) && $subscription->isAutopayActive()) {
            $updates['autopay_status']     = Subscription::AUTOPAY_FAILED;
            $updates['autopay_last_error'] = "FluidPay stopped charging the card (status: {$status}). Monthly payment links resume.";
            // Links resume from the next billing date not already charged.
            $updates['next_billing_on']    = $next !== '' && $next >= today()->toDateString()
                ? $next
                : self::nextBillingDate($this->client($subscription)->subscriptionBillingDay())->toDateString();

            $this->audit('SUBSCRIPTION_AUTOPAY_STOPPED', $subscription, ['fluidpay_status' => $status]);
        }

        if ($updates) {
            Subscription::query()->whereKey($subscription->id)->update($updates);
        }
    }

    // ---- Shared ---------------------------------------------------------------------------------

    /** The first billing day strictly after $today: this month's if still ahead, else next month's. */
    public static function nextBillingDate(int $day, ?CarbonImmutable $today = null): CarbonImmutable
    {
        $today     = ($today ?? CarbonImmutable::today())->startOfDay();
        $thisMonth = SubscriptionService::billingDate($today, $day);

        return $thisMonth->isAfter($today)
            ? $thisMonth
            : SubscriptionService::billingDate($today->startOfMonth()->addMonthNoOverflow(), $day);
    }

    /**
     * Amount + card fee, billing day and next charge date, as sent to FluidPay.
     *
     * @return array{amount_cents: int, fee_cents: int, billing_day: int, next_bill_date: string}
     */
    private function schedule(Subscription $subscription): array
    {
        $client = $this->client($subscription);
        $day    = $client->subscriptionBillingDay();
        $fee    = $this->feeFor($client, (int) $subscription->amount_cents);
        $next   = $subscription->next_billing_on ? CarbonImmutable::parse($subscription->next_billing_on) : null;

        // Before setup there is no date yet; FluidPay only takes future dates.
        if (! $next || ! $next->isAfter(CarbonImmutable::today())) {
            $next = self::nextBillingDate($day);
        }

        return [
            'amount_cents'   => (int) $subscription->amount_cents + $fee,
            'fee_cents'      => $fee,
            'billing_day'    => $day,
            'next_bill_date' => $next->toDateString(),
        ];
    }

    /** The client's card fee on $amountCents, exactly as the payment page charges it. */
    public function feeFor(Client $client, int $amountCents): int
    {
        // Never saved: only carries what the fee rules read (PMS and fund type).
        $invoice = (new Invoice)->forceFill(['pms_source' => SubscriptionService::PMS_SOURCE, 'fund_type' => 'OPERATING', 'amount_cents' => $amountCents]);

        return app(PaymentCheckoutService::class)->cardPresentFeeCents($invoice, $client, $amountCents);
    }

    /**
     * The FluidPay credentials setup used: its routing rule's credentials with the
     * client's own FluidPay Gateway Credentials on top (as checkout merges them).
     */
    public function credentials(Subscription $subscription): array
    {
        $rule = $subscription->autopay_routing_rule_id ? RoutingRule::query()->find($subscription->autopay_routing_rule_id) : null;

        try {
            $ruleCredentials = (array) ($rule?->mid_credentials ?? []);
        } catch (\Throwable) {
            $ruleCredentials = [];
        }

        $clientCredentials = $this->client($subscription)->gatewayCredentialsFor(self::GATEWAY, 'OPERATING');

        return array_merge($ruleCredentials, $clientCredentials, ['__rule_mid' => (string) ($rule?->mid ?? '')]);
    }

    private function client(Subscription $subscription): Client
    {
        return Client::query()->where('pms_client_id', $subscription->pms_client_id)->firstOrFail();
    }

    /** The month a FluidPay charge pays for: its date in UTC, when FluidPay runs the schedule. */
    private static function periodOf(array $charge): CarbonImmutable
    {
        return CarbonImmutable::parse((string) ($charge['created_at'] ?? 'now'))->utc()->startOfMonth();
    }

    /** What is kept of FluidPay's charge: no card number beyond what a receipt shows. */
    private static function cardSafe(array $charge): array
    {
        return [
            'id'                 => $charge['id'] ?? null,
            'type'               => $charge['type'] ?? null,
            'status'             => $charge['status'] ?? null,
            'response'           => $charge['response'] ?? null,
            'response_code'      => $charge['response_code'] ?? null,
            'amount'             => $charge['amount'] ?? null,
            'transaction_source' => $charge['transaction_source'] ?? null,
            'subscription_id'    => $charge['subscription_id'] ?? null,
            'customer_id'        => $charge['customer_id'] ?? null,
            'created_at'         => $charge['created_at'] ?? null,
            'card'               => array_filter([
                'card_type'   => data_get($charge, 'response_body.card.card_type'),
                'last_four'   => data_get($charge, 'response_body.card.last_four'),
                'auth_code'   => data_get($charge, 'response_body.card.auth_code'),
            ]),
        ];
    }

    private function audit(string $action, Subscription $subscription, array $detail = []): void
    {
        AuditLogger::log($action, 'subscription', (string) $subscription->id, [
            'pms_client_id' => $subscription->pms_client_id,
            'reference_id'  => $subscription->reference_id,
        ] + $detail);
    }

    public static function ordinal(int $n): string
    {
        return $n.(in_array($n % 100, [11, 12, 13], true) ? 'th' : (['th', 'st', 'nd', 'rd'][$n % 10] ?? 'th'));
    }
}
