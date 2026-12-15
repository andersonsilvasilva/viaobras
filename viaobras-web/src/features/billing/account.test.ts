import { describe, expect, it } from 'vitest'
import { billingNotice, type BillingState } from './account'

const base: BillingState = { state: 'ok', overdue_days: 0, oldest_due_on: null, last_normal_day: null, grace_days: 10 }

describe('aviso de atraso', () => {
  it('em dia ou sem dado: nenhum aviso', () => {
    expect(billingNotice(base, true)).toBeNull()
    expect(billingNotice(null, true)).toBeNull()
    expect(billingNotice(undefined, false)).toBeNull()
  })

  it('em atraso: avisa os dias e até quando a organização segue liberada', () => {
    const n = billingNotice({ ...base, state: 'overdue', overdue_days: 1, last_normal_day: '2026-12-26' }, true)
    expect(n?.tone).toBe('warning')
    expect(n?.text).toContain('Vencida há 1 dia.')
    expect(n?.text).toContain('26/12/2026')
    expect(n?.text).toContain('Minha assinatura')
  })

  it('somente consulta: tom de alerta e orientação diferente para quem não é administrador', () => {
    const admin = billingNotice({ ...base, state: 'read_only', overdue_days: 11 }, true)
    const member = billingNotice({ ...base, state: 'read_only', overdue_days: 11 }, false)
    expect(admin?.tone).toBe('danger')
    expect(admin?.title).toBe('Organização somente para consulta')
    expect(admin?.text).toContain('11 dias')
    expect(admin?.text).toContain('Pague em Minha assinatura')
    expect(member?.text).toContain('Peça ao administrador')
    expect(member?.text).not.toContain('Minha assinatura')
  })
})
