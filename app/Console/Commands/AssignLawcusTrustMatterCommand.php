<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Modules\Audit\Services\AuditLogger;
use Modules\Billing\Models\Invoice;
use Modules\Billing\Models\Transaction;
use Modules\Inbound\Models\Client;
use Modules\Inbound\Models\LawcusConnection;
use Modules\Inbound\Services\LawcusApiClient;

/**
 * Puts SimpHub's trust payments that Lawcus saved without a matter (before the 2026-12-01 fix)
 * onto their Trust Request's matter, with the same "Update Payment" Lawcus's web app sends.
 * Lawcus replaces the row (new id); amount, date, account and note stay the same.
 *
 * Shows what it would change by default; writes only with --apply.
 */
class AssignLawcusTrustMatterCommand extends Command
{
    protected $signature = 'lawcus:assign-trust-matter
        {invoice : Lawcus Trust Request number (e.g. 01788) or local invoice id}
        {--apply : Make the change in Lawcus (without it, nothing is written)}';

    protected $description = "Put SimpHub's trust payment on its Trust Request's matter in Lawcus when Lawcus saved it without one.";

    public function handle(LawcusApiClient $api): int
    {
        $ref     = (string) $this->argument('invoice');
        $invoice = Invoice::query()->where('pms_source', 'lawcus')
            ->where(fn ($q) => $q->where('id', $ref)->orWhere('invoice_number', $ref))
            ->latest()->first();

        if (! $invoice || $invoice->fund_type !== 'TRUST') {
            $this->components->error("No Lawcus Trust Request {$ref} in SimpHub.");

            return self::FAILURE;
        }

        $client     = Client::query()->where('pms_client_id', $invoice->pms_client_id)->first();
        $trustId    = trim((string) $client?->lawcus_trust_bank_account_id);
        $connection = LawcusConnection::query()->where('provider', 'lawcus')
            ->where('pms_client_id', $invoice->pms_client_id)->latest('created_at')->first();

        if (! $connection || $trustId === '') {
            $this->components->error('Lawcus is not connected, or no trust account is set, for this client.');

            return self::FAILURE;
        }

        $bill       = $api->fetchBill($connection, (string) $invoice->external_invoice_id);
        $matterId   = Arr::get($bill, 'data.matter_id');
        $matterUuid = trim((string) (Arr::get($bill, 'data.matter_uuid') ?? Arr::get($bill, 'data.matter.uuid') ?? ''));

        if (! is_numeric($matterId) || $matterUuid === '') {
            $this->components->error("Trust Request #{$invoice->invoice_number} has no matter in Lawcus; nothing to assign it to.");

            return self::FAILURE;
        }

        $this->line("Trust Request #{$invoice->invoice_number}, matter ".Arr::get($bill, 'data.matter_name', $matterId)." ({$matterId})");

        $refs = Transaction::query()->where('invoice_id', $invoice->id)->where('status', 'CAPTURED')->get()
            ->map(fn (Transaction $t) => strtolower('txn '.($t->gateway_txn_id ?: $t->id)))
            ->all();

        $ours = fn (array $p) => str_starts_with((string) ($p['note'] ?? ''), 'Payment Middleware ')
            && collect($refs)->contains(fn ($r) => str_ends_with(strtolower((string) $p['note']), $r));

        $toFix = collect((array) $bill['payments'])->filter(fn ($p) => is_array($p) && $ours($p)
            && (string) ($p['account_id'] ?? '') === $trustId
            && ($p['matter_id'] ?? null) === null);

        if ($toFix->isEmpty()) {
            $this->components->info('No SimpHub trust payment without a matter on this Trust Request. Nothing to do.');

            return self::SUCCESS;
        }

        $this->table(['Lawcus payment', 'Amount', 'Date', 'Note', 'Matter now'], $toFix->map(fn ($p) => [
            $p['id'], $p['credit'], $p['date'], $p['note'], 'none',
        ])->all());

        if (! $this->option('apply')) {
            $this->components->warn("Preview only. Run again with --apply to put these on matter {$matterId}.");

            return self::SUCCESS;
        }

        $failed = false;

        foreach ($toFix as $p) {
            $row = array_merge($p, [
                'matter_id'             => (int) $matterId,
                'destination_item_id'   => $matterUuid,
                'destination_item_type' => 'MATTER',
                'amount'                => (float) $p['credit'],
                'invocie_type'          => 'TRUST', // sic: Lawcus's own field name
            ]);

            $response = $api->updateTransaction($connection, (string) $p['account_id'], (string) $p['id'], $row);

            // Confirm from Lawcus: the payment (by its note) is now on the matter, and no copy
            // of it is left without one.
            $after   = collect((array) $api->fetchBill($connection, (string) $invoice->external_invoice_id)['payments'])
                ->filter(fn ($q) => is_array($q) && ($q['note'] ?? null) === $p['note']);
            $onIt    = $after->first(fn ($q) => (string) ($q['matter_id'] ?? '') === (string) $matterId);
            $leftOff = $after->contains(fn ($q) => ($q['matter_id'] ?? null) === null);

            AuditLogger::log($onIt && ! $leftOff ? 'LAWCUS_TRUST_PAYMENT_MATTER_ASSIGNED' : 'LAWCUS_TRUST_PAYMENT_MATTER_ASSIGN_FAILED', 'invoice', $invoice->id, [
                'external_invoice_id' => (string) $invoice->external_invoice_id,
                'matter_id'           => (int) $matterId,
                'old_payment_id'      => $p['id'],
                'new_payment_id'      => $onIt['id'] ?? ($response['id'] ?? null),
                'amount'              => $p['credit'],
                'date'                => $p['date'],
                'note'                => $p['note'],
            ], 'console');

            if ($onIt && ! $leftOff) {
                $this->components->info("Payment {$p['credit']} ({$p['note']}) is now on matter {$matterId} (Lawcus id {$onIt['id']}).");
            } else {
                $failed = true;
                $this->components->error("Could not confirm payment {$p['id']} on the matter. Check the Trust Request in Lawcus before retrying.");
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
