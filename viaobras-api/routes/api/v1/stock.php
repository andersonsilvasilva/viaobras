<?php

use App\Modules\Stock\Http\Controllers\StockController;
use Illuminate\Support\Facades\Route;

/*
| Fase 7C — Estoque (depósitos, saldos, movimentações, saída, transferência e ajustes). TODAS em `tenant.required` e
| com `stock.view`. O que cada um pode FAZER (movimentar, aprovar ajuste) depende da permissão e do acesso à obra do
| depósito: StockAccess.
*/

Route::middleware(['tenant.required', 'can:stock.view'])->group(function (): void {
    Route::get('warehouses', [StockController::class, 'warehouses'])->name('warehouses.index');
    Route::post('warehouses', [StockController::class, 'storeWarehouse'])->name('warehouses.store');
    Route::put('warehouses/{uuid}', [StockController::class, 'updateWarehouse'])->whereUuid('uuid')->name('warehouses.update');

    Route::prefix('stock')->group(function (): void {
        Route::get('balances', [StockController::class, 'balances'])->name('stock.balances');
        Route::get('movements', [StockController::class, 'movements'])->name('stock.movements');
        Route::get('summary', [StockController::class, 'summary'])->name('stock.summary');
        Route::put('items/{uuid}', [StockController::class, 'setMinimum'])->whereUuid('uuid')->name('stock.items.minimum');
        Route::post('issues', [StockController::class, 'issue'])->name('stock.issues.store');
        Route::post('transfers', [StockController::class, 'transfer'])->name('stock.transfers.store');
        Route::get('adjustments', [StockController::class, 'adjustments'])->name('stock.adjustments.index');
        Route::post('adjustments', [StockController::class, 'storeAdjustment'])->name('stock.adjustments.store');
        Route::post('adjustments/{uuid}/decide', [StockController::class, 'decideAdjustment'])->whereUuid('uuid')->name('stock.adjustments.decide');
    });
});
