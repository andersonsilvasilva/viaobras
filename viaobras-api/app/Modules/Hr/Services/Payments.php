<?php

namespace App\Modules\Hr\Services;

use App\Models\AccountPayable;
use App\Models\Employee;
use App\Models\FinancialCategory;
use App\Models\HrPayment;
use App\Models\HrPaymentAllocation;
use App\Models\HrPaymentItem;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\User;
use App\Modules\Budgets\Support\Dec;
use App\Modules\Finance\Services\TitleService;
use App\Modules\Projects\Services\ProjectAccess;
use App\Modules\Registry\Services\RegistryService;
use App\Modules\Shared\Exceptions\ApiException;
use Illuminate\Support\Facades\DB;

/**
 * Pagamentos de pessoal: criar (pendente), finalizar, cancelar e excluir o cancelado. Valores sempre auditados.
 * Finalizar lança as contas a pagar no Financeiro, uma por pessoa e obra; cancelar as cancela.
 */
final class Payments
{
    /** Nome da categoria de despesa criada no Financeiro para cada tipo de pagamento. */
    private const CATEGORIES = [
        'payroll' => 'Folha de pagamento', 'food_voucher' => 'Vale alimentação', 'meal_voucher' => 'Vale refeição',
        'health_plan' => 'Plano de saúde', 'life_insurance' => 'Seguro de vida', 'transport' => 'Auxílio transporte',
        'cost_aid' => 'Ajuda de custo', 'lodging' => 'Hospedagem', 'advance' => 'Adiantamento',
        'day_laborer' => 'Pagamento de diarista', 'weekly' => 'Pagamento semanal', 'biweekly' => 'Pagamento quinzenal',
        'thirteenth_salary' => '13º salário', 'fgts' => 'FGTS', 'inss' => 'INSS', 'vacation' => 'Férias',
        'productivity_bonus' => 'Bônus de produtividade', 'family_allowance' => 'Salário família', 'overtime' => 'Hora extra',
    ];

    public function __construct(
        private readonly RegistryService $registry,
        private readonly ProjectAccess $projects,
        private readonly TitleService $titles,
    ) {}

    /** @param  array<string, mixed>  $data  já validado */
    public function create(User $user, array $data): HrPayment
    {
        return DB::transaction(function () use ($user, $data) {
            $payment = $this->registry->create(new HrPayment, [
                'paid_on' => $data['paid_on'], 'competence' => "{$data['competence']}-01", 'type' => $data['type'], 'created_by' => $user->getKey(),
            ], $user);

            $employees = Employee::query()->whereIn('uuid', array_column($data['items'], 'employee_uuid'))->pluck('id', 'uuid');
            $projects = $this->projects->visible(Project::query(), $user)->pluck('projects.id', 'projects.uuid');

            foreach ($data['items'] as $i => $row) {
                $amount = (string) $row['amount'];
                $allocations = $row['allocations'] ?? [];
                $sum = Dec::add('0', ...array_map(fn ($a) => (string) $a['amount'], $allocations));
                if ($allocations !== [] && Dec::cmp($sum, $amount) !== 0) {
                    throw ApiException::unprocessable('allocation_mismatch', 'A divisão por obra precisa somar exatamente o valor da pessoa (linha '.($i + 1).').');
                }

                $item = $this->registry->create(new HrPaymentItem, ['payment_id' => $payment->id, 'employee_id' => $employees[$row['employee_uuid']], 'amount' => $amount], $user);
                foreach ($allocations as $a) {
                    $projectId = $projects[$a['project_uuid']] ?? throw ApiException::notFound();
                    $this->registry->create(new HrPaymentAllocation, ['item_id' => $item->id, 'project_id' => $projectId, 'amount' => (string) $a['amount']], $user);
                }
            }

            return $payment;
        });
    }

    public function finalize(User $user, HrPayment $payment): HrPayment
    {
        return DB::transaction(function () use ($user, $payment) {
            $payment = $this->move($user, $payment, ['pending'], ['status' => 'finalized', 'approved_by' => $user->getKey(), 'approved_at' => now()]);
            $this->post($user, $payment);

            return $payment;
        });
    }

    public function cancel(User $user, HrPayment $payment): HrPayment
    {
        return DB::transaction(function () use ($user, $payment) {
            $payment = $this->move($user, $payment, ['pending', 'finalized'], ['status' => 'canceled']);
            // conta já baixada faz o TitleService recusar, e a transação desfaz o cancelamento inteiro
            foreach (AccountPayable::query()->where('hr_payment_id', $payment->id)->where('status', '<>', 'canceled')->get() as $title) {
                $this->titles->cancel($title, 'Pagamento do RH cancelado.', $user);
            }

            return $payment;
        });
    }

    /** Só o cancelado sai da lista (exclusão lógica): as contas canceladas no Financeiro continuam ligadas a ele. */
    public function delete(User $user, HrPayment $payment): void
    {
        DB::transaction(function () use ($user, $payment) {
            $locked = HrPayment::query()->lockForUpdate()->findOrFail($payment->id);
            if ($locked->status !== 'canceled') {
                throw ApiException::conflict('payment_status', 'Só um pagamento cancelado pode ser excluído.');
            }
            $this->registry->delete($locked, $user);
        });
    }

    /** Lança no Financeiro: obra pela divisão informada; sem ela, a única obra em que a pessoa está alocada. */
    private function post(User $user, HrPayment $payment): void
    {
        $label = self::CATEGORIES[$payment->type];
        $category = FinancialCategory::query()->where('kind', 'expense')->where('name', $label)->first()
            ?? $this->registry->create(new FinancialCategory, ['name' => $label, 'kind' => 'expense'], $user);

        foreach ($payment->items()->with(['employee', 'allocations.project'])->get() as $item) {
            $shares = $item->allocations->map(fn (HrPaymentAllocation $a) => [$a->project, (string) $a->amount])->all();
            if ($shares === []) {
                $current = ProjectMember::query()->with('project')->where('employee_id', $item->employee_id)->whereNull('ended_on')->get();
                $shares = [[$current->count() === 1 ? $current->first()->project : null, (string) $item->amount]];
            }
            foreach ($shares as [$project, $amount]) {
                $this->titles->create(AccountPayable::class, [
                    'company_id' => $project?->company_id ?? $item->employee->company_id,
                    'employee_id' => $item->employee_id,
                    'hr_payment_id' => $payment->id,
                    'project_id' => $project?->id,
                    'category_id' => $category->id,
                    'description' => mb_substr("{$label} {$payment->competence->format('m/Y')} — {$item->employee->name}", 0, 200),
                    'issue_date' => $payment->competence->toDateString(),
                    'due_date' => $payment->paid_on->toDateString(),
                    'amount' => $amount,
                ], 1, $user);
            }
        }
    }

    private function move(User $user, HrPayment $payment, array $from, array $changes): HrPayment
    {
        return DB::transaction(function () use ($user, $payment, $from, $changes) {
            $locked = HrPayment::query()->lockForUpdate()->findOrFail($payment->id);
            if (! in_array($locked->status, $from, true)) {
                throw ApiException::conflict('payment_status', 'O pagamento já não está na situação que permite esta ação.');
            }

            return $this->registry->update($locked, $changes, $user);
        });
    }
}
