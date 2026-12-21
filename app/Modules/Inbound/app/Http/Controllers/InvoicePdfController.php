<?php

namespace Modules\Inbound\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Billing\Models\Invoice;
use Modules\Billing\Models\PaymentSession;
use Modules\Payment\Services\InvoicePdfService;
use Modules\Payment\Services\PaymentLinkService;
use Symfony\Component\HttpFoundation\Response;

/**
 * "View / Download invoice PDF" under "More" on the invoice list: the merchant's copy of the
 * invoice, made on request (nothing stored). The route sits behind merchant.auth, which limits
 * {pms_client_id} to the signed-in client; the invoice must belong to that client too.
 */
class InvoicePdfController extends Controller
{
    public function show(
        Request $request,
        string $pms_client_id,
        Invoice $invoice,
        InvoicePdfService $pdfs,
        PaymentLinkService $paymentLinks,
    ): Response {
        abort_unless((string) $invoice->pms_client_id === $pms_client_id, 404);

        // The customer's own link, as in their email, while there is one to pay.
        $session = PaymentSession::query()
            ->where('invoice_id', $invoice->id)
            ->latest('created_at')
            ->first();

        $paymentUrl = $session?->hosted_url_token
            && $session->link_status === 'active'
            && $session->status !== 'COMPLETED'
            && strtoupper((string) $invoice->status) !== 'PAID'
            ? $paymentLinks->urlForSession($session)
            : null;

        $pdf = $pdfs->merchantCopy($invoice, $paymentUrl);

        if ($pdf === null) {
            return response('The invoice PDF could not be created right now. Please try again in a minute.', 503)
                ->header('Content-Type', 'text/plain; charset=UTF-8');
        }

        $disposition = $request->boolean('download') ? 'attachment' : 'inline';

        return response($pdf, 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => $disposition.'; filename="'.$pdfs->fileName($invoice).'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
