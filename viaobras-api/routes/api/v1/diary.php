<?php

use App\Modules\Diary\Http\Controllers\DiaryController;
use App\Modules\Diary\Services\ConstructionDiaryWorkflow;
use Illuminate\Support\Facades\Route;

/*
| Fase 6C — RDO (Diário de Obra). TODAS em `tenant.required` e com `diary.view`. O que cada um pode FAZER (lançar,
| aprovar) depende da obra: DiaryAccess. As fotos não exigem permissão de Documentos (D-P148).
*/

Route::middleware(['tenant.required', 'can:diary.view'])->prefix('diaries')->group(function (): void {
    Route::get('/', [DiaryController::class, 'index'])->name('diaries.index');
    Route::post('/', [DiaryController::class, 'store'])->name('diaries.store');
    Route::get('summary', [DiaryController::class, 'summary'])->name('diaries.summary');
    Route::get('options', [DiaryController::class, 'options'])->name('diaries.options');

    Route::prefix('{uuid}')->whereUuid('uuid')->group(function (): void {
        Route::get('/', [DiaryController::class, 'show'])->name('diaries.show');
        Route::put('/', [DiaryController::class, 'update'])->name('diaries.update');
        Route::delete('/', [DiaryController::class, 'destroy'])->name('diaries.destroy');
        Route::post('copy-previous', [DiaryController::class, 'copyPrevious'])->name('diaries.copy-previous');
        Route::get('progress-preview', [DiaryController::class, 'preview'])->name('diaries.progress-preview');
        Route::post('workflow/{action}', [DiaryController::class, 'workflow'])
            ->whereIn('action', ConstructionDiaryWorkflow::ACTIONS)->name('diaries.workflow');

        Route::get('photos', [DiaryController::class, 'photos'])->name('diaries.photos.index');
        Route::post('photos', [DiaryController::class, 'storePhoto'])->name('diaries.photos.store');
        Route::post('photos/{photo}/url', [DiaryController::class, 'photoUrl'])->whereUuid('photo')->name('diaries.photos.url');
        Route::delete('photos/{photo}', [DiaryController::class, 'destroyPhoto'])->whereUuid('photo')->name('diaries.photos.destroy');
    });
});
