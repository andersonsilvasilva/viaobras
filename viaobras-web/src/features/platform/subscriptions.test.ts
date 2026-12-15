import { describe, expect, it } from 'vitest'
import { chargeSituation, invoiceSituation, moneyBody, subscriptionSituation, todayIso, validDueDay } from './subscriptions'

describe('assinaturas', () => {
  it('envia o valor com 2 casas, sem erro de ponto flutuante', () => {
    expect([moneyBody(299), moneyBody(1199.9), moneyBody(0.1 + 0.2)]).toEqual(['299.00', '1199.90', '0.30'])
  })

  it('diz a situação da cobrança, com os dias de atraso no singular e no plural', () => {
    expect(invoiceSituation({ situation: 'paid', days_overdue: 0 })).toEqual({ label: 'Paga', tone: 'success' })
    expect(invoiceSituation({ situation: 'pending', days_overdue: 0 }).tone).toBe('warning')
    expect(invoiceSituation({ situation: 'overdue', days_overdue: 1 }).label).toBe('Vencida há 1 dia')
    expect(invoiceSituation({ situation: 'overdue', days_overdue: 5 }).label).toBe('Vencida há 5 dias')
    expect(invoiceSituation({ situation: 'cancelled', days_overdue: 0 }).tone).toBe('neutral')
  })

  it('a assinatura cancelada não aparece como atrasada', () => {
    expect(subscriptionSituation({ status: 'cancelled', overdue_count: 2, oldest_overdue_days: 9 }).label).toBe('Cancelada')
    expect(subscriptionSituation({ status: 'active', overdue_count: 1, oldest_overdue_days: 3 })).toEqual({ label: 'Em atraso há 3 dias', tone: 'danger' })
    expect(subscriptionSituation({ status: 'active', overdue_count: 0, oldest_overdue_days: 0 }).label).toBe('Em dia')
  })

  it('o vencimento vale só do dia 1 ao 28', () => {
    expect([validDueDay('2026-12-28'), validDueDay('2026-12-29'), validDueDay('2026-12-01'), validDueDay('')]).toEqual([true, false, true, false])
  })

  it('hoje no formato da API', () => {
    expect(todayIso(new Date(2026, 11, 5))).toBe('2026-12-05')
  })
})

describe('chargeSituation', () => {
  it('mostra se o PIX ou link está valendo, pago, vencido ou cancelado', () => {
    expect(chargeSituation({ status: 'pending', usable: true })).toBe('Válido')
    expect(chargeSituation({ status: 'pending', usable: false })).toBe('Vencido')
    expect(chargeSituation({ status: 'expired', usable: false })).toBe('Vencido')
    expect(chargeSituation({ status: 'paid', usable: false })).toBe('Pago')
    expect(chargeSituation({ status: 'cancelled', usable: false })).toBe('Cancelado')
  })
})
