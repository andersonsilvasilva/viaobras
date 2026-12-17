import { z } from 'zod'
import { methodLabels, TAX_LABELS, type Direction, type TaxKey, type Title } from './api'

/**
 * Valor digitado em português → texto que a API aceita. "1.234,56" → "1234.56"; "1.500" é mil e quinhentos. Devolve
 * null se não for um número com até 2 casas, maior que zero (ou zero, com `allowZero`).
 */
export function parseMoney(input: string, allowZero = false): string | null {
  let value = input.trim().replace(/^R\$/, '').replace(/\s/g, '')
  if (value.includes(',') || /^\d{1,3}(\.\d{3})+$/.test(value)) value = value.replace(/\./g, '').replace(',', '.')
  if (!/^\d{1,13}(\.\d{1,2})?$/.test(value)) return null
  return allowZero || Number(value) > 0 ? value : null
}

export const money = (value: string) => Number(value).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' })
/** Para preencher um campo: "1234.5" → "1.234,50". */
export const moneyInput = (value: string) => Number(value).toLocaleString('pt-BR', { minimumFractionDigits: 2 })

/** Percentual digitado em português ("4,5") → texto da API, ou null se inválido (vazio vale zero). */
export function parsePercent(input: string): string | null {
  const value = input.trim().replace(',', '.')
  if (value === '') return '0'
  if (!/^\d{1,3}(\.\d{1,2})?$/.test(value) || Number(value) > 100) return null
  return value
}

export const TAX_KEYS = Object.keys(TAX_LABELS) as TaxKey[]
const taxSchema = z.object({ percent: z.string().refine((v) => parsePercent(v) !== null, 'De 0 a 100, até 2 casas'), retain: z.boolean() })

/** Quanto sai de retenção sobre o valor bruto (mesma conta da API, só para mostrar na hora). */
export function retentionPreview(amount: string, taxes: TitleForm['taxes']): { retained: number; net: number } | null {
  const gross = parseMoney(amount)
  if (gross === null) return null
  const retained = TAX_KEYS.reduce((sum, k) => {
    const t = taxes[k]
    const pct = t?.retain ? Number(parsePercent(t.percent) ?? 0) : 0
    return sum + Math.round(Number(gross) * pct) / 100
  }, 0)
  return { retained, net: Number(gross) - retained }
}

/** Só os dígitos da linha digitável (aceita pontos e espaços). */
export const boletoDigits = (value: string) => value.replace(/\D/g, '')

/** Soma dos percentuais digitados (linhas inválidas contam zero), em centésimos para não acumular erro. */
export const allocationSum = (rows: TitleForm['allocations']) =>
  rows.reduce((sum, r) => sum + Math.round(Number(r.percent.trim().replace(',', '.') || 0) * 100), 0) / 100

/** Linhas do rateio para a API; lista vazia remove o rateio. */
export const allocationBody = (rows: TitleForm['allocations']) =>
  rows.filter((r) => r.cost_center_uuid).map((r) => ({ cost_center_uuid: r.cost_center_uuid, percent: r.percent.trim().replace(',', '.') }))

export const titleSchema = z.object({
  company_uuid: z.string().min(1, 'Selecione a empresa'),
  party_uuid: z.string().min(1, 'Campo obrigatório'),
  project_uuid: z.string(),
  contract_uuid: z.string(),
  category_uuid: z.string(),
  description: z.string().trim().min(1, 'Descreva o lançamento').max(200),
  document_number: z.string().max(60),
  stage: z.string(),
  issue_date: z.string(),
  due_date: z.string().min(1, 'Informe o vencimento'),
  amount: z.string().refine((v) => parseMoney(v) !== null, 'Valor maior que zero, com até 2 casas'),
  installments: z.string().refine((v) => /^\d+$/.test(v) && Number(v) >= 1 && Number(v) <= 120, 'De 1 a 120'),
  notes: z.string().max(5000),
  boleto_line: z.string().refine((v) => v.trim() === '' || /^(\d{44}|\d{47}|\d{48})$/.test(boletoDigits(v)), 'O boleto tem 44, 47 ou 48 dígitos'),
  pix_code: z.string().max(600),
  allocations: z.array(z.object({ cost_center_uuid: z.string(), percent: z.string() })),
  taxes: z.object(Object.fromEntries(TAX_KEYS.map((k) => [k, taxSchema])) as Record<TaxKey, typeof taxSchema>),
}).superRefine((v, ctx) => {
  const rows = v.allocations.filter((r) => r.cost_center_uuid)
  if (rows.length === 0) return
  const ok = rows.every((r) => /^\d{1,3}([.,]\d{1,2})?$/.test(r.percent.trim()) && Number(r.percent.trim().replace(',', '.')) > 0)
  if (!ok) ctx.addIssue({ code: 'custom', path: ['allocations'], message: 'Percentuais de 0,01 a 100, com até 2 casas' })
  else if (allocationSum(rows) !== 100) ctx.addIssue({ code: 'custom', path: ['allocations'], message: 'Os percentuais do rateio precisam somar 100%' })
  else if (new Set(rows.map((r) => r.cost_center_uuid)).size !== rows.length) ctx.addIssue({ code: 'custom', path: ['allocations'], message: 'Não repita o centro de custo' })
})

