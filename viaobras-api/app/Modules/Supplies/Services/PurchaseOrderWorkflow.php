<?php

namespace App\Modules\Supplies\Services;

use App\Models\PurchaseApproval;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderHistory;
use App\Models\PurchaseRequest;
use App\Models\User;
use App\Modules\Audit\AuditEvent;
use App\Modules\Audit\AuditLogger;
use App\Modules\Shared\Exceptions\ApiException;
use App\Modules\Shared\Exceptions\DomainRuleException;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Ciclo de vida do pedido de compra (FASE7B_MODELO.md §2): rascunho → pendente → aprovado → emitido.
 * Aprovação por valor (D-P153/D-P154): até o limite, um nível (quem criou pode aprovar, sempre sinalizado); acima,
 * dois níveis, e o segundo precisa ser de OUTRA pessoa (não quem aprovou o primeiro nem quem criou). O limite é gravado
 * no envio. Cada passo: histórico + auditoria na mesma transação, com o pedido travado. Quem pode executar cada ação é
 * decidido por quem chama (PurchasingAccess).
 */
final class PurchaseOrderWorkflow
{
    /** ação => [situações de origem, destino] */
    private const STEPS = [
        'submit' => [['draft'], 'pending'],
        'approve' => [['pending'], 'approved'],
        'send_back' => [['pending'], 'draft'],
        'reject' => [['pending'], 'rejected'],
        'issue' => [['approved'], 'issued'],
        'cancel' => [['draft', 'pending', 'approved', 'issued'], 'canceled'],
    ];

    public const ACTIONS = ['submit', 'approve', 'send_back', 'reject', 'issue', 'cancel'];

    /** @return list<string> */
    public static function actionsFrom(string $status): array
    {
        return array_values(array_filter(self::ACTIONS, fn (string $action) => in_array($status, self::STEPS[$action][0], true)));
    }

    private const REASON_REQUIRED = ['send_back', 'reject'];

    private const LABELS = [
        'submit' => 'enviar', 'approve' => 'aprovar', 'send_back' => 'devolver', 'reject' => 'recusar',
        'issue' => 'marcar como emitido', 'cancel' => 'cancelar',
    ];

