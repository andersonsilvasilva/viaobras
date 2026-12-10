<?php

namespace App\Modules\Finance\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\AccountPayable;
use App\Models\AccountReceivable;
use App\Models\BankStatement;
use App\Models\BankStatementLine;
use App\Models\FinancialAccount;
use App\Models\FinancialTransaction;
use App\Modules\Finance\Services\FinanceAccess;
use App\Modules\Finance\Services\OfxParser;
use App\Modules\Finance\Services\Reconciliation;
use App\Modules\Shared\Exceptions\ApiException;
use App\Modules\Shared\Exceptions\DomainRuleException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Conciliação bancária. O extrato é da conta inteira: só para quem vê a organização toda (D-F03). */
class StatementController extends Controller
{
    public function __construct(private readonly FinanceAccess $access, private readonly Reconciliation $reconciliation) {}

    public function index(Request $request): JsonResponse
    {
        $this->assertWholeOrganization($request);

        return response()->json(['data' => BankStatement::query()->with(['account', 'lines.transaction.reversal'])->orderByDesc('id')->get()
            ->map(fn (BankStatement $s) => $this->summary($s))->all()]);
    }

    public function store(Request $request, OfxParser $parser): JsonResponse
    {
        $this->assertWholeOrganization($request);
        $data = $request->validate([
            'account_uuid' => ['required', 'uuid'],
            'file' => ['required', 'file', 'max:2048', 'extensions:ofx'],
        ], attributes: ['account_uuid' => 'conta', 'file' => 'arquivo OFX']);
        $account = FinancialAccount::query()->where('uuid', $data['account_uuid'])->where('status', 'active')->firstOrFail();
        $parsed = $parser->parse($data['file']->get());

        $statement = DB::transaction(function () use ($account, $parsed, $data) {
            $known = BankStatementLine::query()->where('account_id', $account->id)
                ->whereIn('fitid', array_column($parsed['lines'], 'fitid'))->pluck('fitid')->flip();
            $lines = array_values(array_filter($parsed['lines'], fn (array $l) => ! $known->has($l['fitid'])));
            if ($lines === []) {
                throw new DomainRuleException('Todos os lançamentos deste extrato já foram importados nesta conta.');
            }
            $statement = BankStatement::query()->create([
                'account_id' => $account->id, 'period_start' => $parsed['start'], 'period_end' => $parsed['end'],
                'file_name' => mb_substr($data['file']->getClientOriginalName(), 0, 200),
            ]);
            foreach ($lines as $line) {
                $statement->lines()->create([...$line, 'account_id' => $account->id]);
            }

            return $statement;
        });

        return response()->json(['data' => [
            ...$this->summary($statement->load(['account', 'lines.transaction.reversal'])),
            'warning' => $parser->sameAccount($account->account_number, $parsed['account']) ? null
                : "Atenção: o extrato é da conta {$parsed['account']} e a conta escolhida é a {$account->account_number}. Se enviou na conta errada, exclua o extrato.",
        ]], 201);
    }

    public function show(Request $request, string $uuid): JsonResponse
    {
        $this->assertWholeOrganization($request);
        $filters = $request->validate([
            'date_by' => ['nullable', Rule::in(['due', 'competence', 'confirmation'])],
            'same_date' => ['nullable', 'boolean'],
        ]);
        $statement = $this->find($uuid)->load(['account', 'lines.transaction.reversal', 'lines.transaction.payable', 'lines.transaction.receivable']);
        $candidates = $this->reconciliation->candidates($statement, $filters['date_by'] ?? 'due', (bool) ($filters['same_date'] ?? false));
        $public = fn (array $c) => array_diff_key($c, ['project_id' => 0]);

        return response()->json(['data' => [
            ...$this->summary($statement),
            'lines' => $statement->lines->sortByDesc('posted_on')->values()->map(function (BankStatementLine $line) use ($candidates, $public) {
                $done = $this->reconciliation->isReconciled($line);
                $title = $done ? ($line->transaction->payable ?? $line->transaction->receivable) : null;

                return [
                    'uuid' => $line->uuid,
                    'posted_on' => $line->posted_on->toDateString(),
                    'amount' => (string) $line->amount,
                    'description' => $line->description,
                    'reconciled' => $title === null ? null : [
                        'direction' => $title instanceof AccountPayable ? 'payables' : 'receivables',
                        'title_uuid' => $title->uuid,
                        'description' => $title->description,
                        'date' => $line->transaction->occurred_on->toDateString(),
                    ],
                    'candidates' => array_map($public, $candidates[$line->id] ?? []),
                ];
            })->all(),
        ]]);
    }

