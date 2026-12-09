import { describe, expect, it } from 'vitest'

const sources = import.meta.glob(['../app/**/*.tsx', '../components/**/*.tsx', '../features/**/*.tsx'], { query: '?raw', import: 'default', eager: true }) as Record<string, string>

/** Todo link de texto leva `link-text` (azul e sublinhado): o usuário precisa saber que pode clicar. Botões e linhas inteiras clicáveis ficam de fora. */
describe('links de texto destacados', () => {
  it('nenhum <Link>/<a> de texto fica só com "hover:text-primary" ou "hover:underline"', () => {
    const bad: string[] = []
    for (const [file, code] of Object.entries(sources)) {
      for (const tag of code.match(/<(Link|a)\s[^>]*className="[^"]*"/g) ?? []) {
        const cls = tag.match(/className="([^"]*)"/)![1]!
        if (/hover:(text-primary|underline)/.test(cls) && !cls.includes('link-text')) bad.push(`${file}: ${cls}`)
      }
    }
    expect(bad).toEqual([])
  })
})
