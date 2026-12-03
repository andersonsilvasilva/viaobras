import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Camera, ChevronLeft, ChevronRight, Clock, FileText, Loader2, PenLine, Plus, UserCheck } from 'lucide-react'
import { useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { Panel, TablePagination, TableToolbar } from '@/components/data-display/DataTable'
import { StatCard, StatusBadge } from '@/components/data-display/indicators'
import { Alert } from '@/components/feedback/Alert'
import { Modal } from '@/components/feedback/Modal'
import { EmptyState, ErrorState, LoadingState } from '@/components/feedback/states'
import { FormField, SelectInput, TextInput } from '@/components/forms/fields'
import { Button } from '@/components/ui/button'
import { useAuth } from '@/features/auth/auth-context'
import { atLeast, projectsApi } from '@/features/projects/api'
import { getErrorMessage } from '@/lib/api-error'
import { formatDate } from '@/utils/format'
import { diaryApi, statusMeta } from './api'
import { addDays, longDate, today } from './form'

const PER_PAGE = 25
const noFilters = { project_uuid: '', status: '', from: '', to: '' }

/** Lista de RDOs: no menu Diário de Obras (todas as obras) e na aba RDO da obra (com navegação por dia). */
export function DiaryList({ projectUuid, canCreate }: { projectUuid?: string; canCreate?: boolean }) {
  const { can } = useAuth()
  const navigate = useNavigate()
  const [filters, setFilters] = useState(noFilters)
  const [page, setPage] = useState(1)
  const [creating, setCreating] = useState(false)
  const change = (patch: Partial<typeof noFilters>) => {
    setFilters((f) => ({ ...f, ...patch }))
    setPage(1)
  }

  const project = projectUuid ?? filters.project_uuid
  const query = useQuery({
    queryKey: ['diaries', 'list', projectUuid ?? null, filters, page],
    queryFn: () => diaryApi.list({ ...filters, project_uuid: project, page, per_page: PER_PAGE }),
    placeholderData: keepPreviousData,
  })
  const summary = useQuery({ queryKey: ['diaries', 'summary', project], queryFn: () => diaryApi.summary(project || undefined) })
  const projects = useQuery({ queryKey: ['projects', 'options', 'diaries'], queryFn: () => projectsApi.list({ per_page: 100 }), enabled: !projectUuid })

  const rows = query.data?.data ?? []
  const filtered = JSON.stringify(filters) !== JSON.stringify(noFilters)
  const count = (n: number | undefined) => (n === undefined ? '—' : String(n))
  // no menu a obra é escolhida no diálogo; na aba, a criação fica na navegação por dia
  const menuCreate = !projectUuid && can('diary.manage')

  return (
    <div className="flex flex-col gap-4">
      {menuCreate && (
        <div className="flex justify-end">
          <Button size="lg" onClick={() => setCreating(true)}>
            <Plus className="size-4" /> Novo RDO
          </Button>
        </div>
      )}

      {projectUuid && <DayNavigator projectUuid={projectUuid} canCreate={!!canCreate && can('diary.manage')} />}

      <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <StatCard label="RDOs" value={count(summary.data?.total)} icon={FileText} />
        <StatCard label="Rascunhos" value={count(summary.data?.drafts)} icon={PenLine} />
        <StatCard label="Aguardando aprovação" value={count(summary.data?.submitted)} icon={Clock} />
        <StatCard label="Aguardando a sua" value={count(summary.data?.awaiting_my_approval)} icon={UserCheck} />
      </div>

      <Panel>
        <TableToolbar>
          {!projectUuid && (
            <FormField label="Obra" className="w-full sm:w-56">
              <SelectInput value={filters.project_uuid} onChange={(e) => change({ project_uuid: e.target.value })}>
                <option value="">Todas</option>
                {(projects.data?.data ?? []).map((p) => <option key={p.uuid} value={p.uuid}>{p.code} — {p.name}</option>)}
              </SelectInput>
            </FormField>
          )}
          <FormField label="Situação" className="w-full sm:w-48">
            <SelectInput value={filters.status} onChange={(e) => change({ status: e.target.value })}>
              <option value="">Todas</option>
              {Object.entries(statusMeta).map(([k, m]) => <option key={k} value={k}>{m.label}</option>)}
            </SelectInput>
          </FormField>
          <FormField label="De" className="w-36">
            <TextInput type="date" value={filters.from} max={filters.to || undefined} onChange={(e) => change({ from: e.target.value })} />
          </FormField>
          <FormField label="até" className="w-36">
            <TextInput type="date" value={filters.to} min={filters.from || undefined} onChange={(e) => change({ to: e.target.value })} />
          </FormField>
          {filtered && <Button variant="ghost" onClick={() => change(noFilters)}>Limpar filtros</Button>}
        </TableToolbar>

        {query.isPending ? (
          <LoadingState />
        ) : query.isError ? (
          <ErrorState error={query.error} onRetry={() => query.refetch()} />
        ) : rows.length === 0 ? (
          <EmptyState title={filtered ? 'Nenhum RDO com estes filtros' : 'Nenhum RDO ainda'} description={filtered ? 'Ajuste ou limpe os filtros.' : 'O diário começa no primeiro dia lançado.'} />
        ) : (
          <>
            <ul className="divide-y">
              {rows.map((d) => (
                <li key={d.uuid}>
                  <Link to={`/diario-de-obras/${d.uuid}`} className="hover:bg-primary-soft/50 flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3 text-sm">
                    <span className="w-24 font-semibold tabular-nums">{formatDate(d.date)}</span>
                    <span className="text-muted-foreground w-16 tabular-nums">nº {d.number}</span>
                    <span className="min-w-0 flex-1 basis-40 truncate">{projectUuid ? (d.author?.name ?? '—') : d.project?.name}</span>
                    {!!d.photos_count && (
                      <span className="text-muted-foreground inline-flex items-center gap-1 text-xs" title={`${d.photos_count} foto(s)`}>
                        <Camera className="size-3.5" aria-hidden /> {d.photos_count}
                      </span>
                    )}
                    {d.approved_by_author && <StatusBadge tone="warning">Aprovado por quem lançou</StatusBadge>}
                    <StatusBadge tone={statusMeta[d.status].tone}>{statusMeta[d.status].label}</StatusBadge>
                  </Link>
                </li>
              ))}
            </ul>
            <TablePagination page={query.data.meta.current_page} totalPages={query.data.meta.last_page} total={query.data.meta.total} pageSize={PER_PAGE} onPageChange={setPage} />
          </>
        )}
      </Panel>

      {creating && <NewDiaryDialog onClose={() => setCreating(false)} onCreated={(uuid) => navigate(`/diario-de-obras/${uuid}`)} />}
    </div>
  )
}

function useCreateDiary(onCreated: (uuid: string) => void) {
  const client = useQueryClient()
  return useMutation({
    mutationFn: ({ project, date }: { project: string; date: string }) => diaryApi.create(project, date),
    onSuccess: (diary) => {
      client.invalidateQueries({ queryKey: ['diaries'] })
      client.invalidateQueries({ queryKey: ['project'] })
      client.invalidateQueries({ queryKey: ['projects'] })
      onCreated(diary.uuid)
    },
  })
}

/** ‹ dia › da obra: abre o RDO do dia ou oferece criar. */
function DayNavigator({ projectUuid, canCreate }: { projectUuid: string; canCreate: boolean }) {
  const navigate = useNavigate()
  const [date, setDate] = useState(today)
  const create = useCreateDiary((uuid) => navigate(`/diario-de-obras/${uuid}`))
  const day = useQuery({
    queryKey: ['diaries', 'list', projectUuid, 'day', date],
    queryFn: () => diaryApi.list({ project_uuid: projectUuid, from: date, to: date }),
  })
  const diary = day.data?.data[0]
  const move = (next: string) => {
    create.reset()
    setDate(next)
  }

  return (
    <Panel className="p-3">
      <div className="flex flex-wrap items-center gap-3">
        <div className="flex items-center gap-1">
          <Button variant="outline" size="icon" aria-label="Dia anterior" onClick={() => move(addDays(date, -1))}>
            <ChevronLeft className="size-4" />
          </Button>
          <TextInput type="date" className="w-40" aria-label="Dia do RDO" value={date} max={today()} onChange={(e) => e.target.value && move(e.target.value)} />
          <Button variant="outline" size="icon" aria-label="Próximo dia" disabled={date >= today()} onClick={() => move(addDays(date, 1))}>
            <ChevronRight className="size-4" />
          </Button>
        </div>
        <p className="order-last w-full text-sm sm:order-none sm:w-auto sm:min-w-0 sm:flex-1">
          <span className="font-medium">{longDate(date)}</span>
          <span className="text-muted-foreground"> — {day.isPending ? 'verificando…' : diary ? `RDO nº ${diary.number}` : 'sem RDO'}</span>
        </p>
        {diary ? (
          <>
            <StatusBadge tone={statusMeta[diary.status].tone}>{statusMeta[diary.status].label}</StatusBadge>
            <Button size="lg" onClick={() => navigate(`/diario-de-obras/${diary.uuid}`)}>Abrir</Button>
          </>
        ) : (
          canCreate && (
            <Button size="lg" disabled={!day.isSuccess || date > today() || create.isPending} onClick={() => create.mutate({ project: projectUuid, date })}>
              {create.isPending ? <Loader2 className="size-4 animate-spin" /> : <Plus className="size-4" />} Criar RDO do dia
            </Button>
          )
        )}
      </div>
      {create.isError && <Alert tone="danger" className="mt-3">{getErrorMessage(create.error)}</Alert>}
    </Panel>
  )
}

function NewDiaryDialog({ onClose, onCreated }: { onClose: () => void; onCreated: (uuid: string) => void }) {
  const [project, setProject] = useState('')
  const [date, setDate] = useState(today)
  const create = useCreateDiary(onCreated)
  const projects = useQuery({ queryKey: ['projects', 'options', 'diaries'], queryFn: () => projectsApi.list({ per_page: 100 }) })
  // só obras abertas em que a pessoa pode lançar (a API confere de novo)
  const open = (projects.data?.data ?? []).filter((p) => atLeast(p.access_level, 'edit') && p.status !== 'completed' && p.status !== 'canceled')

  return (
    <Modal
      open
      onClose={onClose}
      title="Novo RDO"
      size="md"
      footer={
        <>
          <Button variant="outline" onClick={onClose}>Cancelar</Button>
          <Button disabled={!project || !date || date > today() || create.isPending} onClick={() => create.mutate({ project, date })}>
            {create.isPending && <Loader2 className="size-4 animate-spin" />} Criar
          </Button>
        </>
      }
    >
      <div className="flex flex-col gap-4">
        {create.isError && <Alert tone="danger">{getErrorMessage(create.error)}</Alert>}
        <FormField label="Obra" required hint={projects.isSuccess && open.length === 0 ? 'Nenhuma obra aberta em que você possa lançar.' : undefined}>
          <SelectInput value={project} onChange={(e) => setProject(e.target.value)}>
            <option value="">Selecione…</option>
            {open.map((p) => <option key={p.uuid} value={p.uuid}>{p.code} — {p.name}</option>)}
          </SelectInput>
        </FormField>
        <FormField label="Dia" required hint="Um RDO por obra e dia; não pode ser no futuro.">
          <TextInput type="date" value={date} max={today()} onChange={(e) => setDate(e.target.value)} />
        </FormField>
      </div>
    </Modal>
  )
}
