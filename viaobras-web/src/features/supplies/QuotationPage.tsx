import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ArrowLeft, Loader2, Pencil, Plus, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { useToast } from '@/app/providers/ToastProvider'
import { Panel } from '@/components/data-display/DataTable'
import { StatusBadge } from '@/components/data-display/indicators'
import { Alert } from '@/components/feedback/Alert'
import { Modal } from '@/components/feedback/Modal'
import { ErrorState, LoadingState } from '@/components/feedback/states'
import { FormField, SelectInput, TextArea, TextInput } from '@/components/forms/fields'
import { Button } from '@/components/ui/button'
import { api } from '@/features/registry/api'
import { getErrorMessage } from '@/lib/api-error'
import { money, orderStatusMeta, purchasingApi, quotationStatusMeta, type QuotationDetail, type QuotationSupplier } from './api'
import { formatQuantity, parseQuantity } from './form'

/** Cotação: propostas por fornecedor lado a lado, menor preço por item em destaque e geração dos pedidos. */
export function QuotationPage() {
  const { uuid = '' } = useParams()
  const { notify } = useToast()
  const client = useQueryClient()
  const navigate = useNavigate()
  const [proposal, setProposal] = useState<{ supplier?: QuotationSupplier } | null>(null)
  const [canceling, setCanceling] = useState(false)
  const [choices, setChoices] = useState<Record<number, string>>({})
  const [tab, setTab] = useState('comparacao')

  const query = useQuery({ queryKey: ['quotations', 'detail', uuid], queryFn: () => purchasingApi.quotation(uuid) })
  const refresh = () => {
    client.invalidateQueries({ queryKey: ['quotations'] })
    client.invalidateQueries({ queryKey: ['purchase-requests'] })
    client.invalidateQueries({ queryKey: ['purchase-orders'] })
  }

  const removeProposal = useMutation({
    mutationFn: (supplier: string) => purchasingApi.removeProposal(uuid, supplier),
    onSuccess: refresh,
    onError: (e) => notify('error', 'Não foi possível remover', getErrorMessage(e)),
  })
  const order = useMutation({
    mutationFn: (list: { item_id: number; supplier_uuid: string }[]) => purchasingApi.orderFromQuotation(uuid, list),
    onSuccess: (q) => {
      notify('success', `${q.orders.length} pedido(s) criado(s) em rascunho.`)
      refresh()
      if (q.orders.length === 1) navigate(`/suprimentos/pedidos/${q.orders[0].uuid}`)
    },
  })

  if (query.isPending) return <LoadingState />
  if (query.isError) return <ErrorState error={query.error} onRetry={() => query.refetch()} />

  const q = query.data
  const meta = quotationStatusMeta[q.status]
  const activeSupplier = q.suppliers.find((x) => x.uuid === tab) ?? null
  const activeTab = activeSupplier ? tab : 'comparacao'
  const supplierName = new Map(q.suppliers.map((s) => [s.uuid, s.name]))
  const chosen = (itemId: number) => choices[itemId] ?? q.items.find((i) => i.id === itemId)?.lowest ?? ''
  const ready = q.items.length > 0 && q.items.every((i) => chosen(i.id) !== '' && i.prices[chosen(i.id)] !== undefined)

  return (
    <div>
      <Link to={q.request ? `/suprimentos/${q.request.uuid}` : '/suprimentos'} className="text-muted-foreground hover:text-primary mb-2 inline-flex items-center gap-1 text-sm">
        <ArrowLeft className="size-4" /> {q.request?.code ?? 'Suprimentos'}
      </Link>

      <div className="mb-5 flex flex-wrap items-start justify-between gap-3 border-b pb-4">
        <div>
          <h1 className="text-2xl font-semibold tracking-tight">Cotação {q.code}</h1>
          {q.project && <p className="text-muted-foreground text-sm">{q.project.code} — {q.project.name}</p>}
          <div className="mt-2"><StatusBadge tone={meta.tone}>{meta.label}</StatusBadge></div>
        </div>
        {q.abilities.manage && (
          <div className="flex flex-wrap gap-2">
            <Button size="lg" onClick={() => setProposal({})}><Plus className="size-4" /> Proposta de fornecedor</Button>
            <Button size="lg" variant="ghost" onClick={() => setCanceling(true)}>Cancelar cotação</Button>
          </div>
        )}
      </div>

      {q.status === 'canceled' && <Alert tone="warning" title="Cotação cancelada" className="mb-4">{q.cancel_reason}</Alert>}
      {q.notes && <Panel title="Observações" className="mb-4"><p className="p-4 text-sm whitespace-pre-line">{q.notes}</p></Panel>}

      <div role="tablist" aria-label="Propostas" className="mb-4 flex gap-1 overflow-x-auto border-b">
        {[{ id: 'comparacao', label: 'Comparação' }, ...q.suppliers.map((s) => ({ id: s.uuid, label: s.name }))].map((t) => (
          <button
            key={t.id}
            role="tab"
            type="button"
            aria-selected={activeTab === t.id}
            onClick={() => setTab(t.id)}
            className={`-mb-px border-b-2 px-4 py-2 text-sm font-medium whitespace-nowrap ${activeTab === t.id ? 'border-primary text-primary' : 'text-muted-foreground hover:text-foreground border-transparent'}`}
          >
            {t.label}
          </button>
        ))}
      </div>

      {activeSupplier && (
        <SupplierTab
          quotation={q}
          supplier={activeSupplier}
          onEdit={() => setProposal({ supplier: activeSupplier })}
          onRemove={() => { removeProposal.mutate(activeSupplier.uuid); setTab('comparacao') }}
        />
      )}

      {!activeSupplier && (
      <Panel title="Comparação de preços" className="mb-4">
        {q.suppliers.length === 0 ? (
          <p className="text-muted-foreground p-4 text-sm">Nenhuma proposta ainda. Registre o preço que cada fornecedor passou para os itens aprovados.</p>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full min-w-max text-sm">
              <caption className="sr-only">Preço unitário por item e fornecedor</caption>
              <thead>
                <tr className="bg-muted/60 text-muted-foreground border-b text-left text-xs uppercase">
                  <th scope="col" className="px-3 py-2.5 font-medium">Item</th>
                  <th scope="col" className="px-3 py-2.5 text-right font-medium">Qtd.</th>
                  {q.suppliers.map((s) => (
                    <th key={s.uuid} scope="col" className="px-3 py-2.5 text-right font-medium">
                      <span className="block normal-case">{s.name}</span>
                      {q.abilities.manage && (
                        <span className="inline-flex gap-1 print:hidden">
                          <button type="button" className="hover:text-primary" aria-label={`Editar proposta de ${s.name}`} onClick={() => setProposal({ supplier: s })}><Pencil className="size-3.5" /></button>
                          <button type="button" className="hover:text-destructive" aria-label={`Remover proposta de ${s.name}`} onClick={() => removeProposal.mutate(s.uuid)}><Trash2 className="size-3.5" /></button>
                        </span>
                      )}
                    </th>
                  ))}
                  {q.abilities.order && <th scope="col" className="px-3 py-2.5 font-medium">Comprar de</th>}
                </tr>
              </thead>
              <tbody>
                {q.items.map((i) => (
                  <tr key={i.id} className="border-b">
                    <td className="max-w-80 px-3 py-2.5 whitespace-normal font-medium">{i.description}</td>
                    <td className="px-3 py-2.5 text-right tabular-nums">{formatQuantity(i.quantity)} {i.unit_code}</td>
                    {q.suppliers.map((s) => (
                      <td key={s.uuid} className={`px-3 py-2.5 text-right tabular-nums ${i.lowest === s.uuid ? 'text-success font-semibold' : ''}`}>
                        {i.prices[s.uuid] === undefined ? '—' : money(i.prices[s.uuid])}
                        {i.lowest === s.uuid && <span className="block text-[10px] uppercase">menor</span>}
                      </td>
                    ))}
                    {q.abilities.order && (
                      <td className="px-3 py-2">
                        <SelectInput aria-label={`Fornecedor de ${i.description}`} value={chosen(i.id)} onChange={(e) => setChoices((c) => ({ ...c, [i.id]: e.target.value }))}>
                          <option value="">Escolher…</option>
                          {q.suppliers.filter((s) => i.prices[s.uuid] !== undefined).map((s) => <option key={s.uuid} value={s.uuid}>{s.name}</option>)}
                        </SelectInput>
                      </td>
                    )}
                  </tr>
                ))}
              </tbody>
              <tfoot>
                <tr className="text-muted-foreground text-xs">
                  <td colSpan={2} className="px-3 py-2 text-right font-medium">Total (todos os itens)</td>
                  {q.suppliers.map((s) => <td key={s.uuid} className="px-3 py-2 text-right tabular-nums">{s.total === null ? 'incompleta' : money(s.total)}</td>)}
                  {q.abilities.order && <td />}
                </tr>
                <tr className="text-muted-foreground text-xs">
                  <td colSpan={2} className="px-3 py-2 text-right font-medium">Entrega / pagamento</td>
                  {q.suppliers.map((s) => (
                    <td key={s.uuid} className="px-3 py-2 text-right">
                      {s.delivery_days === null ? '—' : `${s.delivery_days} dia(s)`}
                      <span className="block">{s.payment_terms ?? '—'}</span>
                    </td>
                  ))}
                  {q.abilities.order && <td />}
                </tr>
              </tfoot>
            </table>
          </div>
        )}
        {q.abilities.order && q.suppliers.length > 0 && (
          <div className="flex flex-wrap items-center justify-end gap-3 border-t p-3">
            {order.isError && <p role="alert" className="text-destructive text-sm">{getErrorMessage(order.error)}</p>}
            <p className="text-muted-foreground text-xs">Gera um pedido em rascunho por fornecedor escolhido; a cotação é encerrada.</p>
            <Button size="lg" disabled={!ready || order.isPending} onClick={() => order.mutate(q.items.map((i) => ({ item_id: i.id, supplier_uuid: chosen(i.id) })))}>
              {order.isPending && <Loader2 className="size-4 animate-spin" />} Gerar pedidos
            </Button>
          </div>
        )}
      </Panel>
      )}

      {q.orders.length > 0 && (
        <Panel title="Pedidos gerados" className="mb-4">
          <ul className="divide-y">
            {q.orders.map((o) => (
              <li key={o.uuid} className="flex flex-wrap items-center justify-between gap-2 px-4 py-2.5 text-sm">
                <Link to={`/suprimentos/pedidos/${o.uuid}`} className="hover:text-primary font-medium underline-offset-2 hover:underline">{o.code}</Link>
                <span className="text-muted-foreground">{o.supplier?.trade_name || o.supplier?.legal_name}</span>
                <span className="tabular-nums">{money(o.total_value)}</span>
                <StatusBadge tone={orderStatusMeta[o.status].tone}>{orderStatusMeta[o.status].label}</StatusBadge>
              </li>
            ))}
          </ul>
        </Panel>
      )}

      {proposal && (
        <ProposalModal
          quotation={q}
          supplier={proposal.supplier}
          taken={supplierName}
          onClose={() => setProposal(null)}
          onSaved={() => { setProposal(null); refresh() }}
        />
      )}
      {canceling && (
        <CancelQuotationModal quotation={q} onClose={() => setCanceling(false)} onDone={() => { setCanceling(false); notify('success', 'Cotação cancelada.'); refresh() }} />
      )}
    </div>
  )
}

