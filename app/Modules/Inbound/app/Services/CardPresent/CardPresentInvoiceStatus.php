<?php

namespace Modules\Inbound\Services\CardPresent;

use Illuminate\Support\Collection;
use Modules\Inbound\Models\TerminalHubPayment;
use Modules\Inbound\Models\TerminalHubRequest;

/**
 * The terminal status of each invoice on the invoice list (guide section 8: sent, on terminal,
 * paying, paid, recorded; Withdraw while pending), from the latest sale SimpHub holds for it.
 */
final class CardPresentInvoiceStatus
{
    /**
     * @param  list<string>  $invoiceIds
     * @return array<string, array{label: string, tone: string, detail: ?string, open: bool, blocks: bool, payment_id: ?string, can_withdraw: bool, retry_request_id: ?int, version: string}>
     */
    public static function for(array $invoiceIds): array
    {
        if ($invoiceIds === []) {
            return [];
        }

        $sales = TerminalHubPayment::query()->where('type', 'sale')->whereIn('invoice_id', $invoiceIds)
            ->orderBy('created_at')->orderBy('id')->get()->groupBy('invoice_id');

        $unknown = TerminalHubRequest::query()->where('kind', TerminalHubRequest::KIND_SALE)
            ->where('status', TerminalHubRequest::STATUS_UNKNOWN)->whereIn('invoice_id', $invoiceIds)
            ->latest('id')->get()->unique('invoice_id')->keyBy('invoice_id');

        $out = [];
        foreach ($invoiceIds as $id) {
            $status = self::fromSale(($sales->get($id) ?? new Collection)->last());

            if ($request = $unknown->get($id)) {
                $status = [
                    'label' => 'Not confirmed', 'tone' => 'warning', 'detail' => 'TerminalHub did not confirm the send. Check again: it can’t charge twice.',
                    'open' => true, 'blocks' => true, 'payment_id' => null, 'can_withdraw' => false, 'retry_request_id' => $request->id,
                    'version' => 'unknown-'.$request->id.'-'.$request->updated_at?->timestamp,
                ];
            }

            if ($status !== null) {
                $out[$id] = $status;
            }
        }

        return $out;
    }

    private static function fromSale(?TerminalHubPayment $sale): ?array
    {
        if ($sale === null) {
            return null;
        }

        $data     = $sale->payment();
        $terminal = $data['terminal_label'] ?? null;
        // blocks: no new terminal payment may start (one open payment per invoice; paid stays paid).
        $blocks   = in_array($sale->status, ['pending', 'in_progress', 'pending_review'], true) || ($sale->status === 'approved' && ! $sale->voided);
        $base     = ['detail' => null, 'open' => false, 'blocks' => $blocks, 'payment_id' => $sale->payment_id, 'can_withdraw' => false, 'retry_request_id' => null,
            'version' => $sale->payment_id.'-'.$sale->sequence.'-'.$sale->last_event.'-'.($sale->transaction_id ? 'r' : '')];

        return match ($sale->status) {
            'pending' => array_merge($base, ['open' => true, 'can_withdraw' => true], match ($sale->last_event) {
                'delivered'      => ['label' => 'On '.($terminal ?: 'the terminal'), 'tone' => 'info'],
                'attempt_failed' => ['label' => 'Card not accepted', 'tone' => 'warning', 'detail' => ucfirst(str_replace('_', ' ', (string) $sale->last_event_detail)).'. Waiting for another try.'],
                default          => ['label' => 'Sent to terminal', 'tone' => 'info'],
            }),
            'in_progress'    => array_merge($base, ['open' => true, 'label' => 'Customer is paying', 'tone' => 'info']),
            'pending_review' => array_merge($base, ['open' => true, 'label' => 'Needs checking', 'tone' => 'warning', 'detail' => 'The terminal’s result is unknown. The office is checking it.']),
            'approved'       => array_merge($base, match (true) {
                $sale->voided            => ['label' => 'Voided on terminal', 'tone' => 'neutral'],
                $sale->needs_review      => ['label' => 'Paid on terminal, held', 'tone' => 'warning', 'detail' => 'Flagged ('.implode(', ', (array) $sale->review_flags).'): recorded once the office checks it.'],
                $sale->refunded_cents > 0 => ['label' => 'Refunded on terminal', 'tone' => 'warning', 'detail' => 'Refunded $'.number_format($sale->refunded_cents / 100, 2).'.'],
                $sale->transaction_id !== null => ['label' => 'Paid on terminal, recorded', 'tone' => 'success'],
                default                  => ['label' => 'Paid on terminal', 'tone' => 'success'],
            }),
            'expired'   => array_merge($base, ['label' => 'Terminal payment expired', 'tone' => 'neutral', 'detail' => 'Send it again if the customer still wants to pay by card.']),
            'withdrawn' => array_merge($base, ['label' => 'Terminal payment withdrawn', 'tone' => 'neutral', 'detail' => $sale->status_reason ? str_replace('_', ' ', $sale->status_reason) : null]),
            default     => array_merge($base, ['label' => ucfirst((string) $sale->status), 'tone' => 'neutral']),
        };
    }
}
