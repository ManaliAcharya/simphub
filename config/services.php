<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'clio' => [
        'base_url' => rtrim(env('CLIO_BASE_URL', 'https://app.clio.com'), '/'),
        'api_base_url' => rtrim(env('CLIO_API_BASE_URL', env('CLIO_BASE_URL', 'https://app.clio.com')), '/'),
        'client_id' => env('CLIO_CLIENT_ID'),
        'client_secret' => env('CLIO_CLIENT_SECRET'),
        'redirect_uri' => env('CLIO_REDIRECT_URI', rtrim(env('APP_URL', 'http://localhost'), '/').'/inbound/clio/callback'),
        'scope' => env('CLIO_SCOPE', 'openid'),
        'webhook_callback_url' => env('CLIO_WEBHOOK_CALLBACK_URL', rtrim(env('APP_URL', 'http://localhost'), '/').'/api/v1/inbound/webhooks/clio'),
        'api_version' => env('CLIO_API_VERSION', '4'),
        'webhook_model' => env('CLIO_WEBHOOK_MODEL', 'bill'),
        'webhook_events' => array_values(array_filter(array_map('trim', explode(',', env('CLIO_WEBHOOK_EVENTS', 'created,updated,deleted'))))),
        // Clio's webhook subscription rejects state/number/total with InvalidFields. updated_at
        // changes on every edit (approval included), and ingestion re-fetches the bill's state.
        'webhook_fields' => array_values(array_filter(array_map('trim', explode(',', env('CLIO_WEBHOOK_FIELDS', 'id,created_at,updated_at'))))),
        'webhook_expiry_days' => (int) env('CLIO_WEBHOOK_EXPIRY_DAYS', 30),
        // Clio bill states: draft, awaiting_approval, awaiting_payment, paid, void, deleted.
        // Approving a bill moves it to awaiting_payment, which releases the payment-link email.
        'approved_bill_states' => array_values(array_filter(array_map('trim', array_map('strtoupper', explode(',', env('CLIO_APPROVED_BILL_STATES', 'awaiting_payment')))))),
        // After SimpHub emails the client, record the send on the Clio bill (mark_as_sent).
        'mark_bills_sent' => (bool) env('CLIO_MARK_BILLS_SENT', true),
        // Emailed when a firm's Clio webhook is suspended, missing, or can't be renewed.
        'ops_alert_email' => env('CLIO_OPS_ALERT_EMAIL'),
    ],

    'zoho' => [
        'book_base_url' => rtrim(env('ZOHO_BOOK_BASE_URL', 'https://www.zohoapis.com/books/v3'), '/'),
        'accounts_base_url' => rtrim(env('ZOHO_ACCOUNTS_BASE_URL', 'https://accounts.zoho.com'), '/'),
        'invoice_base_url' => rtrim(env('ZOHO_INVOICE_BASE_URL', 'https://www.zohoapis.com/invoice/v3'), '/'),
        'api_base_url' => rtrim(env('ZOHO_API_BASE_URL', 'https://www.zohoapis.com/books/v3'), '/'),
        'client_id' => env('ZOHO_CLIENT_ID'),
        'client_secret' => env('ZOHO_CLIENT_SECRET'),
        'redirect_uri' => env('ZOHO_REDIRECT_URI', rtrim(env('APP_URL', 'http://localhost'), '/').'/inbound/zoho/callback'),
        'scope' => env('ZOHO_SCOPE', 'ZohoBooks.fullaccess.all'),
        'organization_id' => env('ZOHO_ORGANIZATION_ID'),
        'organization_name' => env('ZOHO_ORGANIZATION_NAME'),
        'webhook_demo_video_url' => env('ZOHO_WEBHOOK_DEMO_VIDEO_URL'),
        'webhook_callback_url' => env('ZOHO_WEBHOOK_CALLBACK_URL', rtrim(env('APP_URL', 'http://localhost'), '/').'/api/v1/inbound/webhooks/zoho'),
    ],

    // Zoho CRM (subscription clients). Uses the same Zoho OAuth app as Zoho Books; that
    // app's redirect URIs in the Zoho API Console must also include /inbound/zohocrm/callback.
    'zohocrm' => [
        'client_id' => env('ZOHO_CLIENT_ID'),
        'client_secret' => env('ZOHO_CLIENT_SECRET'),
        'redirect_uri' => env('ZOHO_CRM_REDIRECT_URI', rtrim(env('APP_URL', 'http://localhost'), '/').'/inbound/zohocrm/callback'),
        // The Zoho Books scopes let the same connection create the subscription invoices and
        // payments in Books (see ZohoBooksSubscriptionSyncService).
        'scope' => env('ZOHO_CRM_SCOPE', implode(',', [
            'ZohoCRM.modules.contacts.READ',
            'ZohoCRM.modules.contacts.UPDATE',
            'ZohoCRM.settings.fields.ALL',
            'ZohoCRM.org.READ',
            'ZohoCRM.coql.READ',
            'ZohoBooks.settings.READ',
            'ZohoBooks.accountants.READ',
            'ZohoBooks.contacts.CREATE',
            'ZohoBooks.contacts.READ',
            'ZohoBooks.invoices.CREATE',
            'ZohoBooks.invoices.READ',
            'ZohoBooks.invoices.UPDATE',
            'ZohoBooks.customerpayments.CREATE',
        ])),
        'api_version' => env('ZOHO_CRM_API_VERSION', 'v8'),
        // Which Contact fields receive the payment values is mapped per client on the
        // config page (see ZohoCrmPaymentSyncService).
    ],

    'quickbooks' => [
        'client_id'              => env('QB_CLIENT_ID'),
        'client_secret'          => env('QB_CLIENT_SECRET'),
        'client_id_production'     => env('QB_CLIENT_ID_PRODUCTION'),
        'client_secret_production' => env('QB_CLIENT_SECRET_PRODUCTION'),
        'redirect_uri'           => env('QB_REDIRECT_URI', rtrim(env('APP_URL', 'http://localhost'), '/').'/inbound/quickbooks/callback'),
        'scope'                  => env('QB_SCOPE', 'com.intuit.quickbooks.accounting'),
        'base_url'               => rtrim(env('QB_BASE_URL', 'https://sandbox-quickbooks.api.intuit.com'), '/'),
        'base_url_production'    => rtrim(env('QB_BASE_URL_PRODUCTION', 'https://quickbooks.api.intuit.com'), '/'),
        'oauth_base_url'         => rtrim(env('QB_OAUTH_BASE_URL', 'https://appcenter.intuit.com'), '/'),
        'token_url'              => rtrim(env('QB_TOKEN_URL', 'https://oauth.platform.intuit.com'), '/'),
        'webhook_callback_url'   => env('QB_WEBHOOK_CALLBACK_URL', rtrim(env('APP_URL', 'http://localhost'), '/').'/api/v1/inbound/webhooks/quickbooks'),
        'webhook_verifier_token' => env('QB_WEBHOOK_VERIFIER_TOKEN'),
        'minor_version'          => env('QB_MINOR_VERSION', '75'),
    ],

    'lawcus' => [
        'base_url'             => rtrim(env('LAWCUS_BASE_URL', 'https://app.lawcus.com'), '/'),
        'api_base_url'         => rtrim(env('LAWCUS_API_BASE_URL', env('LAWCUS_BASE_URL', 'https://app.lawcus.com')), '/'),
        'rest_api_base_url'    => rtrim(env('LAWCUS_REST_API_BASE_URL', 'https://api.us.lawcus.com'), '/'),
        'client_id'            => env('LAWCUS_CLIENT_ID'),
        'client_secret'        => env('LAWCUS_CLIENT_SECRET'),
        'redirect_uri'         => env('LAWCUS_REDIRECT_URI', rtrim(env('APP_URL', 'http://localhost'), '/').'/inbound/lawcus/callback'),
        'scope'                => env('LAWCUS_SCOPE', 'openid'),
        'webhook_callback_url' => env('LAWCUS_WEBHOOK_CALLBACK_URL', rtrim(env('APP_URL', 'http://localhost'), '/').'/api/v1/inbound/webhooks/lawcus'),
        'webhook_events'       => array_values(array_filter(array_map('trim', explode(',', env('LAWCUS_WEBHOOK_EVENTS', 'invoice.created'))))),
        'ops_alert_email'      => env('LAWCUS_OPS_ALERT_EMAIL'),
        // Matter activity feed entries SimpHub posts (LawcusMatterActivityService): SECURE_MESSAGE or PHONE.
        'activity_interaction_type' => env('LAWCUS_ACTIVITY_INTERACTION_TYPE', 'SECURE_MESSAGE'),
    ],

    // JobTread (Pave API). Field names and enums live in Modules\Inbound\Services\JobTreadPave;
    // the values marked "verify" there are unconfirmed until the first-day tests with HEP's grant key.
    'jobtread' => [
        'api_url'              => rtrim(env('JOBTREAD_API_URL', 'https://api.jobtread.com/pave'), '/'),
        'webhook_callback_url' => env('JOBTREAD_WEBHOOK_CALLBACK_URL', rtrim(env('APP_URL', 'http://localhost'), '/').'/api/v1/inbound/webhooks/jobtread'),
        // Names verified against the live API on 2026-11-27. Payment events let a payment recorded
        // in JobTread (check, card) close or reopen the SimpHub link right away instead of at the next poll.
        'webhook_events'       => array_values(array_filter(array_map('trim', explode(',', env('JOBTREAD_WEBHOOK_EVENTS', 'documentCreated,documentUpdated,documentSent,documentDeleted,documentPaymentCreated,documentPaymentDeleted'))))),
        // Payment written back for a customer receipt: credit or debit (first-day test #3).
        'payment_type'         => env('JOBTREAD_PAYMENT_TYPE', 'credit'),
        // Optional createPayment "source" value; left out when blank (its allowed values are unverified).
        'payment_source'       => env('JOBTREAD_PAYMENT_SOURCE'),
        // No published rate limits: at most one request per this many milliseconds per connection.
        'min_request_interval_ms' => (int) env('JOBTREAD_MIN_REQUEST_INTERVAL_MS', 350),
        // Attach JobTread's own invoice PDF instead of SimpHub's (first-day test #7). Off until verified.
        'native_pdf'           => (bool) env('JOBTREAD_NATIVE_PDF', false),
        'pdf_base_url'         => rtrim(env('JOBTREAD_PDF_BASE_URL', 'https://api.jobtread.com/t'), '/'),
        'ops_alert_email'      => env('JOBTREAD_OPS_ALERT_EMAIL'),

        // ── Safety switches while testing on a live JobTread account ──
        // Off: connecting does not register a webhook; the 5-minute poll finds invoices instead.
        'webhooks_enabled'     => (bool) env('JOBTREAD_WEBHOOKS_ENABLED', false),
        // Off: a SimpHub payment is not written back to JobTread (nothing is created there).
        'payment_writeback'    => (bool) env('JOBTREAD_PAYMENT_WRITEBACK', false),
        // Which invoices are processed and who is emailed is fixed in code while testing:
        // see Modules\Inbound\Services\JobTreadTestMailGuard::ALLOWED.
    ],

    'mindbody' => [
        'api_key' => env('MINDBODY_API_KEY'),
    ],

    'nmi' => [
        'collectjs_url'        => env('NMI_COLLECTJS_URL', 'https://secure.networkmerchants.com/token/Collect.js'),
        'collectjs_public_key' => env('NMI_COLLECTJS_PUBLIC_KEY'),
    ],

    'fluidpay' => [
        'base_url'              => rtrim(env('FLUIDPAY_BASE_URL', 'https://sandbox.fluidpay.com'), '/'),
        'base_url_production'   => rtrim(env('FLUIDPAY_BASE_URL_PRODUCTION', 'https://app.fluidpay.com'), '/'),
        'tokenizer_url'             => env('FLUIDPAY_TOKENIZER_URL'),
        'tokenizer_url_production'  => env('FLUIDPAY_TOKENIZER_URL_PRODUCTION'),
        'public_key'            => env('FLUIDPAY_PUBLIC_KEY'),
        'public_key_production' => env('FLUIDPAY_PUBLIC_KEY_PRODUCTION'),
        'api_key'               => env('FLUIDPAY_API_KEY'),
        'api_key_production'    => env('FLUIDPAY_API_KEY_PRODUCTION'),
        // Signing secret of the FluidPay webhook for subscription auto-pay, when clients share
        // SimpHub's FluidPay account (a client's own secret on its Subscriptions tab wins).
        'webhook_secret'        => env('FLUIDPAY_WEBHOOK_SECRET'),
    ],

    'wave' => [
        'base_url'             => rtrim(env('WAVE_BASE_URL', 'https://api.waveapps.com'), '/'),
        'graphql_url'          => env('WAVE_GRAPHQL_URL', 'https://gql.waveapps.com/graphql/public'),
        'client_id'            => env('WAVE_CLIENT_ID'),
        'client_secret'        => env('WAVE_CLIENT_SECRET'),
        'full_access_token'    => env('WAVE_FULL_ACCESS_TOKEN'),
        'redirect_uri'         => env('WAVE_REDIRECT_URI', rtrim(env('APP_URL', 'http://localhost'), '/').'/inbound/wave/callback'),
        'scope'                => env('WAVE_SCOPE', 'account:*'),
        'webhook_callback_url' => env('WAVE_WEBHOOK_CALLBACK_URL', rtrim(env('APP_URL', 'http://localhost'), '/').'/api/v1/inbound/webhooks/wave'),
        'webhook_secret'       => env('WAVE_WEBHOOK_SECRET'),
    ],

    // Paya GETI ACH status lookup, polled daily by PollAchSettlementsJob. The AuthGateway
    // WSDL we charge through has no status call, so this stays off (ACH notifications go
    // out at submit, as before) until Paya gives us the reporting service and method.
    'paya' => [
        'status_wsdl'   => env('PAYA_STATUS_WSDL'),
        'status_method' => env('PAYA_STATUS_METHOD'),
        // Paya's hosted bank form (AccountForm). Unset = the payment page uses SimpHub's own bank form.
        'developer_id'  => env('PAYA_DEVELOPER_ID'),
    ],

    // TerminalHub: provisions in-person terminals for a client's merchant (POST /v1/provisioning),
    // from the admin panel's Manage Terminals page. The domain differs per environment.
    'terminalhub' => [
        'base_url'      => rtrim((string) env('TERMINALHUB_BASE_URL', 'https://terminalhub.myreporthub.dev'), '/'),
        // OAuth client credentials. Token URL defaults to {base_url}/oauth/token.
        'token_url'     => env('TERMINALHUB_TOKEN_URL'),
        'client_id'     => env('TERMINALHUB_CLIENT_ID'),
        'client_secret' => env('TERMINALHUB_CLIENT_SECRET'),
        // TerminalHub stops a provisioning call itself at 75s, so wait longer than that.
        'timeout'       => (int) env('TERMINALHUB_TIMEOUT', 90),

        // Card-present API (/v1/cp, developer guide v2026.12.10.1). SimpHub signs every call
        // with its own ECDSA P-256 key. The private key is a secret: PEM with real or "\n"
        // line breaks, or the PEM base64-encoded. Sandbox key id: shk_sandbox_itl.
        'signing_key_id'      => env('TERMINALHUB_SIGNING_KEY_ID'),
        'signing_private_key' => env('TERMINALHUB_SIGNING_PRIVATE_KEY'),
        // TerminalHub's public keys, as JSON {"kid": "PEM"}. Empty on the sandbox URL means
        // TerminalHub's published sandbox key (thk_sandbox_2026_12); production must set it.
        'public_keys'         => env('TERMINALHUB_PUBLIC_KEYS'),
        'cp_timeout'          => (int) env('TERMINALHUB_CP_TIMEOUT', 30),
    ],

    // SimpHub Public API for third-party partners (/api/oauth/token, /api/v1/clients...).
    // SimpHub signs every answer with its own ECDSA P-256 key. The private key is a secret:
    // PEM with real or "\n" line breaks, or the PEM base64-encoded. Key id: "smk_" + 1-60 chars.
    'partner_api' => [
        'signing_key_id'      => env('PARTNER_API_SIGNING_KEY_ID'),
        'signing_private_key' => env('PARTNER_API_SIGNING_PRIVATE_KEY'),
        // Plain http is refused (not redirected) unless this is false (local development only).
        'require_https'       => (bool) env('PARTNER_API_REQUIRE_HTTPS', true),
        // Periods are read in the client's time zone; this one when the client has none.
        'default_timezone'    => env('PARTNER_API_DEFAULT_TIMEZONE', 'America/New_York'),
        'token_ttl'           => (int) env('PARTNER_API_TOKEN_TTL', 3600),
        // Calls a minute per partner, before 429 rate_limited.
        'rate_per_minute'     => (int) env('PARTNER_API_RATE_PER_MINUTE', 60),
    ],

    'payment' => [
        'host_url' => rtrim(env('PAYMENT_HOST_URL', env('APP_URL', 'http://localhost')), '/'),
    ],

    'booksync' => [
        'qb_client_id'     => env('BOOKSYNC_QB_CLIENT_ID'),
        'qb_client_secret' => env('BOOKSYNC_QB_CLIENT_SECRET'),
        'qb_redirect_uri'  => env('BOOKSYNC_QB_REDIRECT_URI', rtrim(env('APP_URL', 'http://localhost'), '/').'/booksync/setup/qb/callback'),
    ],

];
