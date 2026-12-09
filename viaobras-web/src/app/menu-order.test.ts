import { describe, expect, it } from 'vitest'
import { applyMenuOrder, moveItem } from './menu-order'

const items = [{ label: 'A' }, { label: 'B' }, { label: 'C' }]

describe('ordem do menu', () => {
  it('sem ordem salva mantém o padrão', () => {
    expect(applyMenuOrder(items, [])).toEqual(items)
  })

  it('aplica a ordem salva e manda itens novos para o fim', () => {
    expect(applyMenuOrder(items, ['C', 'A']).map((i) => i.label)).toEqual(['C', 'A', 'B'])
    expect(applyMenuOrder(items, ['C', 'X', 'B']).map((i) => i.label)).toEqual(['C', 'B', 'A'])
  })

  it('move um item para outra posição sem alterar a lista original', () => {
    expect(moveItem(['A', 'B', 'C'], 0, 2)).toEqual(['B', 'C', 'A'])
    expect(moveItem(['A', 'B', 'C'], 2, 0)).toEqual(['C', 'A', 'B'])
    expect(moveItem(['A', 'B'], 0, 5)).toEqual(['A', 'B'])
  })
})
