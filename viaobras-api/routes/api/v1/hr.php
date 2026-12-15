<?php

use App\Modules\Hr\Http\Controllers\AttendanceController;
use App\Modules\Hr\Http\Controllers\FolderController;
use App\Modules\Hr\Http\Controllers\HrController;
use App\Modules\Hr\Http\Controllers\PaymentController;
use App\Modules\Hr\Http\Controllers\PunchController;
use Illuminate\Support\Facades\Route;

/*
| RH. `hr.*` é separado de `employees.*` porque envolve valores pagos. O controle diário de presença (sem valores) também
| abre com `hr.attendance` (portas `hr-attendance-view` e `hr-attendance-save`, em AppServiceProvider).
*/

Route::middleware(['tenant.required'])->prefix('hr')->name('hr.')->group(function (): void {
    Route::get('timesheet', [HrController::class, 'timesheet'])->middleware('can:hr.view')->name('timesheet');
    Route::get('attendance', [AttendanceController::class, 'index'])->middleware('can:hr-attendance-view')->name('attendance.index');
    Route::put('attendance', [AttendanceController::class, 'save'])->middleware('can:hr-attendance-save')->name('attendance.save');
    Route::delete('attendance/{id}', [AttendanceController::class, 'destroy'])->whereNumber('id')->middleware('can:hr-attendance-save')->name('attendance.destroy');

    Route::prefix('folders')->name('folders.')->group(function (): void {
        Route::get('/', [FolderController::class, 'index'])->middleware('can:hr.view')->name('index');
        Route::get('{uuid}', [FolderController::class, 'show'])->whereUuid('uuid')->middleware('can:hr.view')->name('show');
        Route::middleware('can:hr.manage')->group(function (): void {
            Route::post('/', [FolderController::class, 'store'])->name('store');
            Route::put('{uuid}', [FolderController::class, 'update'])->whereUuid('uuid')->name('update');
            Route::delete('{uuid}', [FolderController::class, 'destroy'])->whereUuid('uuid')->name('destroy');
            Route::post('{uuid}/duplicate', [FolderController::class, 'duplicate'])->whereUuid('uuid')->name('duplicate');
            Route::post('{uuid}/files', [FolderController::class, 'storeFile'])->whereUuid('uuid')->name('files.store');
            Route::put('{uuid}/files/{id}', [FolderController::class, 'updateFile'])->whereUuid('uuid')->whereNumber('id')->name('files.update');
            Route::delete('{uuid}/files/{id}', [FolderController::class, 'destroyFile'])->whereUuid('uuid')->whereNumber('id')->name('files.destroy');
        });
    });

    Route::get('punches', [PunchController::class, 'show'])->middleware('can:hr.view')->name('punches.show');
    Route::put('punches', [PunchController::class, 'save'])->middleware('can:hr.manage')->name('punches.save');

    Route::get('payments', [PaymentController::class, 'index'])->middleware('can:hr.view')->name('payments.index');
    Route::get('payments/prefill', [PaymentController::class, 'prefill'])->middleware('can:hr.manage')->name('payments.prefill');
    Route::get('payments/by-employee', [PaymentController::class, 'byEmployee'])->middleware('can:hr.view')->name('payments.by-employee');
    Route::get('payments/{uuid}', [PaymentController::class, 'show'])->whereUuid('uuid')->middleware('can:hr.view')->name('payments.show');
    Route::delete('payments/{uuid}', [PaymentController::class, 'destroy'])->whereUuid('uuid')->middleware('can:hr.manage')->name('payments.destroy');
    Route::post('payments', [PaymentController::class, 'store'])->middleware('can:hr.manage')->name('payments.store');
    Route::post('payments/{uuid}/finalize', [PaymentController::class, 'finalize'])->whereUuid('uuid')->middleware('can:hr.manage')->name('payments.finalize');
    Route::post('payments/{uuid}/cancel', [PaymentController::class, 'cancel'])->whereUuid('uuid')->middleware('can:hr.manage')->name('payments.cancel');
});
