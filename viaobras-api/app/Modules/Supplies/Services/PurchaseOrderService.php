<?php

namespace App\Modules\Supplies\Services;

use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseRequest;
use App\Models\Quotation;
use App\Models\QuotationPrice;
use App\Models\QuotationSupplier;
use App\Models\Supplier;
use App\Models\User;
use App\Modules\Audit\AuditLogger;
use App\Modules\Budgets\Support\Dec;
use App\Modules\Registry\Services\RegistryService;
use App\Modules\Shared\Exceptions\DomainRuleException;
use App\Modules\Shared\Support\YearlyCodeGenerator;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Escrita dos pedidos de compra (Fase 7B). Quem pode é decidido por quem chama; aqui ficam as regras do dado:
 * - um pedido = um fornecedor, da empresa da obra (D-P157), com os itens APROVADOS da solicitação, quantidade e preço
 *   copiados (a cotação e a solicitação podem mudar depois sem alterar o que foi comprado);
 * - nasce de uma cotação aberta (cada item no fornecedor escolhido, com preço dele) ou direto, sem cotação, com um só
 *   fornecedor para todos os itens (D-P158); a solicitação passa a "com pedido";
 * - só o rascunho é editável (cabeçalho e preços); excluir só o rascunho nunca enviado;
 * - quando o último pedido ativo deixa de existir, a solicitação volta a "aprovada" (PurchaseOrderWorkflow::release).
 */
final class PurchaseOrderService
{
    public function __construct(
        private readonly RegistryService $registry,
        private readonly YearlyCodeGenerator $codes,
        private readonly PurchaseRequestWorkflow $requests,
        private readonly PurchaseOrderWorkflow $workflow,
        private readonly QuotationService $quotations,
        private readonly AuditLogger $audit,
        private readonly TenantContext $context,
    ) {}

    /**
     * Gera os pedidos da cotação: um por fornecedor escolhido, e fecha a cotação.
     *
     * @param  array<int, int>  $choices  id do item da solicitação => id do fornecedor escolhido
     * @return Collection<int, PurchaseOrder>
     */
    public function fromQuotation(Quotation $quotation, array $choices, User $actor): Collection
    {
        return DB::transaction(function () use ($quotation, $choices, $actor) {
            $locked = Quotation::query()->whereKey($quotation->id)->lockForUpdate()->firstOrFail();
            if (! $locked->isOpen()) {
                throw new DomainRuleException('Esta cotação não está mais aberta.');
            }
            $request = PurchaseRequest::query()->whereKey($locked->request_id)->lockForUpdate()->firstOrFail();
            $items = $this->quotations->orderable($request);

            $bySupplier = [];
            foreach ($items as $item) {
                $supplierId = $choices[$item->id] ?? null;
                if ($supplierId === null) {
                    throw new DomainRuleException("Escolha o fornecedor do item \"{$item->description}\".");
                }
                $price = QuotationPrice::query()->where('request_item_id', $item->id)
                    ->whereIn('quotation_supplier_id', QuotationSupplier::query()->select('id')->where('quotation_id', $locked->id)->where('supplier_id', $supplierId))
                    ->value('unit_price');
                if ($price === null) {
                    throw new DomainRuleException("O fornecedor escolhido não cotou o item \"{$item->description}\".");
                }
                $bySupplier[$supplierId][$item->id] = (string) $price;
            }
            if (array_diff(array_keys($choices), $items->pluck('id')->all()) !== []) {
                throw new DomainRuleException('Há escolha para um item que não faz parte da compra.');
            }

            $orders = collect();
            foreach ($bySupplier as $supplierId => $prices) {
                $proposal = QuotationSupplier::query()->where('quotation_id', $locked->id)->where('supplier_id', $supplierId)->firstOrFail();
                $orders->push($this->create($request, Supplier::query()->findOrFail($supplierId), $locked, $prices, [
                    'delivery_days' => $proposal->delivery_days, 'payment_terms' => $proposal->payment_terms,
                ], $actor));
            }

            $locked->forceFill(['status' => 'closed', 'closed_at' => now()])->save();
            $this->quotations->record($locked, 'open', 'closed', $actor, extra: ['orders' => $orders->pluck('code')->all()]);
            $this->requests->run($request, 'order', $actor);

            return $orders;
        }, attempts: 3);
    }

