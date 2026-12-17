import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { CirclePlus, Pencil, Plus } from 'lucide-react'
import { useState } from 'react'
import { useToast } from '@/app/providers/ToastProvider'
import { Panel } from '@/components/data-display/DataTable'
import { StatusBadge } from '@/components/data-display/indicators'
import { Alert } from '@/components/feedback/Alert'
import { Modal } from '@/components/feedback/Modal'
import { QueryBoundary } from '@/components/feedback/QueryBoundary'
import { FormField, SelectInput, TextInput } from '@/components/forms/fields'
import { Button } from '@/components/ui/button'
import { useAuth } from '@/features/auth/auth-context'
import { ApiError, getErrorMessage } from '@/lib/api-error'
import { formatDateOrDash } from '@/utils/format'
import { accountKindLabels, financeApi, methodLabels, transactionLabels, type Account, type Category, type CostCenter, type PaymentMethod } from './api'
import { BranchPicker, type BranchChoice } from './BranchPicker'
import { categoryTree } from './categories'
import { money, parseMoney } from './form'
import { TransfersPanel } from './TransfersPanel'

type Editing = { type: 'account'; item?: Account } | { type: 'category'; item?: Category; parent?: Category } | { type: 'center'; item?: CostCenter } | { type: 'payment'; item?: PaymentMethod } | null

