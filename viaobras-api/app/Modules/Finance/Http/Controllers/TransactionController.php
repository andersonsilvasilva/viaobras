<?php

namespace App\Modules\Finance\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\FinancialAccount;
use App\Models\FinancialTransaction;
use App\Modules\Finance\Http\Resources\TransactionResource;
use App\Modules\Finance\Services\FinanceAccess;
use App\Modules\Finance\Services\SettlementService;
use App\Modules\Registry\Http\Controllers\Concerns\ListsRecords;
use App\Modules\Shared\Exceptions\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Extrato (organização inteira, D-F03) e estorno de uma baixa. */
class TransactionController extends Controller
{
    use ListsRecords;

    public function __construct(private readonly FinanceAccess $access, private readonly SettlementService $settlements) {}

    public function index(Request $request): JsonResponse
    {
        if (! $this->access->seesWholeOrganization($request->user())) {
            throw ApiException::forbidden('forbidden', 'O extrato é da organização inteira: exige também ver todas as obras.');
        }
        $query = FinancialTransaction::query()->with(['account', 'creator', 'reversal', 'payable', 'receivable'])
            ->orderByDesc('occurred_on')->orderByDesc('id');
        if ($request->filled('account_uuid')) {
            $query->where('account_id', FinancialAccount::query()->where('uuid', $request->query('account_uuid'))->value('id') ?? 0);
        }

        return $this->paginated($query, $request, TransactionResource::class);
    }

    public function reverse(Request $request, string $uuid): JsonResponse
    {
        $transaction = FinancialTransaction::query()->with(['payable', 'receivable'])->where('uuid', $uuid)->firstOrFail();
        $title = $transaction->payable ?? $transaction->receivable;
        if (! $this->access->canView($request->user(), $title)) {
            throw ApiException::notFound();
        }
        if (! $this->access->canAct($request->user(), 'finance.pay', $title->project_id)) {
            throw ApiException::forbidden('forbidden', 'Você não tem permissão para estornar esta baixa.');
        }
        $reason = $request->validate(['reason' => ['required', 'string', 'max:1000']], attributes: ['reason' => 'motivo'])['reason'];

        $reversal = $this->settlements->reverse($transaction, $reason, $request->user());

        return response()->json(['data' => (new TransactionResource($reversal->load(['account', 'creator'])))->resolve($request)], 201);
    }
}
