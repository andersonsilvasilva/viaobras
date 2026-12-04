import { describe, expect, it } from 'vitest'
import { parseNumber, suggestCode, withBdi } from './itemForm'

describe('item do contrato — ajudas de preenchimento', () => {
  it('sugere o próximo código na sequência, sem repetir um já usado', () => {
    expect([suggestCode([]), suggestCode(['1', '2']), suggestCode(['1.1', '1.2']), suggestCode(['3', '2']), suggestCode(['CI']), suggestCode([null])]).toEqual(['1', '3', '1.3', '4', '', '1'])
  })

  it('entende números em português e respeita as casas', () => {
    expect([parseNumber('1.234,56', 2), parseNumber('2,5', 4), parseNumber('10', 2)]).toEqual(['1234.56', '2.5', '10'])
    expect([parseNumber('1,234', 2), parseNumber('-1', 2), parseNumber('abc', 2), parseNumber('', 2)]).toEqual([null, null, null, null])
  })

  it('soma o BDI ao custo de referência', () => {
    expect([withBdi('100.00', ''), withBdi('100.00', '25'), withBdi('37.54', '22,5')]).toEqual(['100.00', '125.00', '45.99'])
  })
})
