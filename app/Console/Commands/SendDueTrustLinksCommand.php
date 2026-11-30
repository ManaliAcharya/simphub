<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Modules\Billing\Models\PaymentSession;
use Modules\Inbound\Jobs\SendTrustRequestLinkJob;
use Throwable;

/**
 * Sends Trust Request links whose 2-minute wait is over (SendTrustRequestLinkJob::schedule).
 * Runs every minute from the scheduler, so the wait holds whatever the queue setup is.
 * A balance that can't be confirmed is retried every 30 seconds, 3 tries in all.
 */
class SendDueTrustLinksCommand extends Command
{
    protected $signature = 'trust-links:send-due';

    protected $description = 'Email Trust Request payment links whose 2-minute wait is over.';

    private const MAX_TRIES = 3;

    private const RETRY_SECONDS = 30;

    public function handle(): int
    {
        $due = PaymentSession::query()
            ->whereNotNull('trust_link_due_at')
            ->where('trust_link_due_at', '<=', now())
            ->orderBy('trust_link_due_at')
            ->limit(100)
            ->get();

        foreach ($due as $session) {
            $lastTry = $session->trust_link_attempts + 1 >= self::MAX_TRIES;

            try {
                $result = (new SendTrustRequestLinkJob((string) $session->invoice_id))->attempt($lastTry);
            } catch (Throwable $e) {
                Log::error('Trust Request link send failed', [
                    'payment_session_id' => $session->id,
                    'error'              => $e->getMessage(),
                ]);

                $result = $lastTry ? SendTrustRequestLinkJob::DONE : SendTrustRequestLinkJob::RETRY;
            }

            $session->forceFill($result === SendTrustRequestLinkJob::RETRY
                ? ['trust_link_due_at' => now()->addSeconds(self::RETRY_SECONDS), 'trust_link_attempts' => $session->trust_link_attempts + 1]
                : ['trust_link_due_at' => null])->save();
        }

        if ($due->isNotEmpty()) {
            $this->info("Checked {$due->count()} Trust Request link(s).");
        }

        return self::SUCCESS;
    }
}
