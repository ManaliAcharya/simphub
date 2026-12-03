<?php

namespace Tests\Feature;

use Modules\Billing\Models\Invoice;
use Modules\Billing\Models\Transaction;
use Modules\Payment\Mail\PaymentConfirmationMail;
use Tests\TestCase;

/** ACH confirmations reassure the customer: same wording on the checkout screen and in the email. */
class AchConfirmationWordingTest extends TestCase
{
    private function mailFor(string $gateway): string
    {
        $invoice = (new Invoice)->forceFill([
            'invoice_number' => '01791', 'currency' => 'USD', 'amount_cents' => 500, 'customer' => ['name' => 'Cabo Q'],
        ]);
        $transaction = (new Transaction)->forceFill([
            'gateway' => $gateway, 'gateway_txn_id' => 'T26120218', 'amount_cents' => 500, 'fee_cents' => 0,
        ]);

        return (new PaymentConfirmationMail($transaction, $invoice))->render();
    }

    public function test_an_ach_confirmation_email_uses_the_reassuring_wording(): void
    {
        $html = $this->mailFor('paya');

        $this->assertStringContainsString('Your bank transfer was submitted successfully.', $html);
        $this->assertStringContainsString(e(PaymentConfirmationMail::ACH_NOTICE), $html);
        $this->assertStringNotContainsString('settle', $html);
    }

    public function test_a_card_confirmation_email_has_no_ach_wording(): void
    {
        $html = $this->mailFor('fluidpay');

        $this->assertStringNotContainsString('bank transfer was submitted', $html);
        $this->assertStringNotContainsString('withdrawn from your bank account', $html);
    }

    public function test_the_checkout_screen_uses_the_same_wording_and_a_checkmark(): void
    {
        $source = file_get_contents(base_path('app/Modules/Payment/resources/views/checkout.blade.php'));

        $this->assertStringContainsString('PaymentConfirmationMail::ACH_SUBTITLE', $source);
        $this->assertStringContainsString('PaymentConfirmationMail::ACH_NOTICE', $source);
        $this->assertStringNotContainsString('pending settlement', $source);
        $this->assertStringNotContainsString('&#9203;', $source, 'no hourglass');
    }
}
