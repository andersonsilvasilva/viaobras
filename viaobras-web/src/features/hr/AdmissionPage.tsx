import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Pencil, Plus } from 'lucide-react'
import { useState } from 'react'
import { Link } from 'react-router-dom'
import { useToast } from '@/app/providers/ToastProvider'
import { Panel } from '@/components/data-display/DataTable'
import { StatusBadge } from '@/components/data-display/indicators'
import { Modal } from '@/components/feedback/Modal'
import { QueryBoundary } from '@/components/feedback/QueryBoundary'
import { FormField, SelectInput, TextInput } from '@/components/forms/fields'
import { PageHeader } from '@/components/layout/PageHeader'
import { Button, buttonVariants } from '@/components/ui/button'
import { useAuth } from '@/features/auth/auth-context'
import { api, type Employee } from '@/features/registry/api'
import { CertificationsButton } from '@/features/registry/CertificationsModal'
import { getErrorMessage } from '@/lib/api-error'
import { formatDateOrDash } from '@/utils/format'

const FILTERS = [
  { id: '', label: 'Todos' },
  { id: 'active', label: 'Ativos' },
  { id: 'dismissed', label: 'Demitidos' },
]
const admission = {
  pending: { label: 'Pendente', tone: 'danger' },
  in_progress: { label: 'Em andamento', tone: 'primary' },
  completed: { label: 'Concluída', tone: 'success' },
} as const
const documentation = { pending: { label: 'Pendente', tone: 'neutral' }, regular: { label: 'Regular', tone: 'success' } } as const

/** Admissão e demissão: situação do processo e da documentação de cada funcionário. */
export function AdmissionPage() {
  const { can } = useAuth()
  const [employment, setEmployment] = useState('active')
  const [search, setSearch] = useState('')
  const [page, setPage] = useState(1)
  const [editing, setEditing] = useState<Employee | null>(null)
  const query = useQuery({
    queryKey: ['employees', 'admission', employment, search, page],
    queryFn: () => api.employees.list({ employment, q: search, page, per_page: 25 }),
  })

  return (
    <>
      <PageHeader title="Admissão" description="Admissões, documentação e demissões." />
      <Panel>
        <div className="flex flex-wrap items-center justify-between gap-3 p-3">
          <div className="flex flex-wrap items-center gap-2">
            {FILTERS.map((f) => (
              <Button
                key={f.id}
                variant={employment === f.id ? 'default' : 'outline'}
                aria-pressed={employment === f.id}
                onClick={() => {
                  setEmployment(f.id)
                  setPage(1)
                }}
              >
                {f.label}
              </Button>
            ))}
            <TextInput
              aria-label="Buscar por nome"
              placeholder="Buscar por nome"
              value={search}
              onChange={(e) => {
                setSearch(e.target.value)
                setPage(1)
              }}
            />
          </div>
          {can('employees.manage') && (
            <Link to="/cadastros/funcionarios" className={buttonVariants()}>
              <Plus className="size-4" aria-hidden /> Cadastrar funcionário
            </Link>
          )}
        </div>
        <QueryBoundary query={query}>
          {(data) =>
            data.data.length === 0 ? (
              <p className="text-muted-foreground p-6 text-center text-sm">Nenhum funcionário nesta lista.</p>
            ) : (
              <>
                <div className="overflow-x-auto">
                  <table className="w-full text-sm">
                    <thead className="bg-muted">
                      <tr className="text-left">
                        {['Nome', 'Status', 'Documentação', 'Admissão', 'Demissão', ''].map((h) => (
                          <th key={h} scope="col" className="px-3 py-2 font-semibold">{h}</th>
                        ))}
                      </tr>
                    </thead>
                    <tbody>
                      {data.data.map((e) => (
                        <tr key={e.uuid} className="border-b last:border-0">
                          <td className="px-3 py-2 font-medium">{e.name}</td>
                          <td className="px-3 py-2"><StatusBadge tone={admission[e.admission_status].tone}>{admission[e.admission_status].label}</StatusBadge></td>
                          <td className="px-3 py-2"><StatusBadge tone={documentation[e.documentation_status].tone}>{documentation[e.documentation_status].label}</StatusBadge></td>
                          <td className="px-3 py-2">{formatDateOrDash(e.hired_at)}</td>
                          <td className="px-3 py-2">{formatDateOrDash(e.terminated_at)}</td>
                          <td className="px-3 py-1 text-right">
                            <CertificationsButton employee={e} />
                            {can('employees.manage') && (
                              <Button variant="ghost" size="icon-sm" aria-label={`Editar admissão de ${e.name}`} onClick={() => setEditing(e)}>
                                <Pencil />
                              </Button>
                            )}
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
                {data.meta.last_page > 1 && (
                  <div className="flex items-center justify-end gap-2 p-3 text-sm">
                    <Button variant="outline" size="sm" disabled={page <= 1} onClick={() => setPage(page - 1)}>Anterior</Button>
                    <span>{page} de {data.meta.last_page}</span>
                    <Button variant="outline" size="sm" disabled={page >= data.meta.last_page} onClick={() => setPage(page + 1)}>Próxima</Button>
                  </div>
                )}
              </>
            )
          }
        </QueryBoundary>
      </Panel>
      {editing && <AdmissionModal employee={editing} onClose={() => setEditing(null)} />}
    </>
  )
}

function AdmissionModal({ employee, onClose }: { employee: Employee; onClose: () => void }) {
  const { notify } = useToast()
  const client = useQueryClient()
  const [form, setForm] = useState({
    admission_status: employee.admission_status,
    documentation_status: employee.documentation_status,
    hired_at: employee.hired_at ?? '',
    terminated_at: employee.terminated_at ?? '',
  })
  const set = (k: keyof typeof form) => (e: { target: { value: string } }) => setForm({ ...form, [k]: e.target.value })
  const save = useMutation({
    mutationFn: () => api.employees.update(employee.uuid, { ...form, hired_at: form.hired_at || null, terminated_at: form.terminated_at || null }),
    onSuccess: () => {
      notify('success', 'Admissão atualizada.')
      client.invalidateQueries({ queryKey: ['employees'] })
      onClose()
    },
    onError: (e) => notify('error', 'Não foi possível salvar', getErrorMessage(e)),
  })

  return (
    <Modal
      open
      onClose={onClose}
      title="Admissão"
      description={employee.name}
      size="lg"
      footer={
        <>
          <Button variant="outline" onClick={onClose}>Cancelar</Button>
          <Button disabled={save.isPending} onClick={() => save.mutate()}>Salvar</Button>
        </>
      }
    >
      <div className="grid gap-4 sm:grid-cols-2">
        <FormField label="Status">
          <SelectInput value={form.admission_status} onChange={set('admission_status')}>
            {Object.entries(admission).map(([k, v]) => <option key={k} value={k}>{v.label}</option>)}
          </SelectInput>
        </FormField>
        <FormField label="Documentação">
          <SelectInput value={form.documentation_status} onChange={set('documentation_status')}>
            {Object.entries(documentation).map(([k, v]) => <option key={k} value={k}>{v.label}</option>)}
          </SelectInput>
        </FormField>
        <FormField label="Data de admissão"><TextInput type="date" value={form.hired_at} onChange={set('hired_at')} /></FormField>
        <FormField label="Data de demissão" hint="Preencha para marcar como demitido"><TextInput type="date" value={form.terminated_at} onChange={set('terminated_at')} /></FormField>
      </div>
    </Modal>
  )
}
