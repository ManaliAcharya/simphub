<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Modules\Inbound\Models\Subscription;
use Modules\Inbound\Services\SubscriptionAutopayService;

/**
 * Backstop for the FluidPay webhook: records every FluidPay auto-pay charge (paid or
 * declined) not yet in SimpHub, mirrors FluidPay's next charge date, and retries
 * starting auto-pay where FluidPay refused it at the first payment.
 */
class SyncFluidPaySubscriptions extends Command
{
    protected $signature = 'subscriptions:fluidpay-sync {--subscription= : Only this subscription id}';

    protected $description = 'Record FluidPay card auto-pay charges on Zoho CRM subscriptions.';

    public function handle(SubscriptionAutopayService $autopay): int
    {
        $synced = $failed = 0;

        Subscription::query()
            ->open()
            ->whereNotNull('gateway_customer_id')
            ->where(fn ($q) => $q->where('autopay_status', Subscription::AUTOPAY_ACTIVE)->orWhereNull('autopay_status'))
            ->when($this->option('subscription'), fn ($q, $id) => $q->whereKey($id))
            ->chunkById(100, function ($subscriptions) use ($autopay, &$synced, &$failed): void {
                foreach ($subscriptions as $subscription) {
                    try {
                        $counts = $autopay->reconcile($subscription);
                        $synced++;

                        if ($counts['approved'] || $counts['declined']) {
                            $this->line("{$subscription->reference_id}: {$counts['approved']} paid, {$counts['declined']} declined");
                        }
                    } catch (\Throwable $e) {
                        $failed++;
                        $this->error("{$subscription->reference_id}: {$e->getMessage()}");
                        report($e);
                    }
                }
            });

        $this->info("Synced {$synced} subscription(s); {$failed} failed.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
