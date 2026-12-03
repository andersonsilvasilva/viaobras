import { useQuery } from '@tanstack/react-query'
import { AlertTriangle, ArrowDownCircle, ArrowUpCircle, BookOpenCheck, Calculator, CheckCircle2, Clock, HandCoins, HardHat, Hourglass, Landmark, ReceiptText } from 'lucide-react'
import { Link } from 'react-router-dom'
import { Bar, BarChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts'
import { Panel } from '@/components/data-display/DataTable'
import { ProgressIndicator, StatCard, StatusBadge } from '@/components/data-display/indicators'
import { QueryBoundary } from '@/components/feedback/QueryBoundary'
import { buttonVariants } from '@/components/ui/button'
import { formatCompactCurrency, formatDateOrDash } from '@/utils/format'
import { attentionItems, overviewApi, statusInfo, type Overview } from './api'
import { DashboardHero } from './DashboardHero'

const axis = { fontSize: 12, fill: 'var(--muted-foreground)' }
const money = (value: string) => formatCompactCurrency(Number(value))

export function DashboardPage() {
  const query = useQuery({ queryKey: ['overview'], queryFn: overviewApi.get })

  return (
    <>
      <DashboardHero />
      <QueryBoundary query={query}>{(data) => <OverviewContent data={data} />}</QueryBoundary>
    </>
  )
}

function OverviewContent({ data }: { data: Overview }) {
  const { projects, schedule, budgets, contracts, supplies, diaries, finance } = data
  const attention = attentionItems(data)

  return (
    <div className="flex flex-col gap-4">
      {projects?.total === 0 && (
        <Panel className="flex flex-wrap items-center justify-between gap-3 p-4">
          <p className="text-sm">Os números aparecem aqui conforme você cadastra as obras e lança as informações.</p>
          <Link to="/primeiros-passos" className={buttonVariants({ size: 'lg' })}>Primeiros passos</Link>
        </Panel>
      )}

      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
        {projects && (
          <>
            <StatCard label="Total de obras" value={String(projects.total)} icon={HardHat} />
            <StatCard label="Em andamento" value={String(projects.in_progress)} icon={Clock} />
            <StatCard label="Em atraso" value={String(projects.late)} icon={AlertTriangle} hint={schedule ? `${schedule.late_tasks} atividade(s) vencida(s)` : undefined} />
            <StatCard label="Concluídas" value={String(projects.completed)} icon={CheckCircle2} />
          </>
        )}
        {budgets && (
          <StatCard label="Orçamentos aprovados" value={money(budgets.approved_value)} icon={Calculator} hint={`${budgets.approved} de ${budgets.total} orçamento(s)`} />
        )}
        {finance && (
          <>
            {finance.balance !== null && <StatCard label="Saldo em contas" value={money(finance.balance)} icon={Landmark} />}
            <StatCard label="A pagar" value={money(finance.payables.open.value)} icon={ArrowUpCircle} hint={`vencido: ${money(finance.payables.overdue.value)}`} />
            <StatCard label="A receber" value={money(finance.receivables.open.value)} icon={ArrowDownCircle} hint={`vencido: ${money(finance.receivables.overdue.value)}`} />
          </>
        )}
        {contracts && (
          <>
            <StatCard label="Contratos com clientes" value={money(contracts.customer.value)} icon={HandCoins} hint={`${contracts.customer.active} ativo(s)`} />
            <StatCard label="Contratos com fornecedores" value={money(contracts.supplier.value)} icon={ReceiptText} hint={`${contracts.supplier.active} ativo(s)`} />
          </>
        )}
        {supplies && <StatCard label="Solicitações pendentes" value={String(supplies.pending)} icon={Hourglass} hint={`${supplies.urgent} urgente(s)`} />}
        {diaries && <StatCard label="RDOs enviados" value={String(diaries.submitted)} icon={BookOpenCheck} hint={`${diaries.drafts} rascunho(s)`} />}
      </div>

      <div className="grid items-start gap-4 lg:grid-cols-3">
        {projects && (
          <Panel title="Obras em aberto" className="lg:col-span-2">
            {projects.open.length === 0 ? (
              <p className="text-muted-foreground p-4 text-sm">Nenhuma obra em aberto.</p>
            ) : (
              <ul className="divide-y">
                {projects.open.map((p) => (
                  <li key={p.uuid} className="flex flex-wrap items-center justify-between gap-3 px-4 py-3">
                    <div className="min-w-0">
                      <Link to={`/obras/${p.uuid}`} className="hover:text-primary block text-sm font-medium break-words">{p.name}</Link>
                      <p className="text-muted-foreground text-xs">
                        {p.code} · término previsto {formatDateOrDash(p.expected_end_date)}
                        {p.late_tasks ? ` · ${p.late_tasks} atividade(s) vencida(s)` : ''}
                      </p>
                    </div>
                    <div className="flex items-center gap-3">
                      <ProgressIndicator value={p.progress} label={`Progresso de ${p.name}`} />
                      <StatusBadge tone={p.late ? 'danger' : statusInfo(p.status).tone}>{p.late ? 'Em atraso' : statusInfo(p.status).label}</StatusBadge>
                    </div>
                  </li>
                ))}
              </ul>
            )}
          </Panel>
        )}

        <div className="flex flex-col gap-4">
          <Panel title="Precisa de atenção">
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

          {projects && projects.total > 0 && (
            <Panel title="Obras por situação">
              <div className="h-56 p-3" role="img" aria-label={`Obras por situação: ${projects.by_status.map((s) => `${statusInfo(s.status).label} ${s.total}`).join(', ')}`}>
                <ResponsiveContainer>
                  <BarChart data={projects.by_status.map((s) => ({ name: statusInfo(s.status).label, total: s.total }))} layout="vertical" margin={{ left: 12 }}>
                    <CartesianGrid strokeDasharray="3 3" stroke="var(--border)" horizontal={false} />
                    <XAxis type="number" allowDecimals={false} tick={axis} />
                    <YAxis type="category" dataKey="name" width={108} tick={axis} />
                    <Tooltip />
                    <Bar dataKey="total" name="Obras" fill="var(--chart-1)" radius={[0, 4, 4, 0]} />
                  </BarChart>
                </ResponsiveContainer>
              </div>
            </Panel>
          )}
        </div>
      </div>
    </div>
  )
}
