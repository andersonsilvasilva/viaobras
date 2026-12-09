<?php

namespace App\Modules\Supplies\Services;

use App\Models\AccountPayable;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Modules\Audit\AuditEvent;
use App\Modules\Audit\AuditLogger;
use App\Modules\Budgets\Support\Dec;
use App\Modules\Finance\Models\AccountTitle;
use App\Modules\Finance\Services\TitleService;
use App\Modules\Shared\Exceptions\DomainRuleException;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Leva o pedido ao Financeiro, por ação explícita (D-P156, como a medição, D-F11): uma conta a pagar pelo valor TOTAL.
 * Só pedido aprovado ou emitido; só um título válido por pedido (se for cancelado, pode ser gerado outro).
 */
final class PurchaseOrderBilling
{
    public function __construct(
        private readonly TitleService $titles,
        private readonly AuditLogger $audit,
        private readonly TenantContext $context,
    ) {}

    public function title(PurchaseOrder $order): ?AccountTitle
    {
        return $order->payable;
    }

    public function bill(PurchaseOrder $order, string $dueDate, ?int $categoryId, User $actor): AccountTitle
    {
        return DB::transaction(function () use ($order, $dueDate, $categoryId, $actor) {
            $order = PurchaseOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if (! in_array($order->status, ['approved', 'issued', 'partially_received', 'received'], true)) {
                throw new DomainRuleException('Só pedido aprovado, emitido ou recebido vai para o Financeiro.');
            }
            if (Dec::cmp((string) $order->total_value, '0') <= 0) {
                throw new DomainRuleException('Pedido sem valor positivo não gera título.');
            }
            $current = $this->title($order);
            if ($current !== null && $current->status !== 'canceled') {
                throw new DomainRuleException('Este pedido já está no Financeiro.');
            }

            $project = Project::query()->findOrFail($order->project_id);
            [$title] = $this->titles->create(AccountPayable::class, [
                'company_id' => $project->company_id,
                'project_id' => $project->id,
                'category_id' => $categoryId,
                'supplier_id' => $order->supplier_id,
                'description' => "Pedido {$order->code}",
                'document_number' => $order->code,
                'amount' => (string) $order->total_value,
                'due_date' => $dueDate,
            ], 1, $actor);

            $order->forceFill(['payable_id' => $title->getKey()])->save();
            $this->audit->record(AuditEvent::PURCHASE_ORDER_BILLED, tenantId: $this->context->idOrFail(), userId: $actor->getKey(),
                entityType: 'purchase_order', entityId: $order->id,
                metadata: ['code' => $order->code, 'title' => $title->getMorphClass(), 'amount' => (string) $title->amount]);

            return $title;
        });
    }
}
