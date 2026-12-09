import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ArrowLeft, Banknote, Loader2, PackageCheck, Pencil, Printer, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { useToast } from '@/app/providers/ToastProvider'
import { Panel } from '@/components/data-display/DataTable'
import { StatusBadge } from '@/components/data-display/indicators'
import { Alert } from '@/components/feedback/Alert'
import { ConfirmDialog, Modal } from '@/components/feedback/Modal'
import { ErrorState, LoadingState } from '@/components/feedback/states'
import { FormField, TextArea, TextInput } from '@/components/forms/fields'
import { Button } from '@/components/ui/button'
import { AttachmentsPanel } from '@/features/contracts/AttachmentsPanel'
import { getErrorMessage } from '@/lib/api-error'
import { formatDateOrDash } from '@/utils/format'
import { money, orderActionMeta, orderStatusMeta, purchasingApi, type OrderAction, type OrderDetail } from './api'
import { formatQuantity, parseQuantity } from './form'
import { BillDialog, OrderActionDialog } from './OrderDialogs'
import { ReceiptDialog } from './ReceiptDialog'

const dateTime = (iso: string) => new Date(iso).toLocaleString('pt-BR', { dateStyle: 'short', timeStyle: 'short' })
const historyLabel: Record<string, string> = {
  submit: 'Enviado para aprovação', approve_level_1: 'Primeiro nível aprovado', approve: 'Aprovado', send_back: 'Devolvido para ajuste',
  reject: 'Recusado', issue: 'Emitido', cancel: 'Cancelado', receive: 'Material recebido', cancel_receipt: 'Recebimento estornado',
}