/** Contas (com saldo), categorias e as últimas movimentações. */
export function RegistersTab({ seesOrganization }: { seesOrganization: boolean }) {
  const { can } = useAuth()
  const client = useQueryClient()
  const [editing, setEditing] = useState<Editing>(null)
  const accounts = useQuery({ queryKey: ['finance', 'accounts'], queryFn: financeApi.accounts })
  const categories = useQuery({ queryKey: ['finance', 'categories'], queryFn: financeApi.categories })
  const centers = useQuery({ queryKey: ['finance', 'cost-centers'], queryFn: financeApi.costCenters })
  const paymentMethods = useQuery({ queryKey: ['finance', 'payment-methods'], queryFn: financeApi.paymentMethods })
  const statement = useQuery({ queryKey: ['finance', 'transactions'], queryFn: () => financeApi.transactions({ per_page: 20 }), enabled: seesOrganization })
  const manage = can('finance.manage')
  const add = (type: 'account' | 'category') =>
    manage ? <Button size="sm" variant="outline" onClick={() => setEditing({ type })}><Plus className="size-4" /> {type === 'account' ? 'Nova conta' : 'Nova categoria'}</Button> : undefined
  const row = (key: string, label: string, hint: string, extra: string | null, inactive: boolean, edit: () => void) => (
    <li key={key} className="flex flex-wrap items-center justify-between gap-2 px-4 py-3">
      <div className="min-w-0">
        <p className="text-sm font-medium break-words">{label}</p>
        <p className="text-muted-foreground text-xs">{hint}</p>
      </div>
      <div className="flex items-center gap-3">
        {extra && <span className="text-sm font-semibold tabular-nums">{extra}</span>}
        {inactive && <StatusBadge tone="neutral">Inativa</StatusBadge>}
        {manage && <Button size="sm" variant="ghost" onClick={edit} aria-label={`Editar ${label}`}>Editar</Button>}
      </div>
    </li>
  )

  return (
    <div className="grid items-start gap-4 lg:grid-cols-2">
      <Panel title="Contas" actions={add('account')}>
        <QueryBoundary query={accounts}>
          {(list) =>
            list.length === 0 ? <Empty>Cadastre a conta do banco ou o caixa para registrar pagamentos e recebimentos.</Empty> : (
              <ul className="divide-y">
                {list.map((a) => row(a.uuid, a.name, [accountKindLabels[a.kind], a.company.name, a.branch && `${a.branch.bank} · ${a.branch.name ?? a.branch.code}`, a.account_number && `conta ${a.account_number}`].filter(Boolean).join(' · '), a.balance === null ? null : money(a.balance), a.status === 'inactive', () => setEditing({ type: 'account', item: a })))}
              </ul>
            )
          }
        </QueryBoundary>
      </Panel>

      <Panel title="Categorias" actions={add('category')}>
        <QueryBoundary query={categories}>
          {(list) =>
            list.length === 0 ? <Empty>Nenhuma categoria. Elas são opcionais e ajudam a separar receitas e despesas.</Empty> : (
              <ul className="divide-y">
                {categoryTree(list).map((c) => (
                  <li key={c.uuid} className="flex items-center gap-3 py-2 pr-4" style={{ paddingLeft: `${1 + c.depth * 1.5}rem` }}>
                    <span className="text-muted-foreground w-10 shrink-0 text-xs tabular-nums">{c.number}</span>
                    <span className={`w-16 shrink-0 text-xs ${c.kind === 'income' ? 'text-success-strong' : 'text-destructive'}`}>{c.kind === 'income' ? 'Receita' : 'Despesa'}</span>
                    <span className="min-w-0 flex-1 text-sm break-words">{c.name}</span>
                    {c.status === 'inactive' && <StatusBadge tone="neutral">Inativa</StatusBadge>}
                    {manage && (
                      <>
                        {c.depth < 2 && (
                          <Button size="icon" variant="ghost" onClick={() => setEditing({ type: 'category', parent: c })} aria-label={`Nova subcategoria de ${c.name}`} title="Adicionar subcategoria">
                            <CirclePlus className="size-4" />
                          </Button>
                        )}
                        <Button size="icon" variant="ghost" onClick={() => setEditing({ type: 'category', item: c })} aria-label={`Editar ${c.name}`} title="Editar">
                          <Pencil className="size-4" />
                        </Button>
                      </>
                    )}
                  </li>
                ))}
              </ul>
            )
          }
        </QueryBoundary>
      </Panel>

      <Panel
        title="Centros de custo"
        actions={manage ? <Button size="sm" variant="outline" onClick={() => setEditing({ type: 'center' })}><Plus className="size-4" /> Novo centro</Button> : undefined}
      >
        <QueryBoundary query={centers}>
          {(list) =>
            list.length === 0 ? <Empty>Nenhum centro de custo. Eles permitem dividir um lançamento entre áreas (ex.: Administrativo 40%, Obra 60%).</Empty> : (
              <ul className="divide-y">
                {list.map((c) => row(c.uuid, `${c.code} — ${c.name}`, 'Centro de custo', null, c.status === 'inactive', () => setEditing({ type: 'center', item: c })))}
              </ul>
            )
          }
        </QueryBoundary>
      </Panel>

      <Panel
        title="Formas de pagamento"
        actions={manage ? <Button size="sm" variant="outline" onClick={() => setEditing({ type: 'payment' })}><Plus className="size-4" /> Nova forma</Button> : undefined}
      >
        <QueryBoundary query={paymentMethods}>
          {(list) =>
            list.length === 0 ? <Empty>Nenhuma forma cadastrada: na baixa aparecem os tipos padrão (PIX, boleto, transferência…). Cadastre para separar, por exemplo, "PIX Sicredi" de "Boleto Itaú".</Empty> : (
              <ul className="divide-y">
                {list.map((m) => row(m.uuid, m.name, methodLabels[m.kind], null, m.status === 'inactive', () => setEditing({ type: 'payment', item: m })))}
              </ul>
            )
          }
        </QueryBoundary>
      </Panel>

      {seesOrganization && <TransfersPanel />}

      {seesOrganization && (
        <Panel title="Últimas movimentações" className="lg:col-span-2">
          <QueryBoundary query={statement}>
            {(page) =>
              page.data.length === 0 ? <Empty>Nenhuma movimentação ainda.</Empty> : (
                <ul className="divide-y">
                  {page.data.map((t) => (
                    <li key={t.uuid} className="flex flex-wrap items-center justify-between gap-2 px-4 py-2.5 text-sm">
                      <div className="min-w-0">
                        <p className="break-words">{transactionLabels[t.kind]} · {t.title?.description}</p>
                        <p className="text-muted-foreground text-xs">{formatDateOrDash(t.occurred_on)} · {t.account?.name}</p>
                      </div>
                      <span className={t.direction === 'in' ? 'text-success-strong font-semibold tabular-nums' : 'text-destructive font-semibold tabular-nums'}>
                        {t.direction === 'in' ? '+' : '−'} {money(t.amount)}
                      </span>
                    </li>
                  ))}
                </ul>
              )
            }
          </QueryBoundary>
        </Panel>
      )}

      {editing?.type === 'center' && (
        <CenterModal
          item={editing.item}
          onClose={() => setEditing(null)}
          onSaved={() => {
            setEditing(null)
            void client.invalidateQueries({ queryKey: ['finance'] })
          }}
        />
      )}
      {editing?.type === 'payment' && (
        <PaymentMethodModal
          item={editing.item}
          onClose={() => setEditing(null)}
          onSaved={() => {
            setEditing(null)
            void client.invalidateQueries({ queryKey: ['finance'] })
          }}
        />
      )}
      {editing && editing.type !== 'center' && editing.type !== 'payment' && (
        <RegisterModal
          editing={editing}
          onClose={() => setEditing(null)}
          onSaved={() => {
            setEditing(null)
            void client.invalidateQueries({ queryKey: ['finance'] })
            void client.invalidateQueries({ queryKey: ['overview'] })
          }}
        />
      )}
    </div>
  )
}

