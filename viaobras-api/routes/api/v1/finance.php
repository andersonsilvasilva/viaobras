<?php

use App\Modules\Finance\Http\Controllers\BankController;
use App\Modules\Finance\Http\Controllers\EntryController;
use App\Modules\Finance\Http\Controllers\ManagementReportController;
use App\Modules\Finance\Http\Controllers\RegisterController;
use App\Modules\Finance\Http\Controllers\ReportController;
use App\Modules\Finance\Http\Controllers\ReportExportController;
use App\Modules\Finance\Http\Controllers\ReportLayoutController;
use App\Modules\Finance\Http\Controllers\StageController;
use App\Modules\Finance\Http\Controllers\StatementController;
use App\Modules\Finance\Http\Controllers\TitleController;
use App\Modules\Finance\Http\Controllers\TransactionController;
use App\Modules\Finance\Http\Controllers\TransferController;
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
    Route::get('cost-centers', [RegisterController::class, 'costCenters'])->name('cost-centers.index');
    Route::get('payment-methods', [RegisterController::class, 'paymentMethods'])->name('payment-methods.index');
    Route::get('banks/cities', [BankController::class, 'cities'])->name('banks.cities');
    Route::get('banks', [BankController::class, 'banks'])->name('banks.index');
    Route::get('bank-branches', [BankController::class, 'branches'])->name('bank-branches.index');
    Route::middleware('can:finance.manage')->group(function (): void {
        Route::post('accounts', [RegisterController::class, 'storeAccount'])->name('accounts.store');
        Route::put('accounts/{uuid}', [RegisterController::class, 'updateAccount'])->whereUuid('uuid')->name('accounts.update');
        Route::post('cost-centers', [RegisterController::class, 'storeCostCenter'])->name('cost-centers.store');
        Route::put('cost-centers/{uuid}', [RegisterController::class, 'updateCostCenter'])->whereUuid('uuid')->name('cost-centers.update');
        Route::post('payment-methods', [RegisterController::class, 'storePaymentMethod'])->name('payment-methods.store');
        Route::put('payment-methods/{uuid}', [RegisterController::class, 'updatePaymentMethod'])->whereUuid('uuid')->name('payment-methods.update');
        Route::post('categories', [RegisterController::class, 'storeCategory'])->name('categories.store');
        Route::put('categories/{uuid}', [RegisterController::class, 'updateCategory'])->whereUuid('uuid')->name('categories.update');
    });

    Route::get('stages', [StageController::class, 'index'])->name('stages.index');
    Route::get('statements', [StatementController::class, 'index'])->name('statements.index');
    Route::get('statements/{uuid}', [StatementController::class, 'show'])->whereUuid('uuid')->name('statements.show');
    Route::middleware('can:finance.manage')->prefix('statements')->name('statements.')->group(function (): void {
        Route::post('/', [StatementController::class, 'store'])->name('store');
        Route::delete('{uuid}', [StatementController::class, 'destroy'])->whereUuid('uuid')->name('destroy');
        Route::post('{uuid}/lines/{line}/reconcile', [StatementController::class, 'reconcile'])->whereUuid(['uuid', 'line'])->name('reconcile');
        Route::delete('{uuid}/lines/{line}/reconcile', [StatementController::class, 'unreconcile'])->whereUuid(['uuid', 'line'])->name('unreconcile');
        Route::post('{uuid}/reconcile-all', [StatementController::class, 'reconcileAll'])->whereUuid('uuid')->name('reconcile-all');
        Route::post('{uuid}/finish', [StatementController::class, 'finish'])->whereUuid('uuid')->name('finish');
        Route::post('{uuid}/reopen', [StatementController::class, 'reopen'])->whereUuid('uuid')->name('reopen');
    });
    Route::get('entries', [EntryController::class, 'index'])->name('entries.index');
    Route::get('reports/header', [ReportExportController::class, 'header'])->name('reports.header');
    Route::post('reports/xlsx', [ReportExportController::class, 'xlsx'])->name('reports.xlsx');
    Route::get('reports/result', [ReportController::class, 'result'])->name('reports.result');
    Route::get('reports/cash-flow', [ManagementReportController::class, 'cashFlow'])->name('reports.cash-flow');
    Route::get('reports/overdue', [ManagementReportController::class, 'overdue'])->name('reports.overdue');
    Route::get('reports/budget', [ManagementReportController::class, 'budget'])->name('reports.budget');
    Route::get('reports/custom', [ManagementReportController::class, 'custom'])->name('reports.custom');
    Route::get('report-layouts', [ReportLayoutController::class, 'index'])->name('layouts.index');
    Route::middleware('can:finance.manage')->group(function (): void {
        Route::post('report-layouts', [ReportLayoutController::class, 'store'])->name('layouts.store');
        Route::put('report-layouts/{uuid}', [ReportLayoutController::class, 'update'])->whereUuid('uuid')->name('layouts.update');
        Route::delete('report-layouts/{uuid}', [ReportLayoutController::class, 'destroy'])->whereUuid('uuid')->name('layouts.destroy');
    });
    Route::get('transfers', [TransferController::class, 'index'])->name('transfers.index');
    Route::post('transfers', [TransferController::class, 'store'])->name('transfers.store');
    Route::post('transfers/{uuid}/cancel', [TransferController::class, 'cancel'])->whereUuid('uuid')->name('transfers.cancel');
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
