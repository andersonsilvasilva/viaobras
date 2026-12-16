<?php

namespace App\Modules\Finance\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\AccountTransfer;
use App\Models\FinancialAccount;
use App\Modules\Finance\Services\FinanceAccess;
use App\Modules\Finance\Services\TransferService;
use App\Modules\Shared\Exceptions\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Transferências entre contas (8B). São da organização inteira (movem saldo): exigem ver todas as obras e `finance.pay`. */
class TransferController extends Controller
{
    public function __construct(private readonly FinanceAccess $access, private readonly TransferService $transfers) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorizeWhole($request);
        $rows = AccountTransfer::query()->with(['fromAccount:id,uuid,name', 'toAccount:id,uuid,name', 'creator:id,uuid,name'])
            ->orderByDesc('occurred_on')->orderByDesc('id')->limit(200)->get();

        return response()->json(['data' => $rows->map(fn (AccountTransfer $t) => $this->present($t))]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeWhole($request, pay: true);
        $data = $request->validate([
            'from_account_uuid' => ['required', 'uuid'],
            'to_account_uuid' => ['required', 'uuid', 'different:from_account_uuid'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999999.99', 'regex:/^\d+(\.\d{1,2})?$/'],
            'occurred_on' => ['nullable', 'date_format:Y-m-d'],
            'description' => ['nullable', 'string', 'max:300'],
        ], attributes: ['from_account_uuid' => 'conta de origem', 'to_account_uuid' => 'conta de destino', 'amount' => 'valor',
            'occurred_on' => 'data', 'description' => 'descrição']);

        $from = FinancialAccount::query()->where('uuid', $data['from_account_uuid'])->firstOrFail();
        $to = FinancialAccount::query()->where('uuid', $data['to_account_uuid'])->firstOrFail();
        $transfer = $this->transfers->create([
            'from_account_id' => $from->id, 'to_account_id' => $to->id, 'amount' => (string) $data['amount'],
            'occurred_on' => $data['occurred_on'] ?? null, 'description' => $data['description'] ?? null,
        ], $request->user());

        return response()->json(['data' => $this->present($transfer->load(['fromAccount:id,uuid,name', 'toAccount:id,uuid,name', 'creator:id,uuid,name']))], 201);
    }

    public function cancel(Request $request, string $uuid): JsonResponse
    {
        $this->authorizeWhole($request, pay: true);
        $transfer = AccountTransfer::query()->where('uuid', $uuid)->firstOrFail();
        $reason = $request->validate(['reason' => ['required', 'string', 'max:1000']], attributes: ['reason' => 'motivo'])['reason'];
        $canceled = $this->transfers->cancel($transfer, $reason, $request->user());

        return response()->json(['data' => $this->present($canceled->load(['fromAccount:id,uuid,name', 'toAccount:id,uuid,name', 'creator:id,uuid,name']))]);
    }

    private function authorizeWhole(Request $request, bool $pay = false): void
    {
        $user = $request->user();
        if (! $this->access->seesWholeOrganization($user)) {
            throw ApiException::forbidden('forbidden', 'As transferências são da organização inteira: exigem também ver todas as obras.');
        }
        if ($pay && ! $user->can('finance.pay')) {
            throw ApiException::forbidden('forbidden', 'Você não tem permissão para transferir entre contas.');
        }
    }

    /** @return array<string, mixed> */
    private function present(AccountTransfer $t): array
    {
        return [
            'uuid' => $t->uuid,
            'amount' => (string) $t->amount,
            'occurred_on' => $t->occurred_on->toDateString(),
            'description' => $t->description,
            'from_account' => $t->fromAccount?->only(['uuid', 'name']),
            'to_account' => $t->toAccount?->only(['uuid', 'name']),
            'created_by' => $t->creator?->only(['uuid', 'name']),
            'canceled' => $t->canceled_at !== null,
            'canceled_at' => $t->canceled_at?->toIso8601String(),
            'cancel_reason' => $t->cancel_reason,
        ];
    }
}
