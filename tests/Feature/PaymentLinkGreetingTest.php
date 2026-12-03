<?php

namespace Tests\Feature;

use Tests\TestCase;

/** The payment link email greets the customer once, whether or not the firm's template does. */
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

    public function test_a_greeting_without_the_name_also_counts(): void
    {
        $this->assertStringNotContainsString('<strong>Cabo Q</strong>,', $this->render('Dear client, your invoice is ready.'));
    }

    public function test_without_a_greeting_in_the_header_the_built_in_one_stays(): void
    {
        $this->assertStringContainsString('Hello <strong>Cabo Q</strong>,', $this->render('Thank you for your business.'));
        $this->assertStringContainsString('Hello <strong>Cabo Q</strong>,', $this->render(null));
    }
}