/** Detalhe do pedido de compra: itens, aprovações, anexos, histórico, lançamento no Financeiro e versão para impressão. */
export function OrderDetailPage() {
  const { uuid = '' } = useParams()
  const { notify } = useToast()
  const navigate = useNavigate()
  const client = useQueryClient()
  const [action, setAction] = useState<OrderAction | null>(null)
  const [editing, setEditing] = useState(false)
  const [billing, setBilling] = useState(false)
  const [receiving, setReceiving] = useState(false)
  const [deleting, setDeleting] = useState(false)

  const query = useQuery({ queryKey: ['purchase-orders', 'detail', uuid], queryFn: () => purchasingApi.order(uuid) })
  const refresh = () => {
    client.invalidateQueries({ queryKey: ['purchase-orders'] })
    client.invalidateQueries({ queryKey: ['purchase-requests'] })
    client.invalidateQueries({ queryKey: ['quotations'] })
    client.invalidateQueries({ queryKey: ['stock'] })
    client.invalidateQueries({ queryKey: ['receipts'] })
  }

  const remove = useMutation({
    mutationFn: () => purchasingApi.removeOrder(uuid),
    onSuccess: () => {
      notify('success', 'Rascunho excluído.')
      client.removeQueries({ queryKey: ['purchase-orders'] })
      client.invalidateQueries({ queryKey: ['purchase-requests'] })
      navigate('/suprimentos?aba=pedidos', { replace: true })
    },
    onError: (e) => notify('error', 'Não foi possível excluir', getErrorMessage(e)),
  })

  if (query.isPending) return <LoadingState />
  if (query.isError) return <ErrorState error={query.error} onRetry={() => query.refetch()} />

  const order = query.data
  const a = order.abilities
  const meta = orderStatusMeta[order.status]
  const last = order.history.at(-1)
  const returned = order.status === 'draft' && last?.action === 'send_back' ? last : null
  const lastCycle = Math.max(0, ...order.approvals.map((x) => x.cycle))

  return (
    <div>
      <Link to="/suprimentos?aba=pedidos" className="link-text mb-2 inline-flex items-center gap-1 text-sm print:hidden">
        <ArrowLeft className="size-4" /> Pedidos de compra
      </Link>

      <div className="mb-5 flex flex-wrap items-start justify-between gap-3 border-b pb-4">
        <div className="min-w-0">
          <h1 className="text-2xl font-semibold tracking-tight">Pedido de compra {order.code}</h1>
          {order.project && (
            <p className="text-muted-foreground text-sm">{order.project.code} — {order.project.name}</p>
          )}
          <div className="mt-2 flex flex-wrap gap-2">
            <StatusBadge tone={meta.tone}>{meta.label}</StatusBadge>
            {order.direct && <StatusBadge tone="warning">Sem cotação</StatusBadge>}
            {order.two_levels && <StatusBadge tone="primary">Dois aprovadores</StatusBadge>}
            {order.title && <StatusBadge tone="success">Lançado no Financeiro</StatusBadge>}
          </div>
        </div>
        <div className="flex flex-wrap gap-2 print:hidden">
          {a.actions.map((x) => (
            <Button key={x} size="lg" variant={x === 'approve' || x === 'submit' || x === 'issue' ? 'default' : 'outline'} onClick={() => setAction(x)}>
              {orderActionMeta[x].label}
            </Button>
          ))}
          {a.receive && (
            <Button size="lg" onClick={() => setReceiving(true)}>
              <PackageCheck className="size-4" /> Receber material
            </Button>
          )}
          {a.bill && (
            <Button size="lg" variant="outline" onClick={() => setBilling(true)}>
              <Banknote className="size-4" /> Lançar no Financeiro
            </Button>
          )}
          {a.edit && (
            <Button size="lg" variant="outline" onClick={() => setEditing(true)}>
              <Pencil className="size-4" /> Editar
            </Button>
          )}
          <Button size="lg" variant="outline" onClick={() => window.print()}>
            <Printer className="size-4" /> Imprimir / PDF
          </Button>
          {a.delete && (
            <Button size="lg" variant="ghost" onClick={() => setDeleting(true)}>
              <Trash2 className="size-4" /> Excluir
            </Button>
          )}
        </div>
      </div>

      {returned && (
        <Alert tone="warning" title={`Devolvido para ajuste por ${returned.by?.name ?? 'quem aprova'}`} className="mb-4">{returned.reason}</Alert>
      )}
      {order.status === 'pending' && order.two_levels && (
        <Alert tone="info" title="Aguardando dois aprovadores diferentes" className="mb-4">
          {order.approvals.some((x) => x.cycle === lastCycle && x.level === 1)
            ? 'O primeiro nível já aprovou. Falta outra pessoa, que não tenha criado nem aprovado o primeiro nível.'
            : 'O valor passou do limite da organização.'}
        </Alert>
      )}

      <dl className="mb-5 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <Info label="Fornecedor" value={order.supplier?.name ?? '—'} />
        <Info label="Valor total" value={money(order.total_value)} />
        <Info label="Prazo de entrega" value={order.delivery_days === null ? '—' : `${order.delivery_days} dia(s)`} />
        <Info label="Condição de pagamento" value={order.payment_terms ?? '—'} />
        <Info label="Solicitação" value={order.request?.code ?? '—'} link={order.request ? `/suprimentos/${order.request.uuid}` : undefined} />
        <Info label="Cotação" value={order.quotation?.code ?? 'Sem cotação'} link={order.quotation ? `/suprimentos/cotacoes/${order.quotation.uuid}` : undefined} />
        <Info label="Criado por" value={order.created_by?.name ?? '—'} hint={dateTime(order.created_at)} />
        <Info label="Emitido em" value={formatDateOrDash(order.issued_on)} />
      </dl>

      {order.notes && (
        <Panel title="Observações" className="mb-4"><p className="p-4 text-sm whitespace-pre-line">{order.notes}</p></Panel>
      )}

      <Panel title={`Itens (${order.items.length})`} className="mb-4">
        <div className="overflow-x-auto">
          <table className="w-full min-w-max text-sm">
            <caption className="sr-only">Itens do pedido</caption>
            <thead>
              <tr className="bg-muted/60 text-muted-foreground border-b text-left text-xs uppercase">
                <th scope="col" className="px-3 py-2.5 font-medium">Material</th>
                <th scope="col" className="px-3 py-2.5 font-medium">Un.</th>
                <th scope="col" className="px-3 py-2.5 text-right font-medium">Quantidade</th>
                <th scope="col" className="px-3 py-2.5 text-right font-medium">Recebido</th>
                <th scope="col" className="px-3 py-2.5 text-right font-medium">Preço unitário</th>
                <th scope="col" className="px-3 py-2.5 text-right font-medium">Total</th>
              </tr>
            </thead>
            <tbody>
              {order.items.map((i) => (
                <tr key={i.id} className="border-b">
                  <td className="max-w-96 px-3 py-2.5 whitespace-normal font-medium">{i.description}</td>
                  <td className="px-3 py-2.5">{i.unit_code}</td>
                  <td className="px-3 py-2.5 text-right tabular-nums">{formatQuantity(i.quantity)}</td>
                  <td className="px-3 py-2.5 text-right tabular-nums">{formatQuantity(i.quantity_received)}</td>
                  <td className="px-3 py-2.5 text-right tabular-nums">{money(i.unit_price)}</td>
                  <td className="px-3 py-2.5 text-right font-medium tabular-nums">{money(i.total_value)}</td>
                </tr>
              ))}
            </tbody>
            <tfoot>
              <tr>
                <td colSpan={5} className="px-3 py-2.5 text-right font-semibold">Total do pedido</td>
                <td className="px-3 py-2.5 text-right font-semibold tabular-nums">{money(order.total_value)}</td>
              </tr>
            </tfoot>
          </table>
        </div>
      </Panel>

      {order.receipts.length > 0 && (
        <Panel title={`Recebimentos (${order.receipts.length})`} className="mb-4 print:hidden">
          <ul className="divide-y">
            {order.receipts.map((r) => (
              <li key={r.uuid} className="flex flex-wrap items-center gap-3 px-4 py-2.5 text-sm">
                <Link to={`/suprimentos/recebimentos/${r.uuid}`} className="link-text font-medium">{r.code}</Link>
                <span>{formatDateOrDash(r.received_on)}</span>
                {r.invoice_number && <span className="text-muted-foreground">NF {r.invoice_number}</span>}
                {r.warehouse && <span className="text-muted-foreground">{r.warehouse}</span>}
                {r.status === 'canceled' && <StatusBadge tone="neutral">Estornado</StatusBadge>}
              </li>
            ))}
          </ul>
        </Panel>
      )}

      <div className="grid gap-4 lg:grid-cols-2 print:hidden">
        <div className="flex flex-col gap-4">
          <Panel title="Aprovações">
            {order.approvals.length === 0 ? (
              <p className="text-muted-foreground p-4 text-sm">Nenhuma aprovação ainda.</p>
            ) : (
              <ul className="divide-y">
                {order.approvals.map((x) => (
                  <li key={`${x.cycle}-${x.level}`} className="px-4 py-2.5 text-sm">
                    <p className="font-medium">
                      {x.by?.name ?? '—'} <span className="text-muted-foreground font-normal">· nível {x.level}</span>
                      {x.by_creator && <span className="ml-2"><StatusBadge tone="warning">Aprovado por quem criou</StatusBadge></span>}
                    </p>
                    <p className="text-muted-foreground text-xs">{dateTime(x.at)}</p>
                    {x.note && <p className="mt-1 whitespace-pre-line">{x.note}</p>}
                  </li>
                ))}
              </ul>
            )}
          </Panel>
          <Panel title="Anexos">
            <div className="p-4">
              <AttachmentsPanel type="purchase_order" linkKey={order.uuid} canEdit={a.attach} suggestedTitle={`Anexo ${order.code}`} />
            </div>
          </Panel>
        </div>
        <Panel title="Histórico">
          <ol className="divide-y">
            {order.history.map((h, index) => (
              <li key={`${h.at}-${index}`} className="px-4 py-2.5 text-sm">
                <p className="font-medium">{historyLabel[h.action] ?? h.action}</p>
                <p className="text-muted-foreground text-xs">{h.by?.name ?? '—'} · {dateTime(h.at)}</p>
                {h.reason && <p className="mt-1 whitespace-pre-line">{h.reason}</p>}
              </li>
            ))}
          </ol>
        </Panel>
      </div>

      {action && (
        <OrderActionDialog order={order} action={action} onClose={() => setAction(null)} onDone={(m) => { notify('success', m); setAction(null); refresh() }} />
      )}
      {receiving && (
        <ReceiptDialog order={order} onClose={() => setReceiving(false)} onDone={(receipt) => { notify('success', 'Recebimento registrado.'); setReceiving(false); refresh(); navigate(`/suprimentos/recebimentos/${receipt}`) }} />
      )}
      {billing && (
        <BillDialog order={order} onClose={() => setBilling(false)} onDone={() => { notify('success', 'Conta a pagar lançada no Financeiro.'); setBilling(false); refresh() }} />
      )}
      {editing && <EditOrderModal order={order} onClose={() => setEditing(false)} onSaved={() => { setEditing(false); refresh() }} />}
      <ConfirmDialog
        open={deleting}
        title={`Excluir o rascunho ${order.code}?`}
        description="A solicitação volta a ficar disponível para novo pedido. O número não é reaproveitado."
        confirmLabel="Excluir"
        destructive
        onCancel={() => setDeleting(false)}
        onConfirm={() => { setDeleting(false); remove.mutate() }}
      />
    </div>
  )
}

