<?php

namespace App\Modules\Supplies\Services;

use App\Models\Project;
use App\Models\PurchaseRequest;
use App\Models\PurchaseRequestItem;
use App\Models\Quotation;
use App\Models\QuotationPrice;
use App\Models\QuotationSupplier;
use App\Models\Supplier;
use App\Models\User;
use App\Modules\Audit\AuditEvent;
use App\Modules\Audit\AuditLogger;
use App\Modules\Registry\Services\RegistryService;
use App\Modules\Shared\Exceptions\DomainRuleException;
use App\Modules\Shared\Support\YearlyCodeGenerator;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Cotações (Fase 7B, FASE7B_MODELO.md §2). Quem pode é decidido por quem chama; aqui ficam as regras do dado:
 * - só solicitação APROVADA é cotada, uma cotação aberta por vez; abrir leva a solicitação a "em cotação";
 * - fornecedor do cadastro e da MESMA empresa da obra (D-P157), uma vez por cotação;
 * - preço só para item com quantidade aprovada; sem preço = o fornecedor não cotou o item;
 * - cancelar exige motivo e devolve a solicitação para "aprovada".
 * A cotação é fechada pelo PurchaseOrderService, ao gerar os pedidos.
 */
final class QuotationService
{
    public function __construct(
        private readonly RegistryService $registry,
        private readonly YearlyCodeGenerator $codes,
        private readonly PurchaseRequestWorkflow $requests,
        private readonly AuditLogger $audit,
        private readonly TenantContext $context,
    ) {}

