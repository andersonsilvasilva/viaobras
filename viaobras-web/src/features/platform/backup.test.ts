import { describe, expect, it } from 'vitest'
import { isBusy, isStale, stamp, type BackupStatus } from './backup'

const base: BackupStatus = {
  connected: true, updated_at: '2026-12-16T10:00:00Z', last_backup_at: null, last_failure_at: null, last_integrity_at: null,
  running: null, last_request: null, pending: null, snapshots_updated_at: null, snapshots: [],
}

describe('backup da plataforma', () => {
  it('fica ocupado com pedido esperando ou rodando, mas não com pedido sem resposta', () => {
    expect(isBusy(undefined)).toBe(false)
    expect(isBusy(base)).toBe(false)
    expect(isBusy({ ...base, running: { action: 'run', started_at: null } })).toBe(true)
    expect(isBusy({ ...base, pending: { action: 'run', requested_at: null, unanswered: false } })).toBe(true)
    expect(isBusy({ ...base, pending: { action: 'run', requested_at: null, unanswered: true } })).toBe(false)
  })

  it('avisa quando o servidor está sem atualizar há mais de 20 minutos ou desconectado', () => {
    const at = Date.parse('2026-12-16T10:10:00Z')
    expect(isStale(base, at)).toBe(false)
    expect(isStale(base, Date.parse('2026-12-16T10:30:00Z'))).toBe(true)
    expect(isStale({ ...base, connected: false }, at)).toBe(true)
  })

  it('mostra "nunca" sem data e trata hora sem fuso como UTC', () => {
    expect(stamp(null)).toBe('nunca')
    expect(stamp('2026-12-16T06:00:00')).toBe(stamp('2026-12-16T06:00:00Z'))
    expect(stamp('lixo')).toBe('—')
  })
})
