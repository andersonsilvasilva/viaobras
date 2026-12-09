import { useQuery } from '@tanstack/react-query'
import { useState } from 'react'
import { Bar, CartesianGrid, ComposedChart, Legend, Line, LineChart, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts'
import { Alert } from '@/components/feedback/Alert'
import { EmptyState, ErrorState, LoadingState } from '@/components/feedback/states'
import { Button } from '@/components/ui/button'
import { formatCurrency } from '@/utils/format'
import { budgetsApi } from './api'

const axis = { fontSize: 12, fill: 'var(--muted-foreground)' }
const money = (v: number) => formatCurrency(v)
const day = (iso: string) => iso.split('-').reverse().slice(0, 2).join('/') + '/' + iso.slice(2, 4)
const LINE = 'var(--warning)'

/** Diagramas do orçamento: Curva de Pareto (valor por item + % acumulada) e Curva S planejada. */
export function DiagramsTab({ uuid, number }: { uuid: string; number: number }) {
  return (
    <div className="flex flex-col gap-6">
      <ParetoChart uuid={uuid} number={number} />
      <SCurveChart uuid={uuid} number={number} />
    </div>
  )
}

function ParetoChart({ uuid, number }: { uuid: string; number: number }) {
  const [type, setType] = useState<'services' | 'resources'>('services')
  const q = useQuery({ queryKey: ['budget-abc', uuid, number, type], queryFn: () => budgetsApi.abc(uuid, number, type) })
  const rows = (q.data ?? []).map((r) => ({ code: r.code, description: r.description, total: Number(r.total), cumulative: Number(r.cumulative_percent) }))
  const grand = rows.reduce((sum, r) => sum + r.total, 0)

  return (
    <section aria-label="Curva de Pareto" className="bg-card rounded-lg border p-4">
      <div className="mb-3 flex flex-wrap items-center gap-2">
        <h2 className="text-lg font-semibold">Curva de Pareto</h2>
        <div className="ml-auto flex gap-2" role="tablist" aria-label="Tipo da curva">
          {(['services', 'resources'] as const).map((t) => (
            <Button key={t} role="tab" size="sm" aria-selected={type === t} variant={type === t ? 'default' : 'outline'} onClick={() => setType(t)}>
              {t === 'services' ? 'Serviços' : 'Insumos'}
            </Button>
          ))}
        </div>
      </div>
      {q.isPending ? (
        <LoadingState />
      ) : q.isError ? (
        <ErrorState error={q.error} onRetry={() => q.refetch()} />
      ) : rows.length === 0 ? (
        <EmptyState title="Sem itens para o diagrama." />
      ) : (
        <div className="h-96" role="img" aria-label={`Curva de Pareto de ${rows.length} itens, total ${money(grand)}`}>
          <ResponsiveContainer width="100%" height="100%">
            <ComposedChart data={rows} margin={{ top: 8, right: 8, bottom: 8, left: 8 }}>
              <CartesianGrid strokeDasharray="3 3" vertical={false} />
              <XAxis dataKey="code" tick={{ ...axis, fontSize: 10 }} interval={0} angle={-35} textAnchor="end" height={64} />
              <YAxis yAxisId="left" tick={axis} tickFormatter={(v) => money(Number(v))} width={96} />
              <YAxis yAxisId="right" orientation="right" domain={[0, 100]} tick={axis} tickFormatter={(v) => `${v}%`} width={48} />
              <Tooltip
                formatter={(value, name) => (name === 'Valor' ? money(Number(value)) : `${Number(value).toLocaleString('pt-BR', { maximumFractionDigits: 2 })}%`)}
                labelFormatter={(code) => `${code} — ${rows.find((r) => r.code === code)?.description ?? ''}`}
                contentStyle={{ background: 'var(--card)', border: '1px solid var(--border)', borderRadius: 8 }}
              />
              <Legend />
              <Bar yAxisId="left" isAnimationActive={false} dataKey="total" name="Valor" fill="var(--chart-2)" radius={[3, 3, 0, 0]} />
              <Line yAxisId="right" isAnimationActive={false} dataKey="cumulative" name="% acumulada" type="monotone" stroke={LINE} strokeWidth={2} dot={{ r: 3, fill: LINE }} />
            </ComposedChart>
          </ResponsiveContainer>
        </div>
      )}
    </section>
  )
}

function SCurveChart({ uuid, number }: { uuid: string; number: number }) {
  const q = useQuery({ queryKey: ['budget-curve', uuid, number], queryFn: () => budgetsApi.curve(uuid, number) })

  return (
    <section aria-label="Curva S" className="bg-card rounded-lg border p-4">
      <h2 className="mb-3 text-lg font-semibold">Curva S</h2>
      {q.isPending ? (
        <LoadingState />
      ) : q.isError ? (
        <ErrorState error={q.error} onRetry={() => q.refetch()} />
      ) : !q.data.scheduled ? (
        <EmptyState
          title="A Curva S nasce do planejamento"
          description="Gere o planejamento da obra a partir deste orçamento aprovado (aba Planejamento da obra). O custo de cada item é distribuído pelas datas da atividade."
        />
      ) : (
        <>
          {Number(q.data.unscheduled) > 0 && (
            <Alert tone="warning" title="Parte do orçamento ficou de fora" className="mb-3">
              {money(Number(q.data.unscheduled))} dos {money(Number(q.data.total))} não têm atividade com data no planejamento.
            </Alert>
          )}
          <div className="h-80" role="img" aria-label={`Curva S planejada de ${day(q.data.points[0].date)} a ${day(q.data.points.at(-1)!.date)}`}>
            <ResponsiveContainer width="100%" height="100%">
              <LineChart data={q.data.points.map((p) => ({ date: p.date, value: Number(p.value), percent: Number(p.percent) }))} margin={{ top: 8, right: 16, bottom: 8, left: 8 }}>
                <CartesianGrid strokeDasharray="3 3" vertical={false} />
                <XAxis dataKey="date" tick={axis} tickFormatter={day} minTickGap={32} />
                <YAxis tick={axis} tickFormatter={(v) => money(Number(v))} width={96} />
                <Tooltip
                  formatter={(value, name) => (name === 'Valor' ? money(Number(value)) : `${Number(value).toLocaleString('pt-BR')}%`)}
                  labelFormatter={(d) => day(String(d))}
                  contentStyle={{ background: 'var(--card)', border: '1px solid var(--border)', borderRadius: 8 }}
                />
                <Legend />
                <Line dataKey="value" isAnimationActive={false} name="Valor" type="monotone" stroke={LINE} strokeWidth={2} dot={false} activeDot={{ r: 5 }} />
              </LineChart>
            </ResponsiveContainer>
          </div>
          <p className="text-muted-foreground mt-2 text-xs">Planejado: custo do orçamento distribuído dia a dia entre o início e o término de cada atividade.</p>
        </>
      )}
    </section>
  )
}
