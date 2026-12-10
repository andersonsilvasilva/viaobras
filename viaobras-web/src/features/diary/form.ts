import { formatQuantity, parseQuantity } from '@/features/supplies/form'
import type { Diary, Period, ProductivePeriod, Weather } from './api'

/** Estado do formulário do rascunho e o que vai para a API. Números são digitados em português ("7,5"). */

export interface LaborForm {
  employee_uuid: string | null
  job_title_id: number | null
  label: string
  headcount: string
  hours: string
}
export interface AbsenceForm {
  employee_uuid: string
  label: string
  absence_reason_id: number | null
  note: string
}
export interface EquipmentForm {
  equipment_uuid: string | null
  description: string
  hours_used: string
}
export interface ActivityForm {
  /** null = a atividade foi excluída do planejamento depois do lançamento */
  task_id: number | null
  description: string
  status: 'executed' | 'paralyzed'
  mode: 'quantity' | 'percent'
  value: string
  reason: string
}
export interface MaterialForm {
  movement: 'received' | 'used'
  resource_uuid: string | null
  description: string
  unit_code: string
  quantity: string
  supplier: { uuid: string; name: string } | null
  item_id: number | null
  item_code: string | null
}
export interface OccurrenceForm {
  kind: 'occurrence' | 'comment'
  description: string
  impact: string
}
export interface VisitForm {
  visitor_name: string
  organization: string
  purpose: string
  arrived_at: string
  left_at: string
}

export interface DiaryForm {
  weather: Record<Period, Weather | ''>
  workable: Record<Period, boolean>
  notes: string
  hours: ProductivePeriod[]
  labor: LaborForm[]
  absences: AbsenceForm[]
  equipment: EquipmentForm[]
  activities: ActivityForm[]
  materials: MaterialForm[]
  occurrences: OccurrenceForm[]
  visits: VisitForm[]
}

const typed = (value: string | null) => (value === null ? '' : formatQuantity(value))

export function toForm(diary: Diary): DiaryForm {
  return {
    weather: { morning: diary.weather_morning ?? '', afternoon: diary.weather_afternoon ?? '', night: diary.weather_night ?? '' },
    workable: { morning: diary.workable_morning, afternoon: diary.workable_afternoon, night: diary.workable_night },
    notes: diary.notes ?? '',
    hours: diary.productive_hours.map((p) => ({ start: p.start, end: p.end })),
    labor: diary.labor.map((l) => ({
      employee_uuid: l.employee_uuid,
      job_title_id: l.job_title_id,
      label: l.description,
      headcount: String(l.headcount),
      hours: typed(l.hours),
    })),
    absences: diary.absences.map((a) => ({ employee_uuid: a.employee_uuid, label: a.description, absence_reason_id: a.absence_reason_id, note: a.note ?? '' })),
    equipment: diary.equipment.map((e) => ({ equipment_uuid: e.equipment_uuid, description: e.description, hours_used: typed(e.hours_used) })),
    activities: diary.activities.map((a) => ({
      task_id: a.task_id,
      description: a.description,
      status: a.status,
      mode: a.mode ?? 'percent',
      value: typed(a.mode === 'quantity' ? a.quantity : a.percent),
      reason: a.reason ?? '',
    })),
    materials: diary.materials.map((m) => ({
      movement: m.movement,
      resource_uuid: m.resource_uuid,
      description: m.description,
      unit_code: m.unit_code,
      quantity: formatQuantity(m.quantity),
      supplier: m.supplier,
      item_id: m.purchase_request_item_id,
      item_code: m.purchase_request_code,
    })),
    occurrences: diary.occurrences.map((o) => ({ kind: o.kind, description: o.description, impact: o.impact ?? '' })),
    visits: diary.visits.map((v) => ({
      visitor_name: v.visitor_name,
      organization: v.organization ?? '',
      purpose: v.purpose ?? '',
      arrived_at: v.arrived_at ?? '',
      left_at: v.left_at ?? '',
    })),
  }
}

/** Vazio → null; "7,5" → "7.5". O que não for número segue como digitado, para a API recusar. */
const amount = (value: string) => (value.trim() === '' ? null : (parseQuantity(value, true) ?? value.trim()))
const text = (value: string) => value.trim() || null

function fullBody(form: DiaryForm) {
  return {
    weather_morning: form.weather.morning || null,
    weather_afternoon: form.weather.afternoon || null,
    weather_night: form.weather.night || null,
    workable_morning: form.workable.morning,
    workable_afternoon: form.workable.afternoon,
    workable_night: form.workable.night,
    notes: text(form.notes),
    productive_hours: form.hours.filter((p) => p.start || p.end),
    labor: form.labor.map((l) => ({
      ...(l.employee_uuid ? { employee_uuid: l.employee_uuid } : { job_title_id: l.job_title_id, headcount: amount(l.headcount) }),
      hours: amount(l.hours),
    })),
    absences: form.absences.map((a) => ({ employee_uuid: a.employee_uuid, absence_reason_id: a.absence_reason_id, note: text(a.note) })),
    equipment: form.equipment.map((e) => ({
      ...(e.equipment_uuid ? { equipment_uuid: e.equipment_uuid } : { description: e.description.trim() }),
      hours_used: amount(e.hours_used),
    })),
    // lançamento de atividade excluída do planejamento não pode ser reenviado
    activities: form.activities
      .filter((a) => a.task_id !== null)
      .map((a) =>
        a.status === 'paralyzed'
          ? { task_id: a.task_id, status: a.status, reason: a.reason.trim() }
          : { task_id: a.task_id, status: a.status, mode: a.mode, [a.mode]: amount(a.value) },
      ),
    materials: form.materials.map((m) => ({
      movement: m.movement,
      ...(m.resource_uuid ? { resource_uuid: m.resource_uuid } : { description: m.description.trim(), unit_code: m.unit_code.trim() }),
      quantity: amount(m.quantity),
      ...(m.movement === 'received' ? { supplier_uuid: m.supplier?.uuid ?? null, purchase_request_item_id: m.item_id } : {}),
    })),
    occurrences: form.occurrences.map((o) => ({ kind: o.kind, description: o.description.trim(), impact: o.kind === 'occurrence' ? text(o.impact) : null })),
    visits: form.visits.map((v) => ({
      visitor_name: v.visitor_name.trim(),
      organization: text(v.organization),
      purpose: text(v.purpose),
      arrived_at: v.arrived_at || null,
      left_at: v.left_at || null,
    })),
  }
}

