import { useMutation, useQuery } from '@tanstack/react-query'
import { Copy, Plus, Trash2 } from 'lucide-react'
import { useEffect, useState, type ReactNode } from 'react'
import { useBlocker } from 'react-router-dom'
import { useToast } from '@/app/providers/ToastProvider'
import { Panel } from '@/components/data-display/DataTable'
import { Alert } from '@/components/feedback/Alert'
import { ConfirmDialog } from '@/components/feedback/Modal'
import { SaveBar } from '@/components/feedback/SaveBar'
import { FormField, SelectInput, TextArea, TextInput } from '@/components/forms/fields'
import { Button } from '@/components/ui/button'
import { useAuth } from '@/features/auth/auth-context'
import { CatalogPicker } from '@/features/supplies/CatalogPicker'
import { formatQuantity } from '@/features/supplies/form'
import { ApiError, getErrorMessage } from '@/lib/api-error'
import { diaryApi, periods, weatherLabels, type Diary, type Weather } from './api'
import { CrewPicker } from './CrewPicker'
import { changes, formProblems, toForm, type ActivityForm, type DiaryForm, type MaterialForm, type OccurrenceForm } from './form'

interface Props {
  diary: Diary
  /** Gravado: o detalhe é recarregado com o que a API devolveu. */
  onSaved: (saved: Diary) => void
  /** Avisa a página para travar enviar/aprovar enquanto houver alteração não salva. */
  onDirtyChange: (dirty: boolean) => void
}

type ListKey = 'hours' | 'labor' | 'absences' | 'equipment' | 'activities' | 'materials' | 'occurrences' | 'visits'

