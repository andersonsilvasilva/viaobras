<?php

use App\Modules\Overview\Http\Controllers\OverviewController;
use Illuminate\Support\Facades\Route;

/*
| Visão geral. Só exige a organização ativa: cada bloco da resposta confere a própria permissão (OverviewService).
*/

Route::middleware('tenant.required')->get('overview', OverviewController::class)->name('overview');
