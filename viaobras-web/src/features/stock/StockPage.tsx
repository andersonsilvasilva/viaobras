import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ArrowLeftRight, Loader2, PackageMinus, Plus, SlidersHorizontal } from 'lucide-react'
import { useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { useToast } from '@/app/providers/ToastProvider'
import { Panel, TablePagination, TableToolbar } from '@/components/data-display/DataTable'
import { StatCard, StatusBadge } from '@/components/data-display/indicators'
import { Alert } from '@/components/feedback/Alert'
import { Modal } from '@/components/feedback/Modal'
import { EmptyState, ErrorState, LoadingState } from '@/components/feedback/states'
import { FormField, SearchInput, SelectInput, TextArea, TextInput } from '@/components/forms/fields'
import { PageHeader } from '@/components/layout/PageHeader'
import { Tabs } from '@/components/layout/Tabs'
import { Button } from '@/components/ui/button'
import { useAuth } from '@/features/auth/auth-context'
import { projectsApi } from '@/features/projects/api'
import type { Page } from '@/features/registry/api'
import { formatQuantity, parseQuantity } from '@/features/supplies/form'
import { getErrorMessage } from '@/lib/api-error'
import { http } from '@/lib/http'
import { formatDateOrDash } from '@/utils/format'
import { adjustmentStatusMeta, movementMeta, reasonLabel, stockApi, type AdjustmentReason, type Balance, type Warehouse } from './api'

const PER_PAGE = 50
const brl = (v: string) => Number(v).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' })
const dateTime = (iso: string) => new Date(iso).toLocaleString('pt-BR', { dateStyle: 'short', timeStyle: 'short' })
const TABS = [
  { id: 'saldos', label: 'Saldos' },
  { id: 'movimentacoes', label: 'Movimentações' },
  { id: 'ajustes', label: 'Ajustes' },
  { id: 'depositos', label: 'Depósitos' },
]
type Dialog = 'issue' | 'transfer' | 'adjust' | null

/** Menu Estoque: saldos por depósito, movimentações, ajustes com aprovação e depósitos. O material chega pelo recebimento do pedido. */
export function StockPage() {
  const { can } = useAuth()
  const [params, setParams] = useSearchParams()
  const tab = TABS.some((t) => t.id === params.get('aba')) ? (params.get('aba') as string) : 'saldos'
  const [dialog, setDialog] = useState<Dialog>(null)
  const summary = useQuery({ queryKey: ['stock', 'summary'], queryFn: () => stockApi.summary() })
  const warehouses = useQuery({ queryKey: ['stock', 'warehouses'], queryFn: () => stockApi.warehouses() })
  const manage = can('stock.manage')

  return (
    <>
      <PageHeader
        title="Estoque"
        description="Saldos por depósito. O material entra quando você recebe um pedido de compra, em Suprimentos."
        actions={
          manage ? (
            <div className="flex flex-wrap gap-2">
              <Button variant="outline" onClick={() => setDialog('issue')}><PackageMinus className="size-4" /> Saída para obra</Button>
              <Button variant="outline" onClick={() => setDialog('transfer')}><ArrowLeftRight className="size-4" /> Transferir</Button>
              <Button variant="outline" onClick={() => setDialog('adjust')}><SlidersHorizontal className="size-4" /> Ajustar</Button>
            </div>
          ) : undefined
        }
      />
      <div className="mb-4 grid gap-3 sm:grid-cols-2">
        <StatCard label="Abaixo do estoque mínimo" value={summary.data ? String(summary.data.below_minimum) : '—'} icon={PackageMinus} />
        {can('stock.adjust') && <StatCard label="Ajustes aguardando aprovação" value={summary.data ? String(summary.data.adjustments_pending) : '—'} icon={SlidersHorizontal} />}
      </div>
      <Tabs tabs={TABS} active={tab} label="Estoque" onChange={(id) => setParams(id === 'saldos' ? {} : { aba: id })}>
        {tab === 'saldos' && <Balances warehouses={warehouses.data ?? []} canManage={manage} />}
        {tab === 'movimentacoes' && <Movements warehouses={warehouses.data ?? []} />}
        {tab === 'ajustes' && <Adjustments />}
        {tab === 'depositos' && <Warehouses rows={warehouses.data} loading={warehouses.isPending} canManage={manage} />}
      </Tabs>
      {dialog === 'issue' && <IssueDialog warehouses={warehouses.data ?? []} onClose={() => setDialog(null)} />}
      {dialog === 'transfer' && <TransferDialog warehouses={warehouses.data ?? []} onClose={() => setDialog(null)} />}
      {dialog === 'adjust' && <AdjustDialog warehouses={warehouses.data ?? []} onClose={() => setDialog(null)} />}
    </>
  )
}

function useRefreshStock() {
  const client = useQueryClient()
  return () => client.invalidateQueries({ queryKey: ['stock'] })
}

// ------------------------------------------------------------------ saldos

function Balances({ warehouses, canManage }: { warehouses: Warehouse[]; canManage: boolean }) {
  const [warehouse, setWarehouse] = useState('')
  const [term, setTerm] = useState('')
  const [below, setBelow] = useState(false)
  const [page, setPage] = useState(1)
  const [minimum, setMinimum] = useState<Balance | null>(null)
  const query = useQuery({
    queryKey: ['stock', 'balances', warehouse, term, below, page],
    queryFn: () => stockApi.balances({ warehouse_uuid: warehouse || undefined, q: term || undefined, below_minimum: below ? 1 : undefined, page, per_page: PER_PAGE }),
    placeholderData: keepPreviousData,
  })
  const rows = query.data?.data ?? []

  return (
    <Panel>
      <TableToolbar>
        <SearchInput aria-label="Buscar material" placeholder="Buscar material…" value={term} onChange={(e) => { setTerm(e.target.value); setPage(1) }} />
        <FormField label="Depósito" className="w-full sm:w-64">
          <SelectInput value={warehouse} onChange={(e) => { setWarehouse(e.target.value); setPage(1) }}>
            <option value="">Todos</option>
            {warehouses.map((w) => <option key={w.uuid} value={w.uuid}>{w.name}</option>)}
          </SelectInput>
        </FormField>
        <label className="flex items-center gap-2 pb-2 text-sm">
          <input type="checkbox" checked={below} onChange={(e) => { setBelow(e.target.checked); setPage(1) }} /> Só abaixo do mínimo
        </label>
      </TableToolbar>
      {query.isPending ? <LoadingState /> : query.isError ? <ErrorState error={query.error} onRetry={() => query.refetch()} /> : rows.length === 0 ? (
        <EmptyState title="Nenhum material em estoque" description="Receba um pedido de compra emitido: o material do catálogo entra aqui sozinho." />
      ) : (
        <>
          <div className="overflow-x-auto">
            <table className="w-full min-w-max text-sm">
              <caption className="sr-only">Saldos de estoque</caption>
              <thead>
                <tr className="bg-muted/60 text-muted-foreground border-b text-left text-xs uppercase">
                  <th scope="col" className="px-3 py-2.5 font-medium">Material</th>
                  <th scope="col" className="px-3 py-2.5 font-medium">Depósito</th>
                  <th scope="col" className="px-3 py-2.5 text-right font-medium">Saldo</th>
                  <th scope="col" className="px-3 py-2.5 text-right font-medium">Mínimo</th>
                  <th scope="col" className="px-3 py-2.5 text-right font-medium">Custo médio</th>
                  <th scope="col" className="px-3 py-2.5 text-right font-medium">Valor</th>
                </tr>
              </thead>
              <tbody>
                {rows.map((b) => (
                  <tr key={`${b.warehouse.uuid}-${b.item.uuid}`} className="border-b last:border-0">
                    <td className="px-3 py-2.5 font-medium">{b.item.description}{b.below_minimum && <span className="ml-2"><StatusBadge tone="danger">Abaixo do mínimo</StatusBadge></span>}</td>
                    <td className="px-3 py-2.5">{b.warehouse.name}</td>
                    <td className="px-3 py-2.5 text-right tabular-nums">{formatQuantity(b.quantity)} {b.item.unit_code}</td>
                    <td className="px-3 py-2.5 text-right tabular-nums">
                      {canManage ? (
                        <button type="button" className="link-text" onClick={() => setMinimum(b)}>{b.item.min_stock === null ? 'definir' : formatQuantity(b.item.min_stock)}</button>
                      ) : b.item.min_stock === null ? '—' : formatQuantity(b.item.min_stock)}
                    </td>
                    <td className="px-3 py-2.5 text-right tabular-nums">{brl(b.average_cost)}</td>
                    <td className="px-3 py-2.5 text-right font-medium tabular-nums">{brl(b.total_value)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          <TablePagination page={query.data.meta.current_page} totalPages={query.data.meta.last_page} total={query.data.meta.total} pageSize={PER_PAGE} onPageChange={setPage} />
        </>
      )}
      {minimum && <MinimumDialog balance={minimum} onClose={() => setMinimum(null)} />}
    </Panel>
  )
}

function MinimumDialog({ balance, onClose }: { balance: Balance; onClose: () => void }) {
  const refresh = useRefreshStock()
  const [value, setValue] = useState(balance.item.min_stock === null ? '' : String(Number(balance.item.min_stock)).replace('.', ','))
  const parsed = value.trim() === '' ? null : parseQuantity(value, true)
  const save = useMutation({
    mutationFn: () => stockApi.setMinimum(balance.item.uuid, parsed),
    onSuccess: () => { refresh(); onClose() },
  })
  return (
    <Modal open onClose={onClose} title={`Estoque mínimo — ${balance.item.description}`} description="Abaixo deste saldo o material aparece em destaque. Em branco = sem mínimo." size="md"
      footer={<><Button variant="outline" onClick={onClose}>Voltar</Button><Button disabled={(value.trim() !== '' && parsed === null) || save.isPending} onClick={() => save.mutate()}>Salvar</Button></>}>
      <div className="flex flex-col gap-3">
        {save.isError && <Alert tone="danger" title="Não foi possível salvar">{getErrorMessage(save.error)}</Alert>}
        <FormField label={`Mínimo (${balance.item.unit_code})`}><TextInput inputMode="decimal" value={value} onChange={(e) => setValue(e.target.value)} /></FormField>
      </div>
    </Modal>
  )
}

// ------------------------------------------------------------------ movimentações

function Movements({ warehouses }: { warehouses: Warehouse[] }) {
  const [warehouse, setWarehouse] = useState('')
  const [page, setPage] = useState(1)
  const query = useQuery({
    queryKey: ['stock', 'movements', warehouse, page],
    queryFn: () => stockApi.movements({ warehouse_uuid: warehouse || undefined, page, per_page: PER_PAGE }),
    placeholderData: keepPreviousData,
  })
  const rows = query.data?.data ?? []
  return (
    <Panel>
      <TableToolbar>
        <FormField label="Depósito" className="w-full sm:w-64">
          <SelectInput value={warehouse} onChange={(e) => { setWarehouse(e.target.value); setPage(1) }}>
            <option value="">Todos</option>
            {warehouses.map((w) => <option key={w.uuid} value={w.uuid}>{w.name}</option>)}
          </SelectInput>
        </FormField>
      </TableToolbar>
      {query.isPending ? <LoadingState /> : query.isError ? <ErrorState error={query.error} onRetry={() => query.refetch()} /> : rows.length === 0 ? (
        <EmptyState title="Nenhuma movimentação ainda" description="Recebimentos, saídas, transferências e ajustes aparecem aqui." />
      ) : (
        <>
          <ul className="divide-y">
            {rows.map((m) => (
              <li key={m.id} className="px-4 py-3 text-sm">
                <div className="flex flex-wrap items-center gap-2">
                  <StatusBadge tone={movementMeta[m.kind].tone}>{movementMeta[m.kind].label}</StatusBadge>
                  <span className="font-medium">{m.warehouse.name}</span>
                  <span className="text-muted-foreground text-xs">{formatDateOrDash(m.occurred_on)} · {m.by?.name ?? '—'} · {dateTime(m.created_at)}</span>
                </div>
                <ul className="mt-1.5">
                  {m.items.map((i, n) => (
                    <li key={n} className="flex gap-2 tabular-nums">
                      <span className={Number(i.quantity) < 0 ? 'text-destructive' : 'text-success'}>{Number(i.quantity) > 0 ? '+' : ''}{formatQuantity(i.quantity)} {i.unit_code}</span>
                      <span>{i.description}</span>
                    </li>
                  ))}
                </ul>
                {(m.withdrawn_by || m.project || m.notes) && (
                  <p className="text-muted-foreground mt-1 text-xs">
                    {m.withdrawn_by && <>Retirado por {m.withdrawn_by}. </>}{m.project && <>Obra {m.project.name}. </>}{m.notes}
                  </p>
                )}
              </li>
            ))}
          </ul>
          <TablePagination page={query.data.meta.current_page} totalPages={query.data.meta.last_page} total={query.data.meta.total} pageSize={PER_PAGE} onPageChange={setPage} />
        </>
      )}
    </Panel>
  )
}

// ------------------------------------------------------------------ ajustes

function Adjustments() {
  const { notify } = useToast()
  const refresh = useRefreshStock()
  const [page, setPage] = useState(1)
  const [deciding, setDeciding] = useState<{ uuid: string; approve: boolean } | null>(null)
  const [note, setNote] = useState('')
  const query = useQuery({ queryKey: ['stock', 'adjustments', page], queryFn: () => stockApi.adjustments({ page, per_page: PER_PAGE }), placeholderData: keepPreviousData })
  const decide = useMutation({
    mutationFn: () => stockApi.decide(deciding!.uuid, deciding!.approve, note.trim()),
    onSuccess: () => { notify('success', deciding!.approve ? 'Ajuste aprovado e aplicado.' : 'Ajuste recusado.'); setDeciding(null); setNote(''); refresh() },
  })
  const rows = query.data?.data ?? []
  return (
    <Panel>
      {query.isPending ? <LoadingState /> : query.isError ? <ErrorState error={query.error} onRetry={() => query.refetch()} /> : rows.length === 0 ? (
        <EmptyState title="Nenhum ajuste" description="Contagem, perda, avaria ou correção entram aqui, sempre com motivo." />
      ) : (
        <>
          <ul className="divide-y">
            {rows.map((a) => (
              <li key={a.uuid} className="flex flex-wrap items-start gap-3 px-4 py-3 text-sm">
                <div className="min-w-60 flex-1">
                  <p className="font-medium">{a.code} · {a.item.description} <span className="text-muted-foreground font-normal">({a.warehouse.name})</span></p>
                  <p className="tabular-nums">{reasonLabel[a.reason]}: {Number(a.delta) > 0 ? '+' : ''}{formatQuantity(a.delta)} {a.item.unit_code}{a.counted_quantity !== null && <span className="text-muted-foreground"> (contado {formatQuantity(a.counted_quantity)})</span>}</p>
                  <p className="text-muted-foreground mt-1 whitespace-pre-line">{a.notes}</p>
                  <p className="text-muted-foreground text-xs">{a.created_by?.name ?? '—'} · {dateTime(a.created_at)}{a.decided_by && ` · decidido por ${a.decided_by.name}`}</p>
                  {a.decision_note && <p className="mt-1 text-xs">{a.decision_note}</p>}
                </div>
                <div className="flex flex-col items-end gap-2">
                  <div className="flex gap-1.5">
                    <StatusBadge tone={adjustmentStatusMeta[a.status].tone}>{adjustmentStatusMeta[a.status].label}</StatusBadge>
                    {a.approved_by_creator && <StatusBadge tone="warning">Aprovado por quem pediu</StatusBadge>}
                  </div>
                  {a.can_decide && (
                    <div className="flex gap-2">
                      <Button size="sm" onClick={() => setDeciding({ uuid: a.uuid, approve: true })}>Aprovar</Button>
                      <Button size="sm" variant="outline" onClick={() => setDeciding({ uuid: a.uuid, approve: false })}>Recusar</Button>
                    </div>
                  )}
                </div>
              </li>
            ))}
          </ul>
          <TablePagination page={query.data.meta.current_page} totalPages={query.data.meta.last_page} total={query.data.meta.total} pageSize={PER_PAGE} onPageChange={setPage} />
        </>
      )}
      {deciding && (
        <Modal open onClose={() => setDeciding(null)} title={deciding.approve ? 'Aprovar ajuste' : 'Recusar ajuste'} size="md"
          description={deciding.approve ? 'O estoque é alterado agora.' : 'O estoque não muda. Explique o motivo.'}
          footer={<><Button variant="outline" onClick={() => setDeciding(null)}>Voltar</Button>
            <Button variant={deciding.approve ? 'default' : 'destructive'} disabled={(!deciding.approve && note.trim() === '') || decide.isPending} onClick={() => decide.mutate()}>
              {decide.isPending && <Loader2 className="size-4 animate-spin" />} {deciding.approve ? 'Aprovar' : 'Recusar'}</Button></>}>
          <div className="flex flex-col gap-3">
            {decide.isError && <Alert tone="danger" title="Não foi possível concluir">{getErrorMessage(decide.error)}</Alert>}
            <FormField label={deciding.approve ? 'Observação' : 'Motivo'} required={!deciding.approve}><TextArea maxLength={1000} value={note} onChange={(e) => setNote(e.target.value)} /></FormField>
          </div>
        </Modal>
      )}
    </Panel>
  )
}

// ------------------------------------------------------------------ depósitos

function Warehouses({ rows, loading, canManage }: { rows: Warehouse[] | undefined; loading: boolean; canManage: boolean }) {
  const refresh = useRefreshStock()
  const [creating, setCreating] = useState(false)
  const toggle = useMutation({
    mutationFn: (w: Warehouse) => stockApi.updateWarehouse(w.uuid, { status: w.status === 'active' ? 'inactive' : 'active' }),
    onSuccess: refresh,
  })
  return (
    <Panel
      title="Depósitos"
      actions={canManage ? <Button size="sm" onClick={() => setCreating(true)}><Plus className="size-4" /> Novo depósito</Button> : undefined}
    >
      {loading ? <LoadingState /> : (
        <ul className="divide-y">
          {(rows ?? []).map((w) => (
            <li key={w.uuid} className="flex flex-wrap items-center gap-3 px-4 py-2.5 text-sm">
              <span className="font-medium">{w.name}</span>
              <span className="text-muted-foreground text-xs">{w.code}{w.project ? ` · obra ${w.project.name}` : ' · da empresa'}</span>
              {w.automatic && <StatusBadge tone="primary">Automático</StatusBadge>}
              {w.status === 'inactive' && <StatusBadge tone="neutral">Inativo</StatusBadge>}
              {w.abilities.manage && (
                <Button size="sm" variant="ghost" className="ml-auto" disabled={toggle.isPending} onClick={() => toggle.mutate(w)}>{w.status === 'active' ? 'Inativar' : 'Reativar'}</Button>
              )}
            </li>
          ))}
          {(rows ?? []).length === 0 && <li className="text-muted-foreground p-4 text-sm">Nenhum depósito ainda. O almoxarifado de cada obra é criado no primeiro recebimento.</li>}
        </ul>
      )}
      {creating && <WarehouseDialog onClose={() => setCreating(false)} />}
    </Panel>
  )
}

function WarehouseDialog({ onClose }: { onClose: () => void }) {
  const refresh = useRefreshStock()
  const [name, setName] = useState('')
  const [project, setProject] = useState('')
  const [company, setCompany] = useState('')
  const projects = useQuery({ queryKey: ['projects', 'options', 'stock'], queryFn: () => projectsApi.list({ per_page: 100 }) })
  const companies = useQuery({ queryKey: ['companies', 'options', 'stock'], queryFn: () => http<Page<{ uuid: string; legal_name: string }>>('/companies', { query: { per_page: 100 } }) })
  const save = useMutation({
    mutationFn: () => stockApi.createWarehouse({ name: name.trim(), project_uuid: project || null, company_uuid: project ? undefined : company }),
    onSuccess: () => { refresh(); onClose() },
  })
  return (
    <Modal open onClose={onClose} title="Novo depósito" description="Um depósito extra, além do almoxarifado automático de cada obra." size="md"
      footer={<><Button variant="outline" onClick={onClose}>Voltar</Button><Button disabled={name.trim() === '' || (!project && !company) || save.isPending} onClick={() => save.mutate()}>Criar depósito</Button></>}>
      <div className="flex flex-col gap-4">
        {save.isError && <Alert tone="danger" title="Não foi possível criar">{getErrorMessage(save.error)}</Alert>}
        <FormField label="Nome" required><TextInput maxLength={150} value={name} onChange={(e) => setName(e.target.value)} /></FormField>
        <FormField label="Obra" hint="Opcional. Sem obra, o depósito é da empresa e serve a todas.">
          <SelectInput value={project} onChange={(e) => setProject(e.target.value)}>
            <option value="">Sem obra (da empresa)</option>
            {(projects.data?.data ?? []).map((p) => <option key={p.uuid} value={p.uuid}>{p.code} — {p.name}</option>)}
          </SelectInput>
        </FormField>
        {!project && (
          <FormField label="Empresa" required>
            <SelectInput value={company} onChange={(e) => setCompany(e.target.value)}>
              <option value="">Selecione</option>
              {(companies.data?.data ?? []).map((c) => <option key={c.uuid} value={c.uuid}>{c.legal_name}</option>)}
            </SelectInput>
          </FormField>
        )}
      </div>
    </Modal>
  )
}

// ------------------------------------------------------------------ saída, transferência e ajuste

/** Itens com saldo num depósito (para escolher o que sai, transfere ou ajusta). */
function useItems(warehouse: string) {
  return useQuery({
    queryKey: ['stock', 'balances', 'options', warehouse],
    queryFn: () => stockApi.balances({ warehouse_uuid: warehouse, per_page: 200 }),
    enabled: warehouse !== '',
  })
}

function WarehouseSelect({ label, value, onChange, warehouses }: { label: string; value: string; onChange: (v: string) => void; warehouses: Warehouse[] }) {
  return (
    <FormField label={label} required>
      <SelectInput value={value} onChange={(e) => onChange(e.target.value)}>
        <option value="">Selecione</option>
        {warehouses.filter((w) => w.status === 'active' && w.abilities.manage).map((w) => <option key={w.uuid} value={w.uuid}>{w.name}</option>)}
      </SelectInput>
    </FormField>
  )
}

function ItemSelect({ label, value, onChange, options }: { label: string; value: string; onChange: (v: string) => void; options: Page<Balance> | undefined }) {
  return (
    <FormField label={label} required>
      <SelectInput value={value} onChange={(e) => onChange(e.target.value)}>
        <option value="">Selecione</option>
        {(options?.data ?? []).map((b) => <option key={b.item.uuid} value={b.item.uuid}>{b.item.description} — saldo {formatQuantity(b.quantity)} {b.item.unit_code}</option>)}
      </SelectInput>
    </FormField>
  )
}

function IssueDialog({ warehouses, onClose }: { warehouses: Warehouse[]; onClose: () => void }) {
  const { notify } = useToast()
  const refresh = useRefreshStock()
  const [warehouse, setWarehouse] = useState('')
  const [item, setItem] = useState('')
  const [quantity, setQuantity] = useState('')
  const [by, setBy] = useState('')
  const [project, setProject] = useState('')
  const [notes, setNotes] = useState('')
  const items = useItems(warehouse)
  const projects = useQuery({ queryKey: ['projects', 'options', 'stock'], queryFn: () => projectsApi.list({ per_page: 100 }) })
  const q = parseQuantity(quantity)
  const save = useMutation({
    mutationFn: () => stockApi.issue({ warehouse_uuid: warehouse, withdrawn_by: by.trim(), project_uuid: project || null, notes: notes.trim() || null, lines: [{ item_uuid: item, quantity: q }] }),
    onSuccess: () => { notify('success', 'Saída registrada.'); refresh(); onClose() },
  })
  return (
    <Modal open onClose={onClose} title="Saída para a obra" description="Material que sai do depósito para ser usado. O saldo não pode ficar negativo." size="md"
      footer={<><Button variant="outline" onClick={onClose}>Voltar</Button><Button disabled={!warehouse || !item || q === null || by.trim() === '' || save.isPending} onClick={() => save.mutate()}>Registrar saída</Button></>}>
      <div className="flex flex-col gap-4">
        {save.isError && <Alert tone="danger" title="Não foi possível registrar">{getErrorMessage(save.error)}</Alert>}
        <WarehouseSelect label="Depósito" value={warehouse} onChange={(v) => { setWarehouse(v); setItem('') }} warehouses={warehouses} />
        <ItemSelect label="Material" value={item} onChange={setItem} options={items.data} />
        <div className="grid gap-4 sm:grid-cols-2">
          <FormField label="Quantidade" required><TextInput inputMode="decimal" value={quantity} onChange={(e) => setQuantity(e.target.value)} /></FormField>
          <FormField label="Quem retirou" required><TextInput maxLength={150} value={by} onChange={(e) => setBy(e.target.value)} /></FormField>
        </div>
        <FormField label="Obra" hint="Opcional.">
          <SelectInput value={project} onChange={(e) => setProject(e.target.value)}>
            <option value="">—</option>
            {(projects.data?.data ?? []).map((p) => <option key={p.uuid} value={p.uuid}>{p.code} — {p.name}</option>)}
          </SelectInput>
        </FormField>
        <FormField label="Observação" hint="Opcional."><TextArea maxLength={1000} value={notes} onChange={(e) => setNotes(e.target.value)} /></FormField>
      </div>
    </Modal>
  )
}

function TransferDialog({ warehouses, onClose }: { warehouses: Warehouse[]; onClose: () => void }) {
  const { notify } = useToast()
  const refresh = useRefreshStock()
  const [from, setFrom] = useState('')
  const [to, setTo] = useState('')
  const [item, setItem] = useState('')
  const [quantity, setQuantity] = useState('')
  const items = useItems(from)
  const q = parseQuantity(quantity)
  const save = useMutation({
    mutationFn: () => stockApi.transfer({ from_uuid: from, to_uuid: to, lines: [{ item_uuid: item, quantity: q }] }),
    onSuccess: () => { notify('success', 'Transferência registrada.'); refresh(); onClose() },
  })
  return (
    <Modal open onClose={onClose} title="Transferir entre depósitos" description="Os dois depósitos precisam ser da mesma empresa." size="md"
      footer={<><Button variant="outline" onClick={onClose}>Voltar</Button><Button disabled={!from || !to || !item || q === null || save.isPending} onClick={() => save.mutate()}>Transferir</Button></>}>
      <div className="flex flex-col gap-4">
        {save.isError && <Alert tone="danger" title="Não foi possível transferir">{getErrorMessage(save.error)}</Alert>}
        <WarehouseSelect label="Sai de" value={from} onChange={(v) => { setFrom(v); setItem('') }} warehouses={warehouses} />
        <WarehouseSelect label="Vai para" value={to} onChange={setTo} warehouses={warehouses.filter((w) => w.uuid !== from)} />
        <ItemSelect label="Material" value={item} onChange={setItem} options={items.data} />
        <FormField label="Quantidade" required><TextInput inputMode="decimal" value={quantity} onChange={(e) => setQuantity(e.target.value)} /></FormField>
      </div>
    </Modal>
  )
}

function AdjustDialog({ warehouses, onClose }: { warehouses: Warehouse[]; onClose: () => void }) {
  const { notify } = useToast()
  const refresh = useRefreshStock()
  const [warehouse, setWarehouse] = useState('')
  const [item, setItem] = useState('')
  const [reason, setReason] = useState<AdjustmentReason>('count')
  const [value, setValue] = useState('')
  const [notes, setNotes] = useState('')
  const items = useItems(warehouse)
  const counting = reason === 'count'
  const parsed = counting ? parseQuantity(value, true) : /^-?\d{1,11}([.,]\d{1,4})?$/.test(value.trim()) ? value.trim().replace(',', '.') : null
  const save = useMutation({
    mutationFn: () => stockApi.adjust({ warehouse_uuid: warehouse, item_uuid: item, reason, notes: notes.trim(), ...(counting ? { counted_quantity: parsed } : { delta: parsed }) }),
    onSuccess: (a) => { notify('success', a.status === 'pending' ? 'Ajuste enviado para aprovação.' : 'Ajuste aplicado.'); refresh(); onClose() },
  })
  return (
    <Modal open onClose={onClose} title="Ajustar estoque" description="Contagem, perda, avaria ou correção — sempre com motivo. Perda, avaria e diferença para menos esperam aprovação." size="md"
      footer={<><Button variant="outline" onClick={onClose}>Voltar</Button><Button disabled={!warehouse || !item || parsed === null || notes.trim() === '' || save.isPending} onClick={() => save.mutate()}>Registrar ajuste</Button></>}>
      <div className="flex flex-col gap-4">
        {save.isError && <Alert tone="danger" title="Não foi possível registrar">{getErrorMessage(save.error)}</Alert>}
        <WarehouseSelect label="Depósito" value={warehouse} onChange={(v) => { setWarehouse(v); setItem('') }} warehouses={warehouses} />
        <ItemSelect label="Material" value={item} onChange={setItem} options={items.data} />
        <div className="grid gap-4 sm:grid-cols-2">
          <FormField label="Motivo" required>
            <SelectInput value={reason} onChange={(e) => { setReason(e.target.value as AdjustmentReason); setValue('') }}>
              {Object.entries(reasonLabel).map(([k, label]) => <option key={k} value={k}>{label}</option>)}
            </SelectInput>
          </FormField>
          <FormField label={counting ? 'Quantidade contada' : 'Diferença (use − para diminuir)'} required>
            <TextInput inputMode="decimal" value={value} onChange={(e) => setValue(e.target.value)} />
          </FormField>
        </div>
        <FormField label="Explicação" required><TextArea maxLength={1000} value={notes} onChange={(e) => setNotes(e.target.value)} /></FormField>
      </div>
    </Modal>
  )
}
