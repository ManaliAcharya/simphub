<?php

namespace Modules\Inbound\Services;

use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * TEMPORARY, while testing on HEP's live JobTread account: every email sent during JobTread
 * work (payment links, the admin copy, merchant and ops alerts) goes only to the addresses
 * below (lowercase). Other addresses are removed from To/Cc/Bcc, and an email left with no allowed
 * recipient is not sent at all. Fixed in code on purpose: no env setting can widen it.
 * Also limits which invoices are processed (JobTreadDocument::passesTestFilter), and labels
 * every payment SimpHub records in JobTread as a test (PAYMENT_LABEL).
 */
final class JobTreadTestMailGuard
{
    public const ALLOWED = [
        'manali@impacttechlab.com',
        'arshad@impacttechlab.com',
        'gq@gonorthstarsolutions.com',
    ];

    /** Put in front of the description of every payment written to JobTread while testing. */
    public const PAYMENT_LABEL = 'TEST - ';

    private static int $depth = 0;

    /**
     * @template T
     * @param  callable(): T  $work
     * @return T
     */
    public static function run(callable $work): mixed
    {
        self::$depth++;

        try {
            return $work();
        } finally {
            self::$depth--;
        }
    }

    /** @return list<string> */
    public static function allowed(): array
    {
        return self::ALLOWED;
    }

    /** MessageSending listener: false cancels the email. */
    public static function filter(MessageSending $event): ?bool
    {
        $allowed = self::allowed();

        if (self::$depth === 0 || ! $event->message instanceof Email) {
            return null;
        }

        $message = $event->message;
        $removed = [];

        $keep = static function (array $addresses) use ($allowed, &$removed): array {
            return array_values(array_filter($addresses, static function (Address $address) use ($allowed, &$removed) {
                $ok = in_array(strtolower(trim($address->getAddress())), $allowed, true);

                if (! $ok) {
                    $removed[] = $address->getAddress();
                }

                return $ok;
            }));
        };

        $to  = $keep($message->getTo());
        $cc  = $keep($message->getCc());
        $bcc = $keep($message->getBcc());

        if ($removed !== []) {
            Log::info('JobTread test mode: email addresses removed', [
                'subject' => $message->getSubject(),
                'removed' => $removed,
            ]);
        }

        if ($to === [] && $cc === [] && $bcc === []) {
            return false;
        }

        foreach (['To' => $to ?: [$cc[0] ?? $bcc[0]], 'Cc' => $cc, 'Bcc' => $bcc] as $header => $addresses) {
            $message->getHeaders()->remove($header);

            if ($addresses !== []) {
                $message->getHeaders()->addMailboxListHeader($header, $addresses);
            }
        }

        return null;
    }
}
