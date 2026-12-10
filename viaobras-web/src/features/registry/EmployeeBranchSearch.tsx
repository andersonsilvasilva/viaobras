import { useQuery } from '@tanstack/react-query'
import { useState } from 'react'
import { useAuth } from '@/features/auth/auth-context'
import { financeApi } from '@/features/finance/api'
import { BranchPicker, type BranchChoice } from '@/features/finance/BranchPicker'

/** Busca de agência no cadastro do funcionário: a escolha preenche Banco e Agência, que continuam editáveis. */
export function EmployeeBranchSearch({ companyUuid, onPick }: { companyUuid: string; onPick: (bank: string, agency: string) => void }) {
  const { can } = useAuth()
  // a lista de agências é do Financeiro; sem acesso a ele, o banco e a agência são digitados
  const canSearch = can('finance.view')
  const options = useQuery({ queryKey: ['finance', 'options'], queryFn: financeApi.options, enabled: canSearch })
  const company = options.data?.companies.find((c) => c.uuid === companyUuid)
  const [chosen, setChosen] = useState<BranchChoice | null>(null)
  if (!canSearch) return null
  const branch = chosen ?? { state: company?.state ?? '', city: company?.city ?? '', bank_code: '', cnpj: '' }

  return (
    <fieldset className="rounded-lg border p-3 sm:col-span-2">
      <legend className="px-1 text-sm font-medium">Buscar agência</legend>
      <BranchPicker
        value={branch}
        onChange={setChosen}
        onPick={(b) => onPick(b.bank.slice(0, 80), (b.code && b.code !== '0000' ? b.code : (b.name ?? '')).slice(0, 20))}
      />
      <p className="text-muted-foreground mt-2 text-xs">A UF e o município começam pelos da empresa. A escolha preenche o banco e a agência abaixo.</p>
    </fieldset>
  )
}
