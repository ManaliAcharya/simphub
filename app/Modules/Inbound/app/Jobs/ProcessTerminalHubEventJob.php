<?php

namespace Modules\Inbound\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Modules\Inbound\Models\TerminalHubEvent;
use Modules\Inbound\Models\TerminalHubMerchant;
use Modules\Inbound\Models\TerminalHubPayment;
use Modules\Inbound\Services\CardPresent\CardPresentPayments;

/**
 * Handles one stored TerminalHub event (developer guide section 6). A webhook body is never
 * trusted on its own: for a payment event the payment (and, for a void or refund, its sale)
 * is read back with GET {m}/payments/{id}, and only that signed answer is stored and acted on.
 * An approved payment that needs no review is then recorded in SimpHub (and the PMS).
 *
 * Terminal events clear the cached terminal list; merchant.disabled marks card payments off.
 * A failed event is retried by terminalhub:poll-events.
 */
class ProcessTerminalHubEventJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    /** Give up on an event after this many tries. */
    public const MAX_ATTEMPTS = 10;

    public function __construct(public readonly int $eventRowId) {}

    public function handle(CardPresentPayments $payments): void
    {
        $event = TerminalHubEvent::query()->find($this->eventRowId);
        if (! $event || $event->status === TerminalHubEvent::STATUS_PROCESSED) {
            return;
        }

        $event->increment('attempts');

        try {
            $error = match (true) {
                str_starts_with($event->type, 'payment.')  => $this->handlePayment($payments, $event),
                str_starts_with($event->type, 'terminal.') => $this->handleTerminal($payments, $event),
                $event->type === 'merchant.disabled'       => $this->handleMerchantDisabled($payments, $event),
                default                                    => null, // test.ping and anything new: nothing to do
            };
        } catch (\Throwable $e) {
            Log::error('TerminalHub event could not be handled', ['event_id' => $event->event_id, 'error' => $e->getMessage()]);
            $error = 'Error: '.$e->getMessage();
        }

        $event->forceFill($error === null
            ? ['status' => TerminalHubEvent::STATUS_PROCESSED, 'error' => null, 'processed_at' => now()]
            : ['status' => TerminalHubEvent::STATUS_FAILED, 'error' => mb_substr($error, 0, 2000)]
        )->save();
    }

    /** @return ?string why it failed, or null when the payment was read back and handled */
    private function handlePayment(CardPresentPayments $payments, TerminalHubEvent $event): ?string
    {
        $smid      = (string) $event->simphub_merchant_id;
        $paymentId = (string) $event->payment_id;
        if ($smid === '' || $paymentId === '') {
            return 'The event names no merchant or payment.';
        }

        $client = $payments->api()->forClient($event->client_id);

        $ids      = [$paymentId];
        $original = $event->body()['data']['payment']['original_payment_id'] ?? null;
        if (is_string($original) && $original !== '') {
            $ids[] = $original; // a void or refund changes its sale's refunded_cents / voided
        }

        $rows = [];
        foreach ($ids as $id) {
            $result = $client->payment($smid, $id);
            if (! $result['ok'] || ! is_array($result['json'])) {
                return "Reading payment {$id} back failed: ".($result['error'] ?? 'no answer');
            }
            if (($result['json']['simphub_merchant_id'] ?? null) !== $smid) {
                return "Payment {$id} does not belong to merchant {$smid}.";
            }
            $rows[$id] = TerminalHubPayment::remember($result['json'])
                ?? TerminalHubPayment::query()->where('payment_id', $id)->first();
        }

        $payment = $rows[$paymentId] ?? null;
        if ($payment) {
            $stage = substr($event->type, strlen('payment.'));
            $payment->forceFill([
                'last_event'        => $stage,
                'last_event_detail' => $stage === 'attempt_failed' ? $this->attemptFailure($event, $payment) : null,
            ])->save();

            // Sale first, so a void or refund finds the sale's transaction.
            if (isset($rows[$original ?? ''])) {
                $payments->record($rows[$original]);
            }
            $payments->record($payment->refresh());
        }

        return null;
    }

    private function handleTerminal(CardPresentPayments $payments, TerminalHubEvent $event): ?string
    {
        if ($event->simphub_merchant_id) {
            $payments->forgetTerminals($event->simphub_merchant_id);
        }

        return null;
    }

    private function handleMerchantDisabled(CardPresentPayments $payments, TerminalHubEvent $event): ?string
    {
        if ($event->simphub_merchant_id) {
            TerminalHubMerchant::query()->where('simphub_merchant_id', $event->simphub_merchant_id)
                ->update(['status' => TerminalHubMerchant::STATUS_DISABLED, 'disabled_at' => now()]);
            $payments->forgetTerminals($event->simphub_merchant_id);
        }

        return null;
    }

    /** Why the last card try failed (e.g. declined), from the read-back's tries. */
    private function attemptFailure(TerminalHubEvent $event, TerminalHubPayment $payment): string
    {
        $attempts = (array) ($payment->payment()['attempt_list'] ?? []);
        $last     = is_array(end($attempts)) ? end($attempts) : [];
        $fromEvent = (array) ($event->body()['data']['attempt'] ?? []);

        foreach ([$last['decline_reason'] ?? null, $last['reason'] ?? null, $fromEvent['reason'] ?? null, $last['outcome'] ?? null, $fromEvent['outcome'] ?? null] as $text) {
            if (is_string($text) && trim($text) !== '') {
                return mb_substr(trim($text), 0, 200);
            }
        }

        return 'declined';
    }
}
