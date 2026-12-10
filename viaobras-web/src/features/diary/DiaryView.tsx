import type { ReactNode } from 'react'
import { Panel } from '@/components/data-display/DataTable'
import { formatQuantity } from '@/features/supplies/form'
import { formatDateOrDash } from '@/utils/format'
import { periods, weatherLabels, type Diary } from './api'

/** Cabeçalho da obra como aparece no RDO (tela e impressão). */
export function DiaryHeader({ diary }: { diary: Diary }) {
  const a = diary.header.address
  const address = a
    ? [[a.street, a.number].filter(Boolean).join(', '), a.complement, a.district, [a.city, a.state].filter(Boolean).join('/')].filter(Boolean).join(' · ')
    : ''
  const rows: [string, string][] = [
    ['Obra', diary.project ? `${diary.project.code} — ${diary.project.name}` : '—'],
    ['Endereço', address || '—'],
    ['Responsável técnico', diary.header.technical_manager ?? '—'],
    ['Encarregado', diary.header.foreman ?? '—'],
    ['Início da obra', formatDateOrDash(diary.header.start_date)],
    ['Previsão de término', formatDateOrDash(diary.header.expected_end_date)],
    ['Lançado por', diary.author?.name ?? '—'],
    ['Aprovado por', diary.approved_by?.name ?? '—'],
  ]
  return (
    <dl className="grid gap-x-6 gap-y-2 sm:grid-cols-2 lg:grid-cols-4 print:grid-cols-4">
      {rows.map(([label, value]) => (
        <div key={label} className="min-w-0">
          <dt className="text-muted-foreground text-xs">{label}</dt>
          <dd className="text-sm font-medium break-words">{value}</dd>
        </div>
      ))}
    </dl>
  )
}

function Block({ title, empty, children }: { title: string; empty: boolean; children: ReactNode }) {
  return (
    <Panel title={title} className="print:shadow-none">
      {empty ? <p className="text-muted-foreground px-4 py-3 text-sm">Sem lançamento.</p> : children}
    </Panel>
  )
}

/** `screen`: texto que aparece na tela e não sai no PDF. */
function Lines({ items }: { items: { main: string; side?: string; detail?: string; screen?: string }[] }) {
  return (
    <ul className="divide-y">
      {items.map((item, i) => (
        <li key={i} className="px-4 py-2 text-sm break-inside-avoid">
          <div className="flex flex-wrap items-baseline justify-between gap-x-4">
            <span className="min-w-0 font-medium break-words">{item.main}</span>
            {item.side && <span className="tabular-nums">{item.side}</span>}
          </div>
          {item.detail && <p className="text-muted-foreground text-xs whitespace-pre-line">{item.detail}</p>}
          {item.screen && <p className="text-muted-foreground text-xs whitespace-pre-line print:hidden">{item.screen}</p>}
        </li>
      ))}
    </ul>
  )
}

const hours = (value: string | null) => (value === null ? '' : ` · ${formatQuantity(value)} h`)

/** Conteúdo do RDO só para leitura: usado no detalhe (enviado/aprovado) e na impressão. */
export function DiaryView({ diary }: { diary: Diary }) {
  const executed = diary.activities.filter((a) => a.status === 'executed')
  const paralyzed = diary.activities.filter((a) => a.status === 'paralyzed')
  const occurrences = diary.occurrences.filter((o) => o.kind === 'occurrence')
  const comments = diary.occurrences.filter((o) => o.kind === 'comment')
  const people = diary.labor.reduce((sum, l) => sum + l.headcount, 0)

  return (
    <div className="grid gap-4 lg:grid-cols-2 print:grid-cols-2 print:gap-2">
      <Panel title="Clima" className="print:shadow-none">
        <ul className="divide-y">
          {periods.map((p) => {
            const weather = diary[`weather_${p.id}`]
            return (
              <li key={p.id} className="flex justify-between gap-3 px-4 py-2 text-sm">
                <span className="font-medium">{p.label}</span>
                <span>
                  {weather ? weatherLabels[weather] : '—'}
                  {weather && weather !== 'none' ? ` · ${diary[`workable_${p.id}`] ? 'praticável' : 'impraticável'}` : ''}
                </span>
              </li>
            )
          })}
        </ul>
      </Panel>
      <Block title="Horas produtivas" empty={diary.productive_hours.length === 0}>
        <Lines items={diary.productive_hours.map((p) => ({ main: `${p.start} às ${p.end}` }))} />
      </Block>

      <Block title={`Mão de obra (${people})`} empty={diary.labor.length === 0}>
        <Lines items={diary.labor.map((l) => ({ main: l.description, side: `${l.headcount} ${l.headcount === 1 ? 'pessoa' : 'pessoas'}${hours(l.hours)}` }))} />
      </Block>
      <Block title={`Ausências (${diary.absences.length})`} empty={diary.absences.length === 0}>
        <Lines items={diary.absences.map((a) => ({ main: a.description, detail: a.reason_name ?? 'Sem justificativa', screen: a.note ?? undefined }))} />
      </Block>
      <Block title="Equipamentos" empty={diary.equipment.length === 0}>
        <Lines items={diary.equipment.map((e) => ({ main: e.description, side: e.hours_used === null ? undefined : `${formatQuantity(e.hours_used)} h` }))} />
      </Block>

      <Block title="Atividades executadas" empty={executed.length === 0}>
        <Lines
          items={executed.map((a) => ({
            main: a.description,
            side: a.mode === 'quantity' ? `${formatQuantity(a.quantity ?? '0')} ${a.unit_code ?? ''}`.trim() : `${formatQuantity(a.percent ?? '0')}%`,
            detail: a.applied_percent === null ? undefined : `Somado ao cronograma: ${formatQuantity(a.applied_percent)}%`,
          }))}
        />
      </Block>
      <Block title="Atividades paralisadas" empty={paralyzed.length === 0}>
        <Lines items={paralyzed.map((a) => ({ main: a.description, detail: a.reason ?? undefined }))} />
      </Block>

      <Block title="Materiais" empty={diary.materials.length === 0}>
        <Lines
          items={diary.materials.map((m) => ({
            main: m.description,
            side: `${formatQuantity(m.quantity)} ${m.unit_code}`,
            detail: [m.movement === 'received' ? 'Recebido' : 'Utilizado', m.supplier?.name, m.purchase_request_code].filter(Boolean).join(' · '),
          }))}
        />
      </Block>
      <Block title="Ocorrências" empty={occurrences.length === 0}>
        <Lines items={occurrences.map((o) => ({ main: o.description, detail: o.impact ? `Impacto: ${o.impact}` : undefined }))} />
      </Block>

      <Block title="Comentários" empty={comments.length === 0 && !diary.notes}>
        <Lines items={[...(diary.notes ? [{ main: 'Observações gerais', detail: diary.notes }] : []), ...comments.map((o) => ({ main: o.description }))]} />
      </Block>
      <Block title="Visitas" empty={diary.visits.length === 0}>
        <Lines
          items={diary.visits.map((v) => ({
            main: [v.visitor_name, v.organization].filter(Boolean).join(' — '),
            side: v.arrived_at || v.left_at ? `${v.arrived_at ?? '—'} às ${v.left_at ?? '—'}` : undefined,
            detail: v.purpose ?? undefined,
          }))}
        />
      </Block>
    </div>
  )
}
