<?php

use App\Modules\Finance\Http\Controllers\RegisterController;
use App\Modules\Finance\Http\Controllers\TitleController;
use App\Modules\Finance\Http\Controllers\TransactionController;
use Illuminate\Support\Facades\Route;

/*
| Fase 8A — Financeiro (FASE8_MODELO.md). TODAS em `tenant.required` e com `finance.view`. Cadastros exigem
| `finance.manage`; lançar, baixar e estornar passam também pelo FinanceAccess (permissão + acesso por obra).
| Saldo, extrato e fluxo de caixa: só quem vê a organização inteira (D-F03).
*/

Route::middleware(['tenant.required', 'can:finance.view'])->prefix('finance')->name('finance.')->group(function (): void {
    Route::get('summary', [RegisterController::class, 'summary'])->name('summary');
    Route::get('options', [RegisterController::class, 'options'])->name('options');
    Route::get('accounts', [RegisterController::class, 'accounts'])->name('accounts.index');
    Route::get('categories', [RegisterController::class, 'categories'])->name('categories.index');
    Route::middleware('can:finance.manage')->group(function (): void {
        Route::post('accounts', [RegisterController::class, 'storeAccount'])->name('accounts.store');
        Route::put('accounts/{uuid}', [RegisterController::class, 'updateAccount'])->whereUuid('uuid')->name('accounts.update');
        Route::post('categories', [RegisterController::class, 'storeCategory'])->name('categories.store');
        Route::put('categories/{uuid}', [RegisterController::class, 'updateCategory'])->whereUuid('uuid')->name('categories.update');
    });

    Route::get('transactions', [TransactionController::class, 'index'])->name('transactions.index');
    Route::post('transactions/{uuid}/reversal', [TransactionController::class, 'reverse'])->whereUuid('uuid')->name('transactions.reverse');

    Route::prefix('{direction}')->whereIn('direction', ['payables', 'receivables'])->group(function (): void {
        Route::get('/', [TitleController::class, 'index'])->name('titles.index');
        Route::post('/', [TitleController::class, 'store'])->name('titles.store');
        Route::prefix('{uuid}')->whereUuid('uuid')->group(function (): void {
            Route::get('/', [TitleController::class, 'show'])->name('titles.show');
            Route::put('/', [TitleController::class, 'update'])->name('titles.update');
            Route::post('cancel', [TitleController::class, 'cancel'])->name('titles.cancel');
            Route::post('settlements', [TitleController::class, 'settle'])->name('titles.settle');
        });
    });
});
