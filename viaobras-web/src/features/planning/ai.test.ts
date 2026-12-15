import { describe, expect, it } from 'vitest'
import { excludedKeys, proposalDays } from './ai'
import type { AiProposal } from './api'

const proposal: AiProposal = {
  uuid: 'u',
  summary: '',
  assumptions: [],
  start_date: '2026-03-02',
  stages: [
    { key: '1', name: 'Fundação', activities: [{ key: '1.1', name: 'Locação', duration_days: 2, predecessors: [] }, { key: '1.2', name: 'Radier', duration_days: 6, predecessors: ['1.1'] }] },
    { key: '2', name: 'Alvenaria', activities: [{ key: '2.1', name: 'Paredes', duration_days: 15, predecessors: ['1.2'] }] },
  ],
}

describe('proposta da IA', () => {
  it('envia como recusadas só as atividades desmarcadas', () => {
    expect(excludedKeys(proposal, new Set(['1.1', '1.2', '2.1']))).toEqual([])
    expect(excludedKeys(proposal, new Set(['1.2']))).toEqual(['1.1', '2.1'])
  })

  it('soma só as durações das atividades mantidas', () => {
    expect(proposalDays(proposal, new Set(['1.1', '2.1']))).toBe(17)
    expect(proposalDays(proposal, new Set())).toBe(0)
  })
})