/**
 * Só o que mudou desde a abertura: cada bloco enviado substitui o bloco inteiro, então não reenviar o resto evita
 * apagar o que outra pessoa lançou em outro bloco (o diário é preenchido a várias mãos, D-P141).
 */
export function changes(initial: DiaryForm, form: DiaryForm): Record<string, unknown> {
  const before: Record<string, unknown> = fullBody(initial)
  return Object.fromEntries(Object.entries(fullBody(form)).filter(([key, value]) => JSON.stringify(value) !== JSON.stringify(before[key])))
}

const positive = (value: string, max?: number) => {
  const parsed = parseQuantity(value)
  return parsed !== null && (max === undefined || Number(parsed) <= max)
}

/** O que falta antes de salvar, em frases que apontam o bloco e a linha. */
export function formProblems(form: DiaryForm): string[] {
  const problems: string[] = []
  const line = (block: string, index: number, message: string) => problems.push(`${block}, linha ${index + 1}: ${message}`)

  form.hours.forEach((p, i) => {
    if ((p.start || p.end) && (!p.start || !p.end || p.end <= p.start)) line('Horas produtivas', i, 'informe início e término, com o término depois do início.')
  })
  form.labor.forEach((l, i) => {
    if (!l.employee_uuid && !/^[1-9]\d{0,3}$/.test(l.headcount.trim())) line('Mão de obra', i, 'informe quantas pessoas.')
    if (l.hours.trim() && !positive(l.hours, 24)) line('Mão de obra', i, 'as horas ficam entre 0 e 24.')
  })
  form.absences.forEach((a, i) => {
    if (form.labor.some((l) => l.employee_uuid === a.employee_uuid)) line('Ausências do dia', i, `${a.label} também está em Mão de obra.`)
  })
  form.equipment.forEach((e, i) => {
    if (!e.equipment_uuid && !e.description.trim()) line('Equipamento', i, 'descreva o equipamento.')
    if (e.hours_used.trim() && !positive(e.hours_used, 24)) line('Equipamento', i, 'as horas ficam entre 0 e 24.')
  })
  form.activities.forEach((a, i) => {
    if (a.task_id === null) return
    const block = a.status === 'executed' ? 'Atividades executadas' : 'Atividades paralisadas'
    const index = form.activities.filter((x, j) => x.status === a.status && j < i).length
    if (a.status === 'paralyzed' && !a.reason.trim()) line(block, index, 'informe o motivo da paralisação.')
    if (a.status === 'executed' && !positive(a.value, a.mode === 'percent' ? 100 : undefined)) {
      line(block, index, a.mode === 'percent' ? 'informe o percentual do dia (até 100).' : 'informe a quantidade executada no dia.')
    }
  })
  form.materials.forEach((m, i) => {
    if (!m.resource_uuid && (!m.description.trim() || !m.unit_code.trim())) line('Materiais', i, 'informe descrição e unidade.')
    if (!positive(m.quantity)) line('Materiais', i, 'a quantidade deve ser maior que zero.')
  })
  form.occurrences.forEach((o, i) => {
    if (!o.description.trim()) line(o.kind === 'comment' ? 'Comentários' : 'Ocorrências', form.occurrences.filter((x, j) => x.kind === o.kind && j < i).length, 'escreva a descrição.')
  })
  form.visits.forEach((v, i) => {
    if (!v.visitor_name.trim()) line('Visitas', i, 'informe o nome de quem visitou.')
    if (v.arrived_at && v.left_at && v.left_at < v.arrived_at) line('Visitas', i, 'a saída não pode ser antes da chegada.')
  })
  return problems
}

/** Hoje no fuso do navegador (YYYY-MM-DD). A API confere de novo no fuso da operação. */
export const today = (now = new Date()) => `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`

export function addDays(iso: string, days: number): string {
  const date = new Date(`${iso}T00:00:00Z`)
  date.setUTCDate(date.getUTCDate() + days)
  return date.toISOString().slice(0, 10)
}

/** "sexta-feira, 03/12/2026" */
export const longDate = (iso: string) =>
  new Date(`${iso}T00:00:00Z`).toLocaleDateString('pt-BR', { timeZone: 'UTC', weekday: 'long', day: '2-digit', month: '2-digit', year: 'numeric' })
