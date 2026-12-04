<?php

namespace Modules\Inbound\Services;

use Illuminate\Support\Arr;

/**
 * Pure rules for Clio bills (invoices and Trust Requests), shared by ingestion, the payment
 * page's live balance check, and the invoice list.
 */
final class ClioBillRules
{
    /** Stored at raw_payload.email_skipped when SimpHub deliberately sends no payment email. */
    public const SKIP_LEDES = 'ledes';

    /** The matter-level checkbox custom field a firm ticks for an insurer-billed matter. */
    public const LEDES_FIELD_NAME = 'LEDES';

    /**
     * LEDES field values that mean "not insurer-billed, send the payment email", compared
     * trimmed and case-insensitively. Fail-safe: any other value skips the bill, so a typo
     * such as "Yse" or "Yes - insurer" never emails the client. A typo in "No" skips too;
     * the bill then shows as Skipped and the firm can still send it with Resend.
     */
    public const LEDES_SEND_VALUES = ['', 'no', 'n', 'false', '0', 'none', 'n/a'];

    /** A picklist option is chosen but its text didn't come back from Clio. */
    private const UNREADABLE_OPTION = "\0unreadable-option";

    /**
     * Why the bill's matter(s) get no payment email: the firm's "LEDES" matter custom field
     * holds anything but a send value on any of the bill's matters. Null otherwise.
     *
     * Clio's own LEDES billing setting (require_utbms_codes) is deliberately ignored: firms
     * keep it on for matters billed to both an insurer and the client, so only the custom
     * field says whether a matter's bills go to the insurer.
     *
     * @param  array<int, array>  $matters  matter records (the `data` of GET /matters/{id})
     */
    public static function ledesSkipReason(array $matters): ?string
    {
        return self::ledesSkipValue($matters) !== null ? 'ledes_custom_field' : null;
    }

    /**
     * The LEDES value that made the bill skip, worded for the invoice list ('"Yes"', 'ticked',
     * '"Yse"'). Null when the bill is not skipped.
     *
     * @param  array<int, array>  $matters
     */
    public static function ledesSkipValue(array $matters): ?string
    {
        foreach ($matters as $matter) {
            if (! is_array($matter)) {
                continue;
            }

            foreach ((array) ($matter['custom_field_values'] ?? []) as $field) {
                if (! is_array($field)
                    || strcasecmp(trim((string) ($field['field_name'] ?? '')), self::LEDES_FIELD_NAME) !== 0) {
                    continue;
                }

                $value = self::customFieldValue($field);

                if (! self::ledesSendValue($value)) {
                    return self::describeValue($value);
                }
            }
        }

        return null;
    }

    /**
     * A checkbox's value is true/false; a picklist's value is the option's numeric id, so its
     * label ("Yes"/"No") comes from picklist_option — never treat the id itself as "Yes".
     */
    private static function customFieldValue(array $field): mixed
    {
        $isPicklist = strtolower((string) ($field['field_type'] ?? '')) === 'picklist';

        if ($isPicklist || is_array($field['picklist_option'] ?? null)) {
            if (is_array($field['picklist_option'] ?? null)) {
                return $field['picklist_option']['option'] ?? null;
            }

            // An option is chosen but its text is unknown: fail-safe, treat it as skip.
            $id = $field['value'] ?? null;

            return $id !== null && $id !== '' ? self::UNREADABLE_OPTION : null;
        }

        return $field['value'] ?? null;
    }

    /** True when the LEDES value says "send": blank, No/N/False/0/None/N/A, or unticked. */
    private static function ledesSendValue(mixed $value): bool
    {
        if ($value === null || $value === false) {
            return true;
        }

        if ($value === true) {
            return false;
        }

        if (is_int($value) || is_float($value)) {
            return (float) $value === 0.0;
        }

        return in_array(strtolower(trim((string) $value)), self::LEDES_SEND_VALUES, true);
    }

    private static function describeValue(mixed $value): string
    {
        return match (true) {
            $value === true                    => 'ticked',
            $value === self::UNREADABLE_OPTION => 'an option SimpHub could not read',
            default                            => '"'.mb_strimwidth(trim((string) $value), 0, 40, '...').'"',
        };
    }

