import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { useToast } from '@/app/providers/ToastProvider'
import { Panel } from '@/components/data-display/DataTable'
import { Alert } from '@/components/feedback/Alert'
import { Modal } from '@/components/feedback/Modal'
import { QueryBoundary } from '@/components/feedback/QueryBoundary'
import { FormField, SelectInput, TextInput } from '@/components/forms/fields'
import { PageHeader } from '@/components/layout/PageHeader'
import { Button } from '@/components/ui/button'
import { getErrorMessage } from '@/lib/api-error'
import { formatCurrency } from '@/utils/format'
import { currentMonth, fromCents, paymentApi, paymentTypes, splitCents, toCents, type PaymentType, type Prefill } from './payroll'

interface Row {
  amount: string
  /** uuid da obra → valor digitado */
  split: Record<string, string>
}
const empty: Row = { amount: '', split: {} }
const today = () => new Date().toLocaleDateString('sv-SE')

export function NewPaymentPage() {
  const navigate = useNavigate()
  const { notify } = useToast()
  const client = useQueryClient()
  const [paidOn, setPaidOn] = useState(today)
  const [competence, setCompetence] = useState(currentMonth)
  const [type, setType] = useState<PaymentType | ''>('')
  const [rows, setRows] = useState<Record<string, Row>>({})
  const [editing, setEditing] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)
  const query = useQuery({ queryKey: ['hr', 'prefill', competence], queryFn: () => paymentApi.prefill(competence), enabled: competence !== '' })

  const row = (uuid: string) => rows[uuid] ?? empty
  const patch = (uuid: string, next: Partial<Row>) => setRows((r) => ({ ...r, [uuid]: { ...(r[uuid] ?? empty), ...next } }))

  /** Muda o valor e redivide por igual entre as obras já escolhidas. */
  const setAmount = (uuid: string, amount: string) => {
    const projects = Object.keys(row(uuid).split)
    const parts = splitCents(toCents(amount), projects.length)
    patch(uuid, { amount, split: Object.fromEntries(projects.map((p, i) => [p, fromCents(parts[i]!)])) })
  }
  const fill = (data: Prefill, source: 'base_salary' | 'diary_total' | 'diary_overtime') =>
    setRows((current) => {
      const next = { ...current }
      for (const e of data.employees) {
        // faltas não abonadas só descontam da folha; adiantamento, 13º etc. usam o salário inteiro
        const value = source === 'base_salary' && e.base_salary && (type === '' || type === 'payroll') ? fromCents(toCents(e.base_salary) - toCents(e.salary_discount)) : e[source]
        if (!value || Number(value) <= 0) continue
        if (type === 'advance' && !e.receives_advance) continue
        const projects = e.project_uuids
        const parts = splitCents(toCents(value), projects.length)
        next[e.uuid] = { amount: value, split: Object.fromEntries(projects.map((p, i) => [p, fromCents(parts[i]!)])) }
      }
      return next
    })

  const save = useMutation({
    mutationFn: () =>
      paymentApi.create({
        paid_on: paidOn,
        competence,
        type: type as PaymentType,
        items: Object.entries(rows)
          .filter(([, r]) => toCents(r.amount) > 0)
          .map(([uuid, r]) => ({
            employee_uuid: uuid,
            amount: fromCents(toCents(r.amount)),
            allocations: Object.entries(r.split)
              .filter(([, v]) => toCents(v) > 0)
              .map(([project_uuid, v]) => ({ project_uuid, amount: fromCents(toCents(v)) })),
          })),
      }),
    onSuccess: () => {
      notify('success', 'Pagamento criado como pendente. Finalize para aprovar.')
      client.invalidateQueries({ queryKey: ['hr'] })
      navigate('/rh/pagamentos')
    },
    onError: (e) => setError(getErrorMessage(e)),
  })
  const chosen = Object.values(rows).filter((r) => toCents(r.amount) > 0)
  const total = chosen.reduce((sum, r) => sum + toCents(r.amount), 0) / 100

  return (
    <>
      <PageHeader title="Novo pagamento" />
      <Panel className="mb-4 grid gap-3 p-4 sm:grid-cols-3">
        <FormField label="Data" required>
          <TextInput type="date" value={paidOn} onChange={(e) => setPaidOn(e.target.value)} />
        </FormField>
        <FormField label="Competência" required>
          <TextInput type="month" value={competence} onChange={(e) => setCompetence(e.target.value)} />
        </FormField>
        <FormField label="Tipo" required>
          <SelectInput value={type} onChange={(e) => setType(e.target.value as PaymentType)}>
            <option value="">Escolha…</option>
            {Object.entries(paymentTypes).map(([k, label]) => (
              <option key={k} value={k}>
                {label}
              </option>
            ))}
          </SelectInput>
        </FormField>
      </Panel>
      {error && (
        <Alert tone="danger" className="mb-3">
          {error}
        </Alert>
      )}
      <QueryBoundary query={query}>
        {(data) => (
          <>
            <div className="mb-3 flex flex-wrap gap-2">
              <Button variant="outline" onClick={() => fill(data, 'base_salary')}>
                Preencher com o salário base
              </Button>
              <Button variant="outline" onClick={() => fill(data, 'diary_total')}>
                Preencher com as diárias dos RDOs do mês
              </Button>
              <Button variant="outline" onClick={() => fill(data, 'diary_overtime')}>
                Preencher com a hora extra dos RDOs do mês
              </Button>
            </div>
            <p className="text-muted-foreground mb-3 text-xs">
              Salário base na folha: desconta salário ÷ 30 por falta não abonada. Diárias: a falta abonada é paga. As faltas “a avaliar” não alteram o valor. Confira antes de salvar.
            </p>
            <Panel>
              <div className="overflow-x-auto">
                <table className="w-full text-sm">
                  <thead className="bg-muted">
                    <tr className="text-left">
                      {['Banco', 'Nome', 'Recebe adiantamento?', 'Faltas no mês', 'Valor (R$)', 'Centro de custo'].map((h) => (
                        <th key={h} scope="col" className="px-3 py-2 font-semibold">
                          {h}
                        </th>
                      ))}
                    </tr>
                  </thead>
                  <tbody>
                    {data.employees.map((e) => {
                      const r = row(e.uuid)
                      const names = data.projects.filter((p) => r.split[p.uuid] !== undefined).map((p) => p.name)
                      return (
                        <tr key={e.uuid} className="border-b last:border-0">
                          <td className="px-3 py-2">{e.bank_name ?? ''}</td>
                          <td className="px-3 py-2 font-medium">{e.name}</td>
                          <td className="px-3 py-2">{e.receives_advance ? 'Sim' : 'Não'}</td>
                          <td className="px-3 py-2">
                            <Absences employee={e} />
                          </td>
                          <td className="px-3 py-1">
                            <TextInput type="number" min="0" step="0.01" className="w-36" aria-label={`Valor de ${e.name}`} value={r.amount} onChange={(ev) => setAmount(e.uuid, ev.target.value)} />
                          </td>
                          <td className="px-3 py-1">
                            <Button variant="outline" className="h-auto min-h-9 max-w-80 justify-start py-1 text-left whitespace-normal" aria-label={`Centro de custo de ${e.name}`} onClick={() => setEditing(e.uuid)}>
                              {names.length === 0 ? 'Selecionar' : (
                                <span className="flex flex-wrap gap-1">
                                  {names.map((n) => <span key={n} className="bg-muted rounded px-1.5 py-0.5 text-xs">{n}</span>)}
                                </span>
                              )}
                            </Button>
                          </td>
                        </tr>
                      )
                    })}
                  </tbody>
                </table>
              </div>
            </Panel>
            {editing && (
              <SplitModal
                name={data.employees.find((e) => e.uuid === editing)!.name}
                amount={toCents(row(editing).amount)}
                projects={data.projects}
                initial={row(editing).split}
                onClose={() => setEditing(null)}
                onSave={(split) => {
                  patch(editing, { split })
                  setEditing(null)
                }}
              />
            )}
          </>
        )}
      </QueryBoundary>
      <div className="mt-4 flex flex-wrap items-center justify-end gap-3">
        <span className="text-sm font-semibold">
          {chosen.length} pessoa(s) · {formatCurrency(total)}
        </span>
        <Button variant="outline" onClick={() => navigate('/rh/pagamentos')}>
          Cancelar
        </Button>
        <Button disabled={!type || !paidOn || !competence || chosen.length === 0 || save.isPending} onClick={() => save.mutate()}>
          Salvar pagamento
        </Button>
      </div>
    </>
  )
}