function Info({ label, value, hint, link }: { label: string; value: string; hint?: string; link?: string }) {
  return (
    <div className="bg-card rounded-lg border p-3">
      <dt className="text-muted-foreground text-xs">{label}</dt>
      <dd className="mt-1 font-semibold">{link ? <Link to={link} className="link-text">{value}</Link> : value}</dd>
      {hint && <dd className="text-muted-foreground text-xs">{hint}</dd>}
    </div>
  )
}

/** Rascunho: preços, prazo, condição de pagamento e observações. */
function EditOrderModal({ order, onClose, onSaved }: { order: OrderDetail; onClose: () => void; onSaved: () => void }) {
  const [prices, setPrices] = useState<Record<number, string>>(() => Object.fromEntries(order.items.map((i) => [i.id, String(Number(i.unit_price))])))
  const [days, setDays] = useState(order.delivery_days === null ? '' : String(order.delivery_days))
  const [terms, setTerms] = useState(order.payment_terms ?? '')
  const [notes, setNotes] = useState(order.notes ?? '')
  const parsed = order.items.map((i) => ({ id: i.id, value: parseQuantity(prices[i.id] ?? '') }))
  const invalid = parsed.some((p) => p.value === null) || (days !== '' && !/^\d{1,4}$/.test(days))

  const save = useMutation({
    mutationFn: () =>
      purchasingApi.updateOrder(order.uuid, {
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
      title={`Editar ${order.code}`}
      size="lg"
      footer={
        <>
          <Button variant="outline" onClick={onClose}>Voltar</Button>
          <Button disabled={invalid || save.isPending} onClick={() => save.mutate()}>
            {save.isPending && <Loader2 className="size-4 animate-spin" />} Salvar
          </Button>
        </>
      }
    >
      <div className="flex flex-col gap-4">
        {save.isError && <Alert tone="danger" title="Não foi possível salvar">{getErrorMessage(save.error)}</Alert>}
        <ul className="divide-y rounded-lg border">
          {order.items.map((i) => (
            <li key={i.id} className="flex flex-wrap items-center gap-3 px-3 py-2 text-sm">
              <span className="min-w-40 flex-1">
                <span className="font-medium">{i.description}</span>
                <span className="text-muted-foreground block text-xs">{formatQuantity(i.quantity)} {i.unit_code}</span>
              </span>
              <TextInput
                inputMode="decimal"
                className="w-32 text-right"
                aria-label={`Preço unitário de ${i.description}`}
                aria-invalid={parseQuantity(prices[i.id] ?? '') === null || undefined}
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
        <FormField label="Observações"><TextArea maxLength={5000} value={notes} onChange={(e) => setNotes(e.target.value)} /></FormField>
      </div>
    </Modal>
  )
}