/** Rascunho do RDO: blocos editáveis e um "Salvar" que manda só o que mudou. */
export function DiaryEditor({ diary, onSaved, onDirtyChange }: Props) {
  const { can } = useAuth()
  const { notify } = useToast()
  const [initial] = useState(() => toForm(diary))
  const [form, setForm] = useState<DiaryForm>(initial)
  const [problems, setProblems] = useState<string[]>([])
  const [picking, setPicking] = useState(false)
  const [copying, setCopying] = useState(false)

  const options = useQuery({
    queryKey: ['diaries', 'options', diary.project?.uuid, diary.date],
    queryFn: () => diaryApi.options(diary.project!.uuid, diary.date),
    enabled: !!diary.project,
  })
  const opts = options.data
  const body = changes(initial, form)
  const dirty = Object.keys(body).length > 0

  useEffect(() => {
    onDirtyChange(dirty)
    if (!dirty) return
    const warn = (e: BeforeUnloadEvent) => e.preventDefault()
    window.addEventListener('beforeunload', warn)
    return () => window.removeEventListener('beforeunload', warn)
  }, [dirty, onDirtyChange])
  const blocker = useBlocker(
    // `discard`: a saída depois de excluir o rascunho não tem o que salvar
    ({ currentLocation, nextLocation }) => dirty && currentLocation.pathname !== nextLocation.pathname && !nextLocation.state?.discard,
  )

  const save = useMutation({
    mutationFn: () => diaryApi.update(diary.uuid, body),
    onSuccess: (saved) => {
      notify('success', 'Rascunho salvo.')
      onDirtyChange(false)
      onSaved(saved)
    },
    onError: (e) => {
      const details = e instanceof ApiError ? Object.values(e.details ?? {}).flat() : []
      setProblems(details.length ? details : [getErrorMessage(e)])
    },
  })
  const submit = () => {
    const found = formProblems(form)
    setProblems(found)
    if (found.length === 0) save.mutate()
  }

  const copy = useMutation({
    mutationFn: () => diaryApi.copyPrevious(diary.uuid),
    onSuccess: ({ data, copied }) => {
      const left = copied.skipped.length ? `Ficaram de fora: ${copied.skipped.join(', ')}.` : undefined
      notify(left ? 'warning' : 'success', `Mão de obra e equipamentos copiados do RDO nº ${copied.from_number}.`, left)
      onSaved(data)
    },
    onError: (e) => notify('error', 'Não foi possível copiar', getErrorMessage(e)),
  })

  const patch = <K extends keyof DiaryForm>(key: K, value: DiaryForm[K]) => setForm((f) => ({ ...f, [key]: value }))
  const add = <K extends ListKey>(key: K, row: DiaryForm[K][number]) => setForm((f) => ({ ...f, [key]: [...f[key], row] }))
  const change = <K extends ListKey>(key: K, index: number, row: Partial<DiaryForm[K][number]>) =>
    setForm((f) => ({ ...f, [key]: f[key].map((r, i) => (i === index ? { ...r, ...row } : r)) }))
  const drop = (key: ListKey, index: number) => setForm((f) => ({ ...f, [key]: f[key].filter((_, i) => i !== index) }))
  const remove = (key: ListKey, index: number, label: string) => (
    <Button type="button" variant="ghost" size="icon" aria-label={`Remover ${label}`} onClick={() => drop(key, index)}>
      <Trash2 className="size-4" />
    </Button>
  )

  const activities = (status: ActivityForm['status']) => form.activities.map((a, i) => [a, i] as const).filter(([a]) => a.status === status)
  const notes = (kind: OccurrenceForm['kind']) => form.occurrences.map((o, i) => [o, i] as const).filter(([o]) => o.kind === kind)
  const orphaned = form.activities.some((a) => a.task_id === null)

  const activityPicker = (status: ActivityForm['status']) => {
    const used = new Set(activities(status).map(([a]) => a.task_id))
    return (
      <Adder
        label={status === 'executed' ? 'Lançar atividade executada' : 'Lançar atividade paralisada'}
        placeholder="Escolha a atividade do planejamento…"
        empty="Esta obra não tem atividades no planejamento."
        options={(opts?.tasks ?? []).map((t) => ({ value: String(t.id), label: `${t.wbs} · ${t.name}`, disabled: used.has(t.id) }))}
        onPick={(value) => {
          const task = opts!.tasks.find((t) => String(t.id) === value)!
          add('activities', { task_id: task.id, description: `${task.wbs} ${task.name}`, status, mode: Number(task.quantity) > 0 ? 'quantity' : 'percent', value: '', reason: '' })
        }}
      />
    )
  }

  const noteList = (kind: OccurrenceForm['kind'], title: string) => (
    <Block title={title} onAdd={() => add('occurrences', { kind, description: '', impact: '' })} addLabel={kind === 'comment' ? 'Comentário' : 'Ocorrência'}>
      {notes(kind).map(([o, i]) => (
        <Row key={i} action={remove('occurrences', i, kind === 'comment' ? 'comentário' : 'ocorrência')}>
          <TextArea className="w-full" aria-label={kind === 'comment' ? 'Comentário' : 'Descrição da ocorrência'} maxLength={2000} value={o.description} onChange={(e) => change('occurrences', i, { description: e.target.value })} />
          {kind === 'occurrence' && <TextInput aria-label="Impacto" placeholder="Impacto (opcional)" maxLength={500} value={o.impact} onChange={(e) => change('occurrences', i, { impact: e.target.value })} />}
        </Row>
      ))}
    </Block>
  )

  const newMaterial: MaterialForm = { movement: 'used', resource_uuid: null, description: '', unit_code: '', quantity: '', supplier: null, item_id: null, item_code: null }

  return (
    <div className="space-y-4">
      {options.isError && <Alert tone="danger" title="Não foi possível carregar as listas da obra">{getErrorMessage(options.error)}</Alert>}

      <div className="grid items-start gap-4 lg:grid-cols-2">
        <Block title="Clima">
          {periods.map((p) => (
            <div key={p.id} className="flex flex-wrap items-center gap-3 px-4 py-2">
              <span className="w-14 text-sm font-medium">{p.label}</span>
              <SelectInput
                className="min-w-40 flex-1"
                aria-label={`Clima — ${p.label}`}
                value={form.weather[p.id]}
                onChange={(e) => patch('weather', { ...form.weather, [p.id]: e.target.value as Weather | '' })}
              >
                <option value="">Não informado</option>
                {Object.entries(weatherLabels).map(([k, label]) => <option key={k} value={k}>{label}</option>)}
              </SelectInput>
              <label className="flex items-center gap-2 text-sm">
                <input type="checkbox" className="accent-primary size-4" checked={form.workable[p.id]} onChange={(e) => patch('workable', { ...form.workable, [p.id]: e.target.checked })} />
                Praticável
              </label>
            </div>
          ))}
        </Block>

        <Block title="Horas produtivas" onAdd={form.hours.length < 4 ? () => add('hours', { start: '', end: '' }) : undefined} addLabel="Período">
          {form.hours.map((period, i) => (
            <Row key={i} action={remove('hours', i, 'período')}>
              <div className="flex items-center gap-2">
                <TextInput type="time" aria-label="Início do período" value={period.start} onChange={(e) => change('hours', i, { start: e.target.value })} />
                <span className="text-muted-foreground text-sm">às</span>
                <TextInput type="time" aria-label="Término do período" value={period.end} onChange={(e) => change('hours', i, { end: e.target.value })} />
              </div>
            </Row>
          ))}
        </Block>
      </div>

      <div className="flex flex-wrap items-center justify-between gap-2">
        <p className="text-muted-foreground text-sm">Equipe e equipamentos costumam repetir de um dia para o outro.</p>
        <Button type="button" variant="outline" size="lg" disabled={!diary.previous || dirty || copy.isPending} title={dirty ? 'Salve antes de copiar' : undefined} onClick={() => (form.labor.length || form.equipment.length ? setCopying(true) : copy.mutate())}>
          <Copy className="size-4" /> Copiar do último RDO
        </Button>
      </div>

      <div className="grid items-start gap-4 lg:grid-cols-2">
        <Block title="Mão de obra">
          {form.labor.map((l, i) => (
            <Row key={i} action={remove('labor', i, l.label)}>
              <p className="text-sm font-medium break-words">
                {l.label} <span className="text-muted-foreground text-xs font-normal">{l.employee_uuid ? 'equipe' : 'por cargo'}</span>
              </p>
              <div className="flex flex-wrap gap-3">
                {!l.employee_uuid && (
                  <FormField label="Pessoas" className="w-28">
                    <TextInput inputMode="numeric" aria-label={`Pessoas — ${l.label}`} value={l.headcount} onChange={(e) => change('labor', i, { headcount: e.target.value })} />
                  </FormField>
                )}
                <FormField label={l.employee_uuid ? 'Horas trabalhadas' : 'Horas por pessoa'} className="w-36">
                  <TextInput inputMode="decimal" aria-label={`${l.employee_uuid ? 'Horas trabalhadas' : 'Horas por pessoa'} — ${l.label}`} placeholder="Opcional" value={l.hours} onChange={(e) => change('labor', i, { hours: e.target.value })} />
                </FormField>
              </div>
            </Row>
          ))}
          <CrewPicker
            team={opts?.team ?? []}
            jobTitles={opts?.job_titles ?? []}
            taken={[...form.labor.flatMap((l) => (l.employee_uuid ? [l.employee_uuid] : [])), ...form.absences.map((a) => a.employee_uuid)]}
            onAdd={(rows) => rows.forEach((row) => add('labor', row))}
          />
          <Adder
            label="Adicionar pessoa da equipe"
            placeholder="Escolha pelo nome…"
            empty="Nenhum funcionário na equipe da obra nesta data."
            options={(opts?.team ?? []).map((e) => ({ value: e.uuid, label: e.name, disabled: form.labor.some((l) => l.employee_uuid === e.uuid) || form.absences.some((a) => a.employee_uuid === e.uuid) }))}
            onPick={(uuid) => add('labor', { employee_uuid: uuid, job_title_id: null, label: opts!.team.find((e) => e.uuid === uuid)!.name, headcount: '1', hours: '' })}
          />
          <Adder
            label="Adicionar por cargo (sem nome)"
            placeholder="Escolha o cargo e depois informe quantas pessoas…"
            empty="Nenhum cargo cadastrado."
            options={(opts?.job_titles ?? []).map((j) => ({ value: String(j.id), label: j.name }))}
            onPick={(id) => add('labor', { employee_uuid: null, job_title_id: Number(id), label: opts!.job_titles.find((j) => String(j.id) === id)!.name, headcount: '1', hours: '' })}
          />
        </Block>

        <Block title="Equipamentos" onAdd={() => add('equipment', { equipment_uuid: null, description: '', hours_used: '' })} addLabel="Alugado ou outro">
          {form.equipment.map((e, i) => (
            <Row key={i} action={remove('equipment', i, e.description || 'equipamento')}>
              {e.equipment_uuid ? (
                <p className="text-sm font-medium break-words">{e.description}</p>
              ) : (
                <TextInput aria-label="Descrição do equipamento" placeholder="Equipamento (ex.: andaime alugado)" maxLength={200} value={e.description} onChange={(ev) => change('equipment', i, { description: ev.target.value })} />
              )}
              <FormField label="Horas de uso" className="w-36">
                <TextInput inputMode="decimal" aria-label={`Horas de uso — ${e.description || 'equipamento'}`} placeholder="Opcional" value={e.hours_used} onChange={(ev) => change('equipment', i, { hours_used: ev.target.value })} />
              </FormField>
            </Row>
          ))}
          <Adder
            label="Adicionar equipamento da empresa"
            placeholder="Escolha o equipamento…"
            empty="Nenhum equipamento cadastrado para a empresa da obra. Use “Alugado ou outro”."
            options={(opts?.equipment ?? []).map((e) => ({ value: e.uuid, label: e.name, disabled: form.equipment.some((r) => r.equipment_uuid === e.uuid) }))}
            onPick={(uuid) => add('equipment', { equipment_uuid: uuid, description: opts!.equipment.find((e) => e.uuid === uuid)!.name, hours_used: '' })}
          />
        </Block>
      </div>

      <Block title="Ausências do dia">
        {form.absences.map((a, i) => (
          <Row key={a.employee_uuid} action={remove('absences', i, `ausência de ${a.label}`)}>
            <p className="text-sm font-medium break-words">{a.label}</p>
            <div className="grid gap-2 sm:grid-cols-2">
              <SelectInput aria-label={`Justificativa de ausência — ${a.label}`} value={a.absence_reason_id ?? ''} onChange={(e) => change('absences', i, { absence_reason_id: e.target.value ? Number(e.target.value) : null })}>
                <option value="">Sem justificativa</option>
                {/* justificativa desativada depois de escolhida continua aparecendo */}
                {a.absence_reason_id !== null && !opts?.absence_reasons.some((r) => r.id === a.absence_reason_id) && (
                  <option value={a.absence_reason_id}>{diary.absences.find((x) => x.absence_reason_id === a.absence_reason_id)?.reason_name ?? 'Justificativa atual'}</option>
                )}
                {opts?.absence_reasons.map((r) => <option key={r.id} value={r.id}>{r.name}</option>)}
              </SelectInput>
              <TextInput aria-label={`Observação da ausência — ${a.label}`} placeholder="Observação (opcional, não sai no PDF)" maxLength={500} value={a.note} onChange={(e) => change('absences', i, { note: e.target.value })} />
            </div>
          </Row>
        ))}
        <Adder
          label="Adicionar quem faltou"
          placeholder="Escolha pelo nome…"
          empty="Nenhum funcionário cadastrado na empresa da obra nesta data."
          options={(opts?.employees ?? []).map((e) => ({ value: e.uuid, label: e.name, disabled: form.absences.some((a) => a.employee_uuid === e.uuid) || form.labor.some((l) => l.employee_uuid === e.uuid) }))}
          onPick={(uuid) =>
            add('absences', {
              employee_uuid: uuid,
              label: opts!.employees.find((e) => e.uuid === uuid)!.name,
              absence_reason_id: opts!.attendances.find((x) => x.employee_uuid === uuid)?.absence_reason_id ?? null,
              note: '',
            })
          }
        />
      </Block>

      {orphaned && <Alert tone="warning">Há lançamento de atividade que foi excluída do planejamento. Ele é retirado se as atividades forem alteradas e salvas.</Alert>}
      <div className="grid items-start gap-4 lg:grid-cols-2">
        <Block title="Atividades executadas">
          {activities('executed').map(([a, i]) => {
            const task = opts?.tasks.find((t) => t.id === a.task_id)
            const quantified = Number(task?.quantity) > 0 || a.mode === 'quantity'
            return (
              <Row key={i} action={remove('activities', i, a.description)}>
                <p className="text-sm font-medium break-words">{a.description}</p>
                {a.task_id !== null && <p className="text-muted-foreground -mb-1 text-xs">Quanto foi feito neste dia</p>}
                {a.task_id === null ? (
                  <p className="text-muted-foreground text-xs">Excluída do planejamento.</p>
                ) : (
                  <>
                    <div className="flex flex-wrap items-center gap-2">
                      <SelectInput className="w-44" aria-label={`Lançar por — ${a.description}`} value={a.mode} onChange={(e) => change('activities', i, { mode: e.target.value as ActivityForm['mode'], value: '' })}>
                        <option value="quantity" disabled={!quantified}>Quantidade{task?.unit_code ? ` (${task.unit_code})` : ''}</option>
                        <option value="percent">Percentual (%)</option>
                      </SelectInput>
                      <TextInput className="w-40" inputMode="decimal" aria-label={`Executado no dia — ${a.description}`} placeholder="Executado no dia" value={a.value} onChange={(e) => change('activities', i, { value: e.target.value })} />
                    </div>
                    {task && (
                      <p className="text-muted-foreground text-xs">
                        Avanço atual: {formatQuantity(task.percent_complete ?? '0')}%{Number(task.quantity) > 0 ? ` · previsto ${formatQuantity(task.quantity!)} ${task.unit_code ?? ''}` : ''}
                      </p>
                    )}
                  </>
                )}
              </Row>
            )
          })}
          {activityPicker('executed')}
        </Block>

        <Block title="Atividades paralisadas">
          {activities('paralyzed').map(([a, i]) => (
            <Row key={i} action={remove('activities', i, a.description)}>
              <p className="text-sm font-medium break-words">{a.description}</p>
              <TextArea className="w-full" aria-label={`Motivo da paralisação — ${a.description}`} placeholder="Motivo da paralisação" maxLength={1000} value={a.reason} onChange={(e) => change('activities', i, { reason: e.target.value })} />
            </Row>
          ))}
          {activityPicker('paralyzed')}
        </Block>
      </div>

      <Block title="Materiais" onAdd={() => add('materials', newMaterial)} addLabel="Item digitado">
        {form.materials.map((m, i) => {
          const items = opts?.request_items ?? []
          const knownItem = items.some((r) => r.id === m.item_id)
          const suppliers = opts?.suppliers ?? []
          const knownSupplier = suppliers.some((s) => s.uuid === m.supplier?.uuid)
          return (
            <Row key={i} action={remove('materials', i, m.description || 'material')}>
              <div className="flex flex-wrap items-center gap-2">
                <SelectInput className="w-32" aria-label="Movimento do material" value={m.movement} onChange={(e) => change('materials', i, { movement: e.target.value as MaterialForm['movement'] })}>
                  <option value="used">Utilizado</option>
                  <option value="received">Recebido</option>
                </SelectInput>
                {m.resource_uuid ? (
                  <p className="min-w-40 flex-1 text-sm font-medium break-words">{m.description}</p>
                ) : (
                  <TextInput className="min-w-40 flex-1" aria-label="Descrição do material" placeholder="Material" maxLength={500} value={m.description} onChange={(e) => change('materials', i, { description: e.target.value })} />
                )}
                <TextInput className="w-32" inputMode="decimal" aria-label={`Quantidade — ${m.description || 'material'}`} placeholder="Quantidade" value={m.quantity} onChange={(e) => change('materials', i, { quantity: e.target.value })} />
                {m.resource_uuid ? (
                  <span className="text-muted-foreground w-16 text-sm">{m.unit_code}</span>
                ) : (
                  <TextInput className="w-20" aria-label="Unidade" placeholder="Unid." maxLength={20} value={m.unit_code} onChange={(e) => change('materials', i, { unit_code: e.target.value })} />
                )}
              </div>
              {m.movement === 'received' && (suppliers.length > 0 || items.length > 0 || m.supplier || m.item_id) && (
                <div className="grid gap-2 sm:grid-cols-2">
                  <SelectInput aria-label="Fornecedor" value={m.supplier?.uuid ?? ''} onChange={(e) => change('materials', i, { supplier: suppliers.find((s) => s.uuid === e.target.value) ?? null })}>
                    <option value="">Fornecedor (opcional)</option>
                    {m.supplier && !knownSupplier && <option value={m.supplier.uuid}>{m.supplier.name}</option>}
                    {suppliers.map((s) => <option key={s.uuid} value={s.uuid}>{s.name}</option>)}
                  </SelectInput>
                  <SelectInput
                    aria-label="Item de solicitação"
                    value={m.item_id ?? ''}
                    onChange={(e) => {
                      const item = items.find((r) => String(r.id) === e.target.value)
                      change('materials', i, {
                        item_id: item?.id ?? null,
                        item_code: item?.code ?? null,
                        // linha em branco aproveita o que foi pedido
                        ...(item && !m.resource_uuid && !m.description.trim() ? { description: item.description, unit_code: item.unit_code } : {}),
                      })
                    }}
                  >
                    <option value="">Solicitação atendida (opcional)</option>
                    {m.item_id !== null && !knownItem && <option value={m.item_id}>{m.item_code}</option>}
                    {items.map((r) => <option key={r.id} value={r.id}>{r.code} · {r.description} ({formatQuantity(r.quantity)} {r.unit_code})</option>)}
                  </SelectInput>
                </div>
              )}
            </Row>
          )
        })}
        {can('resources.view') && (
          <div className="px-4 py-2">
            {picking ? (
              <CatalogPicker chosen={new Set()} onPick={(r) => { add('materials', { ...newMaterial, resource_uuid: r.uuid, description: r.name, unit_code: r.unit?.code ?? 'UN' }); setPicking(false) }} />
            ) : (
              <Button type="button" variant="outline" onClick={() => setPicking(true)}>
                <Plus className="size-4" /> Do catálogo
              </Button>
            )}
          </div>
        )}
      </Block>

      <div className="grid items-start gap-4 lg:grid-cols-2">
        {noteList('occurrence', 'Ocorrências')}
        {noteList('comment', 'Comentários')}
      </div>

      <Block title="Visitas" onAdd={() => add('visits', { visitor_name: '', organization: '', purpose: '', arrived_at: '', left_at: '' })} addLabel="Visita">
        {form.visits.map((v, i) => (
          <Row key={i} action={remove('visits', i, v.visitor_name || 'visita')}>
            <div className="grid gap-2 sm:grid-cols-2">
              <TextInput aria-label="Nome de quem visitou" placeholder="Nome" maxLength={150} value={v.visitor_name} onChange={(e) => change('visits', i, { visitor_name: e.target.value })} />
              <TextInput aria-label="Empresa ou órgão" placeholder="Empresa ou órgão" maxLength={150} value={v.organization} onChange={(e) => change('visits', i, { organization: e.target.value })} />
            </div>
            <TextInput aria-label="Motivo da visita" placeholder="Motivo da visita" maxLength={300} value={v.purpose} onChange={(e) => change('visits', i, { purpose: e.target.value })} />
            <div className="flex items-center gap-2">
              <FormField label="Chegada" className="w-32">
                <TextInput type="time" value={v.arrived_at} onChange={(e) => change('visits', i, { arrived_at: e.target.value })} />
              </FormField>
              <FormField label="Saída" className="w-32">
                <TextInput type="time" value={v.left_at} onChange={(e) => change('visits', i, { left_at: e.target.value })} />
              </FormField>
            </div>
          </Row>
        ))}
      </Block>

      <Panel title="Observações gerais">
        <div className="p-4">
          <FormField label="Observações" hint="Opcional">
            <TextArea maxLength={5000} value={form.notes} onChange={(e) => patch('notes', e.target.value)} />
          </FormField>
        </div>
      </Panel>

      {(dirty || problems.length > 0) && (
        <SaveBar message={dirty ? 'Há alterações não salvas.' : ''} label="Salvar rascunho" saving={save.isPending} disabled={!dirty} onSave={submit}>
          {problems.length > 0 && (
            <Alert tone="danger" title="Revise antes de salvar" className="bg-card">
              <ul className="max-h-32 list-disc overflow-y-auto pl-4">
                {problems.map((p) => <li key={p}>{p}</li>)}
              </ul>
            </Alert>
          )}
        </SaveBar>
      )}

      <ConfirmDialog
        open={copying}
        title="Copiar do último RDO?"
        description="A mão de obra e os equipamentos lançados aqui são substituídos pelos do RDO anterior."
        confirmLabel="Copiar"
        onCancel={() => setCopying(false)}
        onConfirm={() => {
          setCopying(false)
          copy.mutate()
        }}
      />
      <ConfirmDialog
        open={blocker.state === 'blocked'}
        title="Sair sem salvar?"
        description="As alterações deste RDO serão perdidas."
        confirmLabel="Sair sem salvar"
        destructive
        onCancel={() => blocker.reset?.()}
        onConfirm={() => blocker.proceed?.()}
      />
    </div>
  )
}