    public function reconcile(Request $request, string $uuid, string $line): JsonResponse
    {
        $this->assertWholeOrganization($request);
        $line = $this->openLine($uuid, $line);
        $data = $request->validate([
            'transaction_uuid' => ['required_without:title_uuid', 'uuid'],
            'title_uuid' => ['required_without:transaction_uuid', 'uuid'],
            'direction' => ['required_with:title_uuid', Rule::in(['payables', 'receivables'])],
        ]);
        if ($this->reconciliation->isReconciled($line->load('transaction.reversal'))) {
            throw new DomainRuleException('Esta linha já está conciliada.');
        }

        if (! empty($data['transaction_uuid'])) {
            $this->reconciliation->linkTransaction($line, FinancialTransaction::query()->where('uuid', $data['transaction_uuid'])->firstOrFail());
        } else {
            $model = $data['direction'] === 'payables' ? AccountPayable::class : AccountReceivable::class;
            $title = $model::query()->where('uuid', $data['title_uuid'])->firstOrFail();
            if (! $this->access->canAct($request->user(), 'finance.pay', $title->project_id)) {
                throw ApiException::forbidden('forbidden', 'Você não tem permissão para confirmar este lançamento.');
            }
            $this->reconciliation->settleAndLink($line, $title, $request->user());
        }

        return response()->json(status: 204);
    }

    public function unreconcile(Request $request, string $uuid, string $line): JsonResponse
    {
        $this->assertWholeOrganization($request);
        $this->openLine($uuid, $line)->update(['transaction_id' => null]);

        return response()->json(status: 204);
    }

    /** Concilia sozinho o que só tem uma sugestão; o que tiver duas ou mais fica para a pessoa escolher. */
    public function reconcileAll(Request $request, string $uuid): JsonResponse
    {
        $this->assertWholeOrganization($request);
        $filters = $request->validate([
            'date_by' => ['nullable', Rule::in(['due', 'competence', 'confirmation'])],
            'same_date' => ['nullable', 'boolean'],
        ]);
        $statement = $this->openStatement($uuid)->load(['account', 'lines.transaction.reversal']);
        $candidates = $this->reconciliation->candidates($statement, $filters['date_by'] ?? 'due', (bool) ($filters['same_date'] ?? false));

        $used = [];
        $count = 0;
        foreach ($statement->lines as $line) {
            $free = array_values(array_filter($candidates[$line->id] ?? [],
                fn (array $c) => ! isset($used[$c['transaction_uuid'] ?? $c['title_uuid']])));
            if (count($free) !== 1) {
                continue;
            }
            $c = $free[0];
            if ($c['transaction_uuid'] !== null) {
                $this->reconciliation->linkTransaction($line, FinancialTransaction::query()->where('uuid', $c['transaction_uuid'])->firstOrFail());
            } elseif ($this->access->canAct($request->user(), 'finance.pay', $c['project_id'])) {
                $model = $c['direction'] === 'payables' ? AccountPayable::class : AccountReceivable::class;
                $this->reconciliation->settleAndLink($line, $model::query()->where('uuid', $c['title_uuid'])->firstOrFail(), $request->user());
            } else {
                continue;
            }
            $used[$c['transaction_uuid'] ?? $c['title_uuid']] = true;
            $count++;
        }

        return response()->json(['data' => ['reconciled' => $count]]);
    }

    public function finish(Request $request, string $uuid): JsonResponse
    {
        $this->assertWholeOrganization($request);
        $this->openStatement($uuid)->update(['status' => 'finished']);

        return response()->json(status: 204);
    }

    public function reopen(Request $request, string $uuid): JsonResponse
    {
        $this->assertWholeOrganization($request);
        $this->find($uuid)->update(['status' => 'open']);

        return response()->json(status: 204);
    }

    /** Arquivo enviado por engano: só sai enquanto nada estiver conciliado. */
    public function destroy(Request $request, string $uuid): JsonResponse
    {
        $this->assertWholeOrganization($request);
        $statement = $this->openStatement($uuid);
        if ($statement->lines()->whereNotNull('transaction_id')->exists()) {
            throw new DomainRuleException('Desconcilie as linhas antes de excluir o extrato.');
        }
        DB::transaction(function () use ($statement) {
            $statement->lines()->delete();
            $statement->delete();
        });

        return response()->json(status: 204);
    }

    private function assertWholeOrganization(Request $request): void
    {
        if (! $this->access->seesWholeOrganization($request->user())) {
            throw ApiException::forbidden('forbidden', 'A conciliação é da organização inteira: exige também ver todas as obras.');
        }
    }

    private function find(string $uuid): BankStatement
    {
        return BankStatement::query()->where('uuid', $uuid)->firstOrFail();
    }

    private function openStatement(string $uuid): BankStatement
    {
        $statement = $this->find($uuid);
        if ($statement->status !== 'open') {
            throw new DomainRuleException('Esta conciliação já foi finalizada. Reabra para alterar.');
        }

        return $statement;
    }

    private function openLine(string $statement, string $line): BankStatementLine
    {
        return $this->openStatement($statement)->lines()->where('uuid', $line)->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function summary(BankStatement $statement): array
    {
        return [
            'uuid' => $statement->uuid,
            'file_name' => $statement->file_name,
            'status' => $statement->status,
            'period_start' => $statement->period_start->toDateString(),
            'period_end' => $statement->period_end->toDateString(),
            'account' => ['uuid' => $statement->account->uuid, 'name' => $statement->account->name],
            'total' => $statement->lines->count(),
            'pending' => $this->reconciliation->pending($statement->lines),
        ];
    }
}
