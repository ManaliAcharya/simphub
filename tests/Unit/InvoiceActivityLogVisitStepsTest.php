<?php

namespace Tests\Unit;

use Modules\Payment\Services\InvoiceActivityLog;
use PHPUnit\Framework\TestCase;

/**
 * Invoice #01790 (RR Law, 2026-12-01): every ACH visit logged "Payment form could not load"
 * because Paya's hosted form isn't set up. That row is no longer written (see
 * PayaHostedFormFlagTest), but rows already written keep showing: history never drops entries.
 */
class InvoiceActivityLogVisitStepsTest extends TestCase
{
    private function visit(array $events): array
    {
        $log    = new InvoiceActivityLog();
        $method = new \ReflectionMethod($log, 'addVisitStep');
        $method->setAccessible(true);

        $visit = ['visit' => true, 'actor' => 'payer', 'steps' => [], 'tone' => 'neutral', 'opened' => false];

        foreach ($events as [$event, $payload]) {
            $method->invokeArgs($log, [&$visit, $event, $payload, 'payer']);
        }

        return $visit;
    }

    public function test_paya_form_rows_already_written_still_show_as_before(): void
    {
        $visit = $this->visit([
            ['CHECKOUT_PAGE_OPENED', []],
            ['PAYA_FORM_UNAVAILABLE', ['message' => 'PAYA_DEVELOPER_ID is not configured. Please add it to your .env file.']],
            ['CHECKOUT_CASH_OPTION_SELECTED', []],
        ]);

        $this->assertSame(['Payment form could not load', 'Chose to pay by cash or check'], $visit['steps']);
        $this->assertSame('danger', $visit['tone']);
    }

    public function test_a_rejected_billing_field_is_named_in_the_history(): void
    {
        $visit = $this->visit([
            ['BILLING_DETAILS_REJECTED', ['invalid_fields' => ['billing_address.state'], 'state_received' => 'Fla']],
            ['PAYMENT_ATTEMPT_FAILED', ['stage' => 'validation', 'invalid_fields' => ['billing_address.zip', 'token']]],
        ]);

        $this->assertSame([
            'Billing details needed correcting: state ("Fla")',
            'Payment form had missing or invalid fields: ZIP code',
        ], $visit['steps']);
    }

    public function test_older_validation_rows_without_field_names_show_as_before(): void
    {
        $visit = $this->visit([
            ['PAYMENT_ATTEMPT_FAILED', ['stage' => 'validation']],
        ]);

        $this->assertSame(['Payment form had missing or invalid fields'], $visit['steps']);
    }

    public function test_a_card_form_that_failed_to_load_is_still_reported(): void
    {
        $visit = $this->visit([
            ['CHECKOUT_PAYMENT_FORM_UNAVAILABLE', ['reason' => 'script_load_failed']],
        ]);

        $this->assertSame(['Payment form could not load'], $visit['steps']);
        $this->assertSame('danger', $visit['tone']);
    }

    private function gatewayError(array $payload): ?array
    {
        $method = new \ReflectionMethod(InvoiceActivityLog::class, 'gatewayError');
        $method->setAccessible(true);

        return $method->invoke(null, $payload);
    }

    public function test_a_rejected_gateway_login_is_explained_to_the_merchant(): void
    {
        $entry = $this->gatewayError([
            'gateway' => 'paya',
            'message' => "Paya certification terminal settings failed: User 'firm@example.com' was not authenticated.",
        ]);

        $this->assertSame("Paya rejected the firm's login, so the payment could not go through", $entry['title']);
        $this->assertStringContainsString('Gateway Credentials', $entry['detail']);
        $this->assertStringNotContainsString('firm@example.com', $entry['title'].$entry['detail']);
        $this->assertSame('danger', $entry['tone']);
    }

    public function test_other_raw_gateway_errors_stay_hidden(): void
    {
        $this->assertNull($this->gatewayError(['gateway' => 'paya', 'message' => 'SOAP-ERROR: Parsing WSDL at https://example.test']));
    }

    public function test_the_failed_ach_payment_is_still_reported(): void
    {
        $visit = $this->visit([
            ['PAYA_FORM_UNAVAILABLE', ['message' => 'PAYA_DEVELOPER_ID is not configured. Please add it to your .env file.']],
            ['PAYMENT_SUBMITTED', ['payment_method' => 'ACH']],
            ['PAYMENT_ATTEMPT_FAILED', ['stage' => 'processing', 'message' => 'Payment could not be processed. Please try again or contact the firm.']],
        ]);

        $this->assertSame([
            'Payment form could not load',
            'Submitted a payment',
            'Payment failed: Payment could not be processed. Please try again or contact the firm.',
        ], $visit['steps']);
        $this->assertSame('danger', $visit['tone']);
    }
}
