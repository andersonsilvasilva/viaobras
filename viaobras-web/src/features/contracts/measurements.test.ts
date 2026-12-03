import { describe, expect, it } from 'vitest'
import { measuredPercent, parseQuantity, quantityInput } from './measurements'

describe('boletim de medição — quantidades', () => {
  it('entende o jeito brasileiro de digitar, aceita correção negativa e recusa o que não é número', () => {
    expect(['4', '2,5', '1.234,5', '-1', ''].map(parseQuantity)).toEqual(['4', '2.5', '1234.5', '-1', '0'])
    expect(['abc', '1,23456', '1,2,3'].map(parseQuantity)).toEqual([null, null, null])
  })

  it('preenche o campo sem zeros sobrando e deixa o zero em branco', () => {
    expect(['4.0000', '1234.5000', '0.0000'].map(quantityInput)).toEqual(['4', '1234,5', ''])
  })

  it('calcula o percentual medido sem dividir por zero', () => {
    expect([measuredPercent('150', '600'), measuredPercent('10', '0')]).toEqual([25, 0])
  })
})
