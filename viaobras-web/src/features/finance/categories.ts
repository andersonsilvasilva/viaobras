import type { Category } from './api'

export type CategoryNode = Category & { number: string; depth: number; path: string }

/** Categorias em árvore, na ordem de cadastro, com a numeração (3, 3.1) e o caminho "Pai › Filha". */
export function categoryTree(categories: Category[]): CategoryNode[] {
  const known = new Set(categories.map((c) => c.uuid))
  const walk = (parent: string | null, prefix: string, path: string, depth: number): CategoryNode[] =>
    categories
      .filter((c) => (c.parent_uuid && known.has(c.parent_uuid) ? c.parent_uuid : null) === parent)
      .flatMap((c, index) => {
        const node = { ...c, number: `${prefix}${index + 1}`, depth, path: path ? `${path} › ${c.name}` : c.name }
        return [node, ...walk(c.uuid, `${node.number}.`, node.path, depth + 1)]
      })
  return walk(null, '', '', 0)
}