    /**
     * Who gets the payment email: the bill's client (primary email), then every contact
     * nominated as a bill recipient on any of the bill's matters (matter_bill_recipients),
     * each once, by email. Other contacts on the matter are ignored. A client with no email
     * (e.g. a company billed through its contacts) still lets the recipients get it.
     *
     * Clio's per-bill "on all matters" flag (BillRecipient) isn't readable through the API,
     * so a bill for several matters goes to the recipients of all of them.
     *
     * @param  array<int, array>  $matters  matter records (the `data` of GET /matters/{id})
     * @return array{recipients: list<array{name: string, email: string, source: string}>, without_email: list<string>}
     */
    public static function billRecipients(array $bill, array $matters): array
    {
        $recipients   = [];
        $withoutEmail = [];
        $seenEmails   = [];
        $seenContacts = [];

        $add = function (mixed $contact, string $source) use (&$recipients, &$withoutEmail, &$seenEmails, &$seenContacts): void {
            if (! is_array($contact)) {
                return;
            }

            $id    = (string) ($contact['id'] ?? '');
            $name  = trim((string) ($contact['name'] ?? ''));
            $email = trim((string) ($contact['primary_email_address'] ?? ''));

            if ($id !== '' && isset($seenContacts[$id])) {
                return;
            }

            if ($id !== '') {
                $seenContacts[$id] = true;
            }

            if ($email === '') {
                // The client without an email is the expected company case; only list
                // nominated recipients who are missing one.
                if ($source === 'bill_recipient' && $name !== '' && ! in_array($name, $withoutEmail, true)) {
                    $withoutEmail[] = $name;
                }

                return;
            }

            if (isset($seenEmails[strtolower($email)])) {
                return;
            }

            $seenEmails[strtolower($email)] = true;
            $recipients[] = ['name' => $name !== '' ? $name : $email, 'email' => $email, 'source' => $source];
        };

        $add($bill['client'] ?? null, 'client');

        foreach ($matters as $matter) {
            foreach ((array) (is_array($matter) ? ($matter['matter_bill_recipients'] ?? []) : []) as $billRecipient) {
                $add(is_array($billRecipient) ? ($billRecipient['recipient'] ?? null) : null, 'bill_recipient');
            }
        }

        return ['recipients' => $recipients, 'without_email' => $withoutEmail];
    }

    /** What's still owed: Clio's balance (total less payments and applied trust funds). */
    public static function amountDue(array $bill): float
    {
        $balance = self::money($bill['balance'] ?? null);

        return $balance ?? (self::money($bill['total'] ?? null) ?? 0.0);
    }

    /**
     * Why the bill can no longer be paid: 'voided' (void or deleted in Clio) or 'paid' (paid,
     * or nothing left owing — e.g. covered by trust funds). Null while it's still payable.
     */
    public static function closedReason(array $bill): ?string
    {
        $state = strtolower(trim((string) ($bill['state'] ?? '')));

        if (in_array($state, ['void', 'deleted'], true)) {
            return 'voided';
        }

        if ($state === 'paid') {
            return 'paid';
        }

        $balance = self::money($bill['balance'] ?? null);

        return $balance !== null && $balance <= 0.0 ? 'paid' : null;
    }

    public static function toCents(float $amount): int
    {
        return (int) round($amount * 100);
    }

    /** Ids of every matter the bill is for (GET /bills `matters`). */
    public static function matterIds(array $bill): array
    {
        $ids = collect((array) ($bill['matters'] ?? []))
            ->map(fn ($matter) => is_array($matter) ? (string) ($matter['id'] ?? '') : '')
            ->push((string) Arr::get($bill, 'matter.id', ''))
            ->filter(fn (string $id) => $id !== '')
            ->unique()
            ->values()
            ->all();

        return $ids;
    }

    private static function money(mixed $value): ?float
    {
        if (is_array($value)) {
            $value = $value['amount'] ?? $value['value'] ?? null;
        }

        return is_numeric($value) ? (float) $value : null;
    }
}
