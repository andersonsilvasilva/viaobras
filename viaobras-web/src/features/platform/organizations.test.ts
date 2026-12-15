import { describe, expect, it } from 'vitest'
import { confirmsName, planBody, usage } from './organizations'

describe('plano da organização', () => {
  it('só o Enterprise envia limites digitados; vazio ou inválido = sem limite', () => {
    expect(planBody({ plan: 'pro', max_users: '99', max_active_projects: '99' })).toEqual({ plan: 'pro', max_users: null, max_active_projects: null })
    expect(planBody({ plan: 'enterprise', max_users: ' 40 ', max_active_projects: '0' })).toEqual({ plan: 'enterprise', max_users: 40, max_active_projects: null })
    expect(planBody({ plan: '', max_users: '3', max_active_projects: '' })).toEqual({ plan: null, max_users: null, max_active_projects: null })
  })

  it('mostra o uso em relação ao limite', () => {
    expect([usage(1, 2), usage(7, null)]).toEqual(['1 de 2', '7 (sem limite)'])
  })

  it('a exclusão só vale com o nome digitado, sem diferenciar maiúsculas', () => {
    expect([confirmsName(' demo construtora ', 'DEMO Construtora'), confirmsName('outra', 'DEMO Construtora'), confirmsName('', '')]).toEqual([true, false, false])
  })
})
