import type { StatusTone } from '@/components/data-display/indicators'
import type { Page } from '@/features/registry/api'
import { http, type Query } from '@/lib/http'

/** RDO — Relatório Diário de Obra (Fase 6C). Quantidades e horas chegam como TEXTO exato; a API decide o que cada um pode fazer. */

export type DiaryStatus = 'draft' | 'submitted' | 'approved'
export type DiaryAction = 'submit' | 'send_back' | 'approve'
export type Weather = 'clear' | 'cloudy' | 'rain' | 'none'
export type Period = 'morning' | 'afternoon' | 'night'

type Person = { uuid: string; name: string }
type Neighbor = { uuid: string; number: number; date: string } | null

export interface ProductivePeriod {
  start: string
  end: string
}

export interface DiaryLaborRow {
  employee_uuid: string | null
  job_title_id: number | null
  description: string
  headcount: number
  hours: string | null
}

export interface DiaryAbsenceRow {
  employee_uuid: string
  description: string
  absence_reason_id: number | null
  reason_name: string | null
  note: string | null
}

export interface DiaryEquipmentRow {
  equipment_uuid: string | null
  description: string
  hours_used: string | null
}

export interface DiaryActivityRow {
  task_id: number | null
  description: string
  status: 'executed' | 'paralyzed'
  mode: 'quantity' | 'percent' | null
  quantity: string | null
  percent: string | null
  applied_percent: string | null
  reason: string | null
  unit_code: string | null
}

export interface DiaryMaterialRow {
  movement: 'received' | 'used'
  resource_uuid: string | null
  description: string
  unit_code: string
  quantity: string
  supplier: Person | null
  purchase_request_item_id: number | null
  purchase_request_code: string | null
}

export interface DiaryOccurrenceRow {
  kind: 'occurrence' | 'comment'
  description: string
  impact: string | null
}

export interface DiaryVisitRow {
  visitor_name: string
  organization: string | null
  purpose: string | null
  arrived_at: string | null
  left_at: string | null
}

export interface DiaryListItem {
  uuid: string
  number: number
  date: string
  status: DiaryStatus
  weather_morning: Weather | null
  weather_afternoon: Weather | null
  weather_night: Weather | null
  workable_morning: boolean
  workable_afternoon: boolean
  workable_night: boolean
  submitted_at: string | null
  approved_at: string | null
  approved_by_author: boolean
  project?: { uuid: string; code: string; name: string }
  author?: Person | null
  approved_by?: Person | null
  photos_count?: number
}

export interface Diary extends DiaryListItem {
  notes: string | null
  productive_hours: ProductivePeriod[]
  labor: DiaryLaborRow[]
  absences: DiaryAbsenceRow[]
  equipment: DiaryEquipmentRow[]
  activities: DiaryActivityRow[]
  materials: DiaryMaterialRow[]
  occurrences: DiaryOccurrenceRow[]
  visits: DiaryVisitRow[]
  history: { action: DiaryAction; from: DiaryStatus; to: DiaryStatus; reason: string | null; at: string; by: Person | null }[]
  abilities: { edit: boolean; delete: boolean; actions: DiaryAction[] }
  header: {
    address: { street: string | null; number: string | null; complement: string | null; district: string | null; city: string | null; state: string | null; postal_code: string | null } | null
    technical_manager: string | null
    foreman: string | null
    start_date: string | null
    expected_end_date: string | null
  }
  previous: Neighbor
  next: Neighbor
}

export interface DiaryOptions {
  productive_hours: ProductivePeriod[]
  team: Person[]
  /** funcionários da empresa da obra na data */
  employees: Person[]
  absence_reasons: { id: number; name: string }[]
  /** justificativas que o RH já registrou na data */
  attendances: { employee_uuid: string; absence_reason_id: number }[]
  job_titles: { id: number; name: string }[]
  equipment: Person[]
  tasks: { id: number; wbs: string; name: string; unit_code: string | null; quantity: string | null; percent_complete: string | null }[]
  suppliers: Person[]
  request_items: { id: number; code: string; description: string; unit_code: string; quantity: string }[]
}

