import { useQuery } from '@tanstack/react-query'
import { Download, Eye, Send } from 'lucide-react'
import { Fragment, useState, type ReactNode } from 'react'
import { Panel } from '@/components/data-display/DataTable'
import { QueryBoundary } from '@/components/feedback/QueryBoundary'
import { FormField, TextInput } from '@/components/forms/fields'
import { PageHeader } from '@/components/layout/PageHeader'
import { Tabs } from '@/components/layout/Tabs'
import { Button } from '@/components/ui/button'
import { formatCurrency, formatDateOrDash } from '@/utils/format'
import { hrApi, toCsv, type Timesheet } from './api'
import { DailyControl } from './DailyControl'
import { download } from './download'
import { ProjectDays } from './ProjectDays'
import { PunchTab } from './PunchTab'

const TABS = [
  { id: 'pessoas', label: 'Mão de obra' },
  { id: 'diario', label: 'Controle diário' },
  { id: 'obras', label: 'Obras' },
  { id: 'ponto', label: 'Ponto' },
]
const money = (v: string) => formatCurrency(Number(v))
const num = (v: string) => Number(v).toLocaleString('pt-BR', { maximumFractionDigits: 2 })
const iso = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`

/** Relatório de efetivos: diárias, horas e valores a partir dos diários de obra enviados ou aprovados. */
export function TimesheetPage() {
  const [today] = useState(() => new Date())
  const [from, setFrom] = useState(iso(new Date(today.getFullYear(), today.getMonth(), 1)))
  const [to, setTo] = useState(iso(new Date(today.getFullYear(), today.getMonth() + 1, 0)))
  const [tab, setTab] = useState('pessoas')
  const [person, setPerson] = useState<string | null>(null)
  const [name, setName] = useState('')
  const [project, setProject] = useState<string | null>(null)
  const match = (n: string) => n.toLocaleLowerCase('pt-BR').includes(name.trim().toLocaleLowerCase('pt-BR'))
  const valid = from !== '' && to !== '' && from <= to
  const query = useQuery({ queryKey: ['hr', 'timesheet', from, to], queryFn: () => hrApi.timesheet(from, to), enabled: valid })

  const exportCsv = (d: Timesheet) =>
    download(
      `efetivos-${from}-a-${to}.csv`,
      toCsv(
        ['Nome', 'Cargo', 'Diárias', 'Horas', 'Horas extras', 'Valor padrão', 'Hora extra', 'Total'],
        d.employees.map((r) => [r.name, r.job_title ?? '', r.days, r.hours, r.overtime_hours, r.base, r.overtime, r.total]),
      ),
    )

  /** Dias de uma pessoa, com o resumo na última linha. */
  const exportPerson = (d: Timesheet, r: Timesheet['employees'][number]) =>
    download(
      `efetivos-${r.name.replace(/[^\p{L}\p{N}]+/gu, '-')}-${from}-a-${to}.csv`,
      toCsv(
        ['Data', 'Obra', 'Horas'],
        [
          ...d.daily.filter((x) => x.employee_uuid === r.uuid).map((x) => [x.date, x.project, x.hours]),
          ['Diárias', r.days, ''],
          ['Horas extras', r.overtime_hours, ''],
          ['Valor padrão', r.base, ''],
          ['Hora extra', r.overtime, ''],
          ['Total', r.total, ''],
        ],
      ),
    )

  return (
    <>
      <PageHeader title="Relatório de efetivos" description="Diárias, horas e valores a partir dos diários de obra enviados ou aprovados." />
      <Panel className="mb-4 flex flex-wrap items-end gap-3 p-4">
        <FormField label="De"><TextInput type="date" value={from} onChange={(e) => setFrom(e.target.value)} /></FormField>
        <FormField label="Até"><TextInput type="date" value={to} onChange={(e) => setTo(e.target.value)} /></FormField>
        <FormField label="Buscar"><TextInput placeholder="Nome da pessoa ou obra" value={name} onChange={(e) => setName(e.target.value)} /></FormField>
        <Button variant="outline" size="lg" disabled={!query.data?.employees.length} onClick={() => query.data && exportCsv(query.data)}>
          <Download className="size-4" aria-hidden /> Exportar
        </Button>
      </Panel>
      <Tabs tabs={TABS} active={tab} onChange={setTab} label="Visões do relatório">
        {tab === 'diario' ? (
          <DailyControl search={name} />
        ) : tab === 'ponto' ? (
          <PunchTab search={name} />
        ) : !valid ? (
          <p className="text-muted-foreground text-sm">Informe um período válido.</p>
        ) : (
          <QueryBoundary query={query}>
            {(data) => (
              <>
              <Panel>
                {data.employees.length === 0 ? (
                  <p className="text-muted-foreground p-6 text-center text-sm">Nenhum funcionário lançado em diário de obra enviado neste período.</p>
                ) : tab === 'pessoas' ? (
                  <Table head={['Nome', 'Diárias', 'Horas', 'Horas extras', 'Valor padrão', 'Hora extra', 'Total', '']}>
                    {data.employees.filter((r) => match(r.name)).map((r) => (
                      <Fragment key={r.uuid}>
                      <tr className="border-b last:border-0">
                        <td className="px-3 py-2">
                          <span className="font-medium">{r.name}</span>
                          <span className="text-muted-foreground block text-xs">
                            {r.job_title ?? '—'}
                            {r.daily_rate === null && ' · sem valor de diária no cadastro'}
                          </span>
                        </td>
                        <td className="px-3 py-2">{r.days}</td>
                        <td className="px-3 py-2">{num(r.hours)}</td>
                        <td className="px-3 py-2">{num(r.overtime_hours)}</td>
                        <td className="px-3 py-2">{money(r.base)}</td>
                        <td className="px-3 py-2">{money(r.overtime)}</td>
                        <td className="px-3 py-2 font-semibold">{money(r.total)}</td>
                        <td className="px-3 py-1 text-right">
                          <Button
                            variant="ghost"
                            size="icon-sm"
                            aria-label={`Ver dias de ${r.name}`}
                            title="Ver os dias"
                            aria-expanded={person === r.uuid}
                            onClick={() => setPerson(person === r.uuid ? null : r.uuid)}
                          >
                            <Eye />
                          </Button>
                          <Button variant="ghost" size="icon-sm" aria-label={`Baixar relatório de ${r.name}`} title="Baixar o relatório da pessoa" onClick={() => exportPerson(data, r)}>
                            <Download />
                          </Button>
                        </td>
                      </tr>
                      {person === r.uuid && (
                        <tr className="border-b">
                          <td colSpan={8} className="bg-muted/50 px-6 py-2 text-xs">
                            {data.daily.filter((d) => d.employee_uuid === r.uuid).map((d, i) => (
                              <p key={i}>{formatDateOrDash(d.date)} · {d.project} · {num(d.hours)} h</p>
                            ))}
                          </td>
                        </tr>
                      )}
                      </Fragment>
                    ))}
                    <tr className="bg-muted font-semibold">
                      <td className="px-3 py-2">Total</td>
                      <td className="px-3 py-2">{data.totals.days}</td>
                      <td className="px-3 py-2">{num(data.totals.hours)}</td>
                      <td />
                      <td className="px-3 py-2">{money(data.totals.base)}</td>
                      <td className="px-3 py-2">{money(data.totals.overtime)}</td>
                      <td className="px-3 py-2">{money(data.totals.total)}</td>
                      <td />
                    </tr>
                  </Table>
                                ) : (
                  <Table head={['Obra', 'Pessoas', 'Diárias', 'Horas', 'Valor', '']}>
                    {data.projects.filter((p) => match(`${p.code} ${p.name}`)).map((p) => (
                      <Fragment key={p.uuid}>
                      <tr className="border-b last:border-0">
                        <td className="px-3 py-2 font-medium">{p.code} — {p.name}</td>
                        <td className="px-3 py-2">{p.workers}</td>
                        <td className="px-3 py-2">{p.days}</td>
                        <td className="px-3 py-2">{num(p.hours)}</td>
                        <td className="px-3 py-2 font-semibold">{money(p.total)}</td>
                        <td className="px-3 py-1 text-right">
                          <Button variant="ghost" size="icon-sm" aria-label={`Ver efetivos de ${p.name}`} title="Efetivos da obra" aria-expanded={project === p.uuid} onClick={() => setProject(project === p.uuid ? null : p.uuid)}>
                            <Send />
                          </Button>
                        </td>
                      </tr>
                      {project === p.uuid && (
                        <tr className="border-b">
                          <td colSpan={6} className="bg-muted/50 px-6 py-3">
                            <ProjectDays project={p.uuid} entries={data.daily.filter((d) => d.project_uuid === p.uuid)} />
                          </td>
                        </tr>
                      )}
                      </Fragment>
                    ))}
                  </Table>
                )}
              </Panel>
              <p className="text-muted-foreground mt-2 text-xs">Jornada de {data.standard_hours} horas: o que passar no dia é hora extra. Diários em rascunho não entram.</p>
              </>
            )}
          </QueryBoundary>
        )}
      </Tabs>
    </>
  )
}

function Table({ head, children }: { head: string[]; children: ReactNode }) {
  return (
    <div className="overflow-x-auto">
      <table className="w-full text-sm">
        <thead className="bg-muted">
          <tr className="text-left">
            {head.map((h, i) => <th key={i} scope="col" className="px-3 py-2 font-semibold">{h}</th>)}
          </tr>
        </thead>
        <tbody>{children}</tbody>
      </table>
    </div>
  )
}
