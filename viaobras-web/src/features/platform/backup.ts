import { http } from '@/lib/http'

/** Plataforma → Backup: situação das cópias e pedidos manuais (só o administrador da plataforma). */

export type BackupAction = 'run' | 'restore-test'

export interface BackupStatus {
  connected: boolean
  updated_at: string | null
  last_backup_at: string | null
  last_failure_at: string | null
  last_integrity_at: string | null
  running: { action: BackupAction; started_at: string | null } | null
  last_request: { action: BackupAction; finished_at: string | null; ok: boolean; message: string | null } | null
  pending: { action: BackupAction; requested_at: string | null; unanswered: boolean } | null
  snapshots_updated_at: string | null
  snapshots: { id: string; time: string }[]
}

export const ACTION_LABEL: Record<BackupAction, string> = {
  run: 'Fazer backup agora',
  'restore-test': 'Testar restauração',
}

export const backupApi = {
  status: () => http<{ data: BackupStatus }>('/platform/backup').then((r) => r.data),
  request: (action: BackupAction, current_password: string) =>
    http<{ data: BackupStatus }>(`/platform/backup/${action}`, { method: 'POST', body: { current_password } }).then((r) => r.data),
}

/** Enquanto houver pedido esperando ou rodando, a tela confere a cada poucos segundos. */
export function isBusy(status: BackupStatus | undefined): boolean {
  return !!status && (status.running !== null || (status.pending !== null && !status.pending.unanswered))
}

/** Há tempo demais sem notícia do servidor (ele atualiza o status a cada minuto). */
export function isStale(status: BackupStatus, now = Date.now(), minutes = 20): boolean {
  if (!status.connected || !status.updated_at) return true
  return now - new Date(status.updated_at).getTime() > minutes * 60_000
}

/** Data e hora no horário do navegador; o servidor grava em UTC. */
export function stamp(value: string | null): string {
  if (!value) return 'nunca'
  const iso = /(?:Z|[+-]\d\d:?\d\d)$/.test(value) ? value : `${value}Z`
  const d = new Date(iso)
  return Number.isNaN(d.getTime()) ? '—' : d.toLocaleString('pt-BR', { dateStyle: 'short', timeStyle: 'short' })
}
