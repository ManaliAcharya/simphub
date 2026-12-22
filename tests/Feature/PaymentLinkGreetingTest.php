<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The payment link email greets the customer only when the firm has no header of its own:
 * a firm's header is shown exactly as written, with or without a greeting.
 */
class PaymentLinkGreetingTest extends TestCase
{
    private function render(?string $bodyHeader): string
    {
        return view('payment::emails.payment-link', [
            'invoice'      => (object) ['invoice_number' => '01791', 'external_invoice_id' => 'x', 'currency' => 'USD', 'amount_cents' => 500],
            'paymentUrl'   => 'https://pay.test/p/abc',
            'customerName' => 'Cabo Q',
            'bodyHeader'   => $bodyHeader,
            'merchantName' => 'Firm',
        ])->render();
    }

    public function test_a_template_header_that_greets_replaces_the_built_in_greeting(): void
    {
        $html = $this->render("Hello Cabo Q,\n\nThank you for choosing us.");

        $this->assertSame(1, substr_count($html, 'Hello'));
        $this->assertStringNotContainsString('Hello <strong>Cabo Q</strong>', $html);
    }

    public function test_a_header_without_a_greeting_gets_no_built_in_greeting(): void
    {
        $html = $this->render('We appreciate your business. Please find your invoice details here.');

        $this->assertStringNotContainsString('Hello <strong>Cabo Q</strong>', $html);
        $this->assertStringNotContainsString('Cabo Q', $html, 'The firm removed the name on purpose.');
    }

    public function test_with_no_header_at_all_the_built_in_greeting_stays(): void
    {
        $this->assertStringContainsString('Hello <strong>Cabo Q</strong>,', $this->render(null));
        $this->assertStringContainsString('Hello <strong>Cabo Q</strong>,', $this->render("  \n "));
    }
}