/** Proposta de um fornecedor numa aba própria: preço por item, total e condições. */
function SupplierTab({ quotation, supplier, onEdit, onRemove }: { quotation: QuotationDetail; supplier: QuotationSupplier; onEdit: () => void; onRemove: () => void }) {
  const lines = quotation.items.map((i) => {
    const price = i.prices[supplier.uuid]
    return { item: i, price, total: price === undefined ? null : Math.round(Number(price) * Number(i.quantity) * 100) / 100 }
  })
  return (
    <Panel title={`Proposta de ${supplier.name}`} className="mb-4">
      <div className="overflow-x-auto">
        <table className="w-full min-w-max text-sm">
          <caption className="sr-only">Itens da proposta de {supplier.name}</caption>
          <thead>
            <tr className="bg-muted/60 text-muted-foreground border-b text-left text-xs uppercase">
              <th scope="col" className="px-3 py-2.5 font-medium">Item</th>
              <th scope="col" className="px-3 py-2.5 text-right font-medium">Quantidade</th>
              <th scope="col" className="px-3 py-2.5 text-right font-medium">Preço unitário</th>
              <th scope="col" className="px-3 py-2.5 text-right font-medium">Total</th>
            </tr>
          </thead>
          <tbody>
            {lines.map(({ item, price, total }) => (
              <tr key={item.id} className="border-b">
                <td className="max-w-80 px-3 py-2.5 whitespace-normal font-medium">{item.description}</td>
                <td className="px-3 py-2.5 text-right tabular-nums">{formatQuantity(item.quantity)} {item.unit_code}</td>
                <td className={`px-3 py-2.5 text-right tabular-nums ${item.lowest === supplier.uuid ? 'text-success font-semibold' : ''}`}>
                  {price === undefined ? 'não cotou' : money(price)}
                  {item.lowest === supplier.uuid && <span className="block text-[10px] uppercase">menor preço</span>}
                </td>
                <td className="px-3 py-2.5 text-right tabular-nums">{total === null ? '—' : money(total)}</td>
              </tr>
            ))}
          </tbody>
          <tfoot>
            <tr>
              <td colSpan={3} className="px-3 py-2.5 text-right font-semibold">Total da proposta</td>
              <td className="px-3 py-2.5 text-right font-semibold tabular-nums">{money(lines.reduce((sum, l) => sum + (l.total ?? 0), 0))}</td>
            </tr>
          </tfoot>
        </table>
      </div>
      <dl className="grid gap-3 border-t p-4 text-sm sm:grid-cols-3">
        <div><dt className="text-muted-foreground text-xs">Prazo de entrega</dt><dd className="font-medium">{supplier.delivery_days === null ? '—' : `${supplier.delivery_days} dia(s)`}</dd></div>
        <div><dt className="text-muted-foreground text-xs">Condição de pagamento</dt><dd className="font-medium">{supplier.payment_terms ?? '—'}</dd></div>
        <div><dt className="text-muted-foreground text-xs">Observações</dt><dd className="font-medium whitespace-pre-line">{supplier.notes ?? '—'}</dd></div>
      </dl>
      {quotation.abilities.manage && (
        <div className="flex justify-end gap-2 border-t p-3 print:hidden">
          <Button variant="ghost" onClick={onRemove}><Trash2 className="size-4" /> Remover proposta</Button>
          <Button variant="outline" onClick={onEdit}><Pencil className="size-4" /> Editar proposta</Button>
        </div>
      )}
    </Panel>
  )
}

