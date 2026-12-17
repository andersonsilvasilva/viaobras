import { keepPreviousData, useQuery, useQueryClient } from '@tanstack/react-query'
import { BookOpen, CheckCircle2, Download, Pencil, Plus, Shuffle, SlidersHorizontal, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { Panel, TablePagination, TableToolbar } from '@/components/data-display/DataTable'
import { QueryBoundary } from '@/components/feedback/QueryBoundary'
import { EmptyState } from '@/components/feedback/states'
import { FormField, SearchInput, SelectInput, TextInput } from '@/components/forms/fields'
import { Button } from '@/components/ui/button'
import { Tabs } from '@/components/layout/Tabs'
import { useAuth } from '@/features/auth/auth-context'
import { toCsv } from '@/features/hr/api'
import { download } from '@/features/hr/download'
import { PaymentView } from '@/features/hr/PaymentsPage'
import { formatDateOrDash } from '@/utils/format'
import { financeApi, methodLabels, statusMeta, type Direction, type Entry, type EntryGroup, type EntryTotals } from './api'
import { money } from './form'
import { TitleDetailModal } from './TitleDetailModal'
import { TitleFormModal } from './TitleFormModal'
import { categoryTree } from './categories'

const PER_PAGE = 25
const EMPTY = { q: '', direction: '', status: '', company_uuid: '', customer_uuid: '', account_uuid: '', method: '' }
const DATE_BY = [
  { id: 'confirmation', label: 'Confirmação' },
  { id: 'due', label: 'Vencimento' },
  { id: 'competence', label: 'Competência' },
]
const currentYear = () => {
  const year = new Date().getFullYear()
  return { from: `${year}-01-01`, to: `${year}-12-31` }
}

/** A bolinha diz o tipo (vermelha = despesa, verde = receita); a situação vai escrita junto da data. */
const kindLabel = (t: Entry) => (t.direction === 'payables' ? 'Despesa' : 'Receita')
const dot = (t: Entry) => (t.status === 'canceled' ? 'bg-muted-foreground' : t.direction === 'payables' ? 'bg-destructive' : 'bg-success')
const situation = (t: Entry) => (t.overdue ? 'Vencido' : t.status === 'open' ? 'A vencer' : t.status === 'paid' ? 'Confirmado' : statusMeta[t.status].label)

/** Receitas menos despesas: valor com sinal, vermelho quando negativo. */
function Signed({ value, strong }: { value: number; strong?: boolean }) {
  return (
    <span className={`tabular-nums whitespace-nowrap ${strong ? 'font-semibold' : ''} ${value < 0 ? 'text-destructive' : value > 0 ? 'text-success' : ''}`}>
      {value < 0 ? '-' : ''}
      {money(Math.abs(value).toFixed(2))}
    </span>
  )
}

/** A pagar e a receber juntos, com filtros e os totais do que foi filtrado. */
export function EntriesTab() {
  const { can } = useAuth()
  const [filters, setFilters] = useState(EMPTY)
  const [period, setPeriod] = useState(currentYear)
  const [dateBy, setDateBy] = useState('due')
  const [view, setView] = useState('lancamentos')
  const [creating, setCreating] = useState<Direction | null>(null)
  const [exporting, setExporting] = useState(false)
  const [hrPayment, setHrPayment] = useState<string | null>(null)
  const [categories, setCategories] = useState<string[]>([])
  const [projects, setProjects] = useState<string[]>([])
  const [centers, setCenters] = useState<string[]>([])
  const [showInactive, setShowInactive] = useState(false)
  const [open, setOpen] = useState(false)
  const [page, setPage] = useState(1)
  const [opened, setOpened] = useState<{ direction: Direction; uuid: string; initial?: 'settle' | 'edit' | 'cancel' } | null>(null)
  const options = useQuery({ queryKey: ['finance', 'options'], queryFn: financeApi.options })
  const registeredCategories = useQuery({ queryKey: ['finance', 'categories'], queryFn: financeApi.categories })
  const accounts = useQuery({ queryKey: ['finance', 'accounts'], queryFn: financeApi.accounts })
  const costCenters = useQuery({ queryKey: ['finance', 'cost-centers'], queryFn: financeApi.costCenters })
  const params = { ...filters, ...period, date_by: dateBy, category_uuids: categories.join(','), project_uuids: projects.join(','), cost_center_uuids: centers.join(',') }
  const query = useQuery({
    queryKey: ['finance', 'entries', params, page],
    queryFn: () => financeApi.entries({ ...params, page, per_page: PER_PAGE }),
    placeholderData: keepPreviousData,
  })
  const set = (key: keyof typeof EMPTY) => (e: { target: { value: string } }) => {
    setFilters((f) => ({ ...f, [key]: e.target.value }))
    setPage(1)
  }
  const pick = (change: (list: string[]) => void) => (list: string[]) => {
    change(list)
    setPage(1)
  }
  const clear = () => {
    setFilters(EMPTY)
    setCategories([])
    setProjects([])
    setPeriod(currentYear())
    setDateBy('due')
    setPage(1)
  }
  const client = useQueryClient()
  const saved = () => {
    setCreating(null)
    void client.invalidateQueries({ queryKey: ['finance'] })
    void client.invalidateQueries({ queryKey: ['overview'] })
  }
  const exportCsv = async () => {
    setExporting(true)
    try {
      const rows: Entry[] = []
      for (let current = 1, last = 1; current <= last; current++) {
        const result = await financeApi.entries({ ...params, page: current, per_page: 100 })
        rows.push(...result.data)
        last = result.meta.last_page
      }
      download('lancamentos.csv', toCsv(
        ['Data', 'Descrição', 'Favorecido', 'Categoria', 'Obra', 'Situação', 'Valor', 'Saldo'],
        rows.map((t) => [formatDateOrDash(t.entry_date), t.description, t.party?.name ?? '', t.category?.name ?? '', t.project?.name ?? '', situation(t), `${t.direction === 'payables' ? '-' : ''}${t.amount}`, t.running_balance]),
      ))
    } finally {
      setExporting(false)
    }
  }
  const active = Object.values(filters).filter(Boolean).length + (categories.length > 0 ? 1 : 0) + (projects.length > 0 ? 1 : 0)

  return (
    <div className="flex flex-col gap-4">
      <Panel>
        <TableToolbar>
          <SearchInput aria-label="Buscar por descrição ou documento" placeholder="Descrição ou documento (NF)" value={filters.q} onChange={set('q')} className="w-full sm:w-60" />
          <Button variant="outline" aria-expanded={open} onClick={() => setOpen((v) => !v)}>
            <SlidersHorizontal className="size-4" /> Filtro{active > 0 ? ` (${active})` : ''}
          </Button>
          <Button variant="ghost" onClick={clear}>Limpar filtros</Button>
          <div className="flex" role="group" aria-label="Data considerada">
            {DATE_BY.map((d) => (
              <Button key={d.id} variant={dateBy === d.id ? 'default' : 'outline'} aria-pressed={dateBy === d.id} className="rounded-none first:rounded-l-lg last:rounded-r-lg" onClick={() => { setDateBy(d.id); setPage(1) }}>
                {d.label}
              </Button>
            ))}
          </div>
          <TextInput type="date" aria-label="Período de" value={period.from} onChange={(e) => { setPeriod((p) => ({ ...p, from: e.target.value })); setPage(1) }} className="w-40" />
          <TextInput type="date" aria-label="Período até" value={period.to} onChange={(e) => { setPeriod((p) => ({ ...p, to: e.target.value })); setPage(1) }} className="w-40" />
          <span className="flex flex-wrap gap-2 sm:ml-auto">
            <Button variant="outline" disabled={exporting} onClick={() => void exportCsv()}><Download className="size-4" /> Exportar</Button>
            {can('finance.manage') && (
              <>
                <Button variant="outline" onClick={() => setCreating('receivables')}><Plus className="size-4" /> Receita</Button>
                <Button onClick={() => setCreating('payables')}><Plus className="size-4" /> Despesa</Button>
              </>
            )}
          </span>
        </TableToolbar>

        {open && (
          <div className="grid gap-3 border-b p-4 sm:grid-cols-2 xl:grid-cols-4">
            <FormField label="Tipo">
              <SelectInput value={filters.direction} onChange={set('direction')}>
                <option value="">Receitas e despesas</option>
                <option value="receivables">Receitas (a receber)</option>
                <option value="payables">Despesas (a pagar)</option>
              </SelectInput>
            </FormField>
            <FormField label="Situação">
              <SelectInput value={filters.status} onChange={set('status')}>
                <option value="">Todas, menos canceladas</option>
                <option value="unsettled">Em aberto</option>
                <option value="overdue">Vencidos</option>
                <option value="paid">Quitados</option>
                <option value="canceled">Cancelados</option>
              </SelectInput>
            </FormField>
            <FormField label="Empresa">
              <SelectInput value={filters.company_uuid} onChange={set('company_uuid')}>
                <option value="">Todas</option>
                {options.data?.companies.map((c) => <option key={c.uuid} value={c.uuid}>{c.name}</option>)}
              </SelectInput>
            </FormField>
            <FormField label="Cliente">
              <SelectInput value={filters.customer_uuid} onChange={set('customer_uuid')}>
                <option value="">Todos</option>
                {options.data?.customers.map((c) => <option key={c.uuid} value={c.uuid}>{c.name}</option>)}
              </SelectInput>
            </FormField>
            <FormField label="Conta bancária">
              <SelectInput value={filters.account_uuid} onChange={set('account_uuid')}>
                <option value="">Todas</option>
                {accounts.data?.map((a) => <option key={a.uuid} value={a.uuid}>{a.name}</option>)}
              </SelectInput>
            </FormField>
            <FormField label="Forma de pagamento">
              <SelectInput value={filters.method} onChange={set('method')}>
                <option value="">Todas</option>
                {Object.entries(methodLabels).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
              </SelectInput>
            </FormField>
            <CheckList
              legend="Categorias"
              className="sm:col-span-2"
              items={[
                { value: 'none', label: 'Sem categoria' },
                ...categoryTree(registeredCategories.data ?? [])
                  .filter((c) => showInactive || c.status === 'active' || categories.includes(c.uuid))
                  .map((c) => ({ value: c.uuid, label: `${c.path}${c.kind === 'income' ? ' (receita)' : ''}` })),
              ]}
              selected={categories}
              onChange={pick(setCategories)}
            >
              <label className="text-muted-foreground flex items-center gap-2 text-xs">
                <input type="checkbox" className="accent-(--primary) size-4" checked={showInactive} onChange={(e) => setShowInactive(e.target.checked)} />
                Mostrar categorias inativas
              </label>
            </CheckList>
            <CheckList
              legend="Centro de custo (rateio)"
              className="sm:col-span-2"
              items={[{ value: 'none', label: 'Sem centro de custo' }, ...(costCenters.data ?? []).map((c) => ({ value: c.uuid, label: `${c.code} · ${c.name}` }))]}
              selected={centers}
              onChange={pick(setCenters)}
            />
            <CheckList
              legend="Centro de custo (obra)"
              className="sm:col-span-2"
              items={[{ value: 'none', label: 'Sem obra' }, ...(options.data?.projects ?? []).map((p) => ({ value: p.uuid, label: `${p.code} · ${p.name}` }))]}
              selected={projects}
              onChange={pick(setProjects)}
            />
          </div>
        )}

      </Panel>

      <Tabs tabs={[{ id: 'lancamentos', label: 'Lançamentos' }, { id: 'centros', label: 'Centro de custos' }]} active={view} onChange={setView} label="Visões dos lançamentos">
        <QueryBoundary query={query}>
          {(result) =>
            view === 'centros' ? (
              <div className="grid gap-4 lg:grid-cols-2">
                <Groups title="Por categoria" rows={result.by_category} />
                <Groups title="Por centro de custo (obra)" rows={result.by_project} />
                <Groups title="Por centro de custo (rateio)" rows={result.by_cost_center} />
              </div>
            ) : (
              <Panel>
                <p className="text-muted-foreground flex flex-wrap gap-4 border-b px-4 py-2 text-xs">
                  {[['bg-destructive', 'Despesa'], ['bg-success', 'Receita']].map(([color, label]) => (
                    <span key={label} className="flex items-center gap-1.5"><span className={`size-2.5 rounded-full ${color}`} aria-hidden /> {label}</span>
                  ))}
                </p>
                <div className="overflow-x-auto">
                  <table className="w-full text-sm">
                    <thead className="bg-muted">
                      <tr className="text-left">
                        <th scope="col" className="w-8 px-3 py-2"><span className="sr-only">Situação</span></th>
                        <th scope="col" className="px-3 py-2 font-semibold">{DATE_BY.find((d) => d.id === dateBy)?.label}</th>
                        <th scope="col" className="px-3 py-2 font-semibold">Descrição</th>
                        <th scope="col" className="px-3 py-2 text-right font-semibold">Valor</th>
                        <th scope="col" className="px-3 py-2 text-right font-semibold">Saldo</th>
                        <th scope="col" className="px-3 py-2"><span className="sr-only">Ações</span></th>
                      </tr>
                    </thead>
                    <tbody>
                      {result.meta.current_page === 1 && (
                        <tr className="border-b">
                          <td />
                          <td className="px-3 py-2 whitespace-nowrap">{formatDateOrDash(dayBefore(period.from))}</td>
                          <td className="px-3 py-2">Saldo anterior</td>
                          <td />
                          <td className="px-3 py-2 text-right"><Signed value={Number(result.previous_balance)} /></td>
                          <td />
                        </tr>
                      )}
                      {result.data.map((t) => {
                        const signed = (t.direction === 'payables' ? -1 : 1) * Number(t.amount)
                        const open = (initial?: 'settle' | 'edit' | 'cancel') => setOpened({ direction: t.direction, uuid: t.uuid, initial })
                        const manage = can('finance.manage') && !t.from_hr && t.status !== 'canceled'
                        return (
                          <tr key={t.uuid} className="hover:bg-primary-soft/50 border-b last:border-0">
                            <td className="px-3 py-2">
                              <span className={`block size-3 rounded-full ${dot(t)}`} role="img" aria-label={kindLabel(t)} title={kindLabel(t)} />
                            </td>
                            <td className="px-3 py-2 whitespace-nowrap tabular-nums">
                              {formatDateOrDash(t.entry_date)}
                              <span className={`block text-xs ${t.overdue ? 'text-destructive font-semibold' : 'text-muted-foreground'}`}>{situation(t)}</span>
                            </td>
                            <td className="min-w-72 px-3 py-2">
                              <button type="button" className="text-left font-medium break-words" onClick={() => open()}>{t.description}</button>
                              <span className="mt-1 flex flex-wrap items-center gap-1.5">
                                {t.category && <span className="bg-primary text-primary-foreground rounded px-1.5 py-0.5 text-xs">{t.category.name}</span>}
                                {t.project && <span className="rounded border px-1.5 py-0.5 text-xs">{t.project.name}</span>}
                              </span>
                            </td>
                            <td className="px-3 py-2 text-right"><Signed value={signed} strong /></td>
                            <td className="px-3 py-2 text-right"><Signed value={Number(t.running_balance)} /></td>
                            <td className="px-3 py-1 text-right whitespace-nowrap">
                              {t.hr_payment_uuid && can('hr.view') && (
                                <Button variant="ghost" size="icon-sm" aria-label={`Abrir detalhes do pagamento (RH) de ${t.description}`} title="Abrir detalhes do pagamento (RH)" onClick={() => setHrPayment(t.hr_payment_uuid!)}><Shuffle /></Button>
                              )}
                              {can('finance.pay') && (t.status === 'open' || t.status === 'partial') && (
                                <Button variant="ghost" size="icon-sm" aria-label={`Confirmar ${t.description}`} title={t.direction === 'payables' ? 'Confirmar pagamento' : 'Confirmar recebimento'} onClick={() => open('settle')}><CheckCircle2 /></Button>
                              )}
                              {manage && <Button variant="ghost" size="icon-sm" aria-label={`Editar ${t.description}`} title="Editar" onClick={() => open('edit')}><Pencil /></Button>}
                              <Button variant="ghost" size="icon-sm" aria-label={`Detalhes de ${t.description}`} title="Detalhes" onClick={() => open()}><BookOpen /></Button>
                              {manage && t.status === 'open' && <Button variant="ghost" size="icon-sm" aria-label={`Cancelar ${t.description}`} title="Cancelar lançamento" onClick={() => open('cancel')}><Trash2 /></Button>}
                            </td>
                          </tr>
                        )
                      })}
                    </tbody>
                  </table>
                </div>
                {result.data.length === 0 ? (
                  <EmptyState title="Nenhum lançamento no período" description="Ajuste o período ou os filtros." />
                ) : (
                  <TablePagination page={result.meta.current_page} totalPages={result.meta.last_page} total={result.meta.total} pageSize={PER_PAGE} onPageChange={setPage} />
                )}
              </Panel>
            )
          }
        </QueryBoundary>
      </Tabs>

      {query.data && <Totals totals={query.data.totals} />}

      {opened && <TitleDetailModal direction={opened.direction} uuid={opened.uuid} initial={opened.initial} onClose={() => setOpened(null)} />}
      {hrPayment && <PaymentView uuid={hrPayment} onClose={() => setHrPayment(null)} />}
      {creating && <TitleFormModal direction={creating} onClose={() => setCreating(null)} onSaved={saved} />}
    </div>
  )
}

function dayBefore(date: string) {
  if (!date) return null
  const day = new Date(`${date}T12:00:00`)
  day.setDate(day.getDate() - 1)
  return day.toLocaleDateString('sv-SE')
}

function CheckList({ legend, items, selected, onChange, className, children }: {
  legend: string
  items: { value: string; label: string }[]
  selected: string[]
  onChange: (list: string[]) => void
  className?: string
  children?: React.ReactNode
}) {
  return (
    <fieldset className={className}>
      <legend className="mb-1.5 text-sm font-medium">{legend}</legend>
      <div className="border-input max-h-44 overflow-y-auto rounded-lg border p-2">
        {items.map((item) => (
          <label key={item.value} className="flex items-center gap-2 py-1 text-sm">
            <input
              type="checkbox"
              className="accent-(--primary) size-4"
              checked={selected.includes(item.value)}
              onChange={(e) => onChange(e.target.checked ? [...selected, item.value] : selected.filter((v) => v !== item.value))}
            />
            {item.label}
          </label>
        ))}
      </div>
      {children && <div className="mt-1.5">{children}</div>}
    </fieldset>
  )
}

function Totals({ totals }: { totals: EntryTotals }) {
  const rows: [string, string][] = [
    ['Receita em aberto', totals.income_open],
    ['Despesa em aberto', totals.expense_open],
    ['Receita confirmada', totals.income_confirmed],
    ['Despesa confirmada', totals.expense_confirmed],
    ['Resultado', totals.result],
    ['Receita total', totals.income_total],
    ['Despesa total', totals.expense_total],
  ]
  return (
    <Panel>
      <dl className="grid grid-cols-2 gap-3 p-4 sm:grid-cols-4 xl:grid-cols-7">
        {rows.map(([label, value]) => (
          <div key={label}>
            <dt className="text-muted-foreground text-xs">{label}</dt>
            <dd className="text-sm font-semibold tabular-nums">{money(value)}</dd>
          </div>
        ))}
      </dl>
    </Panel>
  )
}

function Groups({ title, rows }: { title: string; rows: EntryGroup[] }) {
  return (
    <Panel>
      <div className="grid grid-cols-[1fr_8rem_8rem] gap-3 border-b px-4 py-2 text-xs font-medium">
        <span>{title}</span>
        <span className="text-right">Receitas</span>
        <span className="text-right">Despesas</span>
      </div>
      <ul className="divide-y">
        {rows.map((r) => (
          <li key={r.name} className="grid grid-cols-[1fr_8rem_8rem] gap-3 px-4 py-2 text-sm">
            <span className="min-w-0 break-words">{r.name}</span>
            <span className="text-right tabular-nums">{money(r.income)}</span>
            <span className="text-right tabular-nums">{money(r.expense)}</span>
          </li>
        ))}
      </ul>
    </Panel>
  )
}
