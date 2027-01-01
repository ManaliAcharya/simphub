<?php

use Illuminate\Support\Facades\Route;
use Modules\Boarding\Http\Controllers\Admin\ClientController as BoardingAdminClientController;
use Modules\Boarding\Http\Controllers\Portal\ClientPortalController as BoardingClientPortalController;
use Modules\Inbound\Http\Controllers\AdvancedMdIntegrationController;
use Modules\Inbound\Http\Controllers\ApiPartnersAdminController;
use Modules\Inbound\Http\Controllers\CardPaymentsAdminController;
use Modules\Inbound\Http\Controllers\TerminalPayController;
use Modules\Inbound\Http\Controllers\ClientConfigController;
use Modules\Inbound\Http\Controllers\ClioAuthController;
use Modules\Inbound\Http\Controllers\InvoiceHistoryController;
use Modules\Inbound\Http\Controllers\InvoicePdfController;
use Modules\Inbound\Http\Controllers\MindbodyController;
use Modules\Inbound\Http\Controllers\PmsAuthController;
use Modules\Inbound\Http\Controllers\PmsFeatureSettingsController;
use Modules\Inbound\Http\Controllers\PmsIntegrationController;
use Modules\Inbound\Http\Controllers\QuickBooksAuthController;
use Modules\Inbound\Http\Controllers\CustomPmsController;
use Modules\Inbound\Http\Controllers\SubscriptionSetupController;
use Modules\Inbound\Http\Controllers\TerminalClientController;
use Modules\Inbound\Http\Controllers\TerminalHubController;