    /**
     * Pedido direto, sem cotação (D-P158): um fornecedor para todos os itens aprovados.
     *
     * @param  array<int, string>  $prices  id do item da solicitação => preço unitário
     * @param  array{delivery_days?: ?int, payment_terms?: ?string, notes?: ?string}  $header
     */
    public function direct(PurchaseRequest $request, Supplier $supplier, array $prices, array $header, User $actor): PurchaseOrder
    {
        return DB::transaction(function () use ($request, $supplier, $prices, $header, $actor) {
            $locked = PurchaseRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'approved') {
                throw new DomainRuleException('Pedido direto só sai de uma solicitação aprovada e sem cotação aberta.');
            }

            if ($this->quotations->orderable($locked)->contains(fn ($item) => ! isset($prices[$item->id]))) {
                throw new DomainRuleException('Informe o preço de todos os itens aprovados.');
            }

            $order = $this->create($locked, $supplier, null, $prices, $header, $actor);
            $this->requests->run($locked, 'order', $actor);

            return $order;
        }, attempts: 3);
    }

    /**
     * Altera o rascunho: cabeçalho e, quando `prices` vem, os preços unitários.
     *
     * @param  array{delivery_days?: ?int, payment_terms?: ?string, notes?: ?string}  $header
     * @param  array<int, string>|null  $prices  id do item do PEDIDO => preço unitário
     */
    public function update(PurchaseOrder $order, array $header, ?array $prices, User $actor): PurchaseOrder
    {
        return DB::transaction(function () use ($order, $header, $prices, $actor) {
            $order = $this->lockDraft($order);
            $this->registry->update($order, $this->header($header), $actor);

            if ($prices !== null) {
                $items = $order->items()->get()->keyBy('id');
                if (array_diff(array_keys($prices), $items->keys()->all()) !== []) {
                    throw new DomainRuleException('Há preço para um item que não pertence a este pedido.');
                }
                foreach ($prices as $itemId => $price) {
                    $item = $items[$itemId];
                    $price = $this->price((string) $price);
                    $this->registry->update($item, ['unit_price' => $price, 'total_value' => $this->lineTotal((string) $item->quantity, $price)], $actor);
                }
                $this->registry->update($order, ['total_value' => $this->total($order)], $actor);
            }

            return $order->refresh();
        });
    }

    public function delete(PurchaseOrder $order, User $actor): void
    {
        DB::transaction(function () use ($order, $actor) {
            $order = $this->lockDraft($order);
            if ($order->submitted_at !== null) {
                throw new DomainRuleException('Pedido já enviado não pode ser excluído: cancele, informando o motivo.');
            }
            $this->registry->delete($order, $actor); // lógica: o código continua ocupado
            $this->workflow->release(PurchaseRequest::query()->findOrFail($order->request_id), $actor);
        });
    }

    // ------------------------------------------------------------ apoio

    /** @param  array<int, string>  $prices  id do item da SOLICITAÇÃO => preço unitário */
    private function create(PurchaseRequest $request, Supplier $supplier, ?Quotation $quotation, array $prices, array $header, User $actor): PurchaseOrder
    {
        $this->quotations->assertSupplierOfProject($supplier, $request);
        $all = $this->quotations->orderable($request);
        if ($all->isEmpty()) {
            throw new DomainRuleException('A solicitação não tem item aprovado para comprar.');
        }
        if ($prices === [] || array_diff(array_keys($prices), $all->pluck('id')->all()) !== []) {
            throw new DomainRuleException('Há preço para um item que não faz parte da compra.');
        }
        $items = $all->filter(fn ($item) => isset($prices[$item->id]));

        $order = new PurchaseOrder;
        $order->forceFill([
            'project_id' => $request->project_id, 'request_id' => $request->id, 'supplier_id' => $supplier->id,
            'quotation_id' => $quotation?->id, 'created_by' => $actor->getKey(),
        ]);
        $this->registry->create($order, [
            'code' => $this->codes->next(PurchaseOrder::class, 'PED', (int) substr(LocalDay::today(), 0, 4)),
            ...$this->header($header),
        ], $actor);

        foreach ($items->values() as $position => $item) {
            $price = $this->price((string) $prices[$item->id]);
            $this->registry->create(new PurchaseOrderItem, [
                'order_id' => $order->id, 'request_item_id' => $item->id, 'description' => $item->description, 'unit_code' => $item->unit_code,
                'quantity' => (string) $item->approved_quantity, 'unit_price' => $price,
                'total_value' => $this->lineTotal((string) $item->approved_quantity, $price), 'sort_order' => $position + 1,
            ], $actor);
        }
        $this->registry->update($order, ['total_value' => $this->total($order)], $actor);

        return $order->refresh();
    }

    private function lockDraft(PurchaseOrder $order): PurchaseOrder
    {
        $locked = PurchaseOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
        if (! $locked->isDraft()) {
            throw new DomainRuleException('Só é possível alterar ou excluir um pedido em rascunho.');
        }

        return $locked;
    }

    /** @return array{delivery_days?: ?int, payment_terms?: ?string, notes?: ?string} */
    private function header(array $header): array
    {
        $clean = fn (?string $v) => ($v = trim((string) $v)) === '' ? null : $v;
        $out = [];
        if (array_key_exists('delivery_days', $header)) {
            $out['delivery_days'] = $header['delivery_days'];
        }
        if (array_key_exists('payment_terms', $header)) {
            $out['payment_terms'] = $clean($header['payment_terms']);
        }
        if (array_key_exists('notes', $header)) {
            $out['notes'] = $clean($header['notes']);
        }

        return $out;
    }

    private function price(string $value): string
    {
        $value = str_replace(',', '.', trim($value));
        if (preg_match('/^\d{1,11}(\.\d{1,4})?$/', $value) !== 1 || bccomp($value, '0', 4) !== 1) {
            throw new DomainRuleException('O preço unitário deve ser maior que zero, com até 4 casas decimais.');
        }

        return $value;
    }

    private function lineTotal(string $quantity, string $price): string
    {
        $total = Dec::round(Dec::mul($quantity, $price), 2);
        if (Dec::cmp($total, '0.01') < 0) {
            throw new DomainRuleException('O valor de um item não pode ficar abaixo de R$ 0,01.');
        }

        return $total;
    }

    private function total(PurchaseOrder $order): string
    {
        return Dec::round(Dec::add(...$order->items()->get()->map(fn ($i) => (string) $i->total_value)->all()), 2);
    }

    /** O pedido nasceu sem cotação? */
    public function isDirect(PurchaseOrder $order): bool
    {
        return $order->quotation_id === null;
    }

    public function project(PurchaseOrder $order): Project
    {
        return Project::query()->findOrFail($order->project_id);
    }
}
