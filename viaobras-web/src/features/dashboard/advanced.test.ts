import { describe, expect, it } from 'vitest'
import { advancedQuery, change } from './advanced'

describe('Dashboard avançado', () => {
  it('só envia o período completo e a obra escolhida', () => {
    expect(advancedQuery({ from: '', to: '', project_uuid: '' })).toBe('')
    expect(advancedQuery({ from: '2026-11-01', to: '', project_uuid: '' })).toBe('')
    expect(advancedQuery({ from: '2026-11-01', to: '2026-11-30', project_uuid: 'abc' })).toBe('?from=2026-11-01&to=2026-11-30&project_uuid=abc')
  })

  it('compara com o período anterior sem inventar percentual quando não há base', () => {
    expect(change(150, 100)).toBe('+50% sobre o período anterior')
    expect(change(50, 100)).toBe('−50% sobre o período anterior')
    expect(change(100, 100)).toBe('igual ao período anterior')
    expect(change(0, 0)).toBe('igual ao período anterior')
    expect(change(10, 0)).toBe('sem movimento no período anterior')
  })
})
