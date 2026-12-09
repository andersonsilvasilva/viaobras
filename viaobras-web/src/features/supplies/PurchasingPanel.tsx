import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Loader2, ShoppingCart } from 'lucide-react'
import { useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { Panel } from '@/components/data-display/DataTable'
import { StatusBadge } from '@/components/data-display/indicators'
import { Alert } from '@/components/feedback/Alert'
import { Modal } from '@/components/feedback/Modal'
import { FormField, SelectInput, TextInput } from '@/components/forms/fields'
import { Button } from '@/components/ui/button'
import { api } from '@/features/registry/api'
import { getErrorMessage } from '@/lib/api-error'
import { money, orderStatusMeta, purchasingApi, quotationStatusMeta, type PurchaseRequest } from './api'
import { formatQuantity, parseQuantity } from './form'

/** Compras da solicitação (Fase 7B): cotações, pedidos e os botões para abrir cotação ou fazer pedido direto. */
export function PurchasingPanel({ request }: { request: PurchaseRequest }) {
  const p = request.purchasing
  const navigate = useNavigate()
  const client = useQueryClient()
  const [direct, setDirect] = useState(false)
  const open = useMutation({
    mutationFn: () => purchasingApi.openQuotation(request.uuid),
    onSuccess: (q) => {
      client.invalidateQueries({ queryKey: ['purchase-requests'] })
      navigate(`/suprimentos/cotacoes/${q.uuid}`)
    },
  })
  if (!p || (p.quotations.length === 0 && p.orders.length === 0 && !p.can_quote && !p.can_order)) return null
  const hasOpenQuotation = p.quotations.some((q) => q.status === 'open')

  return (
    <Panel title="Compras" className="mb-4">
      <div className="flex flex-col gap-3 p-4">
        {open.isError && <Alert tone="danger" title="Não foi possível abrir a cotação">{getErrorMessage(open.error)}</Alert>}
        {(p.can_quote || p.can_order) && !hasOpenQuotation && (
          <div className="flex flex-wrap gap-2">
            {p.can_quote && (
              <Button size="lg" onClick={() => open.mutate()} disabled={open.isPending}>
                {open.isPending && <Loader2 className="size-4 animate-spin" />} Abrir cotação
              </Button>
            )}
            {p.can_order && (
              <Button size="lg" variant="outline" onClick={() => setDirect(true)}>
                <ShoppingCart className="size-4" /> Pedido direto, sem cotação
              </Button>
            )}
          </div>
        )}
        {p.quotations.length > 0 && (
          <ul className="divide-y rounded-lg border">
            {p.quotations.map((q) => (
              <li key={q.uuid} className="flex items-center justify-between gap-2 px-3 py-2 text-sm">
                <Link to={`/suprimentos/cotacoes/${q.uuid}`} className="hover:text-primary font-medium underline-offset-2 hover:underline">Cotação {q.code}</Link>
                <StatusBadge tone={quotationStatusMeta[q.status].tone}>{quotationStatusMeta[q.status].label}</StatusBadge>
              </li>
            ))}
          </ul>
        )}
        {p.orders.length > 0 && (
          <ul className="divide-y rounded-lg border">
            {p.orders.map((o) => (
              <li key={o.uuid} className="flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-sm">
                <Link to={`/suprimentos/pedidos/${o.uuid}`} className="hover:text-primary font-medium underline-offset-2 hover:underline">Pedido {o.code}</Link>
                <span className="text-muted-foreground">{o.supplier}</span>
                <span className="tabular-nums">{money(o.total_value)}</span>
                <StatusBadge tone={orderStatusMeta[o.status].tone}>{orderStatusMeta[o.status].label}</StatusBadge>
              </li>
            ))}
          </ul>
        )}
      </div>
      {direct && <DirectOrderModal request={request} onClose={() => setDirect(false)} onCreated={(uuid) => { client.invalidateQueries({ queryKey: ['purchase-requests'] }); navigate(`/suprimentos/pedidos/${uuid}`) }} />}
    </Panel>
  )
}

/** Pedido direto: um fornecedor para todos os itens aprovados; marcado "sem cotação". */
function DirectOrderModal({ request, onClose, onCreated }: { request: PurchaseRequest; onClose: () => void; onCreated: (uuid: string) => void }) {
  const items = (request.items ?? []).filter((i) => i.approved_quantity !== null && Number(i.approved_quantity) > 0)
  const [supplier, setSupplier] = useState('')
  const [prices, setPrices] = useState<Record<number, string>>({})
  const suppliers = useQuery({ queryKey: ['suppliers', 'options', 'order'], queryFn: () => api.suppliers.list({ per_page: 100, status: 'active' }) })
  const parsed = items.map((i) => ({ id: i.id, value: parseQuantity(prices[i.id] ?? '') }))
  const invalid = supplier === '' || parsed.some((x) => x.value === null)

  const save = useMutation({
    mutationFn: () => purchasingApi.createDirect({ request_uuid: request.uuid, supplier_uuid: supplier, prices: parsed.map((x) => ({ item_id: x.id, unit_price: x.value })) }),
    onSuccess: (o) => onCreated(o.uuid),
  })

  return (
    <Modal
      open
      onClose={onClose}
      title="Pedido direto, sem cotação"
      description="Um fornecedor para todos os itens aprovados. O pedido fica marcado como “sem cotação”."
      size="lg"
      footer={
        <>
          <Button variant="outline" onClick={onClose}>Voltar</Button>
          <Button disabled={invalid || save.isPending} onClick={() => save.mutate()}>
            {save.isPending && <Loader2 className="size-4 animate-spin" />} Criar pedido
          </Button>
        </>
      }
    >
      <div className="flex flex-col gap-4">
        {save.isError && <Alert tone="danger" title="Não foi possível criar o pedido">{getErrorMessage(save.error)}</Alert>}
        <FormField label="Fornecedor" required hint="Só fornecedores cadastrados, da empresa da obra.">
          <SelectInput value={supplier} onChange={(e) => setSupplier(e.target.value)}>
            <option value="">Selecione…</option>
            {(suppliers.data?.data ?? []).map((s) => <option key={s.uuid} value={s.uuid}>{s.trade_name || s.legal_name}</option>)}
          </SelectInput>
        </FormField>
        <ul className="divide-y rounded-lg border">
          {items.map((i) => (
            <li key={i.id} className="flex flex-wrap items-center gap-3 px-3 py-2 text-sm">
              <span className="min-w-40 flex-1">
                <span className="font-medium">{i.description}</span>
                <span className="text-muted-foreground block text-xs">{formatQuantity(i.approved_quantity ?? i.quantity)} {i.unit_code}</span>
              </span>
              <TextInput
                inputMode="decimal"
                className="w-32 text-right"
                placeholder="R$ unitário"
                aria-label={`Preço unitário de ${i.description}`}
                value={prices[i.id] ?? ''}
                onChange={(e) => setPrices((p) => ({ ...p, [i.id]: e.target.value }))}
              />
            </li>
          ))}
        </ul>
      </div>
    </Modal>
  )
}