/** Preços de um fornecedor para os itens da cotação; item em branco = o fornecedor não cotou. */
function ProposalModal({ quotation, supplier, taken, onClose, onSaved }: { quotation: QuotationDetail; supplier?: QuotationSupplier; taken: Map<string, string>; onClose: () => void; onSaved: () => void }) {
  const [chosen, setChosen] = useState(supplier?.uuid ?? '')
  const [days, setDays] = useState(supplier?.delivery_days == null ? '' : String(supplier.delivery_days))
  const [terms, setTerms] = useState(supplier?.payment_terms ?? '')
  const [notes, setNotes] = useState(supplier?.notes ?? '')
  const [prices, setPrices] = useState<Record<number, string>>(() =>
    Object.fromEntries(quotation.items.map((i) => [i.id, supplier && i.prices[supplier.uuid] !== undefined ? String(Number(i.prices[supplier.uuid])).replace('.', ',') : ''])),
  )
  const suppliers = useQuery({ queryKey: ['suppliers', 'options', 'quotation'], queryFn: () => api.suppliers.list({ per_page: 100, status: 'active' }), enabled: !supplier })

  const parsed = quotation.items.map((i) => ({ id: i.id, raw: (prices[i.id] ?? '').trim(), value: parseQuantity(prices[i.id] ?? '') }))
  const bad = parsed.some((p) => p.raw !== '' && p.value === null) || (days !== '' && !/^\d{1,4}$/.test(days))
  const none = parsed.every((p) => p.raw === '')

  const save = useMutation({
    mutationFn: () =>
      purchasingApi.saveProposal(quotation.uuid, {
        supplier_uuid: chosen,
        delivery_days: days === '' ? null : Number(days),
        payment_terms: terms.trim() || null,
        notes: notes.trim() || null,
        prices: parsed.map((p) => ({ item_id: p.id, unit_price: p.value })),
      }),
    onSuccess: onSaved,
  })

  return (
    <Modal
      open
      onClose={onClose}
      title={supplier ? `Proposta de ${supplier.name}` : 'Nova proposta de fornecedor'}
      description="Preço unitário de cada item. Deixe em branco o item que o fornecedor não cotou."
      size="lg"
      footer={
        <>
          <Button variant="outline" onClick={onClose}>Voltar</Button>
          <Button disabled={chosen === '' || bad || none || save.isPending} onClick={() => save.mutate()}>
            {save.isPending && <Loader2 className="size-4 animate-spin" />} Salvar proposta
          </Button>
        </>
      }
    >
      <div className="flex flex-col gap-4">
        {save.isError && <Alert tone="danger" title="Não foi possível salvar">{getErrorMessage(save.error)}</Alert>}
        {!supplier && (
          <FormField label="Fornecedor" required hint="Só fornecedores cadastrados, da empresa da obra.">
            <SelectInput value={chosen} onChange={(e) => setChosen(e.target.value)}>
              <option value="">Selecione…</option>
              {(suppliers.data?.data ?? []).filter((s) => !taken.has(s.uuid)).map((s) => <option key={s.uuid} value={s.uuid}>{s.trade_name || s.legal_name}</option>)}
            </SelectInput>
          </FormField>
        )}
        <ul className="divide-y rounded-lg border">
          {quotation.items.map((i) => (
            <li key={i.id} className="flex flex-wrap items-center gap-3 px-3 py-2 text-sm">
              <span className="min-w-40 flex-1">
                <span className="font-medium">{i.description}</span>
                <span className="text-muted-foreground block text-xs">{formatQuantity(i.quantity)} {i.unit_code}</span>
              </span>
              <TextInput
                inputMode="decimal"
                className="w-32 text-right"
                placeholder="R$ unitário"
                aria-label={`Preço unitário de ${i.description}`}
                aria-invalid={(prices[i.id] ?? '').trim() !== '' && parseQuantity(prices[i.id] ?? '') === null ? true : undefined}
                value={prices[i.id] ?? ''}
                onChange={(e) => setPrices((p) => ({ ...p, [i.id]: e.target.value }))}
              />
            </li>
          ))}
        </ul>
        <div className="grid gap-4 sm:grid-cols-2">
          <FormField label="Prazo de entrega (dias)"><TextInput inputMode="numeric" value={days} onChange={(e) => setDays(e.target.value)} /></FormField>
          <FormField label="Condição de pagamento"><TextInput maxLength={200} value={terms} onChange={(e) => setTerms(e.target.value)} /></FormField>
        </div>
        <FormField label="Observações"><TextArea maxLength={500} value={notes} onChange={(e) => setNotes(e.target.value)} /></FormField>
      </div>
    </Modal>
  )
}

function CancelQuotationModal({ quotation, onClose, onDone }: { quotation: QuotationDetail; onClose: () => void; onDone: () => void }) {
  const [reason, setReason] = useState('')
  const run = useMutation({ mutationFn: () => purchasingApi.cancelQuotation(quotation.uuid, reason.trim()), onSuccess: onDone })
  return (
    <Modal
      open
      onClose={onClose}
      title={`Cancelar ${quotation.code}`}
      description="A solicitação volta a ficar aprovada, disponível para nova cotação ou pedido direto."
      size="md"
      footer={
        <>
          <Button variant="outline" onClick={onClose}>Voltar</Button>
          <Button variant="destructive" disabled={reason.trim() === '' || run.isPending} onClick={() => run.mutate()}>Cancelar cotação</Button>
        </>
      }
    >
      <div className="flex flex-col gap-4">
        {run.isError && <Alert tone="danger" title="Não foi possível cancelar">{getErrorMessage(run.error)}</Alert>}
        <FormField label="Motivo" required><TextArea maxLength={1000} value={reason} onChange={(e) => setReason(e.target.value)} /></FormField>
      </div>
    </Modal>
  )
}
