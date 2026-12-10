<?php

namespace App\Modules\Finance\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Bank;
use App\Models\BankBranch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Escolha da agência em passos: UF, município, banco e agência. */
class BankController extends Controller
{
    public function cities(Request $request): JsonResponse
    {
        $filters = $request->validate(['state' => ['required', 'string', 'size:2']]);

        return response()->json(['data' => BankBranch::query()->where('state', $filters['state'])->distinct()->orderBy('city')->pluck('city')]);
    }

    public function banks(Request $request): JsonResponse
    {
        $filters = $request->validate(['state' => ['required', 'string', 'size:2'], 'city' => ['required', 'string', 'max:60']]);

        return response()->json(['data' => Bank::query()
            ->whereIn('id', BankBranch::query()->where('state', $filters['state'])->where('city', $filters['city'])->select('bank_id'))
            ->orderBy('name')->get(['code', 'name'])]);
    }

    public function branches(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'state' => ['required', 'string', 'size:2'],
            'city' => ['required', 'string', 'max:60'],
            'bank_code' => ['required', 'string', 'size:8'],
        ]);

        return response()->json(['data' => BankBranch::query()->with('bank')
            ->where('state', $filters['state'])->where('city', $filters['city'])
            ->where('bank_id', Bank::query()->where('code', $filters['bank_code'])->value('id') ?? 0)
            ->orderBy('name')->orderBy('cnpj')->get()->map(fn (BankBranch $b) => $b->summary())]);
    }
}
