import { useQuery } from '@tanstack/react-query'
import { FormField, SelectInput } from '@/components/forms/fields'
import { financeApi, type BankBranch } from './api'

const STATES = ['AC', 'AL', 'AM', 'AP', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MG', 'MS', 'MT', 'PA', 'PB', 'PE', 'PI', 'PR', 'RJ', 'RN', 'RO', 'RR', 'RS', 'SC', 'SE', 'SP', 'TO']

export interface BranchChoice {
  state: string
  city: string
  bank_code: string
  cnpj: string
}

/** O município do cadastro da empresa tem acento e minúsculas; o da lista oficial, não. */
const plain = (value: string) => value.normalize('NFD').replace(/\p{Diacritic}/gu, '').toUpperCase().trim()

/** Agência em passos: UF → município → banco → agência. UF e município começam pelos da empresa. */
export function BranchPicker({ value, onChange, onPick }: { value: BranchChoice; onChange: (next: BranchChoice) => void; onPick?: (branch: BankBranch) => void }) {
  const { state, bank_code: bankCode, cnpj } = value
  const cities = useQuery({ queryKey: ['finance', 'bank-cities', state], queryFn: () => financeApi.bankCities(state), enabled: state !== '' })
  const city = cities.data?.find((c) => plain(c) === plain(value.city)) ?? ''
  const banks = useQuery({ queryKey: ['finance', 'banks', state, city], queryFn: () => financeApi.banks(state, city), enabled: city !== '' })
  const branches = useQuery({
    queryKey: ['finance', 'bank-branches', state, city, bankCode],
    queryFn: () => financeApi.bankBranches(state, city, bankCode),
    enabled: city !== '' && bankCode !== '',
  })
  const chosen = branches.data?.find((b) => b.cnpj === cnpj)

  return (
    <div className="grid gap-3 sm:grid-cols-2">
      <FormField label="UF">
        <SelectInput value={state} onChange={(e) => onChange({ state: e.target.value, city: '', bank_code: '', cnpj: '' })}>
          <option value="">Selecione…</option>
          {STATES.map((uf) => <option key={uf} value={uf}>{uf}</option>)}
        </SelectInput>
      </FormField>
      <FormField label="Município">
        <SelectInput value={city} disabled={!cities.data} onChange={(e) => onChange({ state, city: e.target.value, bank_code: '', cnpj: '' })}>
          <option value="">Selecione…</option>
          {cities.data?.map((c) => <option key={c} value={c}>{c}</option>)}
        </SelectInput>
      </FormField>
      <FormField label="Banco">
        <SelectInput value={bankCode} disabled={!banks.data} onChange={(e) => onChange({ ...value, city, bank_code: e.target.value, cnpj: '' })}>
          <option value="">Selecione…</option>
          {banks.data?.map((b) => <option key={b.code} value={b.code}>{b.name}</option>)}
        </SelectInput>
      </FormField>
      <FormField label="Agência" hint={chosen?.address}>
        <SelectInput value={cnpj} disabled={!branches.data} onChange={(e) => {
          onChange({ ...value, city, cnpj: e.target.value })
          const picked = branches.data?.find((x) => x.cnpj === e.target.value)
          if (picked) onPick?.(picked)
        }}>
          <option value="">Selecione…</option>
          {branches.data?.map((b) => <option key={b.cnpj} value={b.cnpj}>{[b.code !== '0000' ? b.code : null, b.name, b.address].filter(Boolean).join(' · ')}</option>)}
        </SelectInput>
      </FormField>
    </div>
  )
}
