import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ArrowLeft, Loader2 } from 'lucide-react'
import { useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { useToast } from '@/app/providers/ToastProvider'
import { Panel } from '@/components/data-display/DataTable'
import { MetricCard, StatusBadge } from '@/components/data-display/indicators'
import { Alert } from '@/components/feedback/Alert'
import { Modal } from '@/components/feedback/Modal'
import { ErrorState, LoadingState } from '@/components/feedback/states'
import { FormField, SelectInput, TextArea, TextInput } from '@/components/forms/fields'
import { Button } from '@/components/ui/button'
import { useAuth } from '@/features/auth/auth-context'
import { ApiError, getErrorMessage } from '@/lib/api-error'
import { formatCurrency, formatDateOrDash } from '@/utils/format'
import { AttachmentsPanel } from './AttachmentsPanel'
import { measurementsApi, measurementStatus, parseQuantity, quantityInput, type Measurement, type MeasurementAction } from './measurements'

const money = (v: string) => formatCurrency(Number(v))
const qty = (v: string) => Number(v).toLocaleString('pt-BR', { maximumFractionDigits: 4 })

const actionText: Record<MeasurementAction, { label: string; done: string; explain: string }> = {
  submit: { label: 'Enviar para aprovação', done: 'Medição enviada.', explain: 'Depois de enviada, as quantidades não mudam. A aprovação precisa ser de outra pessoa.' },
  approve: { label: 'Aprovar', done: 'Medição aprovada.', explain: 'A medição aprovada não muda mais e entra no acumulado do contrato.' },
  reject: { label: 'Rejeitar', done: 'Medição rejeitada.', explain: 'Volta para quem lançou corrigir e reenviar.' },
  reopen: { label: 'Reabrir para corrigir', done: 'Medição reaberta.', explain: 'A medição volta ao rascunho.' },
  cancel: { label: 'Cancelar medição', done: 'Medição cancelada.', explain: 'Fica no histórico, sem valer para o contrato. Nada é excluído.' },
}

const errorText = (e: unknown) => {
  const details = e instanceof ApiError ? Object.values(e.details ?? {}).flat() : []
  return details.length ? details.join(' ') : getErrorMessage(e)
}

/** Boletim de medição: quantidades do período por item, totais, aprovação, envio ao Financeiro, anexos e histórico. */
export function MeasurementPage() {
  const { uuid: projectUuid = '', contractUuid = '', measurementUuid = '' } = useParams()
  const query = useQuery({ queryKey: ['measurement', measurementUuid], queryFn: () => measurementsApi.get(measurementUuid) })

  return (
    <div>
      <Link to={`/obras/${projectUuid}/contratos/${contractUuid}?aba=medicoes`} className="text-muted-foreground hover:text-primary mb-2 inline-flex items-center gap-1 text-sm">
        <ArrowLeft className="size-4" /> {query.data ? `Contrato ${query.data.contract.code}` : 'Contrato'}
      </Link>
      {query.isPending ? (
        <LoadingState />
      ) : query.isError ? (
        <ErrorState error={query.error} onRetry={() => query.refetch()} />
      ) : (
        // a chave recria os campos quando o servidor devolve outra situação
        <Bulletin key={`${query.data.uuid}-${query.data.status}`} measurement={query.data} />
      )}
    </div>
  )
}

function Bulletin({ measurement }: { measurement: Measurement }) {
  const { notify } = useToast()
  const { can } = useAuth()
  const client = useQueryClient()
  const navigate = useNavigate()
  const [action, setAction] = useState<MeasurementAction | null>(null)
  const [billing, setBilling] = useState(false)
  const saved = () => Object.fromEntries(measurement.items.map((i) => [i.contract_item_id, quantityInput(i.period)]))
  const [typed, setTyped] = useState<Record<number, string>>(saved)
  const { abilities } = measurement
  const dirty = measurement.items.some((i) => (typed[i.contract_item_id] ?? '') !== quantityInput(i.period))
  const invalid = measurement.items.filter((i) => parseQuantity(typed[i.contract_item_id] ?? '') === null)

  const changed = (next: Measurement) => {
    client.setQueryData(['measurement', measurement.uuid], next)
    for (const key of ['measurements', 'contract', 'contracts', 'overview', 'finance']) void client.invalidateQueries({ queryKey: [key] })
  }
  const save = useMutation({
    mutationFn: () => measurementsApi.items(measurement.uuid, measurement.items.map((i) => ({ contract_item_id: i.contract_item_id, quantity: parseQuantity(typed[i.contract_item_id] ?? '') ?? '0' }))),
    onSuccess: (next) => {
      changed(next)
      setTyped(Object.fromEntries(next.items.map((i) => [i.contract_item_id, quantityInput(i.period)])))
      notify('success', 'Quantidades salvas.')
    },
  })

  return (
    <>
      <div className="mb-5 flex flex-wrap items-start justify-between gap-3 border-b pb-4">
        <div>
          <p className="text-muted-foreground text-sm">{measurement.project ? `${measurement.project.code} — ${measurement.project.name}` : 'Obra'}</p>
          <h1 className="text-2xl font-semibold tracking-tight">
            Medição {measurement.number} · {measurement.contract.code}
          </h1>
          <p className="mt-1 text-sm">
            Período de {formatDateOrDash(measurement.period_start)} a {formatDateOrDash(measurement.period_end)}
          </p>
          <div className="mt-2 flex flex-wrap gap-1">
            <StatusBadge tone={measurementStatus[measurement.status].tone}>{measurementStatus[measurement.status].label}</StatusBadge>
            {measurement.billed && <StatusBadge tone="primary">No Financeiro</StatusBadge>}
          </div>
        </div>
        <div className="flex flex-wrap gap-2">
          {abilities.submit && (
            <Button size="lg" disabled={dirty} title={dirty ? 'Salve as quantidades antes de enviar' : undefined} onClick={() => setAction('submit')}>
              {actionText.submit.label}
            </Button>
          )}
          {(['approve', 'reject', 'reopen', 'cancel'] as const).map(
            (a) =>
              abilities[a] && (
                <Button key={a} size="lg" variant={a === 'approve' ? 'default' : 'outline'} onClick={() => setAction(a)}>
                  {actionText[a].label}
                </Button>
              ),
          )}
          {abilities.bill && (
            <Button size="lg" onClick={() => setBilling(true)}>
              Lançar no Financeiro
            </Button>
          )}
          {measurement.title && can('finance.view') && (
            <Button size="lg" variant="outline" onClick={() => navigate(`/financeiro?aba=${measurement.title!.direction === 'payables' ? 'pagar' : 'receber'}`)}>
              Ver no Financeiro
            </Button>
          )}
        </div>
      </div>

      {measurement.status === 'submitted' && !abilities.approve && (
        <Alert tone="info" className="mb-4">
          Aguardando aprovação{measurement.submitted_by && ` — enviada por ${measurement.submitted_by.name}`}. Quem envia não aprova: é preciso outra pessoa com a permissão de aprovar medições.
        </Alert>
      )}
      {measurement.status === 'rejected' && measurement.history[0]?.reason && (
        <Alert tone="warning" title="Rejeitada" className="mb-4">
          {measurement.history[0].reason}
        </Alert>
      )}

      <div className="mb-5 grid gap-3 sm:grid-cols-3">
        <MetricCard label="Valor bruto" value={money(measurement.gross_value)} />
        <MetricCard label={`Retenção (${Number(measurement.retention_percent).toLocaleString('pt-BR')}%)`} value={money(measurement.retention_value)} />
        <MetricCard label="Valor líquido" value={money(measurement.net_value)} emphasis />
      </div>

      <Panel className="p-4">
        {save.isError && (
          <Alert tone="danger" className="mb-3">
            {errorText(save.error)}
          </Alert>
        )}
        <div className="overflow-x-auto rounded-lg border">
          <table className="w-full text-sm">
            <caption className="sr-only">Boletim de medição</caption>
            <thead className="bg-muted/60 text-muted-foreground text-left text-xs">
              <tr>
                <th scope="col" className="px-3 py-2">Item</th>
                <th scope="col" className="px-3 py-2">Un.</th>
                <th scope="col" className="px-3 py-2 text-right">Preço unit.</th>
                <th scope="col" className="px-3 py-2 text-right">Contratado</th>
                <th scope="col" className="px-3 py-2 text-right">Anterior</th>
                <th scope="col" className="px-3 py-2 text-right">Este período</th>
                <th scope="col" className="px-3 py-2 text-right">Acumulado</th>
                <th scope="col" className="px-3 py-2 text-right">% exec.</th>
                <th scope="col" className="px-3 py-2 text-right">Valor</th>
              </tr>
            </thead>
            <tbody className="divide-y">
              {measurement.items.map((i) => (
                <tr key={i.contract_item_id}>
                  <td className="min-w-48 px-3 py-2">
                    {i.code && <span className="text-muted-foreground mr-1 font-mono text-xs">{i.code}</span>}
                    {i.description}
                  </td>
                  <td className="px-3 py-2">{i.unit_code}</td>
                  <td className="px-3 py-2 text-right tabular-nums">{money(i.unit_price)}</td>
                  <td className="px-3 py-2 text-right tabular-nums">{qty(i.contracted)}</td>
                  <td className="text-muted-foreground px-3 py-2 text-right tabular-nums">{qty(i.previous)}</td>
                  <td className="px-3 py-2 text-right tabular-nums">
                    {abilities.edit ? (
                      <TextInput
                        inputMode="decimal"
                        className="w-28 text-right"
                        aria-label={`Quantidade neste período: ${i.description}`}
                        aria-invalid={parseQuantity(typed[i.contract_item_id] ?? '') === null}
                        value={typed[i.contract_item_id] ?? ''}
                        onChange={(e) => setTyped((t) => ({ ...t, [i.contract_item_id]: e.target.value }))}
                      />
                    ) : (
                      qty(i.period)
                    )}
                  </td>
                  <td className="px-3 py-2 text-right tabular-nums">{qty(i.accumulated)}</td>
                  <td className="px-3 py-2 text-right tabular-nums">
                    {(Number(i.contracted) > 0 ? (Number(i.accumulated) / Number(i.contracted)) * 100 : 0).toLocaleString('pt-BR', { maximumFractionDigits: 1 })}%
                  </td>
                  <td className="px-3 py-2 text-right font-medium tabular-nums">{money(i.value)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
        {abilities.edit && (
          <div className="mt-3 flex flex-wrap items-center justify-between gap-2">
            <p className="text-muted-foreground text-xs">
              {invalid.length > 0 ? 'Há quantidade inválida (até 4 casas).' : 'Quantidade negativa corrige uma medição anterior. Os valores aparecem depois de salvar.'}
            </p>
            <Button size="lg" disabled={!dirty || invalid.length > 0 || save.isPending} onClick={() => save.mutate()}>
              {save.isPending && <Loader2 className="size-4 animate-spin" />} Salvar quantidades
            </Button>
          </div>
        )}
      </Panel>

      {measurement.notes && <p className="mt-4 text-sm whitespace-pre-line">{measurement.notes}</p>}

      <Panel title="Arquivos" className="mt-4">
        <div className="p-4">
          <AttachmentsPanel type="measurement" linkKey={measurement.uuid} canEdit={can('measurements.manage')} suggestedTitle={`Medição ${measurement.number} — ${measurement.contract.code}`} compact />
        </div>
      </Panel>

      {measurement.history.length > 0 && (
        <Panel title="Histórico" className="mt-4">
          <ol className="space-y-2 p-4 text-sm">
            {measurement.history.map((h, i) => (
              <li key={i}>
                <span className="font-medium">{measurementStatus[h.to].label}</span>
                <span className="text-muted-foreground">
                  {' '}
                  · {new Date(h.at).toLocaleString('pt-BR')} · {h.by?.name ?? '—'}
                  {h.reason && ` · ${h.reason}`}
                </span>
              </li>
            ))}
          </ol>
        </Panel>
      )}

      {action && (
        <ActionDialog
          measurement={measurement}
          action={action}
          onClose={() => setAction(null)}
          onDone={(next) => {
            notify('success', actionText[action].done)
            setAction(null)
            changed(next)
          }}
        />
      )}
      {billing && (
        <BillDialog
          measurement={measurement}
          onClose={() => setBilling(false)}
          onDone={(next) => {
            notify('success', 'Lançado no Financeiro.')
            setBilling(false)
            changed(next)
          }}
        />
      )}
    </>
  )
}

function ActionDialog({ measurement, action, onClose, onDone }: { measurement: Measurement; action: MeasurementAction; onClose: () => void; onDone: (next: Measurement) => void }) {
  const [reason, setReason] = useState('')
  const needsReason = action === 'reject' || action === 'cancel'
  const run = useMutation({ mutationFn: () => measurementsApi.workflow(measurement.uuid, action, reason.trim() || undefined), onSuccess: onDone })

  return (
    <Modal
      open
      onClose={onClose}
      title={`${actionText[action].label}?`}
      description={actionText[action].explain}
      size="md"
      footer={
        <>
          <Button variant="outline" size="lg" onClick={onClose}>
            Voltar
          </Button>
          <Button size="lg" variant={action === 'cancel' || action === 'reject' ? 'destructive' : 'default'} disabled={run.isPending || (needsReason && !reason.trim())} onClick={() => run.mutate()}>
            Confirmar
          </Button>
        </>
      }
    >
      {run.isError && (
        <Alert tone="danger" className="mb-3">
          {errorText(run.error)}
        </Alert>
      )}
      <p className="mb-3 text-sm">
        Valor líquido: <strong>{money(measurement.net_value)}</strong>
      </p>
      {(needsReason || action === 'approve') && (
        <FormField label={needsReason ? 'Motivo' : 'Comentário'} required={needsReason}>
          <TextArea value={reason} maxLength={1000} onChange={(e) => setReason(e.target.value)} />
        </FormField>
      )}
    </Modal>
  )
}

function BillDialog({ measurement, onClose, onDone }: { measurement: Measurement; onClose: () => void; onDone: (next: Measurement) => void }) {
  const [due, setDue] = useState('')
  const [category, setCategory] = useState('')
  const run = useMutation({ mutationFn: () => measurementsApi.bill(measurement.uuid, { due_date: due, category_uuid: category || null }), onSuccess: onDone })
  const receivable = measurement.contract.kind === 'customer'

  return (
    <Modal
      open
      onClose={onClose}
      title="Lançar no Financeiro"
      description={`Cria uma conta a ${receivable ? 'receber' : 'pagar'} de ${money(measurement.net_value)} (valor líquido).`}
      size="md"
      footer={
        <>
          <Button variant="outline" size="lg" onClick={onClose}>
            Voltar
          </Button>
          <Button size="lg" disabled={!due || run.isPending} onClick={() => run.mutate()}>
            Lançar
          </Button>
        </>
      }
    >
      {run.isError && (
        <Alert tone="danger" className="mb-3">
          {errorText(run.error)}
        </Alert>
      )}
      <div className="grid gap-3 sm:grid-cols-2">
        <FormField label="Vencimento" required>
          <TextInput type="date" value={due} onChange={(e) => setDue(e.target.value)} />
        </FormField>
        <FormField label="Categoria">
          <SelectInput value={category} onChange={(e) => setCategory(e.target.value)}>
            <option value="">Sem categoria</option>
            {measurement.categories.map((c) => (
              <option key={c.uuid} value={c.uuid}>
                {c.name}
              </option>
            ))}
          </SelectInput>
        </FormField>
      </div>
    </Modal>
  )
}
