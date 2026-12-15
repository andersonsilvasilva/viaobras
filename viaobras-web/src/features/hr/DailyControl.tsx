import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Download, Paperclip, Trash2 } from 'lucide-react'
import { Fragment, useState } from 'react'
import { Panel } from '@/components/data-display/DataTable'
import { StatusBadge } from '@/components/data-display/indicators'
import { Alert } from '@/components/feedback/Alert'
import { ConfirmDialog } from '@/components/feedback/Modal'
import { QueryBoundary } from '@/components/feedback/QueryBoundary'
import { SelectInput, TextInput } from '@/components/forms/fields'
import { Button } from '@/components/ui/button'
import { useAuth } from '@/features/auth/auth-context'
import { AttachmentsPanel } from '@/features/contracts/AttachmentsPanel'
import { api } from '@/features/registry/api'
import { getErrorMessage } from '@/lib/api-error'
import { attendanceApi, toCsv, type AttendanceRow } from './api'
import { download } from './download'

const types = { direct: 'Direta', indirect: 'Indireta' }
const PRESENCE = [
  { id: 'all', label: 'Todos' },
  { id: 'present', label: 'Presentes' },
  { id: 'absent', label: 'Ausentes' },
] as const
const today = () => {
  const d = new Date()
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
}

/** Controle diário: quem está em obra no dia (pelo RDO) e o porquê das ausências. */
export function DailyControl({ search }: { search: string }) {
  const { can } = useAuth()
  const client = useQueryClient()
  const canEdit = can('hr.manage') || can('hr.attendance')
  const [date, setDate] = useState(today)
  const [presence, setPresence] = useState<(typeof PRESENCE)[number]['id']>('all')
  const [type, setType] = useState('')
  const [open, setOpen] = useState<string | null>(null)
  const [removing, setRemoving] = useState<AttendanceRow | null>(null)
  const [error, setError] = useState<string | null>(null)
  const key = ['hr', 'attendance', date]
  const query = useQuery({ queryKey: key, queryFn: () => attendanceApi.day(date), enabled: date !== '' })
  const reasons = useQuery({ queryKey: ['absence-reasons', 'all'], queryFn: () => api.absenceReasons.all(), enabled: can('employees.view') })
  const refresh = () => client.invalidateQueries({ queryKey: key })
  const onError = (e: unknown) => setError(getErrorMessage(e))

  // gravações em fila e só com o campo alterado
  const save = useMutation({
    scope: { id: 'attendance' },
    mutationFn: (body: Parameters<typeof attendanceApi.save>[0]) => attendanceApi.save(body),
    onSuccess: () => {
      setError(null)
      return refresh()
    },
    onError,
  })
  const remove = useMutation({
    mutationFn: (id: number) => attendanceApi.remove(id),
    onSuccess: () => {
      setOpen(null)
      return refresh()
    },
    onError,
    onSettled: () => setRemoving(null),
  })

  const reasonName = (id: number | null) => reasons.data?.find((r) => r.id === id)?.name ?? ''
  const filtered = (rows: AttendanceRow[]) =>
    rows.filter(
      (r) =>
        r.name.toLocaleLowerCase('pt-BR').includes(search.trim().toLocaleLowerCase('pt-BR')) &&
        (presence === 'all' || (presence === 'present') === r.projects.length > 0) &&
        (type === '' || (r.labor_type ?? 'none') === type),
    )

  const toggleFiles = (r: AttendanceRow) => {
    if (open === r.uuid) {
      setOpen(null)
      refresh()
      return
    }
    if (r.id === null) save.mutate({ employee_uuid: r.uuid, date })
    setOpen(r.uuid)
  }

  const exportCsv = (rows: AttendanceRow[]) =>
    download(
      `controle-diario-${date}.csv`,
      toCsv(
        ['Nome', 'Tipo', 'Obra', 'Justificativa de ausência', 'Observação'],
        filtered(rows).map((r) => [r.name, r.labor_type ? types[r.labor_type] : '', r.projects.join(', ') || 'Ausente', reasonName(r.absence_reason_id), r.note ?? '']),
      ),
    )

  return (
    <>
      <div className="mb-3 flex flex-wrap items-center gap-2">
        {PRESENCE.map((p) => (
          <Button key={p.id} variant={presence === p.id ? 'default' : 'outline'} aria-pressed={presence === p.id} onClick={() => setPresence(p.id)}>
            {p.label}
          </Button>
        ))}
        <TextInput type="date" className="w-44" aria-label="Dia" value={date} onChange={(e) => setDate(e.target.value)} />
        <SelectInput className="w-44" aria-label="Tipo de mão de obra" value={type} onChange={(e) => setType(e.target.value)}>
          <option value="">Todos os tipos</option>
          <option value="direct">Direta</option>
          <option value="indirect">Indireta</option>
          <option value="none">Não informado</option>
        </SelectInput>
        <Button variant="outline" disabled={!query.data?.length} onClick={() => query.data && exportCsv(query.data)}>
          <Download className="size-4" aria-hidden /> Exportar o dia
        </Button>
      </div>
      {error && (
        <Alert tone="danger" className="mb-3">
          {error}
        </Alert>
      )}
      <Panel>
        <QueryBoundary query={query}>
          {(data) =>
            filtered(data).length === 0 ? (
              <p className="text-muted-foreground p-6 text-center text-sm">Ninguém para mostrar neste dia.</p>
            ) : (
              <div className="overflow-x-auto">
                <table className="w-full text-sm">
                  <thead className="bg-muted">
                    <tr className="text-left">
                      {['Nome', 'Tipo', 'Obra', 'Justificativa de ausência', 'Observação', 'Anexos', ''].map((h) => (
                        <th key={h} scope="col" className="px-3 py-2 font-semibold">
                          {h}
                        </th>
                      ))}
                    </tr>
                  </thead>
                  <tbody>
                    {filtered(data).map((r) => (
                      <Fragment key={`${date}-${r.uuid}`}>
                        <tr className="border-b">
                          <td className="px-3 py-2 font-medium">{r.name}</td>
                          <td className="px-3 py-2">{r.labor_type ? types[r.labor_type] : '—'}</td>
                          <td className="px-3 py-2">
                            {r.projects.length ? (
                              r.projects.map((p) => (
                                <StatusBadge key={p} tone="primary">
                                  {p}
                                </StatusBadge>
                              ))
                            ) : (
                              <StatusBadge tone="warning">Ausente</StatusBadge>
                            )}
                          </td>
                          <td className="px-3 py-2">
                            <SelectInput
                              className="min-w-44"
                              aria-label={`Justificativa de ${r.name}`}
                              disabled={!canEdit}
                              value={r.absence_reason_id ?? ''}
                              onChange={(e) => save.mutate({ employee_uuid: r.uuid, date, absence_reason_id: e.target.value ? Number(e.target.value) : null })}
                            >
                              <option value="">—</option>
                              {(reasons.data ?? [])
                                .filter((x) => x.status === 'active' || x.id === r.absence_reason_id)
                                .map((x) => (
                                  <option key={x.id} value={x.id}>
                                    {x.name}
                                  </option>
                                ))}
                            </SelectInput>
                          </td>
                          <td className="px-3 py-2">
                            <TextInput
                              key={r.note ?? ''}
                              className="min-w-52"
                              aria-label={`Observação de ${r.name}`}
                              placeholder="Observação"
                              maxLength={500}
                              disabled={!canEdit}
                              defaultValue={r.note ?? ''}
                              onBlur={(e) => {
                                if (e.target.value !== (r.note ?? '')) save.mutate({ employee_uuid: r.uuid, date, note: e.target.value || null })
                              }}
                            />
                          </td>
                          <td className="px-3 py-2">
                            <Button variant="ghost" size="icon-sm" aria-label={`Anexos de ${r.name}`} title="Anexos" aria-expanded={open === r.uuid} disabled={!canEdit && r.id === null} onClick={() => toggleFiles(r)}>
                              <Paperclip />
                              {r.files_count > 0 && <span className="text-xs">{r.files_count}</span>}
                            </Button>
                          </td>
                          <td className="px-3 py-2">
                            <Button variant="ghost" size="icon-sm" aria-label={`Limpar anotações de ${r.name}`} title="Limpar" disabled={!canEdit || r.id === null} onClick={() => setRemoving(r)}>
                              <Trash2 />
                            </Button>
                          </td>
                        </tr>
                        {open === r.uuid && r.id !== null && (
                          <tr className="border-b">
                            <td colSpan={7} className="px-3 py-2">
                              <AttachmentsPanel type="employee_attendance" linkKey={String(r.id)} canEdit={canEdit} suggestedTitle={`${r.name} - ${date}`} compact />
                            </td>
                          </tr>
                        )}
                      </Fragment>
                    ))}
                  </tbody>
                </table>
              </div>
            )
          }
        </QueryBoundary>
      </Panel>
      <p className="text-muted-foreground mt-2 text-xs">Presente é quem está lançado em algum diário de obra do dia, mesmo ainda em rascunho.</p>
      <ConfirmDialog
        open={removing !== null}
        title="Limpar anotações"
        description={`Apagar a justificativa e a observação de "${removing?.name ?? ''}" neste dia? Os arquivos continuam guardados em Documentos.`}
        confirmLabel="Apagar"
        destructive
        onConfirm={() => removing?.id != null && remove.mutate(removing.id)}
        onCancel={() => setRemoving(null)}
      />
    </>
  )
}
