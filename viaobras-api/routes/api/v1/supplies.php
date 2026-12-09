<?php

use App\Modules\Supplies\Http\Controllers\GoodsReceiptController;
use App\Modules\Supplies\Http\Controllers\PurchaseOrderController;
use App\Modules\Supplies\Http\Controllers\PurchaseRequestController;
use App\Modules\Supplies\Http\Controllers\QuotationController;
use App\Modules\Supplies\Services\PurchaseOrderWorkflow;
use App\Modules\Supplies\Services\PurchaseRequestWorkflow;
use Illuminate\Support\Facades\Route;

/*
| Fase 7A — Solicitações de materiais (sempre de uma obra). TODAS em `tenant.required` e com `supplies.view`. O que
| cada um pode FAZER (solicitar, aprovar) depende da solicitação, da situação e do acesso à obra: PurchaseRequestAccess.
*/

Route::middleware(['tenant.required', 'can:supplies.view'])->prefix('purchase-requests')->group(function (): void {
    Route::get('/', [PurchaseRequestController::class, 'index'])->name('purchase-requests.index');
    Route::post('/', [PurchaseRequestController::class, 'store'])->name('purchase-requests.store');
    Route::get('summary', [PurchaseRequestController::class, 'summary'])->name('purchase-requests.summary');
    // o previsto no planejamento é dado do planejamento: exige também vê-lo
    Route::get('planning', [PurchaseRequestController::class, 'planning'])->middleware('can:schedules.view')->name('purchase-requests.planning');

    Route::prefix('{uuid}')->whereUuid('uuid')->group(function (): void {
        Route::get('/', [PurchaseRequestController::class, 'show'])->name('purchase-requests.show');
        Route::put('/', [PurchaseRequestController::class, 'update'])->name('purchase-requests.update');
        Route::delete('/', [PurchaseRequestController::class, 'destroy'])->name('purchase-requests.destroy');
        Route::post('workflow/{action}', [PurchaseRequestController::class, 'workflow'])
            ->whereIn('action', PurchaseRequestWorkflow::ACTIONS)->name('purchase-requests.workflow');
    });
});

/*
| Fase 7B — Cotações e pedidos de compra (de uma solicitação aprovada). TODAS em `tenant.required` e com
| `supplies.view`. O que cada um pode FAZER (cotar, pedir, aprovar, lançar no Financeiro) depende da permissão, da
| situação e do acesso à obra: PurchasingAccess.
*/

Route::middleware(['tenant.required', 'can:supplies.view'])->prefix('quotations')->group(function (): void {
    Route::get('/', [QuotationController::class, 'index'])->name('quotations.index');
    Route::post('/', [QuotationController::class, 'store'])->name('quotations.store');

    Route::prefix('{uuid}')->whereUuid('uuid')->group(function (): void {
        Route::get('/', [QuotationController::class, 'show'])->name('quotations.show');
        Route::put('suppliers', [QuotationController::class, 'saveSupplier'])->name('quotations.suppliers.save');
        Route::delete('suppliers/{supplierUuid}', [QuotationController::class, 'removeSupplier'])->whereUuid('supplierUuid')->name('quotations.suppliers.remove');
        Route::post('cancel', [QuotationController::class, 'cancel'])->name('quotations.cancel');
        Route::post('order', [QuotationController::class, 'order'])->name('quotations.order');
    });
});

Route::middleware(['tenant.required', 'can:supplies.view'])->prefix('purchase-orders')->group(function (): void {
    Route::get('/', [PurchaseOrderController::class, 'index'])->name('purchase-orders.index');
    Route::post('/', [PurchaseOrderController::class, 'store'])->name('purchase-orders.store');
    Route::get('summary', [PurchaseOrderController::class, 'summary'])->name('purchase-orders.summary');

    Route::prefix('{uuid}')->whereUuid('uuid')->group(function (): void {
        Route::get('/', [PurchaseOrderController::class, 'show'])->name('purchase-orders.show');
        Route::put('/', [PurchaseOrderController::class, 'update'])->name('purchase-orders.update');
        Route::delete('/', [PurchaseOrderController::class, 'destroy'])->name('purchase-orders.destroy');
        Route::post('workflow/{action}', [PurchaseOrderController::class, 'workflow'])
            ->whereIn('action', PurchaseOrderWorkflow::ACTIONS)->name('purchase-orders.workflow');
        Route::post('title', [PurchaseOrderController::class, 'bill'])->name('purchase-orders.bill');
        Route::post('receipts', [GoodsReceiptController::class, 'store'])->name('purchase-orders.receipts.store');
    });
});

/*
| Fase 7C — Recebimentos de material. `supplies.view` na rota; receber e estornar: `supplies.receive` + obra
| (PurchasingAccess::canReceive).
*/

Route::middleware(['tenant.required', 'can:supplies.view'])->prefix('receipts')->group(function (): void {
    Route::get('/', [GoodsReceiptController::class, 'index'])->name('receipts.index');

    Route::prefix('{uuid}')->whereUuid('uuid')->group(function (): void {
        Route::get('/', [GoodsReceiptController::class, 'show'])->name('receipts.show');
        Route::post('cancel', [GoodsReceiptController::class, 'cancel'])->name('receipts.cancel');
    });
});
