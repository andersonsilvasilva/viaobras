import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ArrowLeft, ChevronLeft, ChevronRight, Printer, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { useToast } from '@/app/providers/ToastProvider'
import { Panel } from '@/components/data-display/DataTable'
import { StatusBadge } from '@/components/data-display/indicators'
import { Alert } from '@/components/feedback/Alert'
import { ConfirmDialog } from '@/components/feedback/Modal'
import { ErrorState, LoadingState } from '@/components/feedback/states'
import { Button } from '@/components/ui/button'
import { getErrorMessage } from '@/lib/api-error'
import { actionMeta, diaryApi, statusMeta, type Diary, type DiaryAction } from './api'
import { DiaryEditor } from './DiaryEditor'
import { DiaryHeader, DiaryView } from './DiaryView'
import { longDate } from './form'
import { Photos } from './Photos'
import { WorkflowDialog } from './WorkflowDialog'

const dateTime = (iso: string) => new Date(iso).toLocaleString('pt-BR', { dateStyle: 'short', timeStyle: 'short' })

export function DiaryDetailPage() {
  const { uuid = '' } = useParams()
  // outro RDO (‹ ›) = página nova: nada do formulário anterior sobrevive
  return <DiaryDetail key={uuid} uuid={uuid} />
}

/** RDO do dia: cabeçalho da obra, blocos (editáveis no rascunho), fotos, histórico e as ações que a API permite. */
function DiaryDetail({ uuid }: { uuid: string }) {
  const { notify } = useToast()
  const navigate = useNavigate()
  const client = useQueryClient()
  const [action, setAction] = useState<DiaryAction | null>(null)
  const [deleting, setDeleting] = useState(false)
  const [dirty, setDirty] = useState(false)
  // o formulário só recomeça quando a própria pessoa grava; recarregar os dados não apaga o que ela digitou
  const [revision, setRevision] = useState(0)
  const key = ['diaries', 'detail', uuid]
  const query = useQuery({ queryKey: key, queryFn: () => diaryApi.get(uuid) })

  const apply = (saved: Diary) => {
    client.setQueryData(key, saved)
    setRevision((r) => r + 1)
    client.invalidateQueries({ queryKey: ['diaries', 'list'] })
    client.invalidateQueries({ queryKey: ['diaries', 'summary'] })
  }

  const remove = useMutation({
    mutationFn: () => diaryApi.remove(uuid),
    onSuccess: () => {
      notify('success', 'Rascunho excluído.')
      client.removeQueries({ queryKey: ['diaries', 'list'] })
      client.invalidateQueries({ queryKey: ['diaries', 'summary'] })
      client.invalidateQueries({ queryKey: ['project'] })
      client.invalidateQueries({ queryKey: ['projects'] })
      navigate(`/obras/${query.data?.project?.uuid}?aba=rdo`, { replace: true, state: { discard: true } })
    },
    onError: (e) => notify('error', 'Não foi possível excluir', getErrorMessage(e)),
  })

  if (query.isPending) return <LoadingState />
  if (query.isError) return <ErrorState error={query.error} onRetry={() => query.refetch()} />

  const diary = query.data
  const { abilities, history } = diary
  const last = history.at(-1)
  const returned = diary.status === 'draft' && last?.action === 'send_back' ? last : null

  return (
    <div>
      <Link to={`/obras/${diary.project?.uuid}?aba=rdo`} className="text-muted-foreground hover:text-primary mb-2 inline-flex items-center gap-1 text-sm">
        <ArrowLeft className="size-4" /> RDOs da obra
      </Link>

      <div className="mb-4 flex flex-wrap items-start justify-between gap-3 border-b pb-4">
        <div className="min-w-0">
          <h1 className="text-2xl font-semibold tracking-tight">RDO nº {diary.number}</h1>
          <div className="mt-1 flex items-center gap-1">
            <Button variant="outline" size="icon-sm" disabled={!diary.previous} aria-label="RDO anterior" onClick={() => navigate(`/diario-de-obras/${diary.previous!.uuid}`)}>
              <ChevronLeft />
            </Button>
            <span className="px-1 text-sm font-medium">{longDate(diary.date)}</span>
            <Button variant="outline" size="icon-sm" disabled={!diary.next} aria-label="Próximo RDO" onClick={() => navigate(`/diario-de-obras/${diary.next!.uuid}`)}>
              <ChevronRight />
            </Button>
          </div>
          <div className="mt-2 flex flex-wrap gap-2">
            <StatusBadge tone={statusMeta[diary.status].tone}>{statusMeta[diary.status].label}</StatusBadge>
            {diary.approved_by_author && <StatusBadge tone="warning">Aprovado por quem lançou</StatusBadge>}
          </div>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          {abilities.actions.map((a) => (
            <Button key={a} size="lg" variant={a === 'send_back' ? 'outline' : 'default'} disabled={dirty} title={dirty ? 'Salve o rascunho antes' : undefined} onClick={() => setAction(a)}>
              {actionMeta[a].label}
            </Button>
          ))}
          <Button size="lg" variant="outline" onClick={() => navigate(`/diario-de-obras/${uuid}/impressao`)}>
            <Printer className="size-4" /> Imprimir
          </Button>
          {abilities.delete && (
            <Button size="lg" variant="ghost" onClick={() => setDeleting(true)}>
              <Trash2 className="size-4" /> Excluir
            </Button>
          )}
        </div>
      </div>

      {returned && (
        <Alert tone="warning" title={`Devolvido para ajuste por ${returned.by?.name ?? 'quem aprova'}`} className="mb-4">
          {returned.reason}
        </Alert>
      )}

      <Panel className="mb-4 p-4">
        <DiaryHeader diary={diary} />
      </Panel>

      {abilities.edit ? <DiaryEditor key={revision} diary={diary} onSaved={apply} onDirtyChange={setDirty} /> : <DiaryView diary={diary} />}

      <div className="mt-4 grid items-start gap-4 lg:grid-cols-3">
        <Panel title="Fotos" className="lg:col-span-2">
          <div className="p-4">
            <Photos diary={uuid} canEdit={abilities.edit} />
          </div>
        </Panel>
        <Panel title="Histórico">
          {history.length === 0 ? (
            <p className="text-muted-foreground p-4 text-sm">Rascunho: o histórico começa no envio.</p>
          ) : (
            <ol className="divide-y">
              {history.map((h, index) => (
                <li key={`${h.at}-${index}`} className="px-4 py-2.5 text-sm">
                  <p className="font-medium">{actionMeta[h.action].past}</p>
                  <p className="text-muted-foreground text-xs">{h.by?.name ?? '—'} · {dateTime(h.at)}</p>
                  {h.reason && <p className="mt-1 whitespace-pre-line">{h.reason}</p>}
                </li>
              ))}
            </ol>
          )}
        </Panel>
      </div>

      {action && (
        <WorkflowDialog
          diary={diary}
          action={action}
          onClose={() => setAction(null)}
          onDone={(saved, progress) => {
            const done = action
            setAction(null)
            const warnings = progress.flatMap((p) => (p.warning ? [`${p.description}: ${p.warning}`] : []))
            notify(warnings.length ? 'warning' : 'success', `RDO nº ${diary.number}: ${actionMeta[done].past.toLowerCase()}.`, warnings.join(' ') || undefined)
            apply(saved)
            // a aprovação mexe no cronograma e nos indicadores da obra
            if (done === 'approve') client.invalidateQueries({ predicate: (q) => q.queryKey[0] !== 'diaries' })
          }}
        />
      )}
      <ConfirmDialog
        open={deleting}
        title={`Excluir o rascunho do RDO nº ${diary.number}?`}
        description="O rascunho sai da lista. O número não é reaproveitado."
        confirmLabel="Excluir"
        destructive
        onCancel={() => setDeleting(false)}
        onConfirm={() => {
          setDeleting(false)
          remove.mutate()
        }}
      />
    </div>
  )
}