    private const STATUS_LABELS = [
        'draft' => 'em rascunho', 'pending' => 'pendente', 'approved' => 'aprovado', 'issued' => 'emitido',
        'rejected' => 'recusado', 'canceled' => 'cancelado',
    ];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TenantContext $context,
        private readonly PurchasingSettings $settings,
        private readonly PurchaseRequestWorkflow $requests,
    ) {}

    public function run(PurchaseOrder $order, string $action, User $actor, ?string $reason = null, ?string $issuedOn = null): PurchaseOrder
    {
        [$from, $to] = self::STEPS[$action];
        $reason = trim((string) $reason) ?: null;

        return DB::transaction(function () use ($order, $action, $from, $to, $actor, $reason, $issuedOn) {
            $order = PurchaseOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $old = $order->status;

            if (! in_array($old, $from, true)) {
                throw ApiException::unprocessable('invalid_transition', 'Não é possível '.self::LABELS[$action].' um pedido '.self::STATUS_LABELS[$old].'.');
            }
            if ($reason === null && (in_array($action, self::REASON_REQUIRED, true) || ($action === 'cancel' && $old !== 'draft'))) {
                throw ApiException::unprocessable('reason_required', 'Informe o motivo.');
            }

            $changes = ['status' => $to];
            $historyAction = $action;
            $metadata = [];

            switch ($action) {
                case 'submit':
                    $changes += $this->submitChanges($order);
                    break;
                case 'approve':
                    [$extra, $historyAction, $metadata] = $this->approve($order, $actor, $reason);
                    $changes = $extra + $changes;
                    break;
                case 'issue':
                    $changes['issued_on'] = $this->issueDate($order, $issuedOn);
                    break;
                case 'cancel':
                    $this->assertNoActiveTitle($order);
                    break;
            }

            $order->forceFill($changes)->save();

            $history = new PurchaseOrderHistory;
            $history->forceFill(['order_id' => $order->id, 'action' => $historyAction, 'from_status' => $old, 'to_status' => $changes['status'],
                'changed_by' => $actor->getKey(), 'reason' => $reason])->save();

            $this->audit->record(AuditEvent::PURCHASE_ORDER_STATUS_CHANGED, tenantId: $this->context->idOrFail(), userId: $actor->getKey(),
                entityType: 'purchase_order', entityId: $order->id, old: ['status' => $old], new: ['status' => $changes['status']],
                metadata: array_filter(['code' => $order->code, 'action' => $historyAction, 'reason' => $reason, ...$metadata]));

            if (in_array($action, ['reject', 'cancel'], true)) {
                $this->release(PurchaseRequest::query()->findOrFail($order->request_id), $actor);
            }

            return $order->refresh();
        });
    }

    /**
     * Passo automático do recebimento (Fase 7C): emitido ⇄ recebido em parte ⇄ recebido. Só o GoodsReceiptService chama,
     * dentro da própria transação, com o pedido já travado; grava histórico e auditoria como qualquer passo.
     */
    public function markReceiving(PurchaseOrder $order, string $to, string $action, User $actor, ?string $reason = null): PurchaseOrder
    {
        $old = $order->status;
        if ($old === $to) {
            return $order;
        }

        $order->forceFill(['status' => $to])->save();

        $history = new PurchaseOrderHistory;
        $history->forceFill(['order_id' => $order->id, 'action' => $action, 'from_status' => $old, 'to_status' => $to,
            'changed_by' => $actor->getKey(), 'reason' => $reason])->save();

        $this->audit->record(AuditEvent::PURCHASE_ORDER_STATUS_CHANGED, tenantId: $this->context->idOrFail(), userId: $actor->getKey(),
            entityType: 'purchase_order', entityId: $order->id, old: ['status' => $old], new: ['status' => $to],
            metadata: array_filter(['code' => $order->code, 'action' => $action, 'reason' => $reason]));

        return $order;
    }

    /**
     * Quando o pedido deixa de existir (excluído, recusado, cancelado) e não resta outro ativo, a solicitação volta a
     * "aprovada" para poder ser cotada ou pedida de novo.
     */
    public function release(PurchaseRequest $request, User $actor): void
    {
        $request = PurchaseRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
        $live = PurchaseOrder::query()->where('request_id', $request->id)->whereIn('status', PurchaseOrder::LIVE)->exists();

        if ($request->status === 'ordered' && ! $live) {
            $this->requests->run($request, 'cancel_order', $actor);
        }
    }

    /** @return array<string, mixed> */
    private function submitChanges(PurchaseOrder $order): array
    {
        if (! $order->items()->exists() || bccomp((string) $order->total_value, '0', 2) !== 1) {
            throw new DomainRuleException('O pedido precisa de itens com valor para ser enviado.');
        }

        $limit = $this->settings->twoLevelLimit();

        return [
            'submitted_at' => now(),
            'two_levels_limit' => $limit,
            'two_levels' => $limit !== null && bccomp((string) $order->total_value, $limit, 2) === 1,
        ];
    }

    /** @return array{0: array<string, mixed>, 1: string, 2: array<string, mixed>} mudanças, ação do histórico e metadados */
    private function approve(PurchaseOrder $order, User $actor, ?string $note): array
    {
        $cycle = PurchaseOrderHistory::query()->where('order_id', $order->id)->where('action', 'submit')->count();
        $done = PurchaseApproval::query()->where('order_id', $order->id)->where('cycle', $cycle)->orderBy('level')->get();
        $level = $done->count() + 1;
        $creator = (int) $order->created_by === (int) $actor->getKey();

        if ($level === 2 && ($creator || (int) $done->first()->decided_by === (int) $actor->getKey())) {
            throw ApiException::forbidden('second_level_other_person', 'O segundo nível de aprovação precisa ser de outra pessoa: nem quem criou o pedido, nem quem aprovou o primeiro nível.');
        }

        $approval = new PurchaseApproval;
        $approval->forceFill(['order_id' => $order->id, 'cycle' => $cycle, 'level' => $level, 'decided_by' => $actor->getKey(),
            'decided_at' => now(), 'note' => $note])->save();

        $final = ! $order->two_levels || $level === 2;
        $metadata = ['level' => $level, 'approved_by_creator' => $creator];

        return $final
            ? [[], 'approve', $metadata]
            : [['status' => 'pending'], 'approve_level_1', $metadata];
    }

    private function issueDate(PurchaseOrder $order, ?string $date): string
    {
        $today = LocalDay::today();
        $on = $date ?? $today;

        if ($on > $today || $on < LocalDay::of($order->submitted_at)) {
            throw ApiException::unprocessable('invalid_issue_date', 'A data de emissão deve ficar entre o envio do pedido e hoje.');
        }

        return $on;
    }

    private function assertNoActiveTitle(PurchaseOrder $order): void
    {
        $title = $order->payable;
        if ($title !== null && $title->status !== 'canceled') {
            throw new DomainRuleException('Este pedido já foi lançado no Financeiro: cancele antes o título.');
        }
    }
}
