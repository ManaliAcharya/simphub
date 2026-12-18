<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Modules\Inbound\Services\PartnerApi\PartnerApiConfig;

/**
 * Makes SimpHub's ECDSA P-256 signing key for the Public API and prints the .env lines.
 * Nothing is written anywhere: paste the lines into the server's .env (a secret) yourself.
 */
class PartnerApiSigningKeyCommand extends Command
{
    protected $signature = 'partner-api:signing-key {--key-id= : Key id to use, starting with smk_ (default smk_YYYY_MM)}';

    protected $description = 'Make SimpHub\'s Public API signing key pair and print the .env lines';

    public function handle(): int
    {
        $keyId = (string) ($this->option('key-id') ?: 'smk_'.now()->format('Y_m'));
        if (! preg_match(PartnerApiConfig::SIMPHUB_KEY_ID_PATTERN, $keyId)) {
            $this->error('The key id must be "smk_" followed by 1 to 60 letters, digits, _ . -');

            return self::FAILURE;
        }

        [$private, $public] = PartnerApiConfig::generateKeyPair();

        $this->line('# Add to the server .env (the private key is a secret; never commit it):');
        $this->line('PARTNER_API_SIGNING_KEY_ID='.$keyId);
        $this->line('PARTNER_API_SIGNING_PRIVATE_KEY='.base64_encode($private));
        $this->newLine();
        $this->line('# Public key for partners (also shown on Admin > API Partners and in /api/v1/openapi.json):');
        $this->line(trim($public));

        return self::SUCCESS;
    }
}
