import { z } from 'zod'
import type { Direction, Title } from './api'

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

export const titleSchema = z.object({
  company_uuid: z.string().min(1, 'Selecione a empresa'),
  party_uuid: z.string().min(1, 'Campo obrigatório'),
  project_uuid: z.string(),
  contract_uuid: z.string(),
  category_uuid: z.string(),
  description: z.string().trim().min(1, 'Descreva o lançamento').max(200),
  document_number: z.string().max(60),
  due_date: z.string().min(1, 'Informe o vencimento'),
  amount: z.string().refine((v) => parseMoney(v) !== null, 'Valor maior que zero, com até 2 casas'),
  installments: z.string().refine((v) => /^\d+$/.test(v) && Number(v) >= 1 && Number(v) <= 120, 'De 1 a 120'),
  notes: z.string().max(5000),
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
    due_date: title?.due_date ?? '',
    amount: title ? moneyInput(title.amount) : '',
    installments: '1',
    notes: title?.notes ?? '',
  }
}

/** Corpo da API. Empresa e parcelas só na criação; com movimentação, só o que a API ainda deixa mudar. */
export function toBody(form: TitleForm, direction: Direction, title?: Title): Record<string, unknown> {
  const always = {
    due_date: form.due_date,
    category_uuid: form.category_uuid || null,
    document_number: form.document_number.trim() || null,
    notes: form.notes.trim() || null,
  }
  if (title?.transactions?.length) return always

  return {
    ...always,
    ...(title ? {} : { company_uuid: form.company_uuid, installments: Number(form.installments) }),
    [direction === 'payables' ? 'supplier_uuid' : 'customer_uuid']: form.party_uuid,
    project_uuid: form.project_uuid || null,
    contract_uuid: form.contract_uuid || null,
    description: form.description.trim(),
    amount: parseMoney(form.amount),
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
}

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
  return { body: { account_uuid: form.account_uuid, amount, ...extras, ...(form.occurred_on ? { occurred_on: form.occurred_on } : {}), method: form.method || null } }
}