function Block({ title, children, onAdd, addLabel }: { title: string; children: ReactNode; onAdd?: () => void; addLabel?: string }) {
  return (
    <Panel
      title={title}
      actions={
        onAdd && (
          <Button type="button" variant="outline" size="sm" onClick={onAdd}>
            <Plus className="size-4" /> {addLabel}
          </Button>
        )
      }
    >
      <div className="divide-y">{children}</div>
    </Panel>
  )
}

function Row({ children, action }: { children: ReactNode; action: ReactNode }) {
  return (
    <div className="flex items-start gap-2 px-4 py-2.5">
      <div className="flex min-w-0 flex-1 flex-col gap-2">{children}</div>
      {action}
    </div>
  )
}

/** Select que inclui uma linha a cada escolha e volta ao vazio. */
function Adder({ label, placeholder, empty, options, onPick }: { label: string; placeholder: string; empty: string; options: { value: string; label: string; disabled?: boolean }[]; onPick: (value: string) => void }) {
  if (options.length === 0) return <p className="text-muted-foreground px-4 py-2 text-xs">{empty}</p>
  return (
    <div className="px-4 py-2.5">
      <FormField label={label}>
        <SelectInput value="" onChange={(e) => e.target.value && onPick(e.target.value)}>
          <option value="">{placeholder}</option>
          {options.map((o) => <option key={o.value} value={o.value} disabled={o.disabled}>{o.label}</option>)}
        </SelectInput>
      </FormField>
    </div>
  )
}
