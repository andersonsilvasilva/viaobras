import { describe, expect, it } from 'vitest'
import { filterNavigation, navigation } from '@/app/navigation'
import type { Title } from './api'
import { allocationBody, allocationSum, parseMoney, parsePercent, retentionPreview, settlementBody, titleSchema, toBody, toForm } from './form'

describe('Financeiro — valores digitados', () => {
  it.each([
    ['1.234,56', '1234.56'],
    ['1.500', '1500'],
    ['R$ 90,5', '90.5'],
    ['10.5', '10.5'],
  ])('%s vira %s', (input, expected) => {
    expect(parseMoney(input)).toBe(expected)
  })

  it.each(['', '0', '-1', 'abc', '1,234'])('recusa %s', (input) => {
    expect(parseMoney(input)).toBeNull()
  })

  it('zero só vale onde é permitido (juros, multa, desconto)', () => {
    expect(parseMoney('0', true)).toBe('0')
  })
})

describe('Financeiro — corpo enviado à API', () => {
  const form = { ...toForm(), company_uuid: 'c', party_uuid: 'p', description: ' DEMO ', due_date: '2026-12-10', amount: '1.000,00', installments: '3' }

  it('na criação leva empresa, parcelas e a parte conforme o tipo', () => {
    expect(toBody(form, 'payables')).toMatchObject({ company_uuid: 'c', installments: 3, supplier_uuid: 'p', amount: '1000.00', description: 'DEMO', project_uuid: null })
    expect(toBody(form, 'receivables')).toHaveProperty('customer_uuid', 'p')
  })

  it('depois de movimentado manda só o que ainda pode mudar', () => {
    const moved = { transactions: [{}] } as unknown as Title

    expect(Object.keys(toBody(form, 'payables', moved)).sort()).toEqual(['allocations', 'boleto_line', 'category_uuid', 'document_number', 'due_date', 'notes', 'pix_code'])
  })

  it('a baixa exige conta e valor e ignora os campos em branco', () => {
    const settlement = { account_uuid: 'a', amount: '50,00', interest: '', penalty: '', discount: '1,00', occurred_on: '', method: '', destination: '' }

    expect(settlementBody(settlement)).toEqual({ body: { account_uuid: 'a', amount: '50.00', discount: '1.00', method: null } })
    expect(settlementBody({ ...settlement, destination: 'Banco · ag. 1 · conta 2' })).toEqual({ body: { account_uuid: 'a', amount: '50.00', discount: '1.00', method: null, destination: 'Banco · ag. 1 · conta 2' } })
    expect(settlementBody({ ...settlement, account_uuid: '' })).toHaveProperty('error')
    expect(settlementBody({ ...settlement, interest: 'x' })).toHaveProperty('error')
  })
})

describe('Financeiro — menu', () => {
  const paths = (permissions: string[]) => filterNavigation(navigation, (p) => permissions.includes(p)).flatMap((n) => n.children?.map((c) => c.path) ?? [n.path])

  it('só aparece para quem tem finance.view', () => {
    expect(paths(['finance.view'])).toContain('/financeiro')
    expect(paths(['projects.view'])).not.toContain('/financeiro')
  })
})

describe('impostos do lançamento', () => {
  it('lê percentuais em português; vazio vale zero e acima de 100 é inválido', () => {
    expect(parsePercent('4,5')).toBe('4.5')
    expect(parsePercent('')).toBe('0')
    expect(parsePercent('101')).toBeNull()
    expect(parsePercent('abc')).toBeNull()
  })

  it('mostra o retido e o líquido só com os impostos marcados para reter', () => {
    const taxes = {
      inss: { percent: '11', retain: false }, iss: { percent: '4', retain: true }, irrf: { percent: '', retain: false },
      retencao_tecnica: { percent: '', retain: false }, pis: { percent: '1,5', retain: true }, cofins: { percent: '', retain: false }, csll: { percent: '', retain: false },
    }
    expect(retentionPreview('1.000,00', taxes)).toEqual({ retained: 55, net: 945 })
    expect(retentionPreview('', taxes)).toBeNull()
  })
})

describe('Financeiro — rateio por centro de custo', () => {
  it('soma os percentuais digitados com vírgula, sem erro de centavos', () => {
    expect(allocationSum([{ cost_center_uuid: 'a', percent: '33,33' }, { cost_center_uuid: 'b', percent: '66,67' }])).toBe(100)
    expect(allocationSum([{ cost_center_uuid: 'a', percent: '0,1' }, { cost_center_uuid: 'b', percent: '0,2' }])).toBe(0.3)
  })

  it('manda só linhas com centro escolhido, com ponto decimal', () => {
    expect(allocationBody([{ cost_center_uuid: 'a', percent: '60,5' }, { cost_center_uuid: '', percent: '' }])).toEqual([{ cost_center_uuid: 'a', percent: '60.5' }])
  })
})

describe('Financeiro — forma de pagamento e boleto', () => {
  const base = { account_uuid: 'a', amount: '50,00', interest: '', penalty: '', discount: '', occurred_on: '', method: '', destination: '' }

  it('tipo fixo vai como method; forma cadastrada vai como payment_method_uuid', () => {
    expect(settlementBody({ ...base, method: 'pix' })).toEqual({ body: { account_uuid: 'a', amount: '50.00', method: 'pix' } })
    expect(settlementBody({ ...base, method: '5b1c0e1e-0000-4000-8000-000000000001' })).toEqual({
      body: { account_uuid: 'a', amount: '50.00', payment_method_uuid: '5b1c0e1e-0000-4000-8000-000000000001' },
    })
  })

  it('manda a linha digitável só com dígitos e não aceita tamanho errado', () => {
    const form = toForm()
    const linha = '23793.38128 60000.000003 00000.000400 1 84340000010000'
    expect(toBody({ ...form, boleto_line: linha, pix_code: '  chave@pix  ' }, 'payables').boleto_line).toBe('23793381286000000000300000000400184340000010000')
    expect(toBody({ ...form, boleto_line: '', pix_code: '' }, 'payables')).toMatchObject({ boleto_line: null, pix_code: null })
    expect(titleSchema.safeParse({ ...form, boleto_line: '123' }).success).toBe(false)
  })
})
