import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ArrowLeft, Loader2, Undo2 } from 'lucide-react'
import { useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { useToast } from '@/app/providers/ToastProvider'
import { Panel } from '@/components/data-display/DataTable'
import { StatusBadge } from '@/components/data-display/indicators'
import { Alert } from '@/components/feedback/Alert'
import { Modal } from '@/components/feedback/Modal'
import { ErrorState, LoadingState } from '@/components/feedback/states'
import { FormField, TextArea } from '@/components/forms/fields'
import { Button } from '@/components/ui/button'
import { AttachmentsPanel } from '@/features/contracts/AttachmentsPanel'
import { conditionLabel, receiptsApi } from '@/features/stock/api'
import { getErrorMessage } from '@/lib/api-error'
import { formatDateOrDash } from '@/utils/format'
import { money } from './api'
import { formatQuantity } from './form'

const dateTime = (iso: string) => new Date(iso).toLocaleString('pt-BR', { dateStyle: 'short', timeStyle: 'short' })

/** Recebimento de material: o que chegou, em que estado, nota fiscal e fotos (anexos), com estorno e motivo. */
export function ReceiptPage() {
  const { uuid = '' } = useParams()
  const { notify } = useToast()
  const client = useQueryClient()
  const [canceling, setCanceling] = useState(false)
  const [reason, setReason] = useState('')

  const query = useQuery({ queryKey: ['receipts', 'detail', uuid], queryFn: () => receiptsApi.get(uuid) })
  const cancel = useMutation({
    mutationFn: () => receiptsApi.cancel(uuid, reason.trim()),
    onSuccess: () => {
      notify('success', 'Recebimento estornado. O material saiu do estoque e o pedido voltou a esperar a entrega.')
      setCanceling(false)
      setReason('')
      for (const key of ['receipts', 'purchase-orders', 'purchase-requests', 'stock']) client.invalidateQueries({ queryKey: [key] })
    },
  })

  if (query.isPending) return <LoadingState />
  if (query.isError) return <ErrorState error={query.error} onRetry={() => query.refetch()} />
  const r = query.data

  return (
    <div>
      {r.order && (
        <Link to={`/suprimentos/pedidos/${r.order.uuid}`} className="link-text mb-2 inline-flex items-center gap-1 text-sm">
          <ArrowLeft className="size-4" /> Pedido {r.order.code}
        </Link>
      )}
      <div className="mb-5 flex flex-wrap items-start justify-between gap-3 border-b pb-4">
        <div>
          <h1 className="text-2xl font-semibold tracking-tight">Recebimento {r.code}</h1>
          {r.project && <p className="text-muted-foreground text-sm">{r.project.code} — {r.project.name}</p>}
          <div className="mt-2 flex gap-2">
            <StatusBadge tone={r.status === 'posted' ? 'success' : 'neutral'}>{r.status === 'posted' ? 'Registrado' : 'Estornado'}</StatusBadge>
          </div>
        </div>
        {r.abilities.cancel && (
          <Button size="lg" variant="outline" onClick={() => setCanceling(true)}>
            <Undo2 className="size-4" /> Estornar recebimento
          </Button>
        )}
      </div>

      {r.canceled && (
        <Alert tone="warning" title={`Estornado por ${r.canceled.by?.name ?? '—'} em ${dateTime(r.canceled.at)}`} className="mb-4">{r.canceled.reason}</Alert>
      )}

      <dl className="mb-5 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <Info label="Data do recebimento" value={formatDateOrDash(r.received_on)} />
        <Info label="Nota fiscal" value={r.invoice_number ?? '—'} />
        <Info label="Fornecedor" value={r.supplier?.name ?? '—'} />
        <Info label="Depósito" value={r.warehouse?.name ?? '—'} />
        <Info label="Registrado por" value={r.created_by?.name ?? '—'} />
      </dl>
      {r.notes && <Panel title="Observações" className="mb-4"><p className="p-4 text-sm whitespace-pre-line">{r.notes}</p></Panel>}

      <Panel title={`Itens (${r.items.length})`} className="mb-4">
        <div className="overflow-x-auto">
          <table className="w-full min-w-max text-sm">
            <caption className="sr-only">Itens do recebimento</caption>
            <thead>
              <tr className="bg-muted/60 text-muted-foreground border-b text-left text-xs uppercase">
                <th scope="col" className="px-3 py-2.5 font-medium">Material</th>
                <th scope="col" className="px-3 py-2.5 text-right font-medium">Quantidade</th>
                <th scope="col" className="px-3 py-2.5 font-medium">Estado</th>
                <th scope="col" className="px-3 py-2.5 text-right font-medium">Custo unitário</th>
                <th scope="col" className="px-3 py-2.5 font-medium">Estoque</th>
              </tr>
            </thead>
            <tbody>
              {r.items.map((i, n) => (
                <tr key={n} className="border-b">
                  <td className="max-w-96 px-3 py-2.5 whitespace-normal font-medium">{i.description}</td>
                  <td className="px-3 py-2.5 text-right tabular-nums">{formatQuantity(i.quantity)} {i.unit_code}</td>
                  <td className="px-3 py-2.5">
                    <StatusBadge tone={i.condition === 'ok' ? 'success' : i.condition === 'damaged' ? 'warning' : 'danger'}>{conditionLabel[i.condition]}</StatusBadge>
                  </td>
                  <td className="px-3 py-2.5 text-right tabular-nums">{money(i.unit_cost)}</td>
                  <td className="text-muted-foreground px-3 py-2.5">{i.stocked ? 'Entrou no estoque' : i.condition === 'rejected' ? 'Recusado' : 'Fora do catálogo'}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </Panel>

      <Panel title="Anexos (nota fiscal, fotos)">
        <div className="p-4">
          <AttachmentsPanel type="goods_receipt" linkKey={r.uuid} canEdit={r.abilities.attach} suggestedTitle={`Nota fiscal ${r.code}`} />
        </div>
      </Panel>

      <Modal
        open={canceling}
        onClose={() => setCanceling(false)}
        title={`Estornar ${r.code}?`}
        description="O material sai do estoque e o pedido volta a esperar a entrega. Só é possível se o material ainda estiver no saldo."
        size="md"
        footer={
          <>
            <Button variant="outline" onClick={() => setCanceling(false)}>Voltar</Button>
            <Button variant="destructive" disabled={reason.trim() === '' || cancel.isPending} onClick={() => cancel.mutate()}>
              {cancel.isPending && <Loader2 className="size-4 animate-spin" />} Estornar
            </Button>
          </>
        }
      >
        <div className="flex flex-col gap-4">
          {cancel.isError && <Alert tone="danger" title="Não foi possível estornar">{getErrorMessage(cancel.error)}</Alert>}
          <FormField label="Motivo" required><TextArea maxLength={1000} value={reason} onChange={(e) => setReason(e.target.value)} /></FormField>
        </div>
      </Modal>
    </div>
  )
}

function Info({ label, value }: { label: string; value: string }) {
  return (
    <div className="bg-card rounded-lg border p-3">
      <dt className="text-muted-foreground text-xs">{label}</dt>
      <dd className="mt-1 font-semibold">{value}</dd>
    </div>
  )
}
