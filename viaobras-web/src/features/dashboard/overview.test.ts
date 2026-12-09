import { describe, expect, it } from 'vitest'
import { filterNavigation, navigation } from '@/app/navigation'
import { attentionItems, type Overview } from './api'

const empty: Overview = { date: '2026-12-03', projects: null, schedule: null, budgets: null, contracts: null, supplies: null, diaries: null, finance: null, measurements: null, employees: null, charts: { budget_vs_actual: null, budget_totals: null, monthly_performance: null, cost_distribution: null, recent_projects: null, pending_tasks: null, recent_transactions: null } }

describe('Visão geral — o que precisa de atenção', () => {
  it('sem permissões ou sem pendências, a lista é vazia', () => {
    expect(attentionItems(empty)).toEqual([])
    expect(attentionItems({ ...empty, supplies: { pending: 3, late: 0, urgent: 0, awaiting_my_approval: 0 } })).toEqual([])
  })

  it('lista só o que tem quantidade, do mais grave ao informativo, no singular e no plural', () => {
    const items = attentionItems({
      ...empty,
      schedule: { late_tasks: 2 },
      budgets: { total: 1, in_review: 1, approved: 0, approved_value: '0.00' },
      diaries: { drafts: 0, submitted: 1, awaiting_my_approval: 1, projects_without_today: 0 },
    })

    expect(items.map((i) => [i.tone, i.text, i.to])).toEqual([
      ['danger', '2 atividades do cronograma vencidas', '/obras'],
      ['warning', '1 RDO aguardando a sua aprovação', '/diario-de-obras'],
      ['primary', '1 orçamento em revisão', '/orcamentos'],
    ])
  })
})

describe('menu — sem telas por fazer', () => {
  it('não mostra o grupo "Em preparação" nem marca de demonstração', () => {
    const all = filterNavigation(navigation, () => true)

    expect(all.map((n) => n.label)).not.toContain('Em preparação')
    expect(all.filter((n) => n.demo)).toEqual([])
  })
})
