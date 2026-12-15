import type { AiProposal } from './api'

/** Atividades da proposta que a pessoa desmarcou (enviadas como recusadas ao aprovar). */
export function excludedKeys(proposal: AiProposal, kept: Set<string>): string[] {
  return proposal.stages.flatMap((s) => s.activities.map((a) => a.key)).filter((key) => !kept.has(key))
}

/** Soma das durações das atividades mantidas (em paralelo, o prazo final é menor). */
export function proposalDays(proposal: AiProposal, kept: Set<string>): number {
  return proposal.stages.flatMap((s) => s.activities).filter((a) => kept.has(a.key)).reduce((sum, a) => sum + a.duration_days, 0)
}
