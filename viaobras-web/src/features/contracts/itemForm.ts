/** Ajudas de preenchimento do item do contrato: sugestão de código, números digitados em português e preço com BDI. */

/** Próximo código a partir dos já usados: "1.2" → "1.3", "09" → "10"; sem itens → "1". */
export function suggestCode(codes: (string | null)[]): string {
  const used = codes.filter((c): c is string => !!c)
  const last = [...used].reverse().find((c) => /\d$/.test(c))
  if (!last) return used.length ? '' : '1'
  const [, prefix, number] = last.match(/^(.*?)(\d+)$/)!
  let next = Number(number) + 1
  while (used.includes(`${prefix}${next}`)) next++
  return `${prefix}${next}`
}

/** "1.234,5" → "1234.5". Null se não for número positivo (ou zero) com até `decimals` casas. */
export function parseNumber(input: string, decimals: number): string | null {
  let value = input.trim().replace(/^R\$/, '').replace(/\s/g, '')
  if (value.includes(',')) value = value.replace(/\./g, '').replace(',', '.')
  return new RegExp(`^\\d{1,11}(\\.\\d{1,${decimals}})?$`).test(value) ? value : null
}

/** Preço de referência (custo) acrescido do BDI informado, com 2 casas. */
export const withBdi = (cost: string, bdi: string) => (Number(cost) * (1 + Number(parseNumber(bdi, 4) ?? '0') / 100)).toFixed(2)

export const priceInput = (value: string) => Number(value).toLocaleString('pt-BR', { minimumFractionDigits: 2, useGrouping: false })