export interface DiarySummary {
  total: number
  drafts: number
  submitted: number
  awaiting_my_approval: number
}

export interface ProgressLine {
  activity_id: number
  task_id: number | null
  description: string
  from: string | null
  to: string | null
  applied: string
  warning: string | null
}

export interface DiaryPhoto {
  uuid: string
  caption: string
  mime_type: string | null
  size_bytes: number | null
  created_at: string | null
}

type Body = Record<string, unknown>
const one = (uuid: string) => `/diaries/${uuid}`
const data = <T,>(r: { data: T }) => r.data

export const diaryApi = {
  list: (query?: Query) => http<Page<DiaryListItem>>('/diaries', { query }),
  summary: (project_uuid?: string) => http<{ data: DiarySummary }>('/diaries/summary', { query: { project_uuid } }).then(data),
  options: (project_uuid: string, date: string) => http<{ data: DiaryOptions }>('/diaries/options', { query: { project_uuid, date } }).then(data),
  get: (uuid: string) => http<{ data: Diary }>(one(uuid)).then(data),
  create: (project_uuid: string, date: string) => http<{ data: Diary }>('/diaries', { method: 'POST', body: { project_uuid, date } }).then(data),
  update: (uuid: string, body: Body) => http<{ data: Diary }>(one(uuid), { method: 'PUT', body }).then(data),
  remove: (uuid: string) => http<void>(one(uuid), { method: 'DELETE' }),
  copyPrevious: (uuid: string) => http<{ data: Diary; copied: { from_number: number; skipped: string[] } }>(`${one(uuid)}/copy-previous`, { method: 'POST' }),
  preview: (uuid: string) => http<{ data: ProgressLine[] }>(`${one(uuid)}/progress-preview`).then(data),
  workflow: (uuid: string, action: DiaryAction, reason: string | null) =>
    http<{ data: Diary; progress: ProgressLine[] }>(`${one(uuid)}/workflow/${action}`, { method: 'POST', body: { reason } }),
  photos: (uuid: string) => http<{ data: DiaryPhoto[] }>(`${one(uuid)}/photos`).then(data),
  addPhoto: (uuid: string, file: File, caption: string) => {
    const form = new FormData()
    form.append('file', file)
    if (caption) form.append('caption', caption)
    return http<{ data: DiaryPhoto }>(`${one(uuid)}/photos`, { method: 'POST', body: form }).then(data)
  },
  photoUrl: (uuid: string, photo: string) => http<{ data: { url: string } }>(`${one(uuid)}/photos/${photo}/url`, { method: 'POST' }).then(data),
  removePhoto: (uuid: string, photo: string) => http<void>(`${one(uuid)}/photos/${photo}`, { method: 'DELETE' }),
}

export const statusMeta: Record<DiaryStatus, { label: string; tone: StatusTone }> = {
  draft: { label: 'Rascunho', tone: 'neutral' },
  submitted: { label: 'Aguardando aprovação', tone: 'warning' },
  approved: { label: 'Aprovado', tone: 'success' },
}

export const actionMeta: Record<DiaryAction, { label: string; past: string; help: string }> = {
  submit: { label: 'Enviar para aprovação', past: 'Enviado', help: 'Depois de enviado, o RDO só muda se for devolvido.' },
  send_back: { label: 'Devolver para ajuste', past: 'Devolvido para ajuste', help: 'Volta a rascunho para quem lança corrigir.' },
  approve: { label: 'Aprovar', past: 'Aprovado', help: 'Depois de aprovado o RDO não muda mais.' },
}

export const weatherLabels: Record<Weather, string> = { clear: 'Claro', cloudy: 'Nublado', rain: 'Chuvoso', none: 'Sem expediente' }
export const periods: { id: Period; label: string }[] = [
  { id: 'morning', label: 'Manhã' },
  { id: 'afternoon', label: 'Tarde' },
  { id: 'night', label: 'Noite' },
]