    public function open(PurchaseRequest $request, ?string $notes, User $actor): Quotation
    {
        return DB::transaction(function () use ($request, $notes, $actor) {
            $locked = PurchaseRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'approved') {
                throw new DomainRuleException('Só uma solicitação aprovada pode ser cotada (situação atual: '.$locked->status.').');
            }

            $quotation = new Quotation;
            $quotation->forceFill(['request_id' => $locked->id, 'created_by' => $actor->getKey()]);
            $this->registry->create($quotation, [
                'code' => $this->codes->next(Quotation::class, 'COT', (int) substr(LocalDay::today(), 0, 4)),
                'notes' => $this->text($notes),
            ], $actor);

            $this->requests->run($locked, 'open_quotation', $actor);
            $this->record($quotation, null, 'open', $actor);

            return $quotation->refresh();
        }, attempts: 3);
    }

    /**
     * Inclui ou atualiza a proposta de um fornecedor.
     *
     * @param  array{delivery_days?: ?int, payment_terms?: ?string, notes?: ?string}  $data
     * @param  array<int, string>  $prices  id do item da solicitação => preço unitário (vazio = não cotou)
     */
    public function saveSupplier(Quotation $quotation, Supplier $supplier, array $data, array $prices, User $actor): QuotationSupplier
    {
        return DB::transaction(function () use ($quotation, $supplier, $data, $prices, $actor) {
            $locked = $this->lockOpen($quotation);
            $request = PurchaseRequest::query()->findOrFail($locked->request_id);
            $this->assertSupplierOfProject($supplier, $request);

            $line = QuotationSupplier::query()->where('quotation_id', $locked->id)->where('supplier_id', $supplier->id)->first();
            $fields = [
                'delivery_days' => $data['delivery_days'] ?? null,
                'payment_terms' => $this->text($data['payment_terms'] ?? null),
                'notes' => $this->text($data['notes'] ?? null),
            ];
            if ($line === null) {
                $line = new QuotationSupplier;
                $line->forceFill(['quotation_id' => $locked->id, 'supplier_id' => $supplier->id]);
                $this->registry->create($line, $fields, $actor);
            } else {
                $this->registry->update($line, $fields, $actor);
            }

            $this->replacePrices($line, $this->orderable($request), $prices, $actor);

            return $line->refresh();
        });
    }

    public function removeSupplier(Quotation $quotation, QuotationSupplier $line, User $actor): void
    {
        DB::transaction(function () use ($quotation, $line, $actor) {
            $this->lockOpen($quotation);
            foreach (QuotationPrice::query()->where('quotation_supplier_id', $line->id)->get() as $price) {
                $this->registry->delete($price, $actor);
            }
            $this->registry->delete($line, $actor);
        });
    }

    public function cancel(Quotation $quotation, string $reason, User $actor): Quotation
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new DomainRuleException('Informe o motivo do cancelamento.');
        }

        return DB::transaction(function () use ($quotation, $reason, $actor) {
            $locked = $this->lockOpen($quotation);
            $locked->forceFill(['status' => 'canceled', 'cancel_reason' => $reason])->save();

            $this->requests->run(PurchaseRequest::query()->findOrFail($locked->request_id), 'cancel_quotation', $actor);
            $this->record($locked, 'open', 'canceled', $actor, $reason);

            return $locked;
        });
    }

    /** @return Collection<int, PurchaseRequestItem> itens que podem ser comprados: com quantidade aprovada maior que zero */
    public function orderable(PurchaseRequest $request): Collection
    {
        return $request->items()->get()->filter(fn (PurchaseRequestItem $item) => $item->approved_quantity !== null && bccomp((string) $item->approved_quantity, '0', 4) === 1)->values();
    }

    public function assertSupplierOfProject(Supplier $supplier, PurchaseRequest $request): void
    {
        if ($supplier->status !== 'active') {
            throw new DomainRuleException('O fornecedor está inativo.');
        }
        if ((int) $supplier->company_id !== (int) Project::query()->whereKey($request->project_id)->value('company_id')) {
            throw new DomainRuleException('O fornecedor precisa ser da mesma empresa da obra.');
        }
    }

    /** @param  Collection<int, PurchaseRequestItem>  $items */
    private function replacePrices(QuotationSupplier $line, Collection $items, array $prices, User $actor): void
    {
        $known = $items->pluck('id')->all();
        if (array_diff(array_keys($prices), $known) !== []) {
            throw new DomainRuleException('Há preço para um item que não pode ser cotado nesta solicitação.');
        }

        foreach (QuotationPrice::query()->where('quotation_supplier_id', $line->id)->get() as $old) {
            $this->registry->delete($old, $actor);
        }
        foreach ($prices as $itemId => $price) {
            $price = trim((string) $price);
            if ($price === '') {
                continue;
            }
            $this->registry->create(new QuotationPrice, [
                'quotation_supplier_id' => $line->id,
                'request_item_id' => $itemId,
                'unit_price' => $this->price($price),
            ], $actor);
        }
    }

    private function price(string $value): string
    {
        $value = str_replace(',', '.', $value);
        if (preg_match('/^\d{1,11}(\.\d{1,4})?$/', $value) !== 1 || bccomp($value, '0', 4) !== 1) {
            throw new DomainRuleException('O preço unitário deve ser maior que zero, com até 4 casas decimais.');
        }

        return $value;
    }

    private function lockOpen(Quotation $quotation): Quotation
    {
        $locked = Quotation::query()->whereKey($quotation->id)->lockForUpdate()->firstOrFail();
        if (! $locked->isOpen()) {
            throw new DomainRuleException('Esta cotação não está mais aberta.');
        }

        return $locked;
    }

    private function text(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    public function record(Quotation $quotation, ?string $from, string $to, User $actor, ?string $reason = null, array $extra = []): void
    {
        $this->audit->record(AuditEvent::QUOTATION_STATUS_CHANGED, tenantId: $this->context->idOrFail(), userId: $actor->getKey(),
            entityType: 'quotation', entityId: $quotation->id, old: ['status' => $from], new: ['status' => $to],
            metadata: array_filter(['code' => $quotation->code, 'reason' => $reason, ...$extra]));
    }
}
