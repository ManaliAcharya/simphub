<?php

namespace Modules\Outbound\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Modules\Outbound\Adapters\FluidPayAdapter;
use RuntimeException;

/**
 * FluidPay customer vault + recurring billing, for subscription card auto-pay.
 *
 * Every call takes the same $credentials array checkout charges with (routing rule
 * credentials merged with the client's FluidPay Gateway Credentials). Request and
 * response shapes were checked against the FluidPay sandbox on 2026-12-31.
 * Card numbers never pass through here: the card arrives as a tokenizer token.
 */
class FluidPayRecurringClient
{
    public function __construct(
        private readonly FluidPayAdapter $adapter,
    ) {}

    /**
     * Saves the card behind a tokenizer token as a FluidPay vault customer.
     *
     * @return array{customer_id: string, payment_method_id: string, card_brand: ?string, card_last4: ?string}
     */
    public function createCustomer(array $credentials, string $token, array $customer): array
    {
        $address = (array) ($customer['address'] ?? []);

        $data = $this->send($credentials, 'post', '/api/vault/customer', [
            'description'     => mb_substr((string) ($customer['description'] ?? 'SimpHub subscription'), 0, 100),
            'default_payment' => ['token' => $token],
            'default_billing_address' => array_filter([
                'first_name'  => $customer['first_name'] ?? null,
                'last_name'   => $customer['last_name'] ?? null,
                'email'       => $customer['email'] ?? null,
                'line_1'      => $address['address1'] ?? null,
                'city'        => $address['city'] ?? null,
                'state'       => $address['state'] ?? null,
                'postal_code' => $address['zip'] ?? null,
                // FluidPay rejects a postal code without a country.
                'country'     => ! empty($address['zip']) ? 'US' : null,
            ], fn ($v) => $v !== null && $v !== ''),
        ], 'vault_create');

        $customerId = (string) ($data['id'] ?? '');
        $defaults   = (array) data_get($data, 'data.customer.defaults', []);
        $methodId   = (string) ($defaults['payment_method_id'] ?? '');

        if ($customerId === '' || $methodId === '') {
            throw new RuntimeException('FluidPay did not return the saved card.');
        }

        $card = collect((array) data_get($data, 'data.customer.payments.cards', []))
            ->first(fn ($c) => ($c['id'] ?? null) === $methodId) ?? [];

        return [
            'customer_id'       => $customerId,
            'payment_method_id' => $methodId,
            'card_brand'        => ($card['card_type'] ?? '') !== '' ? (string) $card['card_type'] : null,
            'card_last4'        => ($card['masked_number'] ?? '') !== '' ? substr((string) $card['masked_number'], -4) : null,
        ];
    }

    public function deleteCustomer(array $credentials, string $customerId): void
    {
        $this->send($credentials, 'delete', '/api/vault/'.rawurlencode($customerId), null, 'vault_delete');
    }

    /**
     * Authorizes $amountCents on a saved card, then voids it, so the card is checked
     * without charging. Returns the authorization's transaction id.
     *
     * @throws RuntimeException with the decline reason when the card is not approved
     */
    public function verifyCard(array $credentials, string $customerId, string $paymentMethodId, int $amountCents = 100): string
    {
        $data = $this->send($credentials, 'post', '/api/transaction', $this->withProcessor($credentials, [
            'type'                        => 'authorize',
            'amount'                      => $amountCents,
            'payment_method'              => ['customer' => [
                'id'                  => $customerId,
                'payment_method_type' => 'card',
                'payment_method_id'   => $paymentMethodId,
            ]],
            'initiated_by'                => 'customer',
            'card_on_file_indicator'      => 'R',
            'stored_credential_indicator' => 'stored',
            'billing_method'              => 'initial_recurring',
        ]), 'verify_card');

        $transactionId = (string) ($data['id'] ?? '');

        if (! self::approved($data)) {
            throw new RuntimeException('Your card could not be verified: '.((string) ($data['response'] ?? '') ?: 'declined').'.');
        }

        try {
            $this->send($credentials, 'post', '/api/transaction/'.rawurlencode($transactionId).'/void', [], 'verify_void');
        } catch (\Throwable $e) {
            // Never captured either way: an unvoided authorization only holds until the issuer releases it.
            Log::warning('FluidPay $1 verification could not be voided', ['transaction_id' => $transactionId, 'error' => $e->getMessage()]);
        }

        return $transactionId;
    }

    /**
     * Starts FluidPay recurring billing: $amountCents every month on $billingDay,
     * first charge on $firstBillDate (Y-m-d), until cancelled.
     *
     * @return array<string, mixed> FluidPay's subscription
     */
    public function createSubscription(array $credentials, array $params): array
    {
        return $this->send($credentials, 'post', '/api/recurring/subscription', $this->subscriptionBody($credentials, $params), 'subscription_create');
    }

    /** Replaces the amount / billing day / next date. FluidPay expects the whole schedule. */
    public function updateSubscription(array $credentials, string $subscriptionId, array $params): array
    {
        return $this->send($credentials, 'post', '/api/recurring/subscription/'.rawurlencode($subscriptionId), $this->subscriptionBody($credentials, $params), 'subscription_update');
    }

