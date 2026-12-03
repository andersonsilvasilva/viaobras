import { AlertTriangle, ArrowDownCircle, ArrowUpCircle, CalendarClock, Landmark } from 'lucide-react'
import { Bar, BarChart, CartesianGrid, Legend, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts'
import { Panel } from '@/components/data-display/DataTable'
import { StatCard } from '@/components/data-display/indicators'
import { formatCompactCurrency } from '@/utils/format'
import type { CashMonth, Summary } from './api'
import { money } from './form'

const axis = { fontSize: 12, fill: 'var(--muted-foreground)' }
const monthLabel = (month: string) => `${month.slice(5)}/${month.slice(2, 4)}`
const series = [
  { key: 'realized_in', name: 'Recebido', fill: 'var(--chart-2)' },
  { key: 'realized_out', name: 'Pago', fill: 'var(--chart-4)' },
  { key: 'forecast_in', name: 'A receber', fill: 'var(--chart-1)' },
  { key: 'forecast_out', name: 'A pagar', fill: 'var(--chart-3)' },
] as const

const count = (n: number) => `${n} lançamento${n === 1 ? '' : 's'}`

export function SummaryTab({ summary }: { summary: Summary }) {
  const { payables, receivables, balance, cash_flow } = summary

  return (
    <div className="flex flex-col gap-4">
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3">
        {balance !== null && <StatCard label="Saldo em contas" value={money(balance)} icon={Landmark} />}
        <StatCard label="A pagar em aberto" value={money(payables.open.value)} icon={ArrowUpCircle} hint={count(payables.open.count)} />
        <StatCard label="A receber em aberto" value={money(receivables.open.value)} icon={ArrowDownCircle} hint={count(receivables.open.count)} />
        <StatCard label="Pagamentos vencidos" value={money(payables.overdue.value)} icon={AlertTriangle} hint={count(payables.overdue.count)} />
        <StatCard label="Recebimentos vencidos" value={money(receivables.overdue.value)} icon={AlertTriangle} hint={count(receivables.overdue.count)} />
        <StatCard label="Vence em 7 dias (a pagar)" value={money(payables.next_7_days.value)} icon={CalendarClock} hint={`a receber: ${money(receivables.next_7_days.value)}`} />
      </div>
      {cash_flow && <CashFlow months={cash_flow} />}
    </div>
  )
}

function CashFlow({ months }: { months: CashMonth[] }) {
  const rows = months.map((m) => ({ name: monthLabel(m.month), ...Object.fromEntries(series.map((s) => [s.key, Number(m[s.key])])) }))

  return (
    <Panel title="Fluxo de caixa por mês">
      <div className="h-72 p-3" aria-hidden="true">
        <ResponsiveContainer>
          <BarChart data={rows}>
            <CartesianGrid strokeDasharray="3 3" stroke="var(--border)" vertical={false} />
            <XAxis dataKey="name" tick={axis} />
            <YAxis tick={axis} tickFormatter={formatCompactCurrency} width={72} />
            <Tooltip formatter={(v) => money(String(v))} />
            <Legend formatter={(name) => <span className="text-foreground">{name}</span>} />
            {series.map((s) => <Bar key={s.key} dataKey={s.key} name={s.name} fill={s.fill} radius={[3, 3, 0, 0]} />)}
          </BarChart>
        </ResponsiveContainer>
      </div>
      <div className="overflow-x-auto border-t">
        <table className="w-full min-w-max text-sm">
          <caption className="sr-only">Fluxo de caixa por mês: realizado e previsto</caption>
          <thead>
            <tr className="bg-muted/60 text-muted-foreground border-b text-xs uppercase">
              <th scope="col" className="px-3 py-2 text-left font-medium">Mês</th>
              {series.map((s) => <th key={s.key} scope="col" className="px-3 py-2 text-right font-medium">{s.name}</th>)}
            </tr>
          </thead>
          <tbody>
            {months.map((m) => (
              <tr key={m.month} className="border-b last:border-0">
                <th scope="row" className="px-3 py-2 text-left font-medium">{monthLabel(m.month)}</th>
                {series.map((s) => <td key={s.key} className="px-3 py-2 text-right tabular-nums">{money(m[s.key])}</td>)}
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </Panel>
  )
}
