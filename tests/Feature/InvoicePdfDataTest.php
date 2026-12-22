<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Modules\Billing\Models\Invoice;
use Modules\Payment\Services\InvoicePdfService;
use ReflectionMethod;
use Tests\TestCase;

class InvoicePdfDataTest extends TestCase
{
    private function invokePdf(string $method, Invoice $invoice): mixed
    {
        $reflection = new ReflectionMethod(InvoicePdfService::class, $method);

        return $reflection->invoke(app(InvoicePdfService::class), $invoice);
    }

    private function qbInvoice(array $qbInvoice, array $attributes = []): Invoice
    {
        return (new Invoice)->forceFill([
            'pms_source'     => 'quickbooks',
            'invoice_number' => '1051',
            'amount_cents'   => 300,
            'raw_payload'    => ['invoice' => ['Invoice' => $qbInvoice]],
        ] + $attributes);
    }

    private function salesLine(string $item, string $description, float $qty, float $rate): array
    {
        return [
            'DetailType'          => 'SalesItemLineDetail',
            'Amount'              => $qty * $rate,
            'Description'         => $description,
            'SalesItemLineDetail' => ['ItemRef' => ['name' => $item], 'Qty' => $qty, 'UnitPrice' => $rate],
        ];
    }

    public function test_quickbooks_items_are_listed(): void
    {
        $items = $this->invokePdf('resolveLineItems', $this->qbInvoice(['Line' => [
            $this->salesLine('Pool cleaning', 'Weekly service', 2, 1.5),
            ['DetailType' => 'SubTotalLineDetail', 'Amount' => 3],
        ]]));

        $this->assertCount(1, $items);
        $this->assertSame('Pool cleaning', $items[0]['productOrService']);
        $this->assertSame('Weekly service', $items[0]['description']);
        $this->assertSame(2.0, $items[0]['qty']);
    }

    public function test_quickbooks_bundle_lists_its_items(): void
    {
        $items = $this->invokePdf('resolveLineItems', $this->qbInvoice(['Line' => [
            [
                'DetailType'      => 'GroupLineDetail',
                'Amount'          => 3,
                'GroupLineDetail' => ['GroupItemRef' => ['name' => 'Starter bundle'], 'Line' => [
                    $this->salesLine('Setup', 'One-time setup', 1, 2),
                    $this->salesLine('Support', 'First month', 1, 1),
                ]],
            ],
            ['DetailType' => 'SubTotalLineDetail', 'Amount' => 3],
        ]]));

        $this->assertSame(['Setup', 'Support'], array_column($items, 'productOrService'));
        $this->assertNotSame('Invoice #1051', $items[0]['description']);
    }

    public function test_invoice_date_comes_from_quickbooks_not_from_when_simphub_received_it(): void
    {
        $invoice = $this->qbInvoice(['TxnDate' => '2026-10-22', 'DueDate' => '2026-10-22'], [
            'created_at' => Carbon::parse('2026-10-23 09:00:00'),
        ]);

        $this->assertSame('October 22, 2026', $this->invokePdf('resolveIssueDate', $invoice));
    }

    public function test_invoice_date_falls_back_to_when_simphub_received_it(): void
    {
        $invoice = $this->qbInvoice([], ['created_at' => Carbon::parse('2026-10-23 09:00:00')]);

        $this->assertSame('October 23, 2026', $this->invokePdf('resolveIssueDate', $invoice));
    }

    // NorthStar #1059 (2026-12-18): the PDF showed "Consultations:Consultation Services",
    // QuickBooks shows the item without its category.
    public function test_an_item_inside_a_category_shows_only_the_item_name(): void
    {
        $items = $this->invokePdf('resolveLineItems', $this->qbInvoice(['Line' => [
            $this->salesLine('Consultations:Consultation Services', 'Consultation - Flat Fee', 1, 1),
            $this->salesLine('Services:Hourly:Design', 'Two levels deep', 1, 2),
        ]]));

        $this->assertSame(['Consultation Services', 'Design'], array_column($items, 'productOrService'));
    }

