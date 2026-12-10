import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Pencil, Plus, Trash2, Upload } from 'lucide-react'
import { useState } from 'react'
import { useToast } from '@/app/providers/ToastProvider'
import { Panel } from '@/components/data-display/DataTable'
import { StatusBadge } from '@/components/data-display/indicators'
import { Alert } from '@/components/feedback/Alert'
import { ConfirmDialog } from '@/components/feedback/Modal'
import { QueryBoundary } from '@/components/feedback/QueryBoundary'
import { FormField, SelectInput } from '@/components/forms/fields'
import { Button } from '@/components/ui/button'
import { useAuth } from '@/features/auth/auth-context'
import { getErrorMessage } from '@/lib/api-error'
import { formatDateOrDash } from '@/utils/format'
import { financeApi, type Direction, type StatementDetail, type StatementLine, type Title } from './api'
import { money, moneyInput } from './form'
import { TitleDetailModal } from './TitleDetailModal'
import { TitleFormModal } from './TitleFormModal'

type Filters = { date_by: 'due' | 'competence' | 'confirmation'; same_date: boolean }

/** Conciliação bancária: o extrato OFX de um lado, os lançamentos do ViaObras do outro. */
export function ReconciliationTab() {
  const { can } = useAuth()
  const { notify } = useToast()
  const client = useQueryClient()
  const manage = can('finance.manage')
  const [account, setAccount] = useState('')
  const [opened, setOpened] = useState('')
  const [filters, setFilters] = useState<Filters>({ date_by: 'due', same_date: false })
  const accounts = useQuery({ queryKey: ['finance', 'accounts'], queryFn: financeApi.accounts })
  const statements = useQuery({ queryKey: ['finance', 'statements'], queryFn: financeApi.statements })
  const query = { date_by: filters.date_by, same_date: filters.same_date ? 1 : 0 }
  const detail = useQuery({ queryKey: ['finance', 'statement', opened, query], queryFn: () => financeApi.statement(opened, query), enabled: opened !== '' })
  const refresh = () => {
    void client.invalidateQueries({ queryKey: ['finance'] })
    void client.invalidateQueries({ queryKey: ['overview'] })
  }
  const run = useMutation({
    mutationFn: (action: () => Promise<unknown>) => action(),
    onError: (error) => notify('error', getErrorMessage(error)),
    onSettled: refresh,
  })
  const upload = useMutation({
    mutationFn: (file: File) => financeApi.uploadStatement(account, file),
    onSuccess: (statement) => { setOpened(statement.uuid); refresh() },
  })
  const listed = (statements.data ?? []).filter((s) => account === '' || s.account.uuid === account)

  return (
    <div className="flex flex-col gap-4">
      <Panel className="grid items-end gap-3 p-4 sm:grid-cols-2 xl:grid-cols-4">
        <label className="flex items-center gap-2 pb-2 text-sm">
          <input type="checkbox" className="accent-(--primary) size-4" checked={filters.same_date} onChange={(e) => setFilters((f) => ({ ...f, same_date: e.target.checked }))} />
          Filtrar por datas iguais
        </label>
        <FormField label="Banco">
          <SelectInput value={account} onChange={(e) => { setAccount(e.target.value); setOpened('') }}>
            <option value="">Selecione a conta…</option>
            {accounts.data?.filter((a) => a.status === 'active' && a.kind === 'bank').map((a) => <option key={a.uuid} value={a.uuid}>{a.name}</option>)}
          </SelectInput>
        </FormField>
        <FormField label="Data dos lançamentos">
          <SelectInput value={filters.date_by} onChange={(e) => setFilters((f) => ({ ...f, date_by: e.target.value as Filters['date_by'] }))}>
            <option value="due">Vencimento</option>
            <option value="competence">Competência</option>
            <option value="confirmation">Confirmação</option>
          </SelectInput>
        </FormField>
        <FormField label="Período (o do extrato)">
          <p className="bg-muted rounded-lg px-3 py-2 text-sm tabular-nums">
            {opened && detail.data ? `${formatDateOrDash(detail.data.period_start)} → ${formatDateOrDash(detail.data.period_end)}` : '—'}
          </p>
        </FormField>
      </Panel>

      {opened !== '' && upload.data?.uuid === opened && upload.data.warning && <Alert tone="warning">{upload.data.warning}</Alert>}

      {opened === '' ? (
        <>
          {manage && (
            <Panel className="flex flex-col items-center gap-2 p-6">
              {upload.isError && <Alert tone="danger">{getErrorMessage(upload.error)}</Alert>}
              <label className={`flex flex-col items-center gap-2 rounded-lg border border-dashed px-8 py-6 text-sm ${account ? 'hover:bg-muted cursor-pointer' : 'opacity-60'}`}>
                <Upload className="size-5" aria-hidden />
                {upload.isPending ? 'Lendo o extrato…' : 'Enviar o arquivo OFX'}
                <input
                  type="file" accept=".ofx" className="sr-only" disabled={!account || upload.isPending}
                  onChange={(e) => { const file = e.target.files?.[0]; e.target.value = ''; if (file) upload.mutate(file) }}
                />
              </label>
              {!account && <p className="text-muted-foreground text-xs">Escolha primeiro a conta do banco.</p>}
            </Panel>
          )}
          <Panel title="Extratos enviados">
            <QueryBoundary query={statements}>
              {() =>
                listed.length === 0 ? <p className="text-muted-foreground p-4 text-sm">Nenhum extrato enviado.</p> : (
                  <ul className="divide-y">
                    {listed.map((s) => (
                      <li key={s.uuid} className="flex flex-wrap items-center justify-between gap-2 px-4 py-3">
                        <div className="min-w-0">
                          <p className="text-sm font-medium break-words">{s.account.name} · {formatDateOrDash(s.period_start)} a {formatDateOrDash(s.period_end)}</p>
                          <p className="text-muted-foreground text-xs">{s.file_name} · {s.pending} de {s.total} sem conciliar</p>
                        </div>
                        <div className="flex items-center gap-2">
                          {s.status === 'finished' && <StatusBadge tone="success">Finalizada</StatusBadge>}
                          {manage && s.status === 'open' && s.pending === s.total && (
                            <Button size="icon" variant="ghost" aria-label={`Excluir ${s.file_name}`} title="Excluir extrato" onClick={() => run.mutate(() => financeApi.removeStatement(s.uuid))}><Trash2 className="size-4" /></Button>
                          )}
                          <Button size="sm" variant="outline" onClick={() => setOpened(s.uuid)}>Abrir</Button>
                        </div>
                      </li>
                    ))}
                  </ul>
                )
              }
            </QueryBoundary>
          </Panel>
        </>
      ) : (
        <QueryBoundary query={detail}>
          {(statement) => <Lines statement={statement} filters={query} manage={manage} busy={run.isPending} run={(a) => run.mutate(a)} refresh={refresh} onBack={() => setOpened('')} />}
        </QueryBoundary>
      )}
    </div>
  )
}

