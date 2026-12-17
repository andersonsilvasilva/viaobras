<?php

use App\Modules\Platform\Http\Controllers\MercadoPagoWebhookController;
use App\Modules\Platform\Http\Controllers\PlatformAiController;
use App\Modules\Platform\Http\Controllers\PlatformBackupController;
use App\Modules\Platform\Http\Controllers\PlatformMailController;
use App\Modules\Platform\Http\Controllers\PlatformOrganizationController;
use App\Modules\Platform\Http\Controllers\PlatformSubscriptionController;
use App\Modules\Platform\Http\Controllers\PlatformWhatsappController;
use App\Modules\Platform\Services\MailTemplates;
use Illuminate\Support\Facades\Route;

/*
| Administração da PLATAFORMA (D-P113): fora das organizações, sem tenant. TODAS exigem o administrador da plataforma,
| por sessão de navegador. Nenhuma devolve dados de NEGÓCIO das organizações
| (delas, só nome, situação, plano, contagens de uso e o convite do primeiro administrador).
*/

Route::middleware(['authenticated', 'platform.admin'])->prefix('platform/mail')->name('platform.mail.')->group(function (): void {
    Route::get('/', [PlatformMailController::class, 'show'])->name('show');

    // o que envia e-mail ou confere senha tem limite de tentativas
    Route::middleware('throttle:10,1')->group(function (): void {
        Route::put('mailbox', [PlatformMailController::class, 'updateMailbox'])->name('mailbox.update');
        Route::delete('mailbox', [PlatformMailController::class, 'useServer'])->name('mailbox.destroy');
        Route::post('test', [PlatformMailController::class, 'test'])->name('test');
        Route::post('templates/{key}/test', [PlatformMailController::class, 'testTemplate'])->whereIn('key', MailTemplates::KEYS)->name('templates.test');
    });

    Route::prefix('templates/{key}')->whereIn('key', MailTemplates::KEYS)->group(function (): void {
        Route::put('/', [PlatformMailController::class, 'updateTemplate'])->name('templates.update');
        Route::delete('/', [PlatformMailController::class, 'restoreTemplate'])->name('templates.restore');
        Route::post('preview', [PlatformMailController::class, 'preview'])->name('templates.preview');
    });
});

Route::middleware(['authenticated', 'platform.admin'])->prefix('platform/whatsapp')->name('platform.whatsapp.')->group(function (): void {
    Route::get('/', [PlatformWhatsappController::class, 'show'])->name('show');
    Route::post('test', [PlatformWhatsappController::class, 'test'])->middleware('throttle:5,1')->name('test');
    Route::post('disconnect', [PlatformWhatsappController::class, 'disconnect'])->middleware('throttle:5,1')->name('disconnect');
});

Route::middleware(['authenticated', 'platform.admin'])->prefix('platform/backup')->name('platform.backup.')->group(function (): void {
    Route::get('/', [PlatformBackupController::class, 'show'])->name('show');
    Route::middleware('throttle:10,1')->group(function (): void {
        Route::post('run', [PlatformBackupController::class, 'run'])->name('run');
        Route::post('restore-test', [PlatformBackupController::class, 'restoreTest'])->name('restore-test');
    });
});

Route::middleware(['authenticated', 'platform.admin'])->prefix('platform/organizations')->name('platform.organizations.')->group(function (): void {
    Route::get('/', [PlatformOrganizationController::class, 'index'])->name('index');

    Route::middleware('throttle:10,1')->group(function (): void {
        Route::post('/', [PlatformOrganizationController::class, 'store'])->name('store');
        Route::put('{uuid}', [PlatformOrganizationController::class, 'update'])->whereUuid('uuid')->name('update');
        Route::delete('{uuid}', [PlatformOrganizationController::class, 'destroy'])->whereUuid('uuid')->name('destroy');
        Route::post('{uuid}/suspend', [PlatformOrganizationController::class, 'suspend'])->whereUuid('uuid')->name('suspend');
        Route::post('{uuid}/reactivate', [PlatformOrganizationController::class, 'reactivate'])->whereUuid('uuid')->name('reactivate');
        Route::put('{uuid}/plan', [PlatformOrganizationController::class, 'updatePlan'])->whereUuid('uuid')->name('plan');
        Route::post('{uuid}/admin-invitation', [PlatformOrganizationController::class, 'inviteAdmin'])->whereUuid('uuid')->name('invite-admin');
    });
});

Route::middleware(['authenticated', 'platform.admin'])->prefix('platform/subscriptions')->name('platform.subscriptions.')->group(function (): void {
    Route::get('/', [PlatformSubscriptionController::class, 'index'])->name('index');
    Route::get('provider', [PlatformSubscriptionController::class, 'provider'])->name('provider');
    Route::get('{uuid}', [PlatformSubscriptionController::class, 'show'])->whereUuid('uuid')->name('show');

    Route::middleware('throttle:20,1')->group(function (): void {
        Route::post('/', [PlatformSubscriptionController::class, 'store'])->name('store');
        Route::post('{uuid}/cancel', [PlatformSubscriptionController::class, 'cancel'])->whereUuid('uuid')->name('cancel');
        Route::delete('{uuid}', [PlatformSubscriptionController::class, 'destroy'])->whereUuid('uuid')->name('destroy');
        Route::post('{uuid}/invoices', [PlatformSubscriptionController::class, 'issue'])->whereUuid('uuid')->name('invoices.issue');
        Route::post('invoices/{uuid}/cancel', [PlatformSubscriptionController::class, 'cancelInvoice'])->whereUuid('uuid')->name('invoices.cancel');
        Route::post('invoices/{uuid}/payments', [PlatformSubscriptionController::class, 'pay'])->whereUuid('uuid')->name('invoices.pay');
        Route::put('provider', [PlatformSubscriptionController::class, 'saveProvider'])->name('provider.save');
        Route::delete('provider', [PlatformSubscriptionController::class, 'removeProvider'])->name('provider.remove');
        Route::post('invoices/{uuid}/charges', [PlatformSubscriptionController::class, 'charge'])->whereUuid('uuid')->name('invoices.charge');
        Route::post('invoices/{uuid}/send', [PlatformSubscriptionController::class, 'sendInvoice'])->whereUuid('uuid')->name('invoices.send');
        Route::post('payments/{uuid}/reverse', [PlatformSubscriptionController::class, 'reversePayment'])->whereUuid('uuid')->name('payments.reverse');
    });
});

/*
| IA assistiva: chave da Anthropic e modelo (só o administrador da plataforma).
*/
Route::middleware(['authenticated', 'platform.admin'])->prefix('platform/ai')->name('platform.ai.')->group(function (): void {
    Route::get('/', [PlatformAiController::class, 'show'])->name('show');
    Route::middleware('throttle:20,1')->group(function (): void {
        Route::put('/', [PlatformAiController::class, 'save'])->name('save');
        Route::delete('/', [PlatformAiController::class, 'remove'])->name('remove');
    });
});

/*
| Aviso do Mercado Pago: público, protegido pela assinatura do aviso (ver MercadoPagoWebhookController).
*/
Route::post('webhooks/mercadopago', [MercadoPagoWebhookController::class, 'handle'])->middleware('throttle:300,1')->name('webhooks.mercadopago');
