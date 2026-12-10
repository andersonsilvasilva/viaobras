import { describe, expect, it } from 'vitest'
import { toCsv } from './api'

describe('exportação do relatório de efetivos', () => {
  it('usa vírgula decimal, escapa aspas e neutraliza fórmulas', () => {
    expect(toCsv(['Nome', 'Total'], [['Ana "A"', '360.00'], ['=1+1', 2]])).toBe('"Nome";"Total"\r\n"Ana ""A""";"360,00"\r\n"\'=1+1";"2"')
  })
})
