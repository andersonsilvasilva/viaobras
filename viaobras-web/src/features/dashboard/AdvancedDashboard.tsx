import { useQuery } from '@tanstack/react-query'
import { ArrowDownCircle, ArrowUpCircle, BookOpenCheck, CheckCircle2, HandCoins, Package, Printer, ShoppingCart } from 'lucide-react'
import { useState } from 'react'
import { Link } from 'react-router-dom'
import { CartesianGrid, Legend, Line, LineChart, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts'
import { Panel } from '@/components/data-display/DataTable'
import { StatCard, StatusBadge } from '@/components/data-display/indicators'
import { QueryBoundary } from '@/components/feedback/QueryBoundary'
import { FormField, SelectInput, TextInput } from '@/components/forms/fields'
import { buttonVariants } from '@/components/ui/button'
import { formatCompactCurrency, formatCurrency, formatDateOrDash } from '@/utils/format'
import { advancedApi, advancedQuery, change, lightInfo, type Advanced, type AdvancedFilters, type Light, type Ranked } from './advanced'

const axis = { fontSize: 12, fill: 'var(--muted-foreground)' }
const money = (value: string | number) => formatCurrency(Number(value))
const compact = (value: string | number) => formatCompactCurrency(Number(value))
const monthLabel = (ym: string) => `${ym.slice(5, 7)}/${ym.slice(2, 4)}`
const percent = (value: number) => `${value.toLocaleString('pt-BR', { maximumFractionDigits: 1 })}%`

export function AdvancedDashboard() {
  const [filters, setFilters] = useState<AdvancedFilters>({ from: '', to: '', project_uuid: '' })
  const query = useQuery({ queryKey: ['overview', 'advanced', filters], queryFn: () => advancedApi.get(filters), placeholderData: (previous) => previous })
  const data = query.data?.available ? query.data : null
  const set = (patch: Partial<AdvancedFilters>) => setFilters((current) => ({ ...current, ...patch }))

  return (
    <QueryBoundary query={query}>
      {(result) =>
        !result.available ? (
          <Panel className="p-6 text-center">
            <p className="font-semibold">O Dashboard avançado faz parte do plano Pro.</p>
            <p className="text-muted-foreground mt-1 text-sm">Fale com a ViaObras para ampliar o plano da sua organização.</p>
          </Panel>
        ) : (
          <div className="flex flex-col gap-4">
            <Panel className="flex flex-wrap items-end gap-3 p-4">
              <FormField label="De">
                <TextInput type="date" value={filters.from || result.from} onChange={(e) => set({ from: e.target.value, to: filters.to || result.to })} />
              </FormField>
              <FormField label="Até">
                <TextInput type="date" value={filters.to || result.to} onChange={(e) => set({ to: e.target.value, from: filters.from || result.from })} />
              </FormField>
              <FormField label="Obra" className="min-w-56">
                <SelectInput value={filters.project_uuid} onChange={(e) => set({ project_uuid: e.target.value })}>
                  <option value="">Todas as obras</option>
                  {result.options.map((p) => (
                    <option key={p.uuid} value={p.uuid}>{p.code} · {p.name}</option>
                  ))}
                </SelectInput>
              </FormField>
              {data && (
                <Link to={`/dashboard-avancado/impressao${advancedQuery(filters)}`} className={buttonVariants({ size: 'lg', variant: 'outline' })}>
                  <Printer className="size-4" aria-hidden /> PDF / imprimir
                </Link>
              )}
            </Panel>
            <AdvancedReport data={result} />
          </div>
        )
      }
    </QueryBoundary>
  )
}

function Semaphore({ label, light }: { label: string; light: Light | null }) {
  if (light === null) return <span className="text-muted-foreground text-xs">{label}: sem dados</span>
  return <StatusBadge tone={lightInfo[light].tone}>{label}: {lightInfo[light].label}</StatusBadge>
}

function RankedList({ title, rows }: { title: string; rows: Ranked[] }) {
  const top = Math.max(...rows.map((r) => Number(r.value)), 0)

  return (
    <Panel title={title} className="break-inside-avoid">
      {rows.length === 0 ? (
        <p className="text-muted-foreground p-4 text-sm">Nada lançado no período.</p>
      ) : (
        <ul className="flex flex-col gap-3 p-4">
          {rows.map((r) => (
            <li key={r.name}>
              <div className="flex justify-between gap-3 text-sm">
                <span className="min-w-0 break-words">{r.name}</span>
                <span className="font-medium whitespace-nowrap tabular-nums">{money(r.value)}</span>
              </div>
              <div className="bg-muted mt-1 h-1.5 rounded-full" aria-hidden>
                <div className="bg-primary h-full rounded-full" style={{ width: `${top > 0 ? Math.max((Number(r.value) / top) * 100, 0) : 0}%` }} />
              </div>
            </li>
          ))}
        </ul>
      )}
    </Panel>
  )
}

/** Conteúdo do dashboard, o mesmo na tela e na folha de impressão. */
export function AdvancedReport({ data, printing = false }: { data: Advanced; printing?: boolean }) {
  const { comparison, projects, curve, forecast, costs, orders, stock, labor } = data

  return (
    <>
      <p className="text-muted-foreground text-xs">
        Período: {formatDateOrDash(data.from)} a {formatDateOrDash(data.to)}, comparado com {formatDateOrDash(data.previous.from)} a {formatDateOrDash(data.previous.to)}.
      </p>

      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4 print:grid-cols-4">
        {comparison.cash_in && <StatCard label="Entradas no período" value={compact(comparison.cash_in.current)} icon={ArrowDownCircle} hint={change(Number(comparison.cash_in.current), Number(comparison.cash_in.previous))} />}
        {comparison.cash_out && <StatCard label="Saídas no período" value={compact(comparison.cash_out.current)} icon={ArrowUpCircle} hint={change(Number(comparison.cash_out.current), Number(comparison.cash_out.previous))} />}
        {comparison.tasks_completed && <StatCard label="Atividades concluídas" value={String(comparison.tasks_completed.current)} icon={CheckCircle2} hint={change(comparison.tasks_completed.current, comparison.tasks_completed.previous)} />}
        {comparison.diaries && <StatCard label="RDOs enviados" value={String(comparison.diaries.current)} icon={BookOpenCheck} hint={change(comparison.diaries.current, comparison.diaries.previous)} />}
        {labor && <StatCard label="Mão de obra no período" value={compact(labor.total)} icon={HandCoins} hint={`${labor.days} diária(s)`} />}
        {orders && <StatCard label="Pedidos em aberto" value={compact(orders.value)} icon={ShoppingCart} hint={`${orders.count} pedido(s), hoje`} />}
        {stock !== null && <StatCard label="Valor em estoque" value={compact(stock)} icon={Package} hint="pelo custo médio, hoje" />}
      </div>

      {projects && (
        <Panel title="Situação das obras hoje">
          {projects.length === 0 ? (
            <p className="text-muted-foreground p-4 text-sm">Nenhuma obra em aberto.</p>
          ) : (
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead className="text-muted-foreground border-b text-left text-xs">
                  <tr>
                    <th scope="col" className="px-4 py-2 font-medium">Obra</th>
                    <th scope="col" className="px-4 py-2 font-medium">Término previsto</th>
                    <th scope="col" className="px-4 py-2 text-right font-medium">Planejado</th>
                    <th scope="col" className="px-4 py-2 text-right font-medium">Físico</th>
                    <th scope="col" className="px-4 py-2 text-right font-medium">Financeiro</th>
                    <th scope="col" className="px-4 py-2 text-right font-medium">Orçado</th>
                    <th scope="col" className="px-4 py-2 text-right font-medium">Realizado</th>
                    <th scope="col" className="px-4 py-2 font-medium">Situação</th>
                  </tr>
                </thead>
                <tbody className="divide-y">
                  {projects.map((p) => (
                    <tr key={p.uuid} className="break-inside-avoid">
                      <th scope="row" className="px-4 py-2 text-left font-medium">
                        <Link to={`/obras/${p.uuid}`} className="link-text">{p.code} · {p.name}</Link>
                      </th>
                      <td className="px-4 py-2 whitespace-nowrap">{formatDateOrDash(p.expected_end_date)}</td>
                      <td className="px-4 py-2 text-right tabular-nums">{p.planned_percent === null ? '—' : percent(p.planned_percent)}</td>
                      <td className="px-4 py-2 text-right tabular-nums">{percent(p.physical_percent)}</td>
                      <td className="px-4 py-2 text-right tabular-nums">{p.financial_percent === null ? '—' : percent(p.financial_percent)}</td>
                      <td className="px-4 py-2 text-right whitespace-nowrap tabular-nums">{p.budget === null ? '—' : money(p.budget)}</td>
                      <td className="px-4 py-2 text-right whitespace-nowrap tabular-nums">{p.actual === null ? '—' : money(p.actual)}</td>
                      <td className="px-4 py-2">
                        <div className="flex flex-wrap gap-1">
                          <Semaphore label="Prazo" light={p.deadline} />
                          <Semaphore label="Custo" light={p.cost} />
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </Panel>
      )}

      {curve && (
        <Panel title="Curva S das obras: custo previsto no cronograma × custo lançado" className="break-inside-avoid">
          {curve.length === 0 ? (
            <p className="text-muted-foreground p-4 text-sm">A curva aparece quando há obra com orçamento aprovado e planejamento gerado a partir dele.</p>
          ) : (
            <div className="h-80 p-3" role="img" aria-label="Custo previsto e lançado, acumulados por mês">
              <ResponsiveContainer width="100%" height="100%">
                <LineChart data={curve.map((c) => ({ name: monthLabel(c.month), Previsto: Number(c.planned), Lançado: c.actual === null ? null : Number(c.actual) }))}>
                  <CartesianGrid strokeDasharray="3 3" stroke="var(--border)" />
                  <XAxis dataKey="name" tick={axis} minTickGap={16} />
                  <YAxis tick={axis} tickFormatter={compact} width={96} />
                  <Tooltip formatter={(v) => money(Number(v))} contentStyle={{ background: 'var(--card)', border: '1px solid var(--border)', borderRadius: 8 }} />
                  <Legend />
                  <Line type="monotone" dataKey="Previsto" stroke="var(--chart-3)" strokeWidth={2} dot={false} isAnimationActive={!printing} />
                  <Line type="monotone" dataKey="Lançado" stroke="var(--chart-1)" strokeWidth={2.5} dot={false} isAnimationActive={!printing} />
                </LineChart>
              </ResponsiveContainer>
            </div>
          )}
        </Panel>
      )}

      {forecast && (
        <Panel title="Caixa previsto" className="break-inside-avoid">
          <p className="text-muted-foreground px-4 pt-3 text-sm">
            {forecast.balance !== null && <>Saldo atual em contas: <strong className="text-foreground">{money(forecast.balance)}</strong>. </>}
            Vencido e ainda em aberto, fora da projeção: {money(forecast.overdue_in)} a receber e {money(forecast.overdue_out)} a pagar.
          </p>
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="text-muted-foreground border-b text-left text-xs">
                <tr>
                  <th scope="col" className="px-4 py-2 font-medium">Até</th>
                  <th scope="col" className="px-4 py-2 text-right font-medium">A receber</th>
                  <th scope="col" className="px-4 py-2 text-right font-medium">A pagar</th>
                  {forecast.balance !== null && <th scope="col" className="px-4 py-2 text-right font-medium">Saldo projetado</th>}
                </tr>
              </thead>
              <tbody className="divide-y">
                {forecast.periods.map((p) => (
                  <tr key={p.days}>
                    <th scope="row" className="px-4 py-2 text-left font-medium">{p.days} dias</th>
                    <td className="px-4 py-2 text-right tabular-nums">{money(p.in)}</td>
                    <td className="px-4 py-2 text-right tabular-nums">{money(p.out)}</td>
                    {p.projected !== null && (
                      <td className={`px-4 py-2 text-right font-medium tabular-nums ${Number(p.projected) < 0 ? 'text-destructive' : ''}`}>{money(p.projected)}</td>
                    )}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </Panel>
      )}

      {costs && (
        <>
          <p className="text-sm">Custos lançados no período: <strong>{money(costs.total)}</strong></p>
          <div className="grid items-start gap-4 lg:grid-cols-3 print:grid-cols-3">
            <RankedList title="Por categoria" rows={costs.by_category} />
            <RankedList title="Por obra" rows={costs.by_project} />
            <RankedList title="Maiores fornecedores" rows={costs.suppliers} />
          </div>
        </>
      )}
    </>
  )
}
