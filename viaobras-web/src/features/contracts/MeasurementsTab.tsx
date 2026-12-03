import { useMutation, useQuery } from '@tanstack/react-query'
import { Plus } from 'lucide-react'
import { useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { MetricCard, ProgressIndicator, StatusBadge } from '@/components/data-display/indicators'
import { Alert } from '@/components/feedback/Alert'
import { Modal } from '@/components/feedback/Modal'
import { EmptyState, ErrorState, LoadingState } from '@/components/feedback/states'
import { FormField, TextArea, TextInput } from '@/components/forms/fields'
import { Button } from '@/components/ui/button'
import { getErrorMessage } from '@/lib/api-error'
import { formatCurrency, formatDateOrDash } from '@/utils/format'
import type { Contract } from './api'
import { measuredPercent, measurementsApi, measurementStatus } from './measurements'

const money = (v: string) => formatCurrency(Number(v))

/** Medições do contrato: medido, saldo e a lista; cada uma abre o seu boletim. */
export function MeasurementsTab({ contract }: { contract: Contract }) {
  const [creating, setCreating] = useState(false)
  const list = useQuery({ queryKey: ['measurements', contract.uuid], queryFn: () => measurementsApi.list(contract.uuid) })
  const path = (uuid: string) => `/obras/${contract.project?.uuid}/contratos/${contract.uuid}/medicoes/${uuid}`

  if (list.isPending) return <LoadingState />
  if (list.isError) return <ErrorState error={list.error} onRetry={() => list.refetch()} />
  const { data: rows, meta } = list.data
  const percent = measuredPercent(meta.measured_value, meta.contract_value)

  return (
    <div className="flex flex-col gap-4">
      <div className="grid gap-3 sm:grid-cols-3">
        <MetricCard label="Valor atual do contrato" value={money(meta.contract_value)} />
        <MetricCard label="Medido e aprovado (bruto)" value={money(meta.measured_value)} emphasis />
        <MetricCard label="Saldo a medir" value={money(meta.balance)} />
      </div>
      <ProgressIndicator value={Math.round(percent)} label="Executado do contrato" />

      <div className="flex flex-wrap items-center justify-between gap-2">
        <p className="text-muted-foreground text-sm">
          {contract.status === 'active' ? 'Uma medição em aberto por vez. A próxima começa depois que a anterior for aprovada ou cancelada.' : 'Só contrato ativo é medido.'}
        </p>
        {meta.abilities.create && (
          <Button size="lg" onClick={() => setCreating(true)}>
            <Plus className="size-4" /> Nova medição
          </Button>
        )}
      </div>

      {rows.length === 0 ? (
        <EmptyState title="Nenhuma medição" description="Registre o que foi executado em cada período." />
      ) : (
        <div className="overflow-x-auto rounded-lg border">
          <table className="w-full text-sm">
            <caption className="sr-only">Medições do contrato</caption>
            <thead className="bg-muted/60 text-muted-foreground text-left text-xs">
              <tr>
                <th scope="col" className="px-3 py-2">Medição</th>
                <th scope="col" className="px-3 py-2">Período</th>
                <th scope="col" className="px-3 py-2 text-right">Bruto</th>
                <th scope="col" className="px-3 py-2 text-right">Retenção</th>
                <th scope="col" className="px-3 py-2 text-right">Líquido</th>
                <th scope="col" className="px-3 py-2">Situação</th>
              </tr>
            </thead>
            <tbody className="divide-y">
              {rows.map((r) => (
                <tr key={r.uuid}>
                  <td className="px-3 py-2">
                    <Link to={path(r.uuid)} className="text-primary font-medium hover:underline">
                      Medição {r.number}
                    </Link>
                  </td>
                  <td className="px-3 py-2">
                    {formatDateOrDash(r.period_start)} a {formatDateOrDash(r.period_end)}
                  </td>
                  <td className="px-3 py-2 text-right tabular-nums">{money(r.gross_value)}</td>
                  <td className="px-3 py-2 text-right tabular-nums">{money(r.retention_value)}</td>
                  <td className="px-3 py-2 text-right font-medium tabular-nums">{money(r.net_value)}</td>
                  <td className="px-3 py-2">
                    <div className="flex flex-wrap gap-1">
                      <StatusBadge tone={measurementStatus[r.status].tone}>{measurementStatus[r.status].label}</StatusBadge>
                      {r.billed && <StatusBadge tone="primary">No Financeiro</StatusBadge>}
                    </div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}

      {creating && <NewMeasurementDialog contract={contract} onClose={() => setCreating(false)} path={path} />}
    </div>
  )
}

function NewMeasurementDialog({ contract, onClose, path }: { contract: Contract; onClose: () => void; path: (uuid: string) => string }) {
  const navigate = useNavigate()
  const [start, setStart] = useState('')
  const [end, setEnd] = useState('')
  const [notes, setNotes] = useState('')
  const run = useMutation({
    mutationFn: () => measurementsApi.create(contract.uuid, { period_start: start, period_end: end, notes: notes.trim() || null }),
    onSuccess: (m) => navigate(path(m.uuid)),
  })

  return (
    <Modal
      open
      onClose={onClose}
      title="Nova medição"
      description="Informe o período. Em seguida, preencha o que foi executado em cada item."
      size="md"
      footer={
        <>
          <Button variant="outline" size="lg" onClick={onClose}>
            Cancelar
          </Button>
          <Button size="lg" disabled={!start || !end || run.isPending} onClick={() => run.mutate()}>
            Abrir boletim
          </Button>
        </>
      }
    >
      {run.isError && (
        <Alert tone="danger" className="mb-3">
          {getErrorMessage(run.error)}
        </Alert>
      )}
      <div className="grid gap-3 sm:grid-cols-2">
        <FormField label="Início do período" required>
          <TextInput type="date" value={start} onChange={(e) => setStart(e.target.value)} />
        </FormField>
        <FormField label="Fim do período" required>
          <TextInput type="date" value={end} min={start || undefined} onChange={(e) => setEnd(e.target.value)} />
        </FormField>
        <FormField label="Observações" className="sm:col-span-2">
          <TextArea value={notes} maxLength={5000} onChange={(e) => setNotes(e.target.value)} />
        </FormField>
      </div>
    </Modal>
  )
}