const Empty = ({ children }: { children: string }) => <p className="text-muted-foreground p-4 text-sm">{children}</p>

function PaymentMethodModal({ item, onClose, onSaved }: { item?: PaymentMethod; onClose: () => void; onSaved: () => void }) {
  const { notify } = useToast()
  const [form, setForm] = useState({ name: item?.name ?? '', kind: item?.kind ?? 'pix', status: item?.status ?? 'active' })
  const set = (key: keyof typeof form) => (e: { target: { value: string } }) => setForm((f) => ({ ...f, [key]: e.target.value }))
  const save = useMutation({
    mutationFn: () => financeApi.savePaymentMethod({ name: form.name.trim(), kind: form.kind, status: form.status }, item?.uuid),
    onSuccess: () => { notify('success', 'Salvo.'); onSaved() },
  })
  const details = save.error instanceof ApiError ? Object.values(save.error.details ?? {}).flat() : []
  return (
    <Modal
      open
      onClose={onClose}
      title={`${item ? 'Editar' : 'Nova'} forma de pagamento`}
      size="md"
      footer={<><Button variant="ghost" onClick={onClose}>Cancelar</Button><Button disabled={!form.name.trim() || save.isPending} onClick={() => save.mutate()}>Salvar</Button></>}
    >
      <div className="flex flex-col gap-3">
        {save.isError && <Alert tone="danger">{details.join(' ') || getErrorMessage(save.error)}</Alert>}
        <FormField label="Nome" required hint="Ex.: PIX Sicredi, Boleto Itaú"><TextInput value={form.name} onChange={set('name')} maxLength={60} /></FormField>
        <FormField label="Tipo" required>
          <SelectInput value={form.kind} onChange={set('kind')}>
            {Object.entries(methodLabels).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
          </SelectInput>
        </FormField>
        {item && (
          <FormField label="Situação">
            <SelectInput value={form.status} onChange={set('status')}>
              <option value="active">Ativa</option>
              <option value="inactive">Inativa</option>
            </SelectInput>
          </FormField>
        )}
      </div>
    </Modal>
  )
}

function CenterModal({ item, onClose, onSaved }: { item?: CostCenter; onClose: () => void; onSaved: () => void }) {
  const { notify } = useToast()
  const [form, setForm] = useState({ code: item?.code ?? '', name: item?.name ?? '', status: item?.status ?? 'active' })
  const set = (key: keyof typeof form) => (e: { target: { value: string } }) => setForm((f) => ({ ...f, [key]: e.target.value }))
  const save = useMutation({
    mutationFn: () => financeApi.saveCostCenter({ code: form.code.trim(), name: form.name.trim(), status: form.status }, item?.uuid),
    onSuccess: () => { notify('success', 'Salvo.'); onSaved() },
  })
  const details = save.error instanceof ApiError ? Object.values(save.error.details ?? {}).flat() : []
  return (
    <Modal
      open
      onClose={onClose}
      title={`${item ? 'Editar' : 'Novo'} centro de custo`}
      size="md"
      footer={<><Button variant="ghost" onClick={onClose}>Cancelar</Button><Button disabled={!form.code.trim() || !form.name.trim() || save.isPending} onClick={() => save.mutate()}>Salvar</Button></>}
    >
      <div className="flex flex-col gap-3">
        {save.isError && <Alert tone="danger">{details.join(' ') || getErrorMessage(save.error)}</Alert>}
        <FormField label="Código" required hint="Letras, números, ponto, hífen ou sublinhado"><TextInput value={form.code} onChange={set('code')} maxLength={30} /></FormField>
        <FormField label="Nome" required><TextInput value={form.name} onChange={set('name')} maxLength={120} /></FormField>
        {item && (
          <FormField label="Situação">
            <SelectInput value={form.status} onChange={set('status')}>
              <option value="active">Ativo</option>
              <option value="inactive">Inativo</option>
            </SelectInput>
          </FormField>
        )}
      </div>
    </Modal>
  )
}

function RegisterModal({ editing, onClose, onSaved }: { editing: Exclude<NonNullable<Editing>, { type: 'center' | 'payment' }>; onClose: () => void; onSaved: () => void }) {
  const { notify } = useToast()
  const isAccount = editing.type === 'account'
  const item = editing.item
  const parent = editing.type === 'category' ? editing.parent : undefined
  const account = editing.type === 'account' ? editing.item : undefined
  const options = useQuery({ queryKey: ['finance', 'options'], queryFn: financeApi.options, enabled: isAccount && !item })
  const [branch, setBranch] = useState<BranchChoice>({
    state: account?.branch?.state ?? '', city: account?.branch?.city ?? '', bank_code: account?.branch?.bank_code ?? '', cnpj: account?.branch?.cnpj ?? '',
  })
  const [number, setNumber] = useState(account?.account_number ?? '')
  const [form, setForm] = useState({
    name: item?.name ?? '',
    kind: item?.kind ?? parent?.kind ?? (isAccount ? 'bank' : 'expense'),
    status: item?.status ?? 'active',
    company_uuid: '',
    opening_balance: '0',
    opening_date: '',
  })
  const set = (key: keyof typeof form) => (e: { target: { value: string } }) => setForm((f) => ({ ...f, [key]: e.target.value }))
  const negative = form.opening_balance.trim().startsWith('-')
  const opening = parseMoney(form.opening_balance.replace('-', ''), true)
  const ready = form.name.trim() !== '' && (!isAccount || !!item || (form.company_uuid && form.opening_date && opening !== null))

  const save = useMutation({
    mutationFn: (): Promise<unknown> => {
      const body: Record<string, unknown> = { name: form.name.trim(), ...(item ? { status: form.status } : { kind: form.kind }) }
      if (isAccount && !item) Object.assign(body, { company_uuid: form.company_uuid, opening_date: form.opening_date, opening_balance: `${negative ? '-' : ''}${opening}` })
      if (parent) body.parent_uuid = parent.uuid
      if (isAccount && form.kind === 'bank') Object.assign(body, { bank_branch_cnpj: branch.cnpj || null, account_number: number.trim() || null })
      return isAccount ? financeApi.saveAccount(body, item?.uuid) : financeApi.saveCategory(body, item?.uuid)
    },
    onSuccess: () => { notify('success', 'Salvo.'); onSaved() },
  })
  const details = save.error instanceof ApiError ? Object.values(save.error.details ?? {}).flat() : []

  return (
    <Modal
      open
      onClose={onClose}
      title={parent ? `Nova subcategoria de ${parent.name}` : `${item ? 'Editar' : 'Nova'} ${isAccount ? 'conta' : 'categoria'}`}
      size={isAccount && form.kind === 'bank' ? 'lg' : 'md'}
      footer={<><Button variant="ghost" onClick={onClose}>Cancelar</Button><Button disabled={!ready || save.isPending} onClick={() => save.mutate()}>Salvar</Button></>}
    >
      <div className="flex flex-col gap-3">
        {save.isError && <Alert tone="danger">{details.join(' ') || getErrorMessage(save.error)}</Alert>}
        <FormField label="Nome" required><TextInput value={form.name} onChange={set('name')} maxLength={100} /></FormField>
        {!item && !parent && (
          <FormField label="Tipo">
            <SelectInput value={form.kind} onChange={set('kind')}>
              {isAccount
                ? Object.entries(accountKindLabels).map(([k, v]) => <option key={k} value={k}>{v}</option>)
                : <><option value="expense">Despesa</option><option value="income">Receita</option></>}
            </SelectInput>
          </FormField>
        )}
        {isAccount && !item && (
          <>
            <FormField label="Empresa" required>
              <SelectInput
                value={form.company_uuid}
                onChange={(e) => {
                  set('company_uuid')(e)
                  const company = options.data?.companies.find((c) => c.uuid === e.target.value)
                  if (!branch.cnpj) setBranch({ state: company?.state ?? '', city: company?.city ?? '', bank_code: '', cnpj: '' })
                }}
              >
                <option value="">Selecione…</option>
                {options.data?.companies.map((c) => <option key={c.uuid} value={c.uuid}>{c.name}</option>)}
              </SelectInput>
            </FormField>
            <div className="grid gap-3 sm:grid-cols-2">
              <FormField label="Saldo inicial (R$)" error={opening === null ? 'Valor inválido' : undefined}>
                <TextInput inputMode="decimal" value={form.opening_balance} onChange={set('opening_balance')} />
              </FormField>
              <FormField label="Data do saldo" required><TextInput type="date" value={form.opening_date} onChange={set('opening_date')} /></FormField>
            </div>
          </>
        )}
        {isAccount && form.kind === 'bank' && (
          <>
            <BranchPicker value={branch} onChange={setBranch} />
            <FormField label="Número da conta" hint="Com o dígito">
              <TextInput value={number} onChange={(e) => setNumber(e.target.value)} maxLength={30} />
            </FormField>
          </>
        )}
        {item && (
          <FormField label="Situação">
            <SelectInput value={form.status} onChange={set('status')}>
              <option value="active">Ativa</option>
              <option value="inactive">Inativa</option>
            </SelectInput>
          </FormField>
        )}
      </div>
    </Modal>
  )
}
