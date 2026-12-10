import { http } from '@/lib/http'

export interface TimesheetRow {
  uuid: string
  name: string
  job_title: string | null
  days: number
  hours: string
  overtime_hours: string
  daily_rate: string | null
  overtime_rate: string | null
  base: string
  overtime: string
  total: string
}

export interface Timesheet {
  standard_hours: number
  employees: TimesheetRow[]
  daily: { date: string; employee_uuid: string; employee: string; project: string; project_uuid: string; job_title: string | null; hours: string }[]
  projects: { uuid: string; code: string; name: string; workers: number; days: number; hours: string; total: string }[]
  totals: { days: number; hours: string; base: string; overtime: string; total: string }
}

export const hrApi = {
  timesheet: (from: string, to: string) => http<{ data: Timesheet }>('/hr/timesheet', { query: { from, to } }).then((r) => r.data),
}

/** CSV para planilha (separador ";" e vírgula decimal, como o Excel em português espera). */
export function toCsv(header: string[], rows: (string | number)[][]): string {
  const cell = (v: string | number) => {
    const text = typeof v === 'number' ? String(v) : /^-?\d+\.\d+$/.test(v) ? v.replace('.', ',') : v
    // texto que começa com =, +, - ou @ viraria fórmula na planilha
    const safe = /^[=+\-@]/.test(text) ? `'${text}` : text
    return `"${safe.replace(/"/g, '""')}"`
  }
  return [header, ...rows].map((r) => r.map(cell).join(';')).join('\r\n')
}

export interface AttendanceRow {
  uuid: string
  name: string
  labor_type: 'direct' | 'indirect' | null
  projects: string[]
  id: number | null
  absence_reason_id: number | null
  note: string | null
  files_count: number
}

export const attendanceApi = {
  day: (date: string) => http<{ data: AttendanceRow[] }>('/hr/attendance', { query: { date } }).then((r) => r.data),
  save: (body: { employee_uuid: string; date: string; absence_reason_id?: number | null; note?: string | null }) =>
    http<{ data: { id: number } }>('/hr/attendance', { method: 'PUT', body }).then((r) => r.data),
  remove: (id: number) => http<void>(`/hr/attendance/${id}`, { method: 'DELETE' }),
}
