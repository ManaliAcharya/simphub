<?php

namespace Modules\Inbound\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Billing\Models\Invoice;
use Modules\Inbound\Models\Client;
use Modules\Inbound\Models\TerminalHubPayment;
use Modules\Inbound\Models\TerminalHubRequest;
use Modules\Inbound\Services\CardPresent\CardPresentActor;
use Modules\Inbound\Services\CardPresent\CardPresentInvoiceStatus;
use Modules\Inbound\Services\CardPresent\CardPresentPayments;

/**
 * "Pay on terminal" on the merchant's invoice list (guide section 8): send the invoice to a
 * terminal, follow its status, withdraw it while pending. Merchant login required
 * (merchant.auth checks the client in the URL); the invoice must be that client's.
 */
class TerminalPayController extends Controller
{
    public function __construct(private readonly CardPresentPayments $payments) {}

    public function send(Request $request, string $pms_client_id, Invoice $invoice): RedirectResponse
    {
        $client = $this->client($pms_client_id, $invoice);
        $pos    = $request->validate(['pos' => ['nullable', 'string', 'regex:/^pos_[A-Za-z0-9]{1,60}$/']])['pos'] ?? null;

        return $this->back($this->payments->sendSale($client, $invoice, $pos ?: null, $this->actor()));
    }

    public function withdraw(string $pms_client_id, Invoice $invoice): RedirectResponse
    {
        $client  = $this->client($pms_client_id, $invoice);
        $payment = TerminalHubPayment::query()->where('client_id', $client->id)->where('type', 'sale')
            ->where('invoice_id', $invoice->id)->where('status', 'pending')->latest('id')->first();

        if (! $payment) {
            return $this->back(['ok' => false, 'message' => 'There is no pending terminal payment to withdraw.']);
        }

        return $this->back($this->payments->withdraw($client, $payment, 'Withdrawn by staff', $this->actor()));
    }

    public function retry(string $pms_client_id, Invoice $invoice): RedirectResponse
    {
        $client  = $this->client($pms_client_id, $invoice);
        $pending = TerminalHubRequest::query()->where('client_id', $client->id)->where('invoice_id', $invoice->id)
            ->where('kind', TerminalHubRequest::KIND_SALE)->where('status', TerminalHubRequest::STATUS_UNKNOWN)->latest('id')->first();

        if (! $pending) {
            return $this->back(['ok' => false, 'message' => 'Nothing is waiting to be confirmed.']);
        }

        $result = $this->payments->retry($pending);

        return $this->back($result['ok'] ? ['ok' => true, 'message' => 'TerminalHub confirmed the payment was sent.'] : $result);
    }

    /** Terminal status of the given invoices, for the invoice list to update itself. */
    public function status(Request $request, string $pms_client_id): JsonResponse
    {
        $ids = array_slice(array_filter((array) $request->query('ids', []), 'is_string'), 0, 100);
        $ids = Invoice::query()->where('pms_client_id', $pms_client_id)->whereIn('id', $ids)->pluck('id')->map(fn ($id) => (string) $id)->all();

        return response()->json(['statuses' => CardPresentInvoiceStatus::for($ids)]);
    }

    private function client(string $pmsClientId, Invoice $invoice): Client
    {
        abort_unless((string) $invoice->pms_client_id === $pmsClientId, 404);

        return Client::query()->where('pms_client_id', $pmsClientId)->firstOrFail();
    }

    private function actor(): string
    {
        $actor = CardPresentActor::current();
        abort_if($actor === null, 403);

        return $actor;
    }

    private function back(array $result): RedirectResponse
    {
        return back()->with($result['ok'] ? 'success' : 'error', $result['message']);
    }
}
