import { describe, expect, it } from 'vitest'
import { fromCents, hoursLabel, monthLabel, splitCents, toCents } from './payroll'

describe('folha e pagamentos', () => {
  it('divide por obra sem perder centavos', () => {
    expect(splitCents(10000, 3)).toEqual([3334, 3333, 3333])
    expect(splitCents(500, 0)).toEqual([])
    expect(fromCents(toCents('1234,56'))).toBe('1234.56')
  })

  it('escreve horas e mês como na folha', () => {
    expect(hoursLabel(90)).toBe('01:30')
    expect(hoursLabel(0)).toBe('')
    expect(monthLabel('2026-01')).toBe('01/2026')
  })
})
