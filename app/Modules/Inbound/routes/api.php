<?php

use Illuminate\Support\Facades\Route;
use Modules\Inbound\Http\Controllers\CrmInvoiceController;
use Modules\Inbound\Http\Controllers\CrmRefundController;
use Modules\Inbound\Http\Controllers\CrmTransactionController;
use Modules\Inbound\Http\Controllers\EmailConfigController;
use Modules\Inbound\Http\Controllers\FluidPayWebhookController;
use Modules\Inbound\Http\Controllers\InvoiceIngestionController;
use Modules\Inbound\Http\Controllers\MindbodyWebhookController;
use Modules\Inbound\Http\Controllers\SubscriptionController;
use Modules\Inbound\Http\Controllers\TerminalHubCallbackController;
use Modules\Inbound\Http\Controllers\WebhookController;
use Modules\Inbound\Http\Controllers\PartnerApi\ClientsController as PartnerClientsController;
use Modules\Inbound\Http\Controllers\PartnerApi\OpenApiController as PartnerOpenApiController;
use Modules\Inbound\Http\Controllers\PartnerApi\TokenController as PartnerTokenController;
use Modules\Inbound\Http\Middleware\CrmApiAuth;
use Modules\Inbound\Http\Middleware\PartnerApiAuth;
use Modules\Inbound\Services\PartnerApi\PartnerApiScopes;
use Modules\Inbound\Http\Middleware\SubscriptionApiAuth;

Route::prefix('v1/inbound')->name('inbound.')->group(function () {
    // FluidPay subscription card auto-pay events; signature checked in the controller.
    // Registered before {source} so it is not taken for a PMS webhook.
    Route::post('/webhooks/fluidpay', FluidPayWebhookController::class)
        ->middleware('throttle:300,1')
        ->name('webhooks.fluidpay');
    Route::post('/webhooks/{source}', WebhookController::class)->name('webhooks.receive');
    Route::post('/webhooks/mindbody/{siteId}', MindbodyWebhookController::class)->name('webhooks.mindbody');
    Route::post('/invoices/{source}', [InvoiceIngestionController::class, 'store'])->name('invoices.store');
});

Route::prefix('v1')->name('crm.')->middleware(CrmApiAuth::class)->group(function () {
    Route::post('/invoices',                              [CrmInvoiceController::class, 'store'])->name('invoices.store');
    Route::get('/invoices/{invoice_id}',                  [CrmInvoiceController::class, 'show'])->name('invoices.show');
    Route::post('/invoices/{invoice_id}/cancel',          [CrmInvoiceController::class, 'cancel'])->name('invoices.cancel');
    Route::get('/transactions',                           [CrmTransactionController::class, 'index'])->name('transactions.index');
    Route::post('/transactions/{transaction_id}/cancel',  [CrmTransactionController::class, 'cancel'])->name('transactions.cancel');
    Route::post('/refunds',                               [CrmRefundController::class, 'store'])->name('refunds.store');

    Route::get('/clients/{client_id}/email-config',        [EmailConfigController::class, 'show'])->name('email-config.show');
    Route::put('/clients/{client_id}/email-config',        [EmailConfigController::class, 'update'])->name('email-config.update');
    Route::post('/clients/{client_id}/email-config/logo',  [EmailConfigController::class, 'uploadLogo'])->name('email-config.logo');
});

// Zoho CRM subscription API — authenticated with the client's subscription API key.
Route::prefix('v1/subscriptions')
    ->name('subscriptions.')
    ->middleware([SubscriptionApiAuth::class, 'throttle:60,1'])
    ->group(function () {
        Route::post('/subscribe',   [SubscriptionController::class, 'subscribe'])->name('subscribe');
        Route::post('/unsubscribe', [SubscriptionController::class, 'unsubscribe'])->name('unsubscribe');
        Route::post('/update-amount', [SubscriptionController::class, 'updateAmount'])->name('update-amount');
    });

// TerminalHub card-present: the webhook receiver and ad-hoc price URL TerminalHub calls.
// Public; every call is checked against TerminalHub's signature in the controller.
Route::prefix('v1/terminalhub')
    ->name('terminalhub.cp.')
    ->middleware('throttle:300,1')
    ->group(function () {
        Route::post('/webhook', [TerminalHubCallbackController::class, 'webhook'])->name('webhook');
        Route::post('/price', [TerminalHubCallbackController::class, 'price'])->name('price');
    });

// SimpHub Public API for third-party partners. /oauth/token takes client credentials; every
// other call is signed by the partner and every answer is signed by SimpHub (PartnerApiAuth).
Route::post('/oauth/token', [PartnerTokenController::class, 'issue'])
    ->middleware('throttle:120,1')
    ->name('partner.token');
Route::get('/v1/openapi.json', PartnerOpenApiController::class)
    ->middleware('throttle:60,1')
    ->name('partner.openapi');
Route::prefix('v1')->name('partner.')->middleware('throttle:600,1')->group(function () {
    Route::get('/clients', [PartnerClientsController::class, 'index'])
        ->middleware(PartnerApiAuth::class.':'.PartnerApiScopes::CLIENTS_READ)
        ->name('clients.index');
    Route::get('/clients/{client_id}/transactions', [PartnerClientsController::class, 'transactions'])
        ->middleware(PartnerApiAuth::class.':'.PartnerApiScopes::TRANSACTIONS_READ)
        ->name('clients.transactions');
});