    // NorthStar #1059: shipping is off in QuickBooks, so the invoice has no ShipAddr, but the
    // customer's on-file ship address used to fill a Ship To column anyway.
    public function test_no_ship_to_when_the_invoice_has_none_even_if_the_customer_does(): void
    {
        $invoice = $this->qbInvoice([]);
        $invoice->raw_payload = $invoice->raw_payload + ['customer' => ['Customer' => [
            'ShipAddr' => ['Line1' => '123 fake st', 'City' => 'Fort Lauderdale', 'CountrySubDivisionCode' => 'Florida', 'PostalCode' => '33322'],
        ]]];

        $this->assertSame([], $this->invokePdf('resolveShippingAddress', $invoice));
    }

    public function test_ship_to_shows_when_the_invoice_has_one(): void
    {
        $invoice = $this->qbInvoice(['ShipAddr' => ['Line1' => '9 Dock Rd']]);
        $invoice->raw_payload = $invoice->raw_payload + ['customer' => ['Customer' => [
            'ShipAddr' => ['City' => 'Miami', 'CountrySubDivisionCode' => 'FL', 'PostalCode' => '33101'],
        ]]];

        $this->assertSame(['9 Dock Rd', 'Miami, FL 33101'], $this->invokePdf('resolveShippingAddress', $invoice));
    }

    /** resolveShippingAddress with QuickBooks' Preferences stood in for $allowShipping. */
    private function shipToWithPreference(bool $allowShipping): array
    {
        $invoice = $this->qbInvoice(
            ['ShipAddr' => ['Line1' => '123 fake st', 'City' => 'Fort Lauderdale', 'CountrySubDivisionCode' => 'Florida', 'PostalCode' => '33322']],
            ['pms_client_id' => 'client-1'],
        );

        $service = app(InvoicePdfService::class);
        (new \ReflectionProperty(InvoicePdfService::class, 'qbPreferences'))
            ->setValue($service, ['client-1' => ['Preferences' => ['SalesFormsPrefs' => ['AllowShipping' => $allowShipping]]]]);

        return (new ReflectionMethod(InvoicePdfService::class, 'resolveShippingAddress'))->invoke($service, $invoice);
    }

    // NorthStar #1060: shipping is off in QuickBooks, yet QuickBooks still put the customer's
    // address in the invoice's ShipAddr. The QuickBooks setting decides.
    public function test_no_ship_to_when_shipping_is_switched_off_in_quickbooks(): void
    {
        $this->assertSame([], $this->shipToWithPreference(false));
    }

    public function test_ship_to_shows_when_shipping_is_switched_on_in_quickbooks(): void
    {
        $this->assertSame(['123 fake st', 'Fort Lauderdale, Florida 33322'], $this->shipToWithPreference(true));
    }

    private function merchantContact(Invoice $invoice, array $companyInfo, array $cashDetails): ?string
    {
        $service = app(InvoicePdfService::class);
        $client  = (new \Modules\Inbound\Models\Client)->forceFill([
            'pms_client_id'         => 'client-1',
            'cash_discount_details' => $cashDetails,
        ]);

        // Stand in for the live CompanyInfo fetch.
        $memo = new \ReflectionProperty(InvoicePdfService::class, 'qbCompanyInfo');
        $memo->setValue($service, ['client-1' => $companyInfo]);

        return (new ReflectionMethod(InvoicePdfService::class, 'resolveMerchantContact'))
            ->invoke($service, $invoice, $client, null);
    }

    // NorthStar #1059: the phone came from the Cash/Check discount details (954-123-4567).
    public function test_quickbooks_invoices_show_the_phone_from_quickbooks(): void
    {
        $contact = $this->merchantContact(
            $this->qbInvoice([]),
            ['CompanyInfo' => ['PrimaryPhone' => ['FreeFormNumber' => '(954) 555-0100']]],
            ['email' => 'billing@example.com', 'phone' => '954-123-4567'],
        );

        $this->assertSame('billing@example.com • (954) 555-0100', $contact);
    }

    public function test_the_settings_phone_is_used_when_quickbooks_has_none(): void
    {
        $contact = $this->merchantContact(
            $this->qbInvoice([]),
            ['CompanyInfo' => []],
            ['email' => 'billing@example.com', 'phone' => '954-123-4567'],
        );

        $this->assertSame('billing@example.com • 954-123-4567', $contact);
    }
}
