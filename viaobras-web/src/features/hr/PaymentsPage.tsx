import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { CircleCheck, CircleX, Eye, Plus, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { Link } from 'react-router-dom'
import { useToast } from '@/app/providers/ToastProvider'
import { Panel } from '@/components/data-display/DataTable'
import { StatusBadge } from '@/components/data-display/indicators'
import { ConfirmDialog, Modal } from '@/components/feedback/Modal'
import { QueryBoundary } from '@/components/feedback/QueryBoundary'
import { SelectInput, TextInput } from '@/components/forms/fields'
import { PageHeader } from '@/components/layout/PageHeader'
import { Tabs } from '@/components/layout/Tabs'
import { Button, buttonVariants } from '@/components/ui/button'
import { useAuth } from '@/features/auth/auth-context'
import { getErrorMessage } from '@/lib/api-error'
import { formatCurrency, formatDateOrDash } from '@/utils/format'
import { currentMonth, monthLabel, paymentApi, paymentStatus, paymentTypes, type Payment, type PaymentType, toCents } from './payroll'

const TABS = [
  { id: 'lista', label: 'Pagamentos' },
  { id: 'pessoas', label: 'Pagamentos por mão de obra' },
]
const money = (v: string) => formatCurrency(Number(v))

export function PaymentsPage() {
  const { can } = useAuth()
  const [tab, setTab] = useState('lista')

  return (
    <>
      <PageHeader
        title="Pagamentos"
        description="Folha, vales e adiantamentos do pessoal."
        actions={
          can('hr.manage') && (
            <Link to="/rh/pagamentos/novo" className={buttonVariants()}>
              <Plus className="size-4" aria-hidden /> Novo pagamento
            </Link>
          )
        }
      />
      <Tabs tabs={TABS} active={tab} onChange={setTab} label="Visões dos pagamentos">
        {tab === 'lista' ? <PaymentList /> : <ByEmployeeTable />}
      </Tabs>
    </>
  )
}

function PaymentList() {
  const { can } = useAuth()
  const { notify } = useToast()
  const client = useQueryClient()
  const query = useQuery({ queryKey: ['hr', 'payments'], queryFn: paymentApi.list })
  const [type, setType] = useState('')
  const [status, setStatus] = useState('')
  const [viewing, setViewing] = useState<string | null>(null)
  const [acting, setActing] = useState<{ payment: Payment; action: 'finalize' | 'cancel' | 'remove' } | null>(null)
  const act = useMutation({
    mutationFn: ({ payment, action }: NonNullable<typeof acting>) => paymentApi[action](payment.uuid),
    onSuccess: (_, v) => {
      notify('success', { finalize: 'Pagamento finalizado.', cancel: 'Pagamento cancelado.', remove: 'Pagamento excluído.' }[v.action])
      return client.invalidateQueries({ queryKey: ['hr'] })
    },
    onError: (e) => notify('error', getErrorMessage(e)),
    onSettled: () => setActing(null),
  })

  return (
    <>
      <div className="mb-3 flex flex-wrap gap-2">
        <SelectInput className="w-52" aria-label="Tipo" value={type} onChange={(e) => setType(e.target.value)}>
          <option value="">Todos os tipos</option>
          {Object.entries(paymentTypes).map(([k, label]) => (
            <option key={k} value={k}>
              {label}
            </option>
          ))}
        </SelectInput>
        <SelectInput className="w-44" aria-label="Situação" value={status} onChange={(e) => setStatus(e.target.value)}>
          <option value="">Todas as situações</option>
          {Object.entries(paymentStatus).map(([k, s]) => (
            <option key={k} value={k}>
              {s.label}
            </option>
          ))}
        </SelectInput>
      </div>
      <Panel>
        <QueryBoundary query={query}>
          {(data) => {
            const rows = data.filter((p) => (!type || p.type === type) && (!status || p.status === status))
            return rows.length === 0 ? (
              <p className="text-muted-foreground p-6 text-center text-sm">Nenhum pagamento.</p>
            ) : (
              <div className="overflow-x-auto">
                <table className="w-full text-sm">
                  <thead className="bg-muted">
                    <tr className="text-left">
                      {['Data', 'Competência', 'Tipo', 'Valor', 'Criado por', 'Aprovado por', 'Situação', ''].map((h) => (
                        <th key={h} scope="col" className="px-3 py-2 font-semibold">
                          {h}
                        </th>
                      ))}
                    </tr>
                  </thead>
                  <tbody>
                    {rows.map((p) => (
                      <tr key={p.uuid} className="border-b last:border-0">
                        <td className="px-3 py-2">{formatDateOrDash(p.paid_on)}</td>
                        <td className="px-3 py-2">{monthLabel(p.competence)}</td>
                        <td className="px-3 py-2 font-medium">{paymentTypes[p.type]}</td>
                        <td className="px-3 py-2">{money(p.total)}</td>
                        <td className="px-3 py-2">{p.created_by ?? '—'}</td>
                        <td className="px-3 py-2">{p.approved_by ?? '—'}</td>
                        <td className="px-3 py-2">
                          <StatusBadge tone={paymentStatus[p.status].tone}>{paymentStatus[p.status].label}</StatusBadge>
                        </td>
                        <td className="px-3 py-1 text-right whitespace-nowrap">
                          <Button variant="ghost" size="icon-sm" aria-label={`Ver ${paymentTypes[p.type]}`} title="Ver" onClick={() => setViewing(p.uuid)}>
                            <Eye />
                          </Button>
                          {can('hr.manage') && p.status === 'pending' && (
                            <Button variant="ghost" size="icon-sm" aria-label="Finalizar o pagamento" title="Finalizar o pagamento" onClick={() => setActing({ payment: p, action: 'finalize' })}>
                              <CircleCheck />
                            </Button>
                          )}
                          {can('hr.manage') && p.status !== 'canceled' && (
                            <Button variant="ghost" size="icon-sm" aria-label="Cancelar o pagamento" title="Cancelar o pagamento" onClick={() => setActing({ payment: p, action: 'cancel' })}>
                              <CircleX />
                            </Button>
                          )}
                          {can('hr.manage') && p.status === 'canceled' && (
                            <Button variant="ghost" size="icon-sm" aria-label="Excluir o pagamento cancelado" title="Excluir o pagamento cancelado" onClick={() => setActing({ payment: p, action: 'remove' })}>
                              <Trash2 />
                            </Button>
                          )}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )
          }}
        </QueryBoundary>
      </Panel>
      <ConfirmDialog
        open={acting !== null}
        title={acting?.action === 'finalize' ? 'Finalizar o pagamento' : acting?.action === 'remove' ? 'Excluir o pagamento' : 'Cancelar o pagamento'}
        description={acting ? `${paymentTypes[acting.payment.type]} de ${monthLabel(acting.payment.competence)}, ${money(acting.payment.total)}.` : ''}
        confirmLabel={acting?.action === 'finalize' ? 'Finalizar' : acting?.action === 'remove' ? 'Excluir' : 'Cancelar pagamento'}
        destructive={acting?.action !== 'finalize'}
        onConfirm={() => acting && act.mutate(acting)}
        onCancel={() => setActing(null)}
      />
      {viewing && <PaymentView uuid={viewing} onClose={() => setViewing(null)} />}
    </>
  )
}

export function PaymentView({ uuid, onClose }: { uuid: string; onClose: () => void }) {
  const query = useQuery({ queryKey: ['hr', 'payment', uuid], queryFn: () => paymentApi.show(uuid) })
  return (
    <Modal open onClose={onClose} title="Pagamento" size="lg">
      <QueryBoundary query={query}>
        {(p) => (
          <ul className="divide-y text-sm">
            {p.items.map((i) => (
              <li key={i.employee} className="py-2">
                <p className="flex justify-between font-medium">
                  <span>{i.employee}</span>
                  <span>{money(i.amount)}</span>
                </p>
                {i.allocations.map((a) => (
                  <p key={a.project} className="text-muted-foreground flex justify-between text-xs">
                    <span>{a.project}</span>
                    <span>{money(a.amount)}</span>
                  </p>
                ))}
              </li>
            ))}
          </ul>
        )}
      </QueryBoundary>
    </Modal>
  )
}

function ByEmployeeTable() {
  const [month, setMonth] = useState(currentMonth)
  const query = useQuery({ queryKey: ['hr', 'payments-by-employee', month], queryFn: () => paymentApi.byEmployee(month), enabled: month !== '' })
  const types = Object.keys(paymentTypes) as PaymentType[]

  return (
    <>
      <div className="mb-3">
        <TextInput type="month" className="w-48" aria-label="Competência" value={month} onChange={(e) => setMonth(e.target.value)} />
      </div>
      <Panel>
        <QueryBoundary query={query}>
          {(data) =>
            data.length === 0 ? (
              <p className="text-muted-foreground p-6 text-center text-sm">Nenhum pagamento finalizado nesta competência.</p>
            ) : (
              <div className="overflow-x-auto">
                <table className="w-full text-sm whitespace-nowrap">
                  <thead className="bg-muted">
                    <tr className="text-left">
                      {['Mão de obra', ...types.map((t) => paymentTypes[t]), 'Total'].map((h) => (
                        <th key={h} scope="col" className="first:bg-muted last:bg-muted px-3 py-2 font-semibold first:sticky first:left-0 last:sticky last:right-0">
                          {h}
                        </th>
                      ))}
                    </tr>
                  </thead>
                  <tbody>
                    {data.map((r) => (
                      <tr key={r.uuid} className="border-b last:border-0">
                        <td className="bg-card sticky left-0 px-3 py-2 font-medium">{r.name}</td>
                        {types.map((t) => (
                          <td key={t} className="px-3 py-2">
                            {r.values[t] ? money(r.values[t]) : ''}
                          </td>
                        ))}
                        <td className="bg-card sticky right-0 px-3 py-2 font-semibold">{money(r.total)}</td>
                      </tr>
                    ))}
                  </tbody>
                  <tfoot className="bg-muted border-t font-semibold">
                    <tr>
                      <th scope="row" className="bg-muted sticky left-0 px-3 py-2 text-left">Total</th>
                      {types.map((t) => {
                        const sum = data.reduce((s, r) => s + toCents(r.values[t] ?? ''), 0)
                        return (
                          <td key={t} className="px-3 py-2">
                            {sum > 0 ? formatCurrency(sum / 100) : ''}
                          </td>
                        )
                      })}
                      <td className="bg-muted sticky right-0 px-3 py-2">{formatCurrency(data.reduce((s, r) => s + toCents(r.total), 0) / 100)}</td>
                    </tr>
                  </tfoot>
                </table>
              </div>
            )
          }
        </QueryBoundary>
      </Panel>
    </>
  )
}
