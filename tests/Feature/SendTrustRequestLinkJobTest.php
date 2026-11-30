<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery;
use Modules\Billing\Models\Invoice;
use Modules\Billing\Models\PaymentSession;
use Modules\Inbound\Jobs\SendTrustRequestLinkJob;
use Modules\Inbound\Services\LawcusMatterActivityService;
use Modules\Payment\Services\InvoiceLiveStatusResolver;
use Modules\Payment\Services\PaymentLinkService;
use Tests\TestCase;

class SendTrustRequestLinkJobTest extends TestCase
{
    use RefreshDatabase;

    private function trustRequest(): array
    {
        $invoice = Invoice::query()->forceCreate([
            'pms_source'          => 'lawcus',
            'pms_client_id'       => 'firm-1',
            'external_invoice_id' => 'TR-1',
            'external_client_id'  => 'contact-1',
            'amount_cents'        => 150000,
            'currency'            => 'USD',
            'fund_type'           => 'TRUST',
            'status'              => 'APPROVED',
            'recipient_emails'    => ['client@example.com'],
        ]);

        $session = PaymentSession::query()->forceCreate([
            'invoice_id'       => $invoice->id,
            'hosted_url_token' => Str::random(40),
            'status'           => 'AWAITING_PAYMENT',
            'fund_type'        => 'TRUST',
            'idempotency_key'  => 'idem-'.Str::random(8),
            'link_status'      => 'active',
            'expires_at'       => now()->addDays(30),
        ]);

        return [$invoice, $session];
    }

    private function run_job(Invoice $invoice, string $status, int $expectedSends): void
    {
        $resolver = Mockery::mock(InvoiceLiveStatusResolver::class);
        $resolver->shouldReceive('resolve')->andReturn($status);

        $links = Mockery::mock(PaymentLinkService::class);
        $links->shouldReceive('sendInvoiceLinkOnce')->times($expectedSends)->andReturn(1);

        $activity = Mockery::mock(LawcusMatterActivityService::class);
        $activity->shouldReceive('logInvoiceSent')->times($expectedSends);

        $this->app->instance(InvoiceLiveStatusResolver::class, $resolver);
        $this->app->instance(PaymentLinkService::class, $links);
        $this->app->instance(LawcusMatterActivityService::class, $activity);

        (new SendTrustRequestLinkJob((string) $invoice->id))->attempt(true);
    }

    public function test_link_is_sent_when_the_trust_request_is_still_unpaid(): void
    {
        [$invoice] = $this->trustRequest();

        $this->run_job($invoice, 'unpaid', 1);
    }

    public function test_nothing_is_sent_once_the_firm_has_recorded_the_payment(): void
    {
        [$invoice, $session] = $this->trustRequest();

        $this->run_job($invoice, 'paid', 0);

        $this->assertSame('paid', $session->fresh()->link_status);
    }

    public function test_a_link_already_sent_is_not_sent_again(): void
    {
        [$invoice, $session] = $this->trustRequest();
        $session->forceFill(['payment_link_sent_at' => now()])->save();

        $this->run_job($invoice, 'unpaid', 0);
    }

    /** RR Law, 2026-11-30: on a sync queue (production) the delay was ignored and links went out at once. */
    public function test_the_link_waits_two_minutes_whatever_the_queue_setup(): void
    {
        config()->set('queue.default', 'sync');
        $this->travelTo('2026-11-30 12:00:00');
        [$invoice, $session] = $this->trustRequest();

        $resolver = Mockery::mock(InvoiceLiveStatusResolver::class);
        $resolver->shouldReceive('resolve')->andReturn('unpaid');
        $links = Mockery::mock(PaymentLinkService::class);
        $links->shouldReceive('sendInvoiceLinkOnce')->once()->andReturnUsing(function ($invoice, $session) {
            $session->forceFill(['payment_link_sent_at' => now()])->save();

            return 1;
        });
        $activity = Mockery::mock(LawcusMatterActivityService::class);
        $activity->shouldReceive('logInvoiceSent')->once();
        $this->app->instance(InvoiceLiveStatusResolver::class, $resolver);
        $this->app->instance(PaymentLinkService::class, $links);
        $this->app->instance(LawcusMatterActivityService::class, $activity);

        SendTrustRequestLinkJob::schedule($invoice);
        SendTrustRequestLinkJob::schedule($invoice); // a second event during the wait changes nothing
        $this->assertSame('2026-11-30 12:02:00', $session->fresh()->trust_link_due_at->toDateTimeString());

        $this->travelTo('2026-11-30 12:01:00');
        $this->artisan('trust-links:send-due')->assertSuccessful(); // too early: nothing sent

        $this->travelTo('2026-11-30 12:02:00');
        $this->artisan('trust-links:send-due')->assertSuccessful();
        $this->assertNull($session->fresh()->trust_link_due_at);

        $this->artisan('trust-links:send-due')->assertSuccessful(); // sent once only
    }

    public function test_an_unconfirmed_balance_is_retried_then_held(): void
    {
        $this->travelTo('2026-11-30 12:00:00');
        [$invoice, $session] = $this->trustRequest();

        $resolver = Mockery::mock(InvoiceLiveStatusResolver::class);
        $resolver->shouldReceive('resolve')->times(3)->andReturn('unknown');
        $links = Mockery::mock(PaymentLinkService::class);
        $links->shouldNotReceive('sendInvoiceLinkOnce');
        $this->app->instance(InvoiceLiveStatusResolver::class, $resolver);
        $this->app->instance(PaymentLinkService::class, $links);

        SendTrustRequestLinkJob::schedule($invoice);

        foreach (['12:02:00', '12:02:30', '12:03:00'] as $time) {
            $this->travelTo("2026-11-30 {$time}");
            $this->artisan('trust-links:send-due')->assertSuccessful();
        }

        $this->assertNull($session->fresh()->trust_link_due_at, 'Given up after 3 tries.');
        $this->assertTrue(\Modules\Audit\Models\AuditLog::query()->where('event_type', 'PAYMENT_LINK_HELD')->exists());
        $this->assertNull($session->fresh()->payment_link_sent_at);
    }
}
