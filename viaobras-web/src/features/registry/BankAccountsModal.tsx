import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Landmark, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { Alert } from '@/components/feedback/Alert'
import { Modal } from '@/components/feedback/Modal'
import { FormField, SelectInput, TextInput } from '@/components/forms/fields'
import { Button } from '@/components/ui/button'
import { useAuth } from '@/features/auth/auth-context'
import { BranchPicker, type BranchChoice } from '@/features/finance/BranchPicker'
import { getErrorMessage } from '@/lib/api-error'
import { http } from '@/lib/http'
import { api, type BankAccount, type Party } from './api'

type Kind = 'customers' | 'suppliers'

const pixLabels = { document: 'CPF/CNPJ', email: 'E-mail', phone: 'Telefone', random: 'Chave aleatória' } as const
const accountLabels = { checking: 'Corrente', savings: 'Poupança' } as const
const empty = { bank: '', agency: '', account: '', account_type: 'checking', pix_type: '', pix_key: '', holder: '' }

/** Resumo de uma conta para a lista ("Banco 1234 / 56789-0 · PIX e-mail: x"). */
function describeAccount(a: BankAccount): string {
  const bank = a.bank ? `${a.bank} · ag. ${a.agency} · conta ${a.account}${a.account_type ? ` (${accountLabels[a.account_type]})` : ''}` : ''
  const pix = a.pix_key ? `PIX ${a.pix_type ? pixLabels[a.pix_type] : ''}: ${a.pix_key}` : ''
  return [bank, pix].filter(Boolean).join(' · ')
}

/** Ícone de banco na linha do fornecedor/cliente: contas e chaves PIX de recebimento. */
export function BankAccountsButton({ party, kind }: { party: Party; kind: Kind }) {
  const [open, setOpen] = useState(false)
  const name = party.trade_name || party.legal_name || party.name || ''
  return (
    <>
      <Button variant="ghost" size="icon" aria-label={`Dados bancários de ${name}`} title="Dados bancários e PIX" onClick={() => setOpen(true)}>
        <Landmark className="size-4" />
      </Button>
      {open && <BankAccountsModal party={party} kind={kind} name={name} onClose={() => setOpen(false)} />}
    </>
  )
}