interface LinesProps {
  statement: StatementDetail
  filters: Record<string, string | number>
  manage: boolean
  busy: boolean
  run: (action: () => Promise<unknown>) => void
  refresh: () => void
  onBack: () => void
}

function Lines({ statement, filters, manage, busy, run, refresh, onBack }: LinesProps) {
  const { notify } = useToast()
  const [chosen, setChosen] = useState<Record<string, string>>({})
  const [adding, setAdding] = useState<StatementLine | null>(null)
  const [title, setTitle] = useState<{ direction: Direction; uuid: string; initial: 'edit' | 'cancel' } | null>(null)
  const [finishing, setFinishing] = useState(false)
  const accounts = useQuery({ queryKey: ['finance', 'accounts'], queryFn: financeApi.accounts })
  const company = accounts.data?.find((a) => a.uuid === statement.account.uuid)?.company.uuid ?? ''
  const open = manage && statement.status === 'open'
  const direction = (line: StatementLine): Direction => (line.amount.startsWith('-') ? 'payables' : 'receivables')
  const tone = (amount: string) => (amount.startsWith('-') ? 'text-destructive' : 'text-success-strong')
  const finish = () => {
    setFinishing(false)
    run(async () => {
      await financeApi.finishStatement(statement.uuid)
      notify('success', 'Conciliação finalizada com sucesso.')
      onBack()
    })
  }
  // o lançamento novo já nasce confirmado e conciliado com a linha do extrato
  const added = (line: StatementLine, saved: Title) => {
    setAdding(null)
    run(() => financeApi.reconcile(statement.uuid, line.uuid, { direction: saved.direction, title_uuid: saved.uuid }))
  }

  return (
    <>
      <div className="grid items-center gap-2 text-sm font-semibold md:grid-cols-[1fr_9rem_1fr]">
        <span>Lançamentos importados ({statement.pending} sem conciliar)</span>
        {open ? (
          <Button
            disabled={busy || statement.pending === 0}
            onClick={() => run(async () => {
              const { reconciled } = await financeApi.reconcileAll(statement.uuid, filters)
              notify('success', reconciled === 0 ? 'Nada a conciliar sozinho: escolha linha por linha.' : `${reconciled} linha(s) conciliada(s).`)
            })}
          >
            Conciliar todos
          </Button>
        ) : <span />}
        <span className="md:text-right">Lançamentos ViaObras</span>
      </div>

      {statement.lines.map((line) => {
        const selected = line.candidates.find((c) => c.title_uuid === chosen[line.uuid]) ?? line.candidates[0]
        return (
          <div key={line.uuid} className="grid items-center gap-2 border-t pt-3 md:grid-cols-[1fr_9rem_1fr]">
            <Panel className={`flex items-center justify-between gap-3 p-3 ${line.reconciled ? 'bg-success/15' : ''}`}>
              <div className="min-w-0">
                <p className="text-sm break-words">{line.description}</p>
                <p className="text-muted-foreground text-xs">{formatDateOrDash(line.posted_on)}</p>
              </div>
              <span className={`shrink-0 text-sm font-semibold tabular-nums ${tone(line.amount)}`}>{money(line.amount)}</span>
            </Panel>

            <div className="flex justify-center">
              {open && line.reconciled && <Button size="sm" variant="outline" disabled={busy} onClick={() => run(() => financeApi.unreconcile(statement.uuid, line.uuid))}>Desconciliar</Button>}
              {open && !line.reconciled && (
                <Button
                  size="sm" disabled={busy || !selected}
                  onClick={() => run(() => financeApi.reconcile(statement.uuid, line.uuid, selected.transaction_uuid ? { transaction_uuid: selected.transaction_uuid } : { direction: selected.direction, title_uuid: selected.title_uuid }))}
                >
                  Conciliar
                </Button>
              )}
            </div>

            <Panel className="flex flex-col gap-2 p-3">
              {line.reconciled ? (
                <p className="text-sm break-words">{line.reconciled.description} <span className="text-muted-foreground text-xs">· confirmado em {formatDateOrDash(line.reconciled.date)}</span></p>
              ) : line.candidates.length === 0 ? (
                <p className="text-muted-foreground text-center text-sm">Nenhum lançamento encontrado.</p>
              ) : (
                line.candidates.map((c) => (
                  <div key={c.transaction_uuid ?? c.title_uuid} className="flex items-center gap-2 text-sm">
                    <input type="radio" name={line.uuid} className="accent-(--primary) size-4" aria-label={c.description} checked={selected === c} onChange={() => setChosen((m) => ({ ...m, [line.uuid]: c.title_uuid }))} />
                    <div className="min-w-0 flex-1">
                      <p className="break-words">{c.description}</p>
                      <p className="text-muted-foreground text-xs">{formatDateOrDash(c.date)} · {c.transaction_uuid ? 'já confirmado' : 'em aberto'}</p>
                    </div>
                    <span className={`tabular-nums ${tone(c.amount)}`}>{money(c.amount)}</span>
                    {open && (
                      <>
                        <Button size="icon" variant="ghost" aria-label={`Editar ${c.description}`} title="Editar" onClick={() => setTitle({ direction: c.direction, uuid: c.title_uuid, initial: 'edit' })}><Pencil className="size-4" /></Button>
                        {!c.transaction_uuid && <Button size="icon" variant="ghost" aria-label={`Cancelar ${c.description}`} title="Cancelar lançamento" onClick={() => setTitle({ direction: c.direction, uuid: c.title_uuid, initial: 'cancel' })}><Trash2 className="size-4" /></Button>}
                      </>
                    )}
                  </div>
                ))
              )}
              {open && !line.reconciled && (
                <Button size="sm" variant="outline" className="self-center" onClick={() => setAdding(line)}><Plus className="size-4" /> Adicionar</Button>
              )}
            </Panel>
          </div>
        )
      })}

      <div className="flex justify-end gap-2 border-t pt-3">
        <Button variant="outline" onClick={onBack}>Voltar</Button>
        {open && statement.pending === statement.total && (
          <Button variant="outline" disabled={busy} onClick={() => run(async () => { await financeApi.removeStatement(statement.uuid); onBack() })}><Trash2 className="size-4" /> Excluir extrato</Button>
        )}
        {open && <Button disabled={busy} onClick={() => (statement.pending > 0 ? setFinishing(true) : finish())}>Finalizar</Button>}
        {manage && statement.status === 'finished' && <Button variant="outline" disabled={busy} onClick={() => run(() => financeApi.reopenStatement(statement.uuid))}>Reabrir</Button>}
      </div>

      <ConfirmDialog
        open={finishing}
        title="Finalizar conciliação"
        description={`Ainda há ${statement.pending} linha(s) sem conciliar. Finalizar mesmo assim?`}
        confirmLabel="Finalizar"
        onConfirm={finish}
        onCancel={() => setFinishing(false)}
      />
      {adding && (
        <TitleFormModal
          direction={direction(adding)}
          defaults={{
            company_uuid: company,
            description: adding.description,
            amount: moneyInput(adding.amount.replace('-', '')),
            issue_date: adding.posted_on,
            due_date: adding.posted_on,
          }}
          onClose={() => setAdding(null)}
          onSaved={(saved) => added(adding, saved)}
        />
      )}
      {title && <TitleDetailModal direction={title.direction} uuid={title.uuid} initial={title.initial} onClose={() => { setTitle(null); refresh() }} />}
    </>
  )
}