export type TitleForm = z.infer<typeof titleSchema>

export function toForm(title?: Title): TitleForm {
  return {
    company_uuid: title?.company?.uuid ?? '',
    party_uuid: title?.party?.uuid ?? '',
    project_uuid: title?.project?.uuid ?? '',
    contract_uuid: title?.contract?.uuid ?? '',
    category_uuid: title?.category?.uuid ?? '',
    description: title?.description ?? '',
    document_number: title?.document_number ?? '',
    stage: title?.stage ?? '',
    issue_date: title?.issue_date ?? '',
    due_date: title?.due_date ?? '',
    amount: title ? moneyInput(title.amount) : '',
    installments: '1',
    notes: title?.notes ?? '',
    boleto_line: title?.boleto_line ?? '',
    pix_code: title?.pix_code ?? '',
    allocations: (title?.allocations ?? []).map((a) => ({ cost_center_uuid: a.cost_center.uuid, percent: a.percent.replace('.', ',') })),
    taxes: Object.fromEntries(
      TAX_KEYS.map((k) => {
        const t = title?.taxes?.find((x) => x.key === k)
        return [k, { percent: t ? t.percent.replace('.', ',') : '', retain: t?.retain ?? false }]
      }),
    ) as TitleForm['taxes'],
  }
}

/** Corpo da API. Empresa e parcelas só na criação; com movimentação, só o que a API ainda deixa mudar. */
export function toBody(form: TitleForm, direction: Direction, title?: Title): Record<string, unknown> {
  const always = {
    due_date: form.due_date,
    category_uuid: form.category_uuid || null,
    document_number: form.document_number.trim() || null,
    notes: form.notes.trim() || null,
    boleto_line: boletoDigits(form.boleto_line) || null,
    pix_code: form.pix_code.trim() || null,
    allocations: allocationBody(form.allocations),
  }
  if (title?.transactions?.length) return always

  return {
    ...always,
    ...(title ? {} : { company_uuid: form.company_uuid, installments: Number(form.installments) }),
    [direction === 'payables' ? 'supplier_uuid' : 'customer_uuid']: form.party_uuid,
    project_uuid: form.project_uuid || null,
    contract_uuid: form.contract_uuid || null,
    stage: form.stage || null,
    ...(form.issue_date ? { issue_date: form.issue_date } : {}),
    description: form.description.trim(),
    amount: parseMoney(form.amount),
    taxes: TAX_KEYS.flatMap((k) => {
      const percent = parsePercent(form.taxes[k].percent)
      return percent && Number(percent) > 0 ? [{ key: k, percent, retain: form.taxes[k].retain }] : []
    }),
  }
}

export interface SettlementForm {
  account_uuid: string
  amount: string
  interest: string
  penalty: string
  discount: string
  occurred_on: string
  method: string
  /** Texto da conta/PIX do fornecedor escolhida (só pagamentos). */
  destination: string
}

type PartyAccount = { bank?: string | null; agency?: string | null; account?: string | null; pix_type?: string | null; pix_key?: string | null }

/** "Banco · ag. 001 · conta 123 · PIX (phone): 4799…" — como a conta do fornecedor aparece e é gravada na baixa. */
export const describePartyAccount = (a: PartyAccount) =>
  [a.bank ? `${a.bank} · ag. ${a.agency} · conta ${a.account}` : '', a.pix_key ? `PIX (${a.pix_type}): ${a.pix_key}` : ''].filter(Boolean).join(' · ')

/** A forma escolhida é um tipo fixo (pix, boleto…) ou o uuid de uma forma cadastrada. */
const paymentChoice = (value: string) =>
  value in methodLabels ? { method: value } : value ? { payment_method_uuid: value } : { method: null }

/** Valida a baixa; devolve o corpo ou a mensagem do que falta. */
export function settlementBody(form: SettlementForm): { body: Record<string, unknown> } | { error: string } {
  if (!form.account_uuid) return { error: 'Selecione a conta.' }
  const amount = parseMoney(form.amount)
  if (amount === null) return { error: 'Informe o valor, maior que zero.' }
  const extras: Record<string, string> = {}
  for (const key of ['interest', 'penalty', 'discount'] as const) {
    if (!form[key].trim()) continue
    const value = parseMoney(form[key], true)
    if (value === null) return { error: 'Juros, multa e desconto precisam ser valores com até 2 casas.' }
    extras[key] = value
  }
  return { body: { account_uuid: form.account_uuid, amount, ...extras, ...(form.occurred_on ? { occurred_on: form.occurred_on } : {}), ...paymentChoice(form.method), ...(form.destination ? { destination: form.destination } : {}) } }
}
