import { useMutation, useQuery } from '@tanstack/react-query'
import { Link2, Loader2 } from 'lucide-react'
import { useState } from 'react'
import { Alert } from '@/components/feedback/Alert'
import { Modal } from '@/components/feedback/Modal'
import { FormField, SelectInput, TextArea, TextInput } from '@/components/forms/fields'
import { Button } from '@/components/ui/button'
import { useAuth } from '@/features/auth/auth-context'
import { conditionLabel, receiptsApi, stockApi, type ReceiptCondition } from '@/features/stock/api'
import { getErrorMessage } from '@/lib/api-error'
import { type OrderDetail } from './api'
import { CatalogPicker } from './CatalogPicker'
import { formatQuantity, parseQuantity } from './form'

interface Line {
  quantity: string
  condition: ReceiptCondition
  resource: { uuid: string; name: string } | null
  picking: boolean
}

/**
 * "Receber material" (Fase 7C): o que chegou de cada item (padrão: o que falta), em que estado e em qual depósito.
 * Item digitado (fora do catálogo) pode ser ligado a um material do catálogo para entrar no estoque.
 */
export function ReceiptDialog({ order, onClose, onDone }: { order: OrderDetail; onClose: () => void; onDone: (uuid: string) => void }) {
  const { can } = useAuth()
  const pending = (i: OrderDetail['items'][number]) => Math.max(0, Number(i.quantity) - Number(i.quantity_received))
  const [lines, setLines] = useState<Record<number, Line>>(() =>
    Object.fromEntries(order.items.map((i) => [i.id, { quantity: pending(i) > 0 ? String(pending(i)).replace('.', ',') : '', condition: 'ok' as ReceiptCondition, resource: null, picking: false }])),
  )
  const [receivedOn, setReceivedOn] = useState(order.today)
  const [invoice, setInvoice] = useState('')
  const [notes, setNotes] = useState('')
  const [warehouse, setWarehouse] = useState('')

  const warehouses = useQuery({ queryKey: ['warehouses', 'active'], queryFn: () => stockApi.warehouses({ status: 'active' }), enabled: can('stock.view') })
  const usable = (warehouses.data ?? []).filter((w) => w.abilities.manage && (w.project === null || w.project.uuid === order.project?.uuid))

  const set = (id: number, patch: Partial<Line>) => setLines((l) => ({ ...l, [id]: { ...l[id], ...patch } }))
  const filled = order.items.filter((i) => (lines[i.id]?.quantity ?? '').trim() !== '')
  const invalid = filled.length === 0 || filled.some((i) => parseQuantity(lines[i.id].quantity) === null)

  const run = useMutation({
    mutationFn: () =>
      receiptsApi.receive(order.uuid, {
        received_on: receivedOn,
        invoice_number: invoice.trim() || null,
        notes: notes.trim() || null,
        warehouse_uuid: warehouse || null,
        lines: filled.map((i) => ({
          order_item_id: i.id,
          quantity: parseQuantity(lines[i.id].quantity),
          condition: lines[i.id].condition,
          resource_uuid: lines[i.id].resource?.uuid ?? null,
        })),
      }),
    onSuccess: (receipt) => onDone(receipt.uuid),
  })

  return (
    <Modal
      open
      onClose={onClose}
      title={`Receber material — ${order.code}`}
      description="Informe o que chegou. Pode ser em partes: o que faltar continua no pedido."
      size="xl"
      footer={
        <>
          <Button variant="outline" onClick={onClose}>Voltar</Button>
          <Button disabled={invalid || receivedOn === '' || run.isPending} onClick={() => run.mutate()}>
            {run.isPending && <Loader2 className="size-4 animate-spin" />} Registrar recebimento
          </Button>
        </>
      }
    >
      <div className="flex flex-col gap-4">
        {run.isError && <Alert tone="danger" title="Não foi possível registrar">{getErrorMessage(run.error)}</Alert>}
        <div className="grid gap-4 sm:grid-cols-3">
          <FormField label="Data do recebimento" required>
            <TextInput type="date" value={receivedOn} min={order.issued_on ?? undefined} max={order.today} onChange={(e) => setReceivedOn(e.target.value)} />
          </FormField>
          <FormField label="Nota fiscal" hint="Opcional. Anexe a foto da nota depois, no recebimento.">
            <TextInput maxLength={60} value={invoice} onChange={(e) => setInvoice(e.target.value)} />
          </FormField>
          <FormField label="Depósito" hint="Em branco = almoxarifado da obra.">
            <SelectInput value={warehouse} onChange={(e) => setWarehouse(e.target.value)}>
              <option value="">Almoxarifado da obra (automático)</option>
              {usable.filter((w) => !w.automatic).map((w) => <option key={w.uuid} value={w.uuid}>{w.name}</option>)}
            </SelectInput>
          </FormField>
        </div>

        <ul className="divide-y rounded-lg border">
          {order.items.map((i) => {
            const l = lines[i.id]
            const left = pending(i)
            const done = left <= 0
            const stocked = i.in_catalog || l.resource !== null
            return (
              <li key={i.id} className="flex flex-col gap-2 px-3 py-2.5 text-sm">
                <div className="flex flex-wrap items-center gap-3">
                  <span className="min-w-48 flex-1">
                    <span className="font-medium">{i.description}</span>
                    <span className="text-muted-foreground block text-xs">
                      Pedido {formatQuantity(i.quantity)} {i.unit_code} · já recebido {formatQuantity(i.quantity_received)} · falta {formatQuantity(String(left))}
                    </span>
                  </span>
                  <TextInput
                    inputMode="decimal"
                    className="w-28 text-right"
                    placeholder="Quantidade"
                    disabled={done}
                    aria-label={`Quantidade recebida de ${i.description}`}
                    aria-invalid={l.quantity.trim() !== '' && parseQuantity(l.quantity) === null ? true : undefined}
                    value={l.quantity}
                    onChange={(e) => set(i.id, { quantity: e.target.value })}
                  />
                  <SelectInput className="w-40" disabled={done} aria-label={`Estado de ${i.description}`} value={l.condition} onChange={(e) => set(i.id, { condition: e.target.value as ReceiptCondition })}>
                    {Object.entries(conditionLabel).map(([k, label]) => <option key={k} value={k}>{label}</option>)}
                  </SelectInput>
                </div>
                {!done && (
                  <div className="text-muted-foreground flex flex-wrap items-center gap-2 text-xs">
                    {stocked ? (
                      <span>{l.resource ? `Entra no estoque como “${l.resource.name}”.` : 'Entra no estoque (material do catálogo).'}</span>
                    ) : (
                      <>
                        <span>Item digitado: não entra no estoque.</span>
                        <Button type="button" variant="outline" size="sm" onClick={() => set(i.id, { picking: !l.picking })}>
                          <Link2 className="size-3.5" /> Ligar a um material do catálogo
                        </Button>
                      </>
                    )}
                    {l.resource && (
                      <Button type="button" variant="ghost" size="sm" onClick={() => set(i.id, { resource: null })}>Desfazer ligação</Button>
                    )}
                    {l.condition === 'rejected' && <span>Material recusado não entra no estoque nem conta como recebido.</span>}
                    {l.condition === 'damaged' && <span>Material avariado entra no estoque, sinalizado no recebimento.</span>}
                  </div>
                )}
                {l.picking && (
                  <CatalogPicker
                    chosen={new Set(l.resource ? [l.resource.uuid] : [])}
                    onPick={(m) => set(i.id, { resource: { uuid: m.uuid, name: m.name }, picking: false })}
                  />
                )}
              </li>
            )
          })}
        </ul>

        <FormField label="Observações" hint="Opcional.">
          <TextArea maxLength={1000} value={notes} onChange={(e) => setNotes(e.target.value)} />
        </FormField>
      </div>
    </Modal>
  )
}
