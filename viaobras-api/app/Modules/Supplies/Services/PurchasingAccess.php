<?php

namespace App\Modules\Supplies\Services;

use App\Models\Project;
use App\Models\PurchaseApproval;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderHistory;
use App\Models\PurchaseRequest;
use App\Models\Quotation;
use App\Models\User;
use App\Modules\Finance\Services\FinanceAccess;
use App\Modules\Projects\Services\ProjectAccess;
use Illuminate\Database\Eloquent\Builder;

/**
 * Quem pode o quê em cotações e pedidos (FASE7B_MODELO.md D-P152): permissão do módulo E acesso por obra (D-P24).
 * Ver exige `supplies.view` e ver a obra; qualquer escrita exige também nível `edit` na obra.
 *  - cotar: `supplies.quote`;
 *  - criar, editar, excluir, enviar, emitir e anexar pedidos: `supplies.order`;
 *  - aprovar, devolver e recusar: `supplies.order_approve`;
 *  - cancelar: rascunho ou pendente, `supplies.order` ou `supplies.order_approve`; aprovado ou emitido, só aprovador;
 *  - lançar no Financeiro: `supplies.order` e `finance.manage` na obra.
 * Cotação ou pedido que o usuário não pode ver → 404. As checagens passam por $user->can() (abilities do token, D-29).
 */
final class PurchasingAccess
{
    public function __construct(
        private readonly ProjectAccess $projects,
        private readonly FinanceAccess $finance,
    ) {}

    public function canViewRequest(User $user, PurchaseRequest $request): bool
    {
        return $user->can('supplies.view') && $this->onProject($user, $request->project_id, 'view');
    }

    // ------------------------------------------------------------ cotações

    public function canQuote(User $user, PurchaseRequest $request): bool
    {
        return $user->can('supplies.quote') && $this->onProject($user, $request->project_id, 'edit');
    }

    public function canViewQuotation(User $user, Quotation $quotation): bool
    {
        $request = PurchaseRequest::query()->find($quotation->request_id);

        return $request !== null && $this->canViewRequest($user, $request);
    }

    public function canManageQuotation(User $user, Quotation $quotation): bool
    {
        $request = PurchaseRequest::query()->find($quotation->request_id);

        return $request !== null && $this->canQuote($user, $request);
    }

    /** @return array{manage: bool, order: bool} */
    public function quotationAbilities(User $user, Quotation $quotation): array
    {
        $manage = $quotation->isOpen() && $this->canManageQuotation($user, $quotation);

        return ['manage' => $manage, 'order' => $manage && $user->can('supplies.order')];
    }

    public function visibleQuotations(Builder $query, User $user): Builder
    {
        if (! $user->can('supplies.view')) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn('quotations.request_id', PurchaseRequest::query()->select('id')
            ->whereIn('project_id', $this->projects->visible(Project::query(), $user)->select('projects.id')));
    }

    // ------------------------------------------------------------ pedidos

    public function canView(User $user, PurchaseOrder $order): bool
    {
        return $user->can('supplies.view') && $this->onProject($user, $order->project_id, 'view');
    }

    public function canOrder(User $user, PurchaseRequest $request): bool
    {
        return $user->can('supplies.order') && $this->onProject($user, $request->project_id, 'edit');
    }

    /** Editar, excluir, enviar, emitir e anexar (a situação é conferida pelas regras dos serviços). */
    public function canChange(User $user, PurchaseOrder $order): bool
    {
        return $user->can('supplies.order') && $this->onProject($user, $order->project_id, 'edit');
    }

    public function canRun(User $user, PurchaseOrder $order, string $action): bool
    {
        if (! $this->onProject($user, $order->project_id, 'edit')) {
            return false;
        }

        return match ($action) {
            'submit', 'issue' => $user->can('supplies.order'),
            'cancel' => in_array($order->status, ['approved', 'issued'], true)
                ? $user->can('supplies.order_approve')
                : ($user->can('supplies.order') || $user->can('supplies.order_approve')),
            default => $user->can('supplies.order_approve'),
        };
    }

    public function canBill(User $user, PurchaseOrder $order): bool
    {
        return $user->can('supplies.order') && $this->finance->canAct($user, 'finance.manage', $order->project_id);
    }

    /** Receber material (Fase 7C): `supplies.receive` e nível `edit` na obra; a situação é conferida pelo serviço. */
    public function canReceive(User $user, PurchaseOrder $order): bool
    {
        return $user->can('supplies.receive') && $this->onProject($user, $order->project_id, 'edit');
    }

    /**
     * O que mostrar na tela: o que a situação permite E o usuário pode fazer (a API confere de novo).
     *
     * @return array{edit: bool, delete: bool, attach: bool, bill: bool, receive: bool, actions: list<string>}
     */
    public function abilities(User $user, PurchaseOrder $order): array
    {
        $change = $this->canChange($user, $order);
        $title = $order->payable;

        return [
            'edit' => $change && $order->isDraft(),
            'delete' => $change && $order->isDraft() && $order->submitted_at === null,
            'attach' => $change,
            'receive' => in_array($order->status, PurchaseOrder::RECEIVABLE, true) && $this->canReceive($user, $order),
            'bill' => in_array($order->status, ['approved', 'issued', 'partially_received', 'received'], true) && ($title === null || $title->status === 'canceled') && $this->canBill($user, $order),
            'actions' => array_values(array_filter(
                PurchaseOrderWorkflow::actionsFrom($order->status),
                fn (string $action) => $this->canRun($user, $order, $action) && ($action !== 'approve' || $this->mayApproveNow($user, $order)),
            )),
        ];
    }

    /** Segundo nível: quem criou ou quem aprovou o primeiro nível não vê o botão de aprovar. */
    public function mayApproveNow(User $user, PurchaseOrder $order): bool
    {
        if (! $order->two_levels) {
            return true;
        }
        $cycle = PurchaseOrderHistory::query()->where('order_id', $order->id)->where('action', 'submit')->count();
        $first = PurchaseApproval::query()->where('order_id', $order->id)->where('cycle', $cycle)->where('level', 1)->first();

        return $first === null || ((int) $first->decided_by !== (int) $user->getKey() && (int) $order->created_by !== (int) $user->getKey());
    }

    public function visible(Builder $query, User $user): Builder
    {
        if (! $user->can('supplies.view')) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn('purchase_orders.project_id', $this->projects->visible(Project::query(), $user)->select('projects.id'));
    }

    /** Quantos pedidos pendentes esperam decisão deste usuário (número do menu e Visão geral). */
    public function awaitingApproval(User $user): int
    {
        if (! $user->can('supplies.order_approve') || ! $user->can('supplies.view')) {
            return 0;
        }

        return $this->visible(PurchaseOrder::query(), $user)->where('status', 'pending')->get()
            ->filter(fn (PurchaseOrder $order) => $this->onProject($user, $order->project_id, 'edit') && $this->mayApproveNow($user, $order))
            ->count();
    }

    private function onProject(User $user, int $projectId, string $level): bool
    {
        $project = Project::query()->find($projectId);

        return $project !== null && $this->projects->allows($user, $project, $level);
    }
}
