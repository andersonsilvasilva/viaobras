import type { NavNode } from './navigation'

/** Ordem do menu lateral escolhida pela pessoa (guardada no servidor, na conta dela): nomes dos itens do 1º nível. */

/** Itens na ordem salva; o que não está na lista (item novo) vai para o fim, na ordem padrão. */
export function applyMenuOrder<T extends Pick<NavNode, 'label'>>(items: T[], order: string[]): T[] {
  if (order.length === 0) return items
  const rank = (i: T) => {
    const at = order.indexOf(i.label)
    return at === -1 ? order.length : at
  }
  return items.map((item, index) => ({ item, index })).sort((a, b) => rank(a.item) - rank(b.item) || a.index - b.index).map((x) => x.item)
}

/** Move o item `from` para a posição `to` (sem alterar a lista original). */
export function moveItem<T>(list: T[], from: number, to: number): T[] {
  if (from === to || from < 0 || to < 0 || from >= list.length || to >= list.length) return list
  const next = [...list]
  next.splice(to, 0, ...next.splice(from, 1))
  return next
}
