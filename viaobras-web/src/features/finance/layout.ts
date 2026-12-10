import { TAX_LABELS, type Category, type LayoutGroup, type LayoutNode, type TaxKey } from './api'

export const emptyNode = (name: string): LayoutNode => ({ name, categories: [], taxes: [] })
export const newGroup = (name: string, kind: LayoutGroup['kind'] = 'sum'): LayoutGroup => ({ ...emptyNode(name), kind, children: [] })

export const taxKinds = [
  { prefix: 'due', label: 'A pagar' },
  { prefix: 'retained', label: 'Retido' },
] as const

export const taxLabel = (key: string) => {
  const [prefix, tax] = key.split(':') as [string, TaxKey]
  return `${TAX_LABELS[tax]} (${prefix === 'retained' ? 'retido' : 'a pagar'})`
}

/** Ponto de partida no formato de uma DRE, já com as categorias que a organização tiver. */
export function dreTemplate(categories: Category[]): LayoutGroup[] {
  const pick = (names: string[]) => names.flatMap((name) => categories.find((c) => c.name === name)?.uuid ?? [])
  const group = (name: string, names: string[], taxes: string[] = []) => ({ ...newGroup(name), categories: pick(names), taxes })
  const taxes = (prefix: string) => Object.keys(TAX_LABELS).map((k) => `${prefix}:${k}`)
  return [
    group('Receita bruta', ['Recebimento de clientes', 'Medições', 'Receitas de obras', 'Venda de imóveis', 'Aluguéis e rendimentos', 'Receitas de parcerias']),
    group('Deduções da receita bruta', ['Impostos sobre vendas'], taxes('retained')),
    newGroup('Receita líquida', 'result'),
    group('Custo das vendas', [
      'Materiais de construção', 'Compra de materiais', 'Serviços de terceiros', 'Pagamento de serviços', 'Locação de equipamentos', 'Aluguel de equipamentos',
      'Ferramentas', 'EPI e uniformes', 'Combustível', 'Fretes e entregas',
      'Folha de pagamento', 'Adiantamento', 'Ajuda de custo', 'Auxílio transporte', 'Vale alimentação', 'Vale refeição', 'Plano de saúde', 'Seguro de vida',
      'Hospedagem', 'Pagamento de diarista', 'Pagamento semanal', 'Pagamento quinzenal', '13º salário', 'Férias', 'Hora extra', 'Bônus de produtividade',
      'Salário família', 'FGTS', 'INSS',
    ]),
    newGroup('Resultado operacional bruto', 'result'),
    group('Despesas operacionais', ['Despesas com vendas', 'Despesas administrativas', 'Pró-labore', 'Aluguel', 'Água, energia e internet', 'Impostos e taxas']),
    group('Receitas/Despesas financeiras', ['Despesas financeiras', 'Receitas financeiras']),
    group('Outras receitas e despesas', ['Outras receitas', 'Outras despesas']),
    newGroup('Resultado operacional antes dos impostos', 'result'),
    group('Impostos', ['IR e CSLL'], taxes('due')),
    newGroup('Resultado líquido do exercício', 'result'),
  ]
}
