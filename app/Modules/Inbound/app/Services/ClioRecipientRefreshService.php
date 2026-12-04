<?php

namespace Modules\Inbound\Services;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Modules\Billing\Models\Invoice;
use Modules\Inbound\Models\ClioConnection;
use Throwable;

/**
 * The recipients are stored when the bill arrives. A merchant who adds a missing email or
 * a bill recipient in Clio and clicks Resend expects it to be used, and editing a contact
 * or matter sends no bill webhook — so Resend re-reads them from Clio first: the client's
 * primary email plus every bill recipient on the bill's matters.
 */
class ClioRecipientRefreshService
{
    public function __construct(
        private readonly ClioApiClient $client,
        private readonly ClioOAuthService $oauth,
    ) {}

    /** Updates the invoice's recipients from Clio; leaves them as they were if Clio has none or can't be read. */
    public function refresh(Invoice $invoice): Invoice
    {
        if ((string) $invoice->pms_source !== 'clio') {
            return $invoice;
        }

        $billData = (array) data_get($invoice->raw_payload, 'invoice.data', []);

        try {
            $connection = ClioConnection::query()
                ->where('provider', 'clio')
                ->where('pms_client_id', $invoice->pms_client_id)
                ->first();

            if (! $connection) {
                return $invoice;
            }

            $connection = $this->oauth->ensureValidAccessToken($connection);

            if (trim((string) $invoice->external_client_id) !== '') {
                $contact = (array) Arr::get($this->client->fetchContact($connection, (string) $invoice->external_client_id), 'data', []);
                $billData['client'] = [
                    'id'                    => $contact['id'] ?? $invoice->external_client_id,
                    'name'                  => $contact['name'] ?? Arr::get($billData, 'client.name'),
                    'primary_email_address' => $contact['primary_email_address'] ?? null,
                ];
            }

            $matterIds = ClioBillRules::matterIds($billData);
            if ($matterIds === [] && trim((string) $invoice->external_matter_id) !== '') {
                $matterIds = [(string) $invoice->external_matter_id];
            }

            $matters = [];
            foreach ($matterIds as $matterId) {
                $matters[] = (array) Arr::get($this->client->fetchMatter($connection, $matterId), 'data', []);
            }
        } catch (Throwable $e) {
            Log::warning('Clio recipient refresh before Resend failed; using the stored recipients', [
                'invoice_id' => $invoice->id,
                'error'      => $e->getMessage(),
            ]);

            return $invoice;
        }

        $resolved = ClioInvoiceIngestionService::resolveRecipients($billData, $matters);

        if ($resolved['emails'] === []) {
            return $invoice;
        }

        $payload = (array) $invoice->raw_payload;
        $payload['recipients']               = $resolved['recipients'];
        $payload['recipients_without_email'] = $resolved['without_email'];

        $invoice->forceFill([
            'recipient_emails' => $resolved['emails'],
            'raw_payload'      => $payload,
        ])->save();

        return $invoice;
    }
}
