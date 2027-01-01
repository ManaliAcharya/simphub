<?php

namespace Modules\Inbound\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Modules\Inbound\Models\Subscription;
use Modules\Inbound\Services\SubscriptionAutopayService;

/** Records FluidPay's charges on one auto-pay subscription (webhook or hourly sync). */
class SyncSubscriptionAutopayJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(
        public readonly int $subscriptionId,
    ) {}

    public function handle(SubscriptionAutopayService $autopay): void
    {
        $subscription = Subscription::query()->find($this->subscriptionId);

        if (! $subscription || ! $subscription->gateway_customer_id) {
            return;
        }

        $counts = $autopay->reconcile($subscription);

        if ($counts['approved'] || $counts['declined']) {
            Log::info('Subscription auto-pay synced', ['subscription_id' => $subscription->id] + $counts);
        }
    }
}
