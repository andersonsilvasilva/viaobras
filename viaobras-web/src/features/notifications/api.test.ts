import { describe, expect, it } from 'vitest'
import { ago, badgeText, safeLink } from './api'

describe('avisos', () => {
  const now = Date.parse('2026-12-17T12:00:00Z')

  it('escreve o tempo de forma curta', () => {
    expect(ago('2026-12-17T11:59:40Z', now)).toBe('agora')
    expect(ago('2026-12-17T11:55:00Z', now)).toBe('há 5 min')
    expect(ago('2026-12-17T09:00:00Z', now)).toBe('há 3 h')
    expect(ago('2026-12-16T09:00:00Z', now)).toBe('ontem')
    expect(ago('2026-12-14T09:00:00Z', now)).toBe('há 3 dias')
    expect(ago(null, now)).toBe('')
    expect(ago('lixo', now)).toBe('')
  })

  it('só segue links do próprio app', () => {
    expect(safeLink('/membros')).toBe('/membros')
    expect(safeLink('https://exemplo.com')).toBeNull()
    expect(safeLink('//exemplo.com')).toBeNull()
    expect(safeLink(null)).toBeNull()
  })

  it('limita o contador a 9+', () => {
    expect(badgeText(3)).toBe('3')
    expect(badgeText(10)).toBe('9+')
  })
})

describe('meus avisos', () => {
  it('liga e desliga situações sem repetir', async () => {
    const { toggleKind } = await import('./api')
    expect(toggleKind(['finance'], 'measurements', true)).toEqual(['finance', 'measurements'])
    expect(toggleKind(['finance', 'measurements'], 'finance', false)).toEqual(['measurements'])
    expect(toggleKind(['finance'], 'finance', true)).toEqual(['finance'])
  })
})