function Absences({ employee: { absences, salary_discount, diary_excused } }: { employee: Prefill['employees'][number] }) {
  const counts = [
    absences.unexcused && `${absences.unexcused} não abonada(s)`,
    absences.excused && `${absences.excused} abonada(s)`,
    absences.pending && `${absences.pending} a avaliar`,
  ].filter(Boolean)
  if (counts.length === 0) return <span className="text-muted-foreground">—</span>
  return (
    <span className="flex flex-col text-xs">
      <span>{counts.join(' · ')}</span>
      {Number(salary_discount) > 0 && <span className="text-muted-foreground">Desconto no salário: {formatCurrency(Number(salary_discount))}</span>}
      {Number(diary_excused) > 0 && <span className="text-muted-foreground">Diárias abonadas: {formatCurrency(Number(diary_excused))}</span>}
    </span>
  )
}

function SplitModal({ name, amount, projects, initial, onClose, onSave }: { name: string; amount: number; projects: Prefill['projects']; initial: Record<string, string>; onClose: () => void; onSave: (split: Record<string, string>) => void }) {
  const [split, setSplit] = useState(initial)
  const [mode, setMode] = useState<'value' | 'percent'>('value')
  const chosen = projects.filter((p) => split[p.uuid] !== undefined)
  const sum = chosen.reduce((s, p) => s + toCents(split[p.uuid]!), 0)
  const valid = chosen.length === 0 || sum === amount

  const toggle = (uuid: string, on: boolean) => {
    const ids = projects.map((p) => p.uuid).filter((id) => (id === uuid ? on : split[id] !== undefined))
    const parts = splitCents(amount, ids.length)
    setSplit(Object.fromEntries(ids.map((id, i) => [id, fromCents(parts[i]!)])))
  }
  const shown = (uuid: string) => (mode === 'value' ? split[uuid]! : String(Math.round((toCents(split[uuid]!) / amount) * 10000) / 100))
  const change = (uuid: string, v: string) => setSplit((s) => ({ ...s, [uuid]: mode === 'value' ? v : fromCents(Math.round((Number(v) / 100) * amount)) }))

  return (
    <Modal open onClose={onClose} title="Valores por centro de custo" description={`${name} · ${formatCurrency(amount / 100)}`} size="md">
      <div className="mb-3 flex gap-2">
        <Button variant={mode === 'value' ? 'default' : 'outline'} aria-pressed={mode === 'value'} onClick={() => setMode('value')}>
          Valor
        </Button>
        <Button variant={mode === 'percent' ? 'default' : 'outline'} aria-pressed={mode === 'percent'} disabled={amount <= 0} onClick={() => setMode('percent')}>
          %
        </Button>
      </div>
      {amount <= 0 && <p className="text-muted-foreground mb-2 text-sm">Marque as obras; o valor digitado depois é dividido por igual entre elas.</p>}
      <ul className="max-h-72 space-y-2 overflow-y-auto">
        {projects.map((p) => (
          <li key={p.uuid} className="flex items-center gap-3 text-sm">
            <label className="flex flex-1 items-center gap-2">
              <input type="checkbox" className="accent-primary size-4" checked={split[p.uuid] !== undefined} onChange={(e) => toggle(p.uuid, e.target.checked)} />
              {p.name}
            </label>
            {split[p.uuid] !== undefined && <TextInput key={mode} type="number" min="0" step="0.01" className="w-32" aria-label={`${mode === 'value' ? 'Valor' : 'Percentual'} de ${p.name}`} defaultValue={shown(p.uuid)} onChange={(e) => change(p.uuid, e.target.value)} />}
          </li>
        ))}
      </ul>
      {!valid && (
        <Alert tone="warning" className="mt-3">
          A soma das obras ({formatCurrency(sum / 100)}) precisa fechar o valor da pessoa.
        </Alert>
      )}
      <div className="mt-4 flex justify-end gap-2">
        <Button variant="outline" onClick={onClose}>
          Cancelar
        </Button>
        <Button disabled={!valid} onClick={() => onSave(split)}>
          Salvar
        </Button>
      </div>
    </Modal>
  )
}
