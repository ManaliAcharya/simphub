<?php

namespace Modules\Inbound\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Modules\Inbound\Models\Client;
use Modules\Inbound\Models\EmailConfiguration;
use Modules\Inbound\Models\Subscription;

/** The card setup link for a Zoho CRM subscription on card auto-pay. */
class SubscriptionSetupMail extends Mailable
{
    public function __construct(
        public Subscription $subscription,
        public Client $client,
        public string $setupUrl,
        public array $terms,
        public ?EmailConfiguration $emailConfig = null,
    ) {}

    public function build(): self
    {
        $merchant = $this->client->client_name ?: config('app.name');

        $mail = $this
            ->from((string) config('mail.from.address'), $merchant)
            ->subject("Set up your monthly payments to {$merchant}")
            ->view('inbound::emails.subscription-setup', [
                'merchantName' => $merchant,
                'customerName' => $this->subscription->customer_name,
                'setupUrl'     => $this->setupUrl,
                'terms'        => $this->terms,
                'logoUrl'      => $this->client->logo_path ? url('/storage/'.$this->client->logo_path) : null,
                'brandColor'   => preg_match('/^#[0-9a-fA-F]{6}$/', (string) $this->emailConfig?->primary_color) ? $this->emailConfig->primary_color : '#111827',
            ]);

        if ($this->emailConfig?->reply_to_email) {
            $mail->replyTo(new Address($this->emailConfig->reply_to_email, (string) ($this->emailConfig->reply_to_name ?? '')));
        }

        return $mail;
    }
}