Route::middleware('web')->group(function (): void {

    // ── Admin settings ────────────────────────────────────────────────────
    Route::prefix('inbound/settings')->name('inbound.settings.')->group(function (): void {
        Route::get('/pms-features', [PmsFeatureSettingsController::class, 'show'])->name('pms-features');
        Route::post('/pms-features', [PmsFeatureSettingsController::class, 'update'])->name('pms-features.update');
    });

    // ── API Partners: who may call the SimpHub Public API (super-admins only) ──
    Route::prefix('inbound/api-partners')->name('inbound.api-partners.')
        ->middleware(['auth', 'no-cache', 'admin.only', 'throttle:60,1'])
        ->group(function (): void {
            Route::get('/', [ApiPartnersAdminController::class, 'index'])->name('index');
            Route::post('/', [ApiPartnersAdminController::class, 'store'])->name('store');
            Route::get('/{partner}', [ApiPartnersAdminController::class, 'show'])->name('show');
            Route::put('/{partner}', [ApiPartnersAdminController::class, 'update'])->name('update');
            Route::post('/{partner}/status', [ApiPartnersAdminController::class, 'status'])->name('status');
            Route::post('/{partner}/secrets', [ApiPartnersAdminController::class, 'rotateSecret'])->name('secrets.rotate');
            Route::post('/{partner}/secrets/{secret}/revoke', [ApiPartnersAdminController::class, 'revokeSecret'])->name('secrets.revoke');
            Route::post('/{partner}/keys', [ApiPartnersAdminController::class, 'addKey'])->name('keys.add');
            Route::post('/{partner}/keys/sandbox', [ApiPartnersAdminController::class, 'generateKey'])->name('keys.sandbox');
            Route::post('/{partner}/keys/{key}/revoke', [ApiPartnersAdminController::class, 'revokeKey'])->name('keys.revoke');
            Route::post('/{partner}/clients/{client_id}/timezone', [ApiPartnersAdminController::class, 'clientTimezone'])->name('clients.timezone');
        });

    // ── Public / admin routes (no merchant login required) ────────────────
    Route::get('/setup/{provider}/{token}', [PmsIntegrationController::class, 'showByToken'])
        ->whereIn('provider', ['clio', 'zoho', 'zohocrm', 'lawcus', 'wave', 'quickbooks', 'mindbody', 'jobtread'])
        ->middleware(['merchant.auth', 'no-cache'])
        ->name('inbound.setup.share');

    Route::prefix('inbound/clients')->name('inbound.clients.')->group(function (): void {
        Route::middleware(['auth', 'no-cache'])->group(function (): void {
            Route::get('/', [ClientConfigController::class, 'index'])->name('index');
            Route::get('/create', [ClientConfigController::class, 'create'])->name('create');
            Route::post('/', [ClientConfigController::class, 'store'])->name('store');
            Route::get('/created', [ClientConfigController::class, 'created'])->name('created');

            //New routes for delete &  inactivate client
            Route::patch('/{client_id}',[ClientConfigController::class,'updateStatus'])->name('update-status');
            Route::delete('/{client_id}',[ClientConfigController::class,'destroy'])->name('destroy');

            // Manage Terminals: provision a client's in-person terminals in TerminalHub.
            Route::get('/{client_id}/terminals', [TerminalHubController::class, 'show'])->name('terminals');
            Route::post('/{client_id}/terminals', [TerminalHubController::class, 'provision'])
                ->middleware('throttle:20,1')
                ->name('terminals.provision');
            // Link existing: look up a device already in TerminalHub by serial number (read-only).
            Route::get('/{client_id}/terminals/device', [TerminalHubController::class, 'device'])
                ->middleware('throttle:30,1')
                ->name('terminals.device');
            // API test: run TerminalHub's read-only Parameters GETs and show the raw answer.
            Route::get('/{client_id}/terminals/api-test', [TerminalHubController::class, 'apiTest'])
                ->middleware('throttle:30,1')
                ->name('terminals.api-test');
            // Card payments (TerminalHub card-present): setup, URLs for ITL, signed test calls. Admins only.
            Route::get('/{client_id}/terminals/card-payments', [TerminalHubController::class, 'cardPayments'])
                ->name('terminals.card');
            Route::post('/{client_id}/terminals/card-payments', [TerminalHubController::class, 'cardPaymentsRun'])
                ->middleware('throttle:20,1')
                ->name('terminals.card.run');
            // Card payments actions: merchant on/off, settings, terminals, void/refund, needs checking.
            Route::post('/{client_id}/terminals/card-payments/{action}', [CardPaymentsAdminController::class, 'handle'])
                ->where('action', implode('|', CardPaymentsAdminController::ACTIONS))
                ->middleware('throttle:30,1')
                ->name('terminals.card.action');
        });

        // ── Boarding (ISO) client admin pages — additional to the shared flow above ──
        Route::prefix('boarding')->name('boarding.')->group(function (): void {
            // api-docs is also linked from the client's own portal, so it can't require an admin login.
            Route::get('/{clientId}/api-docs', [BoardingAdminClientController::class, 'apiDocs'])->name('api-docs');

            Route::middleware(['auth', 'no-cache'])->group(function (): void {
                Route::get('/{clientId}', [BoardingAdminClientController::class, 'show'])->name('show');
                Route::post('/{clientId}/toggle-status', [BoardingAdminClientController::class, 'toggleStatus'])->name('toggle-status');
                Route::post('/{clientId}/resend-invitation', [BoardingAdminClientController::class, 'resendInvitation'])->name('resend-invitation');
            });
        });

        Route::middleware(['merchant.auth', 'no-cache'])->group(function (): void {

            Route::post('/{pms_client_id}/gateways', [ClientConfigController::class, 'updateGateways'])->name('update-gateways');
            Route::post('/{pms_client_id}/gateway-credentials', [ClientConfigController::class, 'updateGatewayCredentials'])->name('update-gateway-credentials');
            Route::post('/{pms_client_id}/gateways/pause', [ClientConfigController::class, 'toggleGatewayPause'])->name('toggle-gateway-pause');
            Route::post('/{pms_client_id}/webhook-url', [ClientConfigController::class, 'updateWebhookUrl'])->name('update-webhook-url');
            Route::post('/{pms_client_id}/subscription-api-key', [ClientConfigController::class, 'generateSubscriptionApiKey'])->name('subscription-api-key');
            Route::post('/{pms_client_id}/subscription-billing-day', [ClientConfigController::class, 'updateSubscriptionBillingDay'])->name('subscription-billing-day');
            Route::post('/{pms_client_id}/subscription-autopay', [ClientConfigController::class, 'updateSubscriptionAutopay'])->name('subscription-autopay');
            Route::post('/{pms_client_id}/subscription-terms', [ClientConfigController::class, 'uploadSubscriptionTerms'])->name('subscription-terms.upload');
            Route::get('/{pms_client_id}/subscription-terms', [ClientConfigController::class, 'viewSubscriptionTerms'])->name('subscription-terms.view');
            Route::post('/{pms_client_id}/subscription-terms/remove', [ClientConfigController::class, 'removeSubscriptionTerms'])->name('subscription-terms.remove');
            Route::post('/{pms_client_id}/subscriptions/{subscription}/setup-link', [ClientConfigController::class, 'sendSubscriptionSetupLink'])
                ->whereNumber('subscription')->middleware('throttle:20,1')->name('subscription-setup-link');
            Route::post('/{pms_client_id}/fees', [ClientConfigController::class, 'updateFees'])->name('update-fees');
            Route::post('/{pms_client_id}/qb-settings', [ClientConfigController::class, 'updateQbSettings'])->name('update-qb-settings');
            Route::post('/{pms_client_id}/reminder-settings', [ClientConfigController::class, 'updateReminderSettings'])->name('update-reminder-settings');
            Route::post('/{pms_client_id}/mid-routes', [ClientConfigController::class, 'saveMidRoutes'])->name('save-mid-routes');
            Route::post('/{pms_client_id}/fluidpay-merchants', [ClientConfigController::class, 'fluidpayMerchants'])->name('fluidpay-merchants');
            Route::post('/{pms_client_id}/fluidpay-processors', [ClientConfigController::class, 'fluidpayProcessors'])->name('fluidpay-processors');
            Route::post('/{pms_client_id}/fluidpay-test-credentials', [ClientConfigController::class, 'testFluidpayCredentials'])->name('fluidpay-test-credentials');
            Route::post('/{pms_client_id}/paya-test-credentials', [ClientConfigController::class, 'testPayaCredentials'])->name('paya-test-credentials');
            Route::post('/{pms_client_id}/logo', [ClientConfigController::class, 'uploadLogo'])->name('upload-logo');
            Route::delete('/{pms_client_id}/logo', [ClientConfigController::class, 'removeLogo'])->name('remove-logo');
            Route::post('/{pms_client_id}/notification-settings', [ClientConfigController::class, 'updateNotificationSettings'])->name('update-notification-settings');
            Route::post('/{pms_client_id}/email-config', [ClientConfigController::class, 'updateEmailConfig'])->name('update-email-config');
            Route::get('/terminal-created', [TerminalClientController::class, 'created'])->name('terminal-created');
            Route::get('/api-docs', [CustomPmsController::class, 'apiDocs'])->name('api-docs');
            Route::get('/{pms_client_id}/subscription-api-docs', [CustomPmsController::class, 'subscriptionApiDocs'])->name('subscription-api-docs');
            Route::get('/{pms_client_id}/{action}', [ClientConfigController::class, 'redirectAction'])
                ->where('action', 'email-config|fees|gateways|gateway-credentials|webhook-url|notification-settings|qb-settings|mid-routes|logo')
                ->name('redirect-action');
            Route::post('/{pms_client_id}/invoices/{invoice}/resend', [ClientConfigController::class, 'resendInvoice'])->name('resend-invoice');
            Route::post('/{pms_client_id}/invoices/{invoice}/reminders', [ClientConfigController::class, 'updateInvoiceReminders'])->name('invoice-reminders');
            Route::get('/{pms_client_id}/invoices/{invoice}/history', [InvoiceHistoryController::class, 'show'])->name('invoice-history');
            Route::get('/{pms_client_id}/invoices/{invoice}/pdf', [InvoicePdfController::class, 'show'])->middleware('throttle:30,1')->name('invoice-pdf');
            // Pay on terminal (TerminalHub card-present) from the invoice list.
            Route::post('/{pms_client_id}/invoices/{invoice}/terminal-pay', [TerminalPayController::class, 'send'])->middleware('throttle:20,1')->name('terminal-pay');
            Route::post('/{pms_client_id}/invoices/{invoice}/terminal-withdraw', [TerminalPayController::class, 'withdraw'])->middleware('throttle:20,1')->name('terminal-withdraw');
            Route::post('/{pms_client_id}/invoices/{invoice}/terminal-retry', [TerminalPayController::class, 'retry'])->middleware('throttle:20,1')->name('terminal-retry');
            Route::get('/{pms_client_id}/invoices/terminal-status', [TerminalPayController::class, 'status'])->middleware('throttle:120,1')->name('terminal-status');

        });
    });

    Route::middleware(['merchant.auth', 'no-cache'])->group(function (): void {

        Route::post('/inbound/zoho/default-account', [PmsIntegrationController::class, 'saveZohoDefaultAccount'])
            ->name('inbound.zoho.default-account');

        Route::post('/inbound/zohocrm/contact-fields', [PmsIntegrationController::class, 'saveZohoCrmContactFields'])
            ->name('inbound.zohocrm.contact-fields');

        Route::post('/inbound/zohocrm/books-settings', [PmsIntegrationController::class, 'saveZohoCrmBooksSettings'])
            ->name('inbound.zohocrm.books-settings');

        Route::post('/inbound/zohocrm/books-retry', [PmsIntegrationController::class, 'retryZohoCrmBooksSync'])
            ->name('inbound.zohocrm.books-retry');

        Route::post('/inbound/clio/default-bank-account', [PmsIntegrationController::class, 'saveClioDefaultBankAccount'])
            ->name('inbound.clio.default-bank-account');

        Route::post('/inbound/clio/trust-settings', [PmsIntegrationController::class, 'saveClioTrustSettings'])
            ->name('inbound.clio.trust-settings');

        Route::post('/inbound/quickbooks/default-account', [PmsIntegrationController::class, 'saveQbDefaultAccount'])
            ->name('inbound.quickbooks.default-account');

        Route::post('/inbound/quickbooks/surcharge-account', [PmsIntegrationController::class, 'saveQbSurchargeAccount'])
            ->name('inbound.quickbooks.surcharge-account');

        Route::post('/inbound/quickbooks/auto-resend-toggle', [PmsIntegrationController::class, 'saveAutoResendToggle'])
            ->name('inbound.quickbooks.auto-resend-toggle');

        Route::post('/inbound/clio/auto-resend-toggle', [PmsIntegrationController::class, 'saveAutoResendToggle'])
            ->name('inbound.clio.auto-resend-toggle');

        Route::post('/inbound/zoho/auto-resend-toggle', [PmsIntegrationController::class, 'saveAutoResendToggle'])
            ->name('inbound.zoho.auto-resend-toggle');

        Route::post('/inbound/wave/auto-resend-toggle', [PmsIntegrationController::class, 'saveAutoResendToggle'])
            ->name('inbound.wave.auto-resend-toggle');

        Route::post('/inbound/lawcus/auto-resend-toggle', [PmsIntegrationController::class, 'saveAutoResendToggle'])
            ->name('inbound.lawcus.auto-resend-toggle');

        Route::post('/inbound/quickbooks/surcharge-toggle', [PmsIntegrationController::class, 'saveQbSurchargeToggle'])
            ->name('inbound.quickbooks.surcharge-toggle');

        Route::post('/inbound/quickbooks/pdf-mode', [PmsIntegrationController::class, 'saveQbPdfMode'])
            ->name('inbound.quickbooks.pdf-mode');

        Route::post('/inbound/lawcus/default-bank-account', [PmsIntegrationController::class, 'saveLawcusDefaultBankAccount'])
            ->name('inbound.lawcus.default-bank-account');

        Route::post('/inbound/lawcus/trust-settings', [PmsIntegrationController::class, 'saveLawcusTrustSettings'])
            ->name('inbound.lawcus.trust-settings');
        Route::post('/inbound/lawcus/ach-settings', [PmsIntegrationController::class, 'saveLawcusAchSettings'])
            ->name('inbound.lawcus.ach-settings');

        Route::post('/inbound/lawcus/connect-token', [PmsAuthController::class, 'connectLawcusToken'])
            ->name('inbound.lawcus.connect-token');

        Route::post('/inbound/wave/default-account', [PmsIntegrationController::class, 'saveWaveDefaultAccount'])
            ->name('inbound.wave.default-account');

        Route::post('/inbound/wave/surcharge-toggle', [PmsIntegrationController::class, 'saveWaveSurchargeToggle'])
            ->name('inbound.wave.surcharge-toggle');

        Route::post('/inbound/wave/surcharge-account', [PmsIntegrationController::class, 'saveWaveSurchargeAccount'])
            ->name('inbound.wave.surcharge-account');

        Route::post('/inbound/jobtread/connect-key', [PmsAuthController::class, 'connectJobTreadKey'])
            ->name('inbound.jobtread.connect-key');

        Route::post('/inbound/jobtread/disconnect', [PmsAuthController::class, 'disconnectJobTread'])
            ->name('inbound.jobtread.disconnect');

        Route::post('/inbound/jobtread/auto-resend-toggle', [PmsIntegrationController::class, 'saveAutoResendToggle'])
            ->name('inbound.jobtread.auto-resend-toggle');
    });

    // OAuth callbacks — initiated by external provider, no session cookie present
    foreach (['clio', 'zoho', 'zohocrm', 'lawcus', 'wave', 'jobtread'] as $provider) {

        Route::prefix("inbound/{$provider}")
            ->name("inbound.{$provider}.")
            ->middleware(['merchant.auth', 'no-cache'])
            ->group(function () use ($provider): void {

                Route::get('/', [PmsIntegrationController::class, 'show'])
                    ->defaults('provider', $provider)
                    ->name('page');

                Route::get('/connect', [PmsAuthController::class, 'redirect'])
                    ->defaults('provider', $provider)
                    ->name('connect');
            });

        Route::prefix("inbound/{$provider}")
            ->name("inbound.{$provider}.")
            ->group(function () use ($provider): void {

                Route::get('/share/{token}', [PmsIntegrationController::class, 'showByToken'])
                    ->defaults('provider', $provider)
                    ->name('share');

                Route::get('/callback', [PmsAuthController::class, 'callback'])
                    ->defaults('provider', $provider)
                    ->name('callback');
            });
    }

    Route::prefix('inbound/mindbody')->name('inbound.mindbody.')->group(function (): void {
        Route::get('/', [MindbodyController::class, 'show'])->name('page');
        Route::post('/connect', [MindbodyController::class, 'connect'])->name('connect');
        Route::post('/disconnect', [MindbodyController::class, 'disconnect'])->name('disconnect');
        Route::post('/settings', [MindbodyController::class, 'saveSettings'])->name('settings');
    });

    Route::prefix('inbound/advancedmd')->name('inbound.advancedmd.')->middleware(['merchant.auth', 'no-cache'])->group(function (): void {
        Route::get('/', [AdvancedMdIntegrationController::class, 'show'])->name('page');
        Route::post('/connect', [AdvancedMdIntegrationController::class, 'connect'])->name('connect');
        Route::post('/disconnect', [AdvancedMdIntegrationController::class, 'disconnect'])->name('disconnect');
    });

    // ── Boarding (ISO) clients — same URL space/shell as PMS clients, separate DB ──
    Route::prefix('inbound/boarding')->name('inbound.boarding.')->middleware(['merchant.auth', 'no-cache'])->group(function (): void {
        Route::get('/', [BoardingClientPortalController::class, 'show'])->name('page');
        Route::post('/master-links', [BoardingClientPortalController::class, 'updateMasterLinks'])->name('master-links');
        Route::post('/webhook-url', [BoardingClientPortalController::class, 'updateWebhookUrl'])->name('webhook-url');
    });


    Route::prefix('inbound/quickbooks')
        ->name('inbound.quickbooks.')
        ->group(function (): void {

            // Merchant-only pages
            Route::middleware(['merchant.auth', 'no-cache'])->group(function (): void {
                Route::get('/', [PmsIntegrationController::class, 'show'])
                    ->defaults('provider', 'quickbooks')
                    ->name('page');

                Route::get('/connect', [PmsAuthController::class, 'redirect'])
                    ->defaults('provider', 'quickbooks')
                    ->name('connect');

                Route::get('/select-company', [QuickBooksAuthController::class, 'selectCompany'])
                    ->name('select-company');

                Route::post('/confirm-company', [QuickBooksAuthController::class, 'confirmCompany'])
                    ->name('confirm-company');

                Route::post('/disconnect', [QuickBooksAuthController::class, 'disconnect'])->name('disconnect');

                Route::post('/refresh-company-name', [PmsIntegrationController::class, 'refreshQbCompanyName'])
                    ->name('refresh-company-name');
            });

            // Public routes
            Route::get('/share/{token}', [PmsIntegrationController::class, 'showByToken'])
                ->defaults('provider', 'quickbooks')
                ->name('share');

            Route::get('/callback', [QuickBooksAuthController::class, 'callback'])
                ->name('callback');
        });

    // Separate Wave routes
    Route::prefix('inbound/wave')->name('inbound.wave.')->middleware(['merchant.auth', 'no-cache'])->group(function (): void {

        Route::post('/disconnect', [PmsAuthController::class, 'disconnect'])->name('disconnect');
    });

    // Zoho Books and Zoho CRM disconnect
    foreach (['zoho', 'zohocrm'] as $zohoProvider) {
        Route::post("/inbound/{$zohoProvider}/disconnect", [PmsAuthController::class, 'disconnectZoho'])
            ->defaults('provider', $zohoProvider)
            ->middleware(['merchant.auth', 'no-cache'])
            ->name("inbound.{$zohoProvider}.disconnect");
    }

    // Separate Clio routes
    Route::prefix('inbound/clio')->name('inbound.clio.')->middleware(['merchant.auth', 'no-cache'])->group(function (): void {

        Route::post('/disconnect', [ClioAuthController::class, 'disconnect'])->name('disconnect');
    });

    // Public card setup page for Zoho CRM subscriptions on card auto-pay (the emailed link).
    Route::prefix('subscription-setup')->name('subscription.setup.')->middleware(['no-cache', 'throttle:60,1'])->group(function (): void {
        Route::get('/{token}', [SubscriptionSetupController::class, 'show'])->name('show');
        Route::get('/{token}/terms', [SubscriptionSetupController::class, 'terms'])->name('terms');
        Route::post('/{token}', [SubscriptionSetupController::class, 'store'])->middleware('throttle:10,1')->name('store');
    });
});