    public function getSubscription(array $credentials, string $subscriptionId): array
    {
        return $this->send($credentials, 'get', '/api/recurring/subscription/'.rawurlencode($subscriptionId), null, 'subscription_get');
    }

    /** $status: active | paused | cancelled. */
    public function setSubscriptionStatus(array $credentials, string $subscriptionId, string $status): array
    {
        return $this->send($credentials, 'get', '/api/recurring/subscription/'.rawurlencode($subscriptionId).'/status/'.rawurlencode($status), null, 'subscription_status');
    }

    /**
     * Every transaction on a vault customer since $since (newest pages included).
     *
     * @return list<array<string, mixed>>
     */
    public function customerTransactions(array $credentials, string $customerId, \DateTimeInterface $since): array
    {
        $rows   = [];
        $offset = 0;

        do {
            ['api_key' => $apiKey, 'base_url' => $baseUrl] = $this->adapter->resolveCredentials($credentials);

            $response = Http::withHeaders(['Authorization' => $apiKey])->timeout(30)
                ->post("{$baseUrl}/api/transaction/search", [
                    'customer_id' => ['operator' => '=', 'value' => $customerId],
                    'created_at'  => [
                        'start_date' => \Carbon\CarbonImmutable::instance($since)->utc()->format('Y-m-d\TH:i:s\Z'),
                        'end_date'   => now()->utc()->addDay()->format('Y-m-d\TH:i:s\Z'),
                    ],
                    'limit'  => 100,
                    'offset' => $offset,
                ]);

            $json = (array) $response->json();
            if (! $response->successful() || ($json['status'] ?? '') !== 'success') {
                throw new RuntimeException('FluidPay transaction search failed: '.($json['msg'] ?? 'HTTP '.$response->status()));
            }

            $page   = (array) ($json['data'] ?? []);
            $rows   = array_merge($rows, $page);
            $offset += 100;
        } while (count($page) === 100 && $offset < 1000);

        return $rows;
    }

    /** FluidPay response codes 100–199 are approvals. */
    public static function approved(array $transaction): bool
    {
        $code = (int) ($transaction['response_code'] ?? 0);

        return $code >= 100 && $code <= 199;
    }

    /** FluidPay's day codes: 1–28 as is; "0" is the last day of the month (used for the 31st). */
    public static function billingDayCode(int $day): string
    {
        return $day >= 31 ? '0' : (string) max(1, $day);
    }

    private function subscriptionBody(array $credentials, array $params): array
    {
        return $this->withProcessor($credentials, array_filter([
            'description'            => isset($params['description']) ? mb_substr((string) $params['description'], 0, 100) : null,
            'customer'               => [
                'id'                  => (string) $params['customer_id'],
                'payment_method_type' => 'card',
                'payment_method_id'   => (string) $params['payment_method_id'],
            ],
            'amount'                 => (int) $params['amount_cents'],
            'billing_cycle_interval' => 1,
            'billing_frequency'      => 'monthly',
            'billing_days'           => self::billingDayCode((int) $params['billing_day']),
            'duration'               => 0,
            'next_bill_date'         => (string) $params['next_bill_date'],
        ], fn ($v) => $v !== null));
    }

    /** Multi-MID FluidPay accounts need processor_id, as in FluidPayAdapter::charge(). */
    private function withProcessor(array $credentials, array $body): array
    {
        $processorId = trim((string) ($credentials['processor_id'] ?? ''));

        return $processorId !== '' ? $body + ['processor_id' => $processorId] : $body;
    }

    /** @return array<string, mixed> the response's "data" */
    private function send(array $credentials, string $method, string $path, ?array $body, string $operation): array
    {
        ['api_key' => $apiKey, 'base_url' => $baseUrl, 'is_production' => $isProduction] = $this->adapter->resolveCredentials($credentials);

        if ($apiKey === '') {
            throw new RuntimeException('FluidPay API key is not configured.');
        }

        $startedAt = microtime(true);

        try {
            $request  = Http::withHeaders(['Authorization' => $apiKey])->timeout(45);
            $response = $body === null ? $request->{$method}($baseUrl.$path) : $request->{$method}($baseUrl.$path, $body);
        } catch (ConnectionException $e) {
            Log::error('FluidPay recurring call could not connect', ['operation' => $operation, 'error' => $e->getMessage()]);
            throw new RuntimeException('FluidPay could not be reached. Please try again.', 0, $e);
        }

        $json = (array) $response->json();

        Log::info('FluidPay recurring call', [
            'operation'      => $operation,
            'environment'    => $isProduction ? 'production' : 'sandbox',
            'http_status'    => $response->status(),
            'status'         => $json['status'] ?? null,
            'msg'            => $json['msg'] ?? null,
            'id'             => data_get($json, 'data.id'),
            'response_code'  => data_get($json, 'data.response_code'),
            'correlation_id' => $response->header('x-correlation-id') ?: null,
            'elapsed_ms'     => (int) ((microtime(true) - $startedAt) * 1000),
        ]);

        if (! $response->successful() || ($json['status'] ?? '') !== 'success') {
            throw new RuntimeException('FluidPay '.str_replace('_', ' ', $operation).' failed: '.((string) ($json['msg'] ?? '') ?: 'HTTP '.$response->status()));
        }

        return (array) ($json['data'] ?? []);
    }
}
