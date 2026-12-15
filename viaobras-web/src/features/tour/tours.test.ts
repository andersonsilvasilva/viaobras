import { describe, expect, it } from 'vitest'
import { TOURS, detectHint, markTourSeen, pickIndex, placePopover, tourFor, tourSeen } from './tours'

function memory() {
  const data = new Map<string, string>()
  return { getItem: (k: string) => data.get(k) ?? null, setItem: (k: string, v: string) => void data.set(k, v) }
}

describe('guia passo a passo', () => {
  it('cada tela pedida tem seu guia, e telas de detalhe não têm', () => {
    expect(tourFor('/obras')?.id).toBe('obras')
    expect(tourFor('/obras/')?.id).toBe('obras')
    expect(tourFor('/orcamentos')?.id).toBe('orcamentos')
    expect(tourFor('/financeiro')?.id).toBe('financeiro')
    expect(tourFor('/financeiro/pagar')?.id).toBe('financeiro')
    expect(tourFor('/diario-de-obras')?.id).toBe('diario')
    expect(tourFor('/rh/admissao')?.id).toBe('rh-admissao')
    expect(tourFor('/rh/pagamentos')?.id).toBe('rh-pagamentos')
    expect(tourFor('/rh/documentos')?.id).toBe('rh-documentos')
    expect(tourFor('/rh/efetivos')?.id).toBe('rh-efetivos')
    expect(tourFor('/rh/pagamentos/novo')).toBeNull()
    expect(tourFor('/rh/epi')).toBeNull()
    expect(tourFor('/obras/123-abc')).toBeNull()
    expect(tourFor('/orcamentos/abc')).toBeNull()
    expect(tourFor('/diario-de-obras/abc')).toBeNull()
    expect(tourFor('/')).toBeNull()
  })

  it('na tela da obra só o planejamento tem guia, conforme a parte aberta', () => {
    expect(tourFor('/obras/abc')).toBeNull()
    expect(tourFor('/obras/abc', 'planning-start')?.id).toBe('planejamento-inicio')
    expect(tourFor('/obras/abc', 'planning')?.id).toBe('planejamento')
    expect(tourFor('/obras/abc/', 'planning')?.id).toBe('planejamento')
    expect(tourFor('/obras', 'planning')?.id).toBe('obras') // a lista de obras segue o seu guia
    expect(tourFor('/orcamentos/abc', 'planning')).toBeNull()
  })

  it('reconhece a parte do planejamento pela aba selecionada e pelo que está na tela', () => {
    expect(detectHint('Planejamento', true, false)).toBe('planning-start')
    expect(detectHint('Planejamento', false, true)).toBe('planning')
    expect(detectHint('Planejamento', false, false)).toBeNull() // ainda carregando
    expect(detectHint('Fases', false, true)).toBeNull()
    expect(detectHint(null, true, true)).toBeNull()
  })

  it('os guias têm identificadores únicos e todo passo tem título e texto', () => {
    expect(new Set(TOURS.map((t) => t.id)).size).toBe(TOURS.length)
    for (const tour of TOURS) {
      expect(tour.steps.length).toBeGreaterThanOrEqual(3)
      for (const step of tour.steps) {
        expect(step.title.length).toBeGreaterThan(0)
        expect(step.body.length).toBeGreaterThan(0)
      }
    }
  })

  it('escolhe o elemento pelo texto, ou o primeiro sem texto', () => {
    expect(pickIndex(['Cancelar', 'Adicionar obra'], /Adicionar obra/)).toBe(1)
    expect(pickIndex(['Cancelar'], /Adicionar obra/)).toBe(-1)
    expect(pickIndex(['a', 'b'])).toBe(0)
    expect(pickIndex([])).toBe(-1)
  })

  it('lembra por pessoa e por guia o que já foi visto', () => {
    const storage = memory()
    expect(tourSeen(storage, 'u1', 'obras')).toBe(false)
    markTourSeen(storage, 'u1', 'obras', 'done')
    expect(tourSeen(storage, 'u1', 'obras')).toBe(true)
    expect(tourSeen(storage, 'u1', 'financeiro')).toBe(false)
    expect(tourSeen(storage, 'u2', 'obras')).toBe(false)
  })

  it('sem armazenamento não insiste com o guia', () => {
    const broken = { getItem: () => { throw new Error('bloqueado') }, setItem: () => { throw new Error('bloqueado') } }
    expect(tourSeen(broken, 'u1', 'obras')).toBe(true)
    expect(() => markTourSeen(broken, 'u1', 'obras', 'skipped')).not.toThrow()
  })

  it('posiciona o balão abaixo, acima ou no centro, sempre dentro da tela', () => {
    const view = { width: 1000, height: 700 }
    const pop = { width: 360, height: 200 }
    expect(placePopover({ top: 100, left: 100, width: 200, height: 40 }, pop, view)).toEqual({ top: 152, left: 20 })
    expect(placePopover({ top: 600, left: 900, width: 80, height: 40 }, pop, view)).toEqual({ top: 388, left: 628 })
    expect(placePopover(null, pop, view)).toEqual({ top: 250, left: 320 })
    const tiny = placePopover({ top: 300, left: 10, width: 50, height: 300 }, pop, { width: 400, height: 500 })
    expect(tiny.top).toBeGreaterThanOrEqual(12)
    expect(tiny.left).toBeGreaterThanOrEqual(12)
  })
})
