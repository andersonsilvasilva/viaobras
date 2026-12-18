import { useQuery } from '@tanstack/react-query'
import { AlertTriangle, ArrowDownCircle, ArrowUpCircle, BookOpenCheck, Calculator, CheckCircle2, PiggyBank, Users, Wallet, Clock, HandCoins, HardHat, Hourglass, Landmark, ReceiptText } from 'lucide-react'
import { Link, useSearchParams } from 'react-router-dom'
import { Bar, BarChart, CartesianGrid, Cell, Legend, Line, LineChart, Pie, PieChart, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts'
import { Panel } from '@/components/data-display/DataTable'
import { ProgressIndicator, StatCard, StatusBadge } from '@/components/data-display/indicators'
import { QueryBoundary } from '@/components/feedback/QueryBoundary'
import { Tabs } from '@/components/layout/Tabs'
import { buttonVariants } from '@/components/ui/button'
import { formatCompactCurrency, formatCurrency, formatDateOrDash } from '@/utils/format'
import { AdvancedDashboard } from './AdvancedDashboard'
import { attentionItems, overviewApi, statusInfo, type Overview } from './api'
import { DashboardHero } from './DashboardHero'

const axis = { fontSize: 12, fill: 'var(--muted-foreground)' }
const money = (value: string) => formatCompactCurrency(Number(value))
const pieColors = ['var(--chart-1)', 'var(--chart-2)', 'var(--chart-3)', 'var(--chart-4)', 'var(--chart-5)', 'var(--warning)']
const MONTHS = ['jan', 'fev', 'mar', 'abr', 'mai', 'jun', 'jul', 'ago', 'set', 'out', 'nov', 'dez']
const monthLabel = (ym: string) => MONTHS[Number(ym.slice(5, 7)) - 1] ?? ym
const tip = (v: unknown) => formatCurrency(Number(v))
const mi = (v: unknown) => String(Math.round((Number(v) / 1_000_000) * 10) / 10).replace('.', ',')
const accumulate = (values: number[]) => values.reduce<number[]>((acc, v) => [...acc, (acc.at(-1) ?? 0) + v], [])

const legendText = (value: string) => <span style={{ color: 'var(--foreground)' }}>{value}</span>
const pieProps = { innerRadius: 45, outerRadius: 75, cy: '42%', paddingAngle: 2 } as const

function ChartBox({ label, empty, children, tall }: { label: string; empty: boolean; children: React.ReactElement; tall?: boolean }) {
  return empty ? (
    <p className="text-muted-foreground p-4 text-sm">Sem dados ainda.</p>
  ) : (
    <div className={tall ? 'h-72 p-3' : 'h-64 p-3'} role="img" aria-label={label}>
      <ResponsiveContainer>{children}</ResponsiveContainer>
    </div>
  )
}

const TABS = [
  { id: 'geral', label: 'Visão geral' },
  { id: 'avancado', label: 'Dashboard avançado' },
]

export function DashboardPage() {
  const query = useQuery({ queryKey: ['overview'], queryFn: overviewApi.get })
  const [params, setParams] = useSearchParams()
  const tab = params.get('aba') === 'avancado' ? 'avancado' : 'geral'

  return (
    <>
      <DashboardHero />
      <Tabs tabs={TABS} active={tab} onChange={(id) => setParams(id === 'geral' ? {} : { aba: id }, { replace: true })} label="Painéis">
        {tab === 'avancado' ? <AdvancedDashboard /> : <QueryBoundary query={query}>{(data) => <OverviewContent data={data} />}</QueryBoundary>}
      </Tabs>
    </>
  )
}

function OverviewContent({ data }: { data: Overview }) {
  const { projects, schedule, budgets, contracts, supplies, diaries, finance, charts, employees } = data
  const cash = finance?.cash_flow ?? null
  const totals = charts.budget_totals
  const spent = totals ? Number(totals.actual) : 0
  const planned = totals ? Number(totals.budget) : 0
  const attention = attentionItems(data)

  return (
    <div className="flex flex-col gap-4">
      {projects?.total === 0 && (
        <Panel className="flex flex-wrap items-center justify-between gap-3 p-4">
          <p className="text-sm">Os números aparecem aqui conforme você cadastra as obras e lança as informações.</p>
          <Link to="/primeiros-passos" className={buttonVariants({ size: 'lg' })}>Primeiros passos</Link>
        </Panel>
      )}

      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-5">
        {projects && (
          <>
            <StatCard label="Total de obras" to="/obras" value={String(projects.total)} icon={HardHat} />
            <StatCard label="Em andamento" to="/obras" value={String(projects.in_progress)} icon={Clock} />
            <StatCard label="Concluídas" to="/obras" value={String(projects.completed)} icon={CheckCircle2} />
            <StatCard label="Em atraso" to="/obras" value={String(projects.late)} icon={AlertTriangle} hint={schedule ? `${schedule.late_tasks} atividade(s) vencida(s)` : undefined} />
          </>
        )}
        {supplies && <StatCard label="Solicitações pendentes" to="/suprimentos" value={String(supplies.pending)} icon={Hourglass} hint={`${supplies.urgent} urgente(s)`} />}
        {totals && (
          <>
            <StatCard label="Orçamento total" to="/orcamentos" value={money(totals.budget)} icon={Calculator} hint={budgets ? `${budgets.approved} aprovado(s)` : undefined} />
            <StatCard label="Custo realizado" to="/financeiro?aba=pagar" value={money(totals.actual)} icon={Wallet} hint={planned > 0 ? `${Math.round((spent / planned) * 100)}% do orçado` : undefined} />
            <StatCard label="Saldo orçamentário" to="/orcamentos" value={formatCompactCurrency(planned - spent)} icon={PiggyBank} />
          </>
        )}
        {finance && (
          <>
            <StatCard label="Contas a pagar" to="/financeiro?aba=pagar" value={money(finance.payables.open.value)} icon={ArrowUpCircle} hint={`vencido: ${money(finance.payables.overdue.value)}`} />
            <StatCard label="Contas a receber" to="/financeiro?aba=receber" value={money(finance.receivables.open.value)} icon={ArrowDownCircle} hint={`vencido: ${money(finance.receivables.overdue.value)}`} />
            {finance.balance !== null && <StatCard label="Saldo em contas" to="/financeiro" value={money(finance.balance)} icon={Landmark} />}
          </>
        )}
        {contracts && (
          <>
            <StatCard label="Contratos com clientes" to="/contratos" value={money(contracts.customer.value)} icon={HandCoins} hint={`${contracts.customer.active} ativo(s)`} />
            <StatCard label="Contratos com fornecedores" to="/contratos" value={money(contracts.supplier.value)} icon={ReceiptText} hint={`${contracts.supplier.active} ativo(s)`} />
          </>
        )}
        {employees && <StatCard label="Funcionários ativos" to="/cadastros/funcionarios" value={String(employees.active)} icon={Users} />}
        {diaries && <StatCard label="RDOs enviados" to="/diario-de-obras" value={String(diaries.submitted)} icon={BookOpenCheck} hint={`${diaries.drafts} rascunho(s)`} />}
      </div>

      {(cash || charts.budget_vs_actual) && (
        <div className="grid gap-4 lg:grid-cols-2">
          {cash && (
            <Panel title="Evolução financeira (R$ milhões)">
              <ChartBox label="Resultado financeiro por mês, previsto e realizado" empty={cash.length === 0}>
                <LineChart data={(() => {
                  const prev = accumulate(cash.map((m) => Number(m.forecast_in) - Number(m.forecast_out)))
                  const real = accumulate(cash.map((m) => Number(m.realized_in) - Number(m.realized_out)))
                  return cash.map((m, i) => ({ name: monthLabel(m.month), Previsto: prev[i], Realizado: real[i] }))
                })()}>
                  <CartesianGrid strokeDasharray="3 3" stroke="var(--border)" />
                  <XAxis dataKey="name" tick={axis} />
                  <YAxis tick={axis} tickFormatter={mi} width={48} />
                  <Tooltip formatter={tip} />
                  <Legend />
                  <Line type="monotone" dataKey="Previsto" stroke="var(--chart-3)" strokeWidth={2} dot={{ r: 3 }} />
                  <Line type="monotone" dataKey="Realizado" stroke="var(--chart-1)" strokeWidth={2.5} dot={{ r: 3 }} />
                </LineChart>
              </ChartBox>
            </Panel>
          )}
          {charts.budget_vs_actual && (
            <Panel title="Orçamento × realizado por obra (R$ milhões)">
              <ChartBox label="Orçamento aprovado e custo realizado por obra" empty={charts.budget_vs_actual.length === 0}>
                <BarChart data={charts.budget_vs_actual.map((r) => ({ name: r.project, Orçado: Number(r.budget), Realizado: Number(r.actual) }))}>
                  <CartesianGrid strokeDasharray="3 3" stroke="var(--border)" />
                  <XAxis dataKey="name" tick={axis} />
                  <YAxis tick={axis} tickFormatter={mi} width={48} />
                  <Tooltip formatter={tip} />
                  <Legend />
                  <Bar dataKey="Orçado" fill="var(--chart-4)" radius={[4, 4, 0, 0]} />
                  <Bar dataKey="Realizado" fill="var(--chart-1)" radius={[4, 4, 0, 0]} />
                </BarChart>
              </ChartBox>
            </Panel>
          )}
        </div>
      )}

      <div className="grid gap-4 lg:grid-cols-3">
        {projects && (
          <Panel title="Obras por situação">
            <ChartBox tall label={`Obras por situação: ${projects.by_status.map((s) => `${statusInfo(s.status).label} ${s.total}`).join(', ')}`} empty={projects.total === 0}>
              <PieChart>
                <Pie data={projects.by_status.map((s) => ({ name: statusInfo(s.status).label, value: s.total }))} dataKey="value" nameKey="name" {...pieProps}>
                  {projects.by_status.map((s, i) => <Cell key={s.status} fill={pieColors[i % pieColors.length]} />)}
                </Pie>
                <Tooltip />
                <Legend formatter={legendText} />
              </PieChart>
            </ChartBox>
          </Panel>
        )}
        {charts.monthly_performance && (
          <Panel title="Desempenho mensal (atividades concluídas)">
            <ChartBox label="Atividades do cronograma concluídas por mês" empty={charts.monthly_performance.every((m) => m.completed === 0)}>
              <BarChart data={charts.monthly_performance.map((m) => ({ name: monthLabel(m.month), Concluídas: m.completed }))}>
                <CartesianGrid strokeDasharray="3 3" stroke="var(--border)" />
                <XAxis dataKey="name" tick={axis} />
                <YAxis allowDecimals={false} tick={axis} width={32} />
                <Tooltip />
                <Bar dataKey="Concluídas" fill="var(--chart-2)" radius={[4, 4, 0, 0]} />
              </BarChart>
            </ChartBox>
          </Panel>
        )}
        {charts.cost_distribution && (
          <Panel title="Distribuição de custos">
            <ChartBox tall label="Custos por categoria" empty={charts.cost_distribution.length === 0}>
              <PieChart>
                <Pie data={charts.cost_distribution.map((c) => ({ name: c.name, value: Number(c.value) }))} dataKey="value" nameKey="name" {...pieProps}>
                  {charts.cost_distribution.map((c, i) => <Cell key={c.name} fill={pieColors[i % pieColors.length]} />)}
                </Pie>
                <Tooltip formatter={tip} />
                <Legend formatter={legendText} />
              </PieChart>
            </ChartBox>
          </Panel>
        )}
      </div>

      <div className="grid items-start gap-4 lg:grid-cols-2">
        {charts.recent_projects && (
          <Panel title="Obras recentes">
            {charts.recent_projects.length === 0 ? (
              <p className="text-muted-foreground p-4 text-sm">Nenhuma obra cadastrada.</p>
            ) : (
              <ul className="divide-y">
                {charts.recent_projects.map((p) => (
                  <li key={p.uuid} className="flex flex-wrap items-center justify-between gap-3 px-4 py-3">
                    <div className="min-w-0">
                      <Link to={`/obras/${p.uuid}`} className="link-text block text-sm font-medium break-words">{p.name}</Link>
                      <p className="text-muted-foreground text-xs">{p.code}</p>
                    </div>
                    <div className="flex items-center gap-3">
                      <ProgressIndicator value={p.progress} label={`Progresso de ${p.name}`} />
                      <StatusBadge tone={statusInfo(p.status).tone}>{statusInfo(p.status).label}</StatusBadge>
                    </div>
                  </li>
                ))}
              </ul>
            )}
          </Panel>
        )}

        <Panel title="Alertas — precisa de atenção">
          {attention.length === 0 ? (
            <p className="text-muted-foreground p-4 text-sm">Nada pendente.</p>
          ) : (
            <ul className="divide-y">
              {attention.map((a) => (
                <li key={a.key}>
                  <Link to={a.to} className="hover:bg-muted flex items-start gap-3 px-4 py-3 text-sm">
                    <StatusBadge tone={a.tone}>{a.tone === 'danger' ? 'Crítico' : a.tone === 'warning' ? 'Atenção' : 'Info'}</StatusBadge>
                    <span>{a.text}</span>
                  </Link>
                </li>
              ))}
            </ul>
          )}
        </Panel>

        {charts.pending_tasks && (
          <Panel title="Atividades pendentes">
            {charts.pending_tasks.length === 0 ? (
              <p className="text-muted-foreground p-4 text-sm">Nenhuma atividade vencida.</p>
            ) : (
              <ul className="divide-y">
                {charts.pending_tasks.map((t, i) => (
                  <li key={i} className="flex flex-wrap items-center justify-between gap-3 px-4 py-3">
                    <div className="min-w-0">
                      <p className="text-sm font-medium break-words">{t.name}</p>
                      <Link to={`/obras/${t.project.uuid}`} className="link-text text-xs">{t.project.name}</Link>
                    </div>
                    <StatusBadge tone="danger">venceu em {formatDateOrDash(t.planned_end)}</StatusBadge>
                  </li>
                ))}
              </ul>
            )}
          </Panel>
        )}

        {charts.recent_transactions && (
          <Panel title="Últimas movimentações">
            {charts.recent_transactions.length === 0 ? (
              <p className="text-muted-foreground p-4 text-sm">Nenhuma movimentação.</p>
            ) : (
              <ul className="divide-y">
                {charts.recent_transactions.map((t, i) => (
                  <li key={i} className="flex items-center justify-between gap-3 px-4 py-3 text-sm">
                    <div className="min-w-0">
                      <p className="font-medium break-words">{t.description ?? '—'}</p>
                      <p className="text-muted-foreground text-xs">{formatDateOrDash(t.occurred_on)}</p>
                    </div>
                    <span className={t.direction === 'in' ? 'text-success-strong font-medium' : 'text-destructive font-medium'}>
                      {t.direction === 'in' ? '+' : '−'} {formatCurrency(Number(t.amount))}
                    </span>
                  </li>
                ))}
              </ul>
            )}
          </Panel>
        )}
      </div>
    </div>
  )
}
