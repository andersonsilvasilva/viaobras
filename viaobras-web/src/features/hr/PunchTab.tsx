import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Eye, Printer } from 'lucide-react'
import { useState } from 'react'
import { Link } from 'react-router-dom'
import { Panel } from '@/components/data-display/DataTable'
import { Alert } from '@/components/feedback/Alert'
import { Modal } from '@/components/feedback/Modal'
import { QueryBoundary } from '@/components/feedback/QueryBoundary'
import { TextInput } from '@/components/forms/fields'
import { Button, buttonVariants } from '@/components/ui/button'
import { useAuth } from '@/features/auth/auth-context'
import { api, type Employee } from '@/features/registry/api'
import { getErrorMessage } from '@/lib/api-error'
import { formatDateOrDash } from '@/utils/format'
import { currentMonth, hoursLabel, monthLabel, punchApi, type PunchDay, type PunchField } from './payroll'

const FIELDS: { id: PunchField; label: string }[] = [
  { id: 'start_1', label: 'Início 1º turno' },
  { id: 'end_1', label: 'Fim 1º turno' },
  { id: 'start_2', label: 'Início 2º turno' },
  { id: 'end_2', label: 'Fim 2º turno' },
]
const printPath = (uuid: string, month: string) => `/rh/ponto/${uuid}/${month}/impressao`

/** Aba Ponto: uma folha por pessoa e mês. */
export function PunchTab({ search }: { search: string }) {
  const [month, setMonth] = useState(currentMonth)
  const [page, setPage] = useState(1)
  const [sheet, setSheet] = useState<Employee | null>(null)
  const query = useQuery({
    queryKey: ['hr', 'punch-people', page, search],
    queryFn: () => api.employees.list({ employment: 'active', per_page: 50, page, q: search.trim() || undefined }),
  })

  return (
    <>
      <div className="mb-3 flex items-center gap-2">
        <TextInput type="month" className="w-48" aria-label="Mês da folha" value={month} onChange={(e) => setMonth(e.target.value)} />
      </div>
      <Panel>
        <QueryBoundary query={query}>
          {(data) => (
            <>
              <div className="overflow-x-auto">
                <table className="w-full text-sm">
                  <thead className="bg-muted">
                    <tr className="text-left">
                      {['Mão de obra', 'Cargo/Função', 'Setor', ''].map((h) => (
                        <th key={h} scope="col" className="px-3 py-2 font-semibold">
                          {h}
                        </th>
                      ))}
                    </tr>
                  </thead>
                  <tbody>
                    {data.data.map((e) => (
                      <tr key={e.uuid} className="border-b last:border-0">
                        <td className="px-3 py-2 font-medium">{e.name}</td>
                        <td className="px-3 py-2">{e.job_title?.name ?? '—'}</td>
                        <td className="px-3 py-2">{e.department?.name ?? '—'}</td>
                        <td className="px-3 py-1 text-right whitespace-nowrap">
                          <Button variant="ghost" size="icon-sm" aria-label={`Folha de ponto de ${e.name}`} title="Folha de ponto" disabled={!month} onClick={() => setSheet(e)}>
                            <Eye />
                          </Button>
                          {month && (
                            <Link to={printPath(e.uuid, month)} target="_blank" aria-label={`Exportar a folha de ${e.name}`} title="Exportar folha de ponto" className={buttonVariants({ variant: 'ghost', size: 'icon-sm' })}>
                              <Printer />
                            </Link>
                          )}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
              {data.meta.last_page > 1 && (
                <div className="flex items-center justify-end gap-2 p-3 text-sm">
                  <Button variant="outline" size="sm" disabled={page <= 1} onClick={() => setPage(page - 1)}>
                    Anterior
                  </Button>
                  <span>
                    {page} de {data.meta.last_page}
                  </span>
                  <Button variant="outline" size="sm" disabled={page >= data.meta.last_page} onClick={() => setPage(page + 1)}>
                    Próxima
                  </Button>
                </div>
              )}
            </>
          )}
        </QueryBoundary>
      </Panel>
      {sheet && <SheetModal employee={sheet} month={month} onClose={() => setSheet(null)} />}
    </>
  )
}

function SheetModal({ employee, month, onClose }: { employee: Employee; month: string; onClose: () => void }) {
  const { can } = useAuth()
  const client = useQueryClient()
  const canEdit = can('hr.manage')
  const key = ['hr', 'punches', employee.uuid, month]
  const query = useQuery({ queryKey: key, queryFn: () => punchApi.month(employee.uuid, month) })
  const [error, setError] = useState<string | null>(null)
  // gravações em fila e só com o campo alterado
  const save = useMutation({
    scope: { id: 'punches' },
    mutationFn: punchApi.save,
    onSuccess: () => {
      setError(null)
      return client.invalidateQueries({ queryKey: key })
    },
    onError: (e) => setError(getErrorMessage(e)),
  })
  const change = (day: PunchDay, patch: Partial<Record<PunchField | 'note', string | null>>) => save.mutate({ employee_uuid: employee.uuid, date: day.date, ...patch })

  return (
    <Modal open onClose={onClose} title="Folha de ponto" description={`${employee.name} · ${monthLabel(month)}`} size="full">
      {error && (
        <Alert tone="danger" className="mb-3">
          {error}
        </Alert>
      )}
      <div className="mb-3 flex justify-end">
        <Link to={printPath(employee.uuid, month)} target="_blank" className={buttonVariants({ variant: 'outline' })}>
          <Printer className="size-4" aria-hidden /> Exportar folha de ponto
        </Link>
      </div>
      <QueryBoundary query={query}>
        {(sheet) => (
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="bg-muted">
                <tr className="text-left">
                  {['Data', ...FIELDS.map((f) => f.label), 'Horas extras', 'Observação'].map((h) => (
                    <th key={h} scope="col" className="px-2 py-2 font-semibold">
                      {h}
                    </th>
                  ))}
                </tr>
              </thead>
              <tbody>
                {sheet.days.map((d) => (
                  <tr key={d.date} className="border-b last:border-0">
                    <td className="px-2 py-1">{formatDateOrDash(d.date)}</td>
                    {FIELDS.map((f) => (
                      <td key={f.id} className="px-2 py-1">
                        <TextInput
                          key={d[f.id] ?? ''}
                          type="time"
                          className="w-28"
                          aria-label={`${f.label} em ${formatDateOrDash(d.date)}`}
                          disabled={!canEdit}
                          defaultValue={d[f.id] ?? ''}
                          onBlur={(e) => {
                            if (e.target.value !== (d[f.id] ?? '')) change(d, { [f.id]: e.target.value || null })
                          }}
                        />
                      </td>
                    ))}
                    <td className="px-2 py-1">{hoursLabel(d.overtime_minutes)}</td>
                    <td className="px-2 py-1">
                      <TextInput
                        key={d.note ?? ''}
                        className="min-w-56"
                        aria-label={`Observação de ${formatDateOrDash(d.date)}`}
                        maxLength={500}
                        disabled={!canEdit}
                        defaultValue={d.note ?? ''}
                        onBlur={(e) => {
                          if (e.target.value !== (d.note ?? '')) change(d, { note: e.target.value || null })
                        }}
                      />
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </QueryBoundary>
    </Modal>
  )
}