function BankAccountsModal({ party, kind, name, onClose }: { party: Party; kind: Kind; name: string; onClose: () => void }) {
  const { can } = useAuth()
  const canManage = can(`${kind}.manage`)
  const client = useQueryClient()
  const [accounts, setAccounts] = useState<BankAccount[]>(party.bank_accounts ?? [])
  const [form, setForm] = useState(empty)
  const [error, setError] = useState<string | null>(null)
  // a lista de agências é do Financeiro; sem acesso a ele, o banco e a agência são digitados
  const canSearch = can('finance.view')
  const addresses = useQuery({
    queryKey: [kind, party.uuid, 'addresses'],
    queryFn: () => http<{ data: { kind: string; city: string; state: string }[] }>(`/${kind}/${party.uuid}/addresses`),
    enabled: canSearch && canManage,
  })
  const address = addresses.data?.data.find((a) => a.kind === 'main') ?? addresses.data?.data[0]
  const [chosen, setChosen] = useState<BranchChoice | null>(null)
  const branch = chosen ?? { state: address?.state ?? '', city: address?.city ?? '', bank_code: '', cnpj: '' }
  const set = (k: keyof typeof empty) => (e: { target: { value: string } }) => setForm({ ...form, [k]: e.target.value })

  const save = useMutation({
    mutationFn: (next: BankAccount[]) => api[kind].update(party.uuid, { bank_accounts: next }),
    onSuccess: (saved) => {
      setAccounts(saved.bank_accounts ?? [])
      setForm(empty)
      setChosen(null)
      setError(null)
      client.invalidateQueries({ queryKey: [kind] })
    },
    onError: (e) => setError(getErrorMessage(e)),
  })

  const hasBank = form.bank.trim() && form.agency.trim() && form.account.trim()
  const valid = (hasBank || form.pix_key.trim()) && (!form.pix_key.trim() || form.pix_type)
  const add = () => {
    const clean = (v: string) => v.trim() || null
    save.mutate([
      ...accounts,
      {
        bank: clean(form.bank), agency: clean(form.agency), account: clean(form.account), account_type: hasBank ? (form.account_type as BankAccount['account_type']) : null,
        pix_type: form.pix_key.trim() ? (form.pix_type as BankAccount['pix_type']) : null, pix_key: clean(form.pix_key), holder: clean(form.holder),
      },
    ])
  }

  return (
    <Modal open onClose={onClose} title="Dados bancários e PIX" description={name} size="lg">
      {error && <Alert tone="danger" className="mb-3">{error}</Alert>}
      {accounts.length === 0 ? (
        <p className="text-muted-foreground py-4 text-center text-sm">Nenhuma conta ou chave PIX cadastrada.</p>
      ) : (
        <ul className="mb-4 divide-y rounded-lg border">
          {accounts.map((a, i) => (
            <li key={i} className="flex items-center justify-between gap-3 px-3 py-2 text-sm">
              <div className="min-w-0">
                <p className="break-words">{describeAccount(a)}</p>
                {a.holder && <p className="text-muted-foreground text-xs">Titular: {a.holder}</p>}
              </div>
              {canManage && (
                <Button variant="ghost" size="icon-sm" aria-label="Excluir conta" disabled={save.isPending} onClick={() => save.mutate(accounts.filter((_, j) => j !== i))}>
                  <Trash2 />
                </Button>
              )}
            </li>
          ))}
        </ul>
      )}
      {canManage && (
        <>
        {canSearch && (
          <fieldset className="mb-4 rounded-lg border p-3">
            <legend className="px-1 text-sm font-medium">Buscar agência</legend>
            <BranchPicker
              value={branch}
              onChange={setChosen}
              onPick={(b) => setForm((f) => ({ ...f, bank: b.bank.slice(0, 80), agency: (b.code && b.code !== '0000' ? b.code : (b.name ?? '')).slice(0, 20) }))}
            />
            <p className="text-muted-foreground mt-2 text-xs">
              {addresses.isSuccess && !address ? 'Este cadastro não tem endereço: escolha a UF e o município.' : 'A UF e o município vêm do endereço do cadastro. A escolha preenche o banco e a agência abaixo.'}
            </p>
          </fieldset>
        )}
        <form className="grid gap-3 sm:grid-cols-3" onSubmit={(e) => { e.preventDefault(); if (valid) add() }}>
          <FormField label="Banco"><TextInput value={form.bank} onChange={set('bank')} maxLength={80} placeholder="Ex.: Banco do Brasil" /></FormField>
          <FormField label="Agência"><TextInput value={form.agency} onChange={set('agency')} maxLength={20} /></FormField>
          <FormField label="Conta"><TextInput value={form.account} onChange={set('account')} maxLength={30} /></FormField>
          <FormField label="Tipo de conta">
            <SelectInput value={form.account_type} onChange={set('account_type')}>
              <option value="checking">Corrente</option>
              <option value="savings">Poupança</option>
            </SelectInput>
          </FormField>
          <FormField label="Tipo da chave PIX">
            <SelectInput value={form.pix_type} onChange={set('pix_type')}>
              <option value="">Sem PIX</option>
              {Object.entries(pixLabels).map(([k, l]) => <option key={k} value={k}>{l}</option>)}
            </SelectInput>
          </FormField>
          <FormField label="Chave PIX"><TextInput value={form.pix_key} onChange={set('pix_key')} maxLength={140} /></FormField>
          <FormField label="Titular" className="sm:col-span-2" hint="Se for diferente do cadastro"><TextInput value={form.holder} onChange={set('holder')} maxLength={200} /></FormField>
          <div className="flex items-end">
            <Button type="submit" size="lg" disabled={!valid || save.isPending}>Adicionar conta</Button>
          </div>
          <p className="text-muted-foreground text-xs sm:col-span-3">Informe banco, agência e conta, ou uma chave PIX (com o tipo). Dá para cadastrar mais de uma.</p>
        </form>
        </>
      )}
    </Modal>
  )
}
