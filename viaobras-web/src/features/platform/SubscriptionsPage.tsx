import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Copy, CreditCard, FilePlus2, Loader2, Mail, QrCode, Settings2, Sparkles } from 'lucide-react'
import { useState, type ReactNode } from 'react'
import { useToast } from '@/app/providers/ToastProvider'
import { DataTable, Panel, type Column } from '@/components/data-display/DataTable'
import { StatusBadge } from '@/components/data-display/indicators'
import { Alert } from '@/components/feedback/Alert'
import { Modal } from '@/components/feedback/Modal'
import { QueryBoundary } from '@/components/feedback/QueryBoundary'
import { CurrencyInput, FormField, SelectInput, TextArea, TextInput } from '@/components/forms/fields'
import { PageHeader } from '@/components/layout/PageHeader'
import { Button } from '@/components/ui/button'
import { ApiError, getErrorMessage } from '@/lib/api-error'
import { formatCurrency } from '@/utils/format'
import {
  CYCLE_LABEL,
  METHOD_LABEL,
  chargeSituation,
  invoiceSituation,
  moneyBody,
  moneyNumber,
  subscriptionSituation,
  subscriptionsApi,
  todayIso,
  validDueDay,
  type Charge,
  type ChargeKind,
  type Invoice,
  type Method,
  type Payment,
  type Subscription,
  type SubscriptionList,
} from './subscriptions'

const KEY = ['platform', 'subscriptions']
const date = (iso: string) => iso.split('-').reverse().join('/')
const money = (value: string) => formatCurrency(moneyNumber(value))
const errorText = (e: unknown) => {
  const details = e instanceof ApiError ? Object.values(e.details ?? {}).flat() : []
  return details.length ? details.join(' ') : getErrorMessage(e)
}

type Dialog =
  | { kind: 'create' }
  | { kind: 'pay'; invoice: Invoice }
  | { kind: 'cancel-invoice'; invoice: Invoice }
  | { kind: 'reverse'; payment: Payment }
  | { kind: 'cancel-subscription' }
  | { kind: 'delete-subscription' }

/** Plataforma → Assinaturas: contratação, cobranças, baixa manual e estorno (ASSINATURAS_DASHBOARD_MODELO.md). */
export function SubscriptionsPage() {
  const query = useQuery({ queryKey: KEY, queryFn: subscriptionsApi.list })
  const [openUuid, setOpenUuid] = useState<string | null>(null)
  const [creating, setCreating] = useState(false)
  const [provider, setProvider] = useState(false)
  const [ai, setAi] = useState(false)
  const client = useQueryClient()
  const { notify } = useToast()

  const columns: Column<Subscription>[] = [
    { key: 'org', header: 'Organização', cell: (s) => <span className="font-medium">{s.organization.name}</span>, sortValue: (s) => s.organization.name },
    { key: 'plan', header: 'Plano', cell: (s) => `${s.plan_label} · ${CYCLE_LABEL[s.cycle]}` },
    { key: 'amount', header: 'Valor', align: 'right', cell: (s) => money(s.amount) },
    {
      key: 'situation',
      header: 'Situação',
      cell: (s) => {
        const info = subscriptionSituation(s)
        return <StatusBadge tone={info.tone}>{info.label}</StatusBadge>
      },
    },
    { key: 'open', header: 'Em aberto', align: 'right', cell: (s) => (s.status === 'active' || moneyNumber(s.open_amount) > 0 ? money(s.open_amount) : '—') },
    { key: 'next', header: 'Próximo vencimento', cell: (s) => (s.next_due_on ? date(s.next_due_on) : '—') },
    {
      key: 'actions',
      header: 'Ações',
      align: 'right',
      cell: (s) => (
        <Button variant="outline" size="sm" onClick={() => setOpenUuid(s.uuid)} aria-label={`Ver cobranças de ${s.organization.name}`}>
          Cobranças
        </Button>
      ),
    },
  ]

  return (
    <>
      <PageHeader
        title="Assinaturas"
        description="Contratos dos clientes: valor combinado, cobranças emitidas e baixas."
        actions={
          <>
            <Button variant="outline" onClick={() => setAi(true)}><Sparkles className="size-4" /> IA</Button>
            <Button variant="outline" onClick={() => setProvider(true)}><Settings2 className="size-4" /> Mercado Pago</Button>
            <Button onClick={() => setCreating(true)}><FilePlus2 className="size-4" /> Nova assinatura</Button>
          </>
        }
      />
      {provider && <ProviderDialog onClose={() => setProvider(false)} />}
      {ai && <AiDialog onClose={() => setAi(false)} />}
      <QueryBoundary query={query}>
        {(list) => (
          <>
            <Panel>
              <DataTable caption="Assinaturas" columns={columns} rows={list.data} rowKey={(s) => s.uuid} pageSize={15} emptyTitle="Nenhuma assinatura ainda" emptyDescription="Crie a primeira em “Nova assinatura”." />
            </Panel>
            {creating && (
              <CreateDialog
                list={list}
                onClose={() => setCreating(false)}
                onDone={(s) => {
                  setCreating(false)
                  client.invalidateQueries({ queryKey: KEY })
                  client.setQueryData([...KEY, s.uuid], s)
                  setOpenUuid(s.uuid)
                  notify('success', 'Assinatura criada.')
                }}
              />
            )}
            {openUuid && <DetailModal uuid={openUuid} onClose={() => setOpenUuid(null)} />}
          </>
        )}
      </QueryBoundary>
    </>
  )
}

function FormModal({ id, title, description, submitLabel, pending, error, onClose, onSubmit, children }: {
  id: string
  title: string
  description?: string
  submitLabel: string
  pending: boolean
  error: unknown
  onClose: () => void
  onSubmit: () => void
  children: ReactNode
}) {
  return (
    <Modal
      open
      onClose={onClose}
      title={title}
      description={description}
      size="md"
      footer={
        <>
          <Button variant="outline" onClick={onClose}>Voltar</Button>
          <Button type="submit" form={id} disabled={pending}>
            {pending && <Loader2 className="size-4 animate-spin" />} {submitLabel}
          </Button>
        </>
      }
    >
      <form
        id={id}
        className="flex flex-col gap-4"
        onSubmit={(e) => {
          e.preventDefault()
          onSubmit()
        }}
      >
        {error != null && <Alert tone="danger">{errorText(error)}</Alert>}
        {children}
      </form>
    </Modal>
  )
}

function CreateDialog({ list, onClose, onDone }: { list: SubscriptionList; onClose: () => void; onDone: (s: Subscription) => void }) {
  const options = list.available_organizations
  const [organization, setOrganization] = useState(options[0]?.uuid ?? '')
  const [cycle, setCycle] = useState<'monthly' | 'annual'>('monthly')
  const [amount, setAmount] = useState<number | null>(null)
  const [setup, setSetup] = useState<number | null>(null)
  const [dueOn, setDueOn] = useState('')

  const chosen = options.find((o) => o.uuid === organization)
  const tablePrice = list.plans.find((p) => p.key === chosen?.plan)?.price?.[cycle] ?? null
  const defaultSetup = cycle === 'monthly' ? list.setup_fee : '0.00'
  const dueError = dueOn && !validDueDay(dueOn) ? 'Escolha um dia de 1 a 28, para valer todos os meses.' : undefined

  const create = useMutation({
    mutationFn: () =>
      subscriptionsApi.create({
        organization_uuid: organization,
        cycle,
        amount: amount === null ? null : moneyBody(amount),
        setup_fee: setup === null ? null : moneyBody(setup),
        first_due_on: dueOn,
      }),
    onSuccess: onDone,
  })

  if (options.length === 0) {
    return (
      <Modal open onClose={onClose} title="Nova assinatura" size="md" footer={<Button onClick={onClose}>Entendi</Button>}>
        <p className="text-sm">
          Nenhuma organização está pronta para uma assinatura. Defina o plano da organização em <strong>Plataforma → Organizações</strong> e volte aqui; quem já tem
          assinatura ativa não aparece.
        </p>
      </Modal>
    )
  }

  return (
    <FormModal id="subscription-form" title="Nova assinatura" description="O valor fica congelado: mudar a tabela depois não altera este contrato." submitLabel="Criar assinatura"
      pending={create.isPending} error={create.error} onClose={onClose} onSubmit={() => !dueError && create.mutate()}>
      <FormField label="Organização" required>
        <SelectInput value={organization} onChange={(e) => { setOrganization(e.target.value); setAmount(null) }}>
          {options.map((o) => <option key={o.uuid} value={o.uuid}>{o.name} — plano {o.plan_label}</option>)}
        </SelectInput>
      </FormField>
      <FormField label="Cobrança" required>
        <SelectInput value={cycle} onChange={(e) => { setCycle(e.target.value as 'monthly' | 'annual'); setAmount(null); setSetup(null) }}>
          <option value="monthly">Mensal</option>
          <option value="annual">Anual</option>
        </SelectInput>
      </FormField>
      <div className="grid gap-3 sm:grid-cols-2">
        <FormField label={cycle === 'monthly' ? 'Mensalidade' : 'Anuidade'} required={tablePrice === null} hint={tablePrice ? `Tabela: ${money(tablePrice)}` : 'Plano sob proposta: informe o valor.'}>
          <CurrencyInput value={amount ?? (tablePrice ? moneyNumber(tablePrice) : 0)} onValueChange={setAmount} />
        </FormField>
        <FormField label="Implantação" hint={cycle === 'monthly' ? 'Cobrada uma vez.' : 'Isenta no plano anual.'}>
          <CurrencyInput value={setup ?? moneyNumber(defaultSetup)} onValueChange={setSetup} />
        </FormField>
      </div>
      <FormField label="Primeiro vencimento" required error={dueError} hint="O dia escolhido vale para todas as cobranças seguintes.">
        <TextInput type="date" required min={todayIso()} value={dueOn} onChange={(e) => setDueOn(e.target.value)} />
      </FormField>
    </FormModal>
  )
}

function DetailModal({ uuid, onClose }: { uuid: string; onClose: () => void }) {
  const client = useQueryClient()
  const { notify } = useToast()
  const query = useQuery({ queryKey: [...KEY, uuid], queryFn: () => subscriptionsApi.get(uuid) })
  const [dialog, setDialog] = useState<Dialog | null>(null)

  const refreshed = (s: Subscription, message?: string) => {
    client.setQueryData([...KEY, uuid], s)
    client.invalidateQueries({ queryKey: KEY })
    setDialog(null)
    if (message) notify('success', message)
  }
  const issue = useMutation({
    mutationFn: () => subscriptionsApi.issue(uuid),
    onSuccess: (s) => refreshed(s, 'Cobrança emitida.'),
    onError: (e) => notify('error', 'Não foi possível emitir', errorText(e)),
  })

  const charge = useMutation({
    mutationFn: ({ invoice, kind }: { invoice: string; kind: ChargeKind }) => subscriptionsApi.charge(invoice, kind),
    onSuccess: (s, v) => refreshed(s, v.kind === 'pix' ? 'PIX gerado.' : 'Link de pagamento gerado.'),
    onError: (e) => notify('error', 'Não foi possível gerar', errorText(e)),
  })
  const send = useMutation({
    mutationFn: (invoice: string) => subscriptionsApi.send(invoice),
    onSuccess: (s) => refreshed(s, 'Cobrança enviada por e-mail.'),
    onError: (e) => notify('error', 'Não foi possível enviar', errorText(e)),
  })

  const sub = query.data

  return (
    <Modal
      open
      onClose={onClose}
      title={sub ? `Assinatura de ${sub.organization.name}` : 'Assinatura'}
      description={sub ? `${sub.plan_label} · ${CYCLE_LABEL[sub.cycle]} · ${money(sub.amount)} · vence todo dia ${sub.due_day}` : undefined}
      size="xl"
      footer={
        <>
          {sub?.status === 'cancelled' && <Button variant="outline" onClick={() => setDialog({ kind: 'delete-subscription' })}>Excluir assinatura</Button>}
          {sub?.status === 'active' && (
            <>
              <Button variant="outline" onClick={() => setDialog({ kind: 'cancel-subscription' })}>Cancelar assinatura</Button>
              <Button variant="outline" onClick={() => issue.mutate()} disabled={issue.isPending}>
                {issue.isPending && <Loader2 className="size-4 animate-spin" />} Emitir próxima cobrança
              </Button>
            </>
          )}
          <Button onClick={onClose}>Fechar</Button>
        </>
      }
    >
      <QueryBoundary query={query}>
        {(s) => (
          <div className="flex flex-col gap-4">
            {s.status === 'cancelled' && <Alert tone="warning">Assinatura cancelada{s.cancel_reason ? `: ${s.cancel_reason}` : '.'}</Alert>}
            <div className="grid gap-3 sm:grid-cols-3">
              <Summary label="Em aberto" value={money(s.open_amount)} />
              <Summary label="Implantação" value={moneyNumber(s.setup_fee) > 0 ? money(s.setup_fee) : 'Isenta'} />
              <Summary label="Primeiro vencimento" value={date(s.first_due_on)} />
            </div>
            <ul className="flex flex-col gap-3" aria-label="Cobranças">
              {(s.invoices ?? []).map((i) => <InvoiceCard key={i.uuid} invoice={i} busy={charge.isPending || send.isPending} onCharge={(kind) => charge.mutate({ invoice: i.uuid, kind })} onSend={() => send.mutate(i.uuid)} onPay={() => setDialog({ kind: 'pay', invoice: i })} onCancel={() => setDialog({ kind: 'cancel-invoice', invoice: i })} onReverse={(p) => setDialog({ kind: 'reverse', payment: p })} />)}
            </ul>
          </div>
        )}
      </QueryBoundary>
      {dialog?.kind === 'pay' && <PayDialog invoice={dialog.invoice} onClose={() => setDialog(null)} onDone={(s) => refreshed(s, 'Baixa registrada.')} />}
      {dialog?.kind === 'cancel-invoice' && (
        <ReasonDialog id="cancel-invoice" title="Cancelar cobrança" description={dialog.invoice.description} submitLabel="Cancelar cobrança"
          run={(reason) => subscriptionsApi.cancelInvoice(dialog.invoice.uuid, reason)} onClose={() => setDialog(null)} onDone={(s) => refreshed(s, 'Cobrança cancelada.')} />
      )}
      {dialog?.kind === 'reverse' && (
        <ReasonDialog id="reverse-payment" title="Estornar baixa" description={`${money(dialog.payment.amount)} em ${date(dialog.payment.paid_on)}. A cobrança volta a ficar em aberto; o registro permanece.`}
          submitLabel="Estornar" run={(reason) => subscriptionsApi.reverse(dialog.payment.uuid, reason)} onClose={() => setDialog(null)} onDone={(s) => refreshed(s, 'Baixa estornada.')} />
      )}
      {dialog?.kind === 'delete-subscription' && (
        <DeleteSubscriptionDialog uuid={uuid} onClose={() => setDialog(null)} onDone={() => {
          client.removeQueries({ queryKey: [...KEY, uuid] })
          client.invalidateQueries({ queryKey: KEY })
          notify('success', 'Assinatura excluída.')
          onClose()
        }} />
      )}
      {dialog?.kind === 'cancel-subscription' && (
        <ReasonDialog id="cancel-subscription" title="Cancelar assinatura" description="As cobranças em aberto sem baixa são canceladas e nenhuma nova é emitida. Nada é apagado."
          submitLabel="Cancelar assinatura" run={(reason) => subscriptionsApi.cancel(uuid, reason)} onClose={() => setDialog(null)} onDone={(s) => refreshed(s, 'Assinatura cancelada.')} />
      )}
    </Modal>
  )
}

function CopyButton({ value, label }: { value: string; label: string }) {
  const { notify } = useToast()

  return (
    <Button
      size="sm"
      variant="ghost"
      aria-label={label}
      onClick={() => navigator.clipboard.writeText(value).then(() => notify('success', 'Copiado.'), () => notify('error', 'Não foi possível copiar.'))}
    >
      <Copy className="size-4" /> Copiar
    </Button>
  )
}

/** PIX (QR e copia e cola) ou link de pagamento já gerado; vencido não mostra o código. */
function ChargeBox({ charge }: { charge: Charge }) {
  const label = charge.kind === 'pix' ? 'PIX' : 'Link de pagamento'
  const until = charge.expires_at ? new Date(charge.expires_at).toLocaleString('pt-BR') : null

  return (
    <div className="bg-muted/40 rounded-md p-2 text-xs" aria-label={label}>
      <p className="font-medium">
        {label} · {chargeSituation(charge)}
        {charge.usable && until ? ` até ${until}` : ''}
        {charge.sent_at ? ' · enviado por e-mail' : ''}
      </p>
      {charge.usable && charge.kind === 'pix' && charge.qr_code && (
        <div className="mt-1 flex flex-wrap items-center gap-3">
          {charge.qr_code_base64 && <img className="size-28 rounded bg-white p-1" alt="QR Code do PIX" src={`data:image/png;base64,${charge.qr_code_base64}`} />}
          <div className="min-w-0 flex-1">
            <p className="break-all font-mono">{charge.qr_code}</p>
            <CopyButton value={charge.qr_code} label="Copiar código PIX" />
          </div>
        </div>
      )}
      {charge.usable && charge.kind === 'link' && charge.checkout_url && (
        <div className="mt-1 flex flex-wrap items-center gap-2">
          <a className="text-primary break-all underline" href={charge.checkout_url} target="_blank" rel="noopener noreferrer">{charge.checkout_url}</a>
          <CopyButton value={charge.checkout_url} label="Copiar link de pagamento" />
        </div>
      )}
    </div>
  )
}

/** Credenciais do Mercado Pago: o token e o segredo só entram aqui; depois aparecem mascarados. */
function ProviderDialog({ onClose }: { onClose: () => void }) {
  const client = useQueryClient()
  const { notify } = useToast()
  const query = useQuery({ queryKey: [...KEY, 'provider'], queryFn: subscriptionsApi.provider })
  const [token, setToken] = useState('')
  const [secret, setSecret] = useState('')
  const done = (message: string) => {
    client.invalidateQueries({ queryKey: [...KEY, 'provider'] })
    setToken('')
    setSecret('')
    notify('success', message)
  }
  const save = useMutation({
    mutationFn: () => subscriptionsApi.saveProvider({ ...(token.trim() ? { access_token: token.trim() } : {}), ...(secret.trim() ? { webhook_secret: secret.trim() } : {}) }),
    onSuccess: () => done('Mercado Pago salvo.'),
  })
  const remove = useMutation({ mutationFn: subscriptionsApi.removeProvider, onSuccess: () => done('Credenciais removidas.') })
  const status = query.data

  return (
    <FormModal id="provider" title="Mercado Pago" description="Cobrança por PIX e link de cartão, com baixa automática." submitLabel="Salvar"
      pending={save.isPending} error={save.error ?? remove.error} onClose={onClose}
      onSubmit={() => (token.trim() || secret.trim()) && save.mutate()}>
      {status && (
        <Alert tone={status.configured && status.webhook_secret_set ? 'success' : 'warning'}>
          {status.configured
            ? `Conta ${status.account_label ?? ''} · token ${status.token_hint ?? ''} · segredo do aviso ${status.webhook_secret_set ? 'cadastrado' : 'não cadastrado (sem ele a baixa automática não funciona)'}.`
            : 'Ainda não configurado. Sem o Mercado Pago, só a baixa manual está disponível.'}
        </Alert>
      )}
      {status && (
        <FormField label="Endereço de aviso (webhook)" hint="Cadastre este endereço no painel do Mercado Pago, em Webhooks, marcando o evento Pagamentos.">
          <div className="flex items-center gap-2">
            <TextInput readOnly value={status.webhook_url} />
            <CopyButton value={status.webhook_url} label="Copiar endereço de aviso" />
          </div>
        </FormField>
      )}
      <FormField label="Access Token" hint="Do painel do Mercado Pago (credenciais de produção). Fica cifrado e nunca é mostrado de novo.">
        <TextInput type="password" autoComplete="off" value={token} onChange={(e) => setToken(e.target.value)} placeholder={status?.configured ? 'Deixe em branco para manter o atual' : 'APP_USR-…'} />
      </FormField>
      <FormField label="Segredo do aviso (assinatura secreta)" hint="Gerado no painel ao cadastrar o webhook. Sem ele, os avisos são recusados.">
        <TextInput type="password" autoComplete="off" value={secret} onChange={(e) => setSecret(e.target.value)} placeholder={status?.webhook_secret_set ? 'Deixe em branco para manter o atual' : ''} />
      </FormField>
      {status?.configured && (
        <div>
          <Button type="button" variant="outline" disabled={remove.isPending} onClick={() => remove.mutate()}>Remover credenciais</Button>
        </div>
      )}
    </FormModal>
  )
}

/** Chave da IA (Anthropic) do planejamento com IA: cifrada, mascarada e nunca mostrada de novo. */
function AiDialog({ onClose }: { onClose: () => void }) {
  const client = useQueryClient()
  const { notify } = useToast()
  const query = useQuery({ queryKey: [...KEY, 'ai'], queryFn: subscriptionsApi.ai })
  const [key, setKey] = useState('')
  const [model, setModel] = useState('')
  const done = (message: string) => {
    client.invalidateQueries({ queryKey: [...KEY, 'ai'] })
    setKey('')
    setModel('')
    notify('success', message)
  }
  const save = useMutation({
    mutationFn: () => subscriptionsApi.saveAi({ ...(key.trim() ? { api_key: key.trim() } : {}), ...(model.trim() ? { model: model.trim() } : {}) }),
    onSuccess: () => done('IA salva.'),
  })
  const remove = useMutation({ mutationFn: subscriptionsApi.removeAi, onSuccess: () => done('Chave removida.') })
  const status = query.data

  return (
    <FormModal id="ai-settings" title="IA do planejamento" description="Planejamento da obra com inteligência artificial, a partir do plano Pro." submitLabel="Salvar"
      pending={save.isPending} error={save.error ?? remove.error} onClose={onClose}
      onSubmit={() => (key.trim() || model.trim()) && save.mutate()}>
      {status && (
        <Alert tone={status.configured ? 'success' : 'warning'}>
          {status.configured ? `Chave ${status.key_hint ?? ''} · modelo ${status.model}.` : 'Ainda não configurada. Sem a chave, o botão "Planejamento com IA" fica indisponível para os clientes.'}
        </Alert>
      )}
      <FormField label="Chave da API (Anthropic)" hint="Criada no console da Anthropic. Fica cifrada e nunca é mostrada de novo. Defina lá um limite de gasto mensal.">
        <TextInput type="password" autoComplete="off" value={key} onChange={(e) => setKey(e.target.value)} placeholder={status?.configured ? 'Deixe em branco para manter a atual' : 'sk-ant-…'} />
      </FormField>
      <FormField label="Modelo" hint="Opcional. Em branco, usa o modelo padrão.">
        <TextInput value={model} onChange={(e) => setModel(e.target.value)} placeholder={status?.model ?? ''} />
      </FormField>
      {status?.configured && (
        <div>
          <Button type="button" variant="outline" disabled={remove.isPending} onClick={() => remove.mutate()}>Remover chave</Button>
        </div>
      )}
    </FormModal>
  )
}

function Summary({ label, value }: { label: string; value: string }) {
  return (
    <div className="bg-muted/40 rounded-lg px-3 py-2">
      <p className="text-muted-foreground text-xs">{label}</p>
      <p className="text-sm font-semibold">{value}</p>
    </div>
  )
}

function InvoiceCard({ invoice, busy, onCharge, onSend, onPay, onCancel, onReverse }: {
  invoice: Invoice
  busy: boolean
  onCharge: (kind: ChargeKind) => void
  onSend: () => void
  onPay: () => void
  onCancel: () => void
  onReverse: (p: Payment) => void
}) {
  const info = invoiceSituation(invoice)
  const hasActivePayment = invoice.payments.some((p) => !p.reversed)

  return (
    <li className="border-border rounded-lg border p-3">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div>
          <p className="text-sm font-medium">{invoice.description}</p>
          <p className="text-muted-foreground text-xs">
            Vence em {date(invoice.due_on)} · {money(invoice.amount)}
            {invoice.status === 'pending' && moneyNumber(invoice.paid_amount) > 0 && ` · falta ${money(invoice.open_amount)}`}
            {invoice.status === 'paid' && invoice.paid_on && ` · paga em ${date(invoice.paid_on)}`}
            {invoice.automatic ? ' · emitida automaticamente' : ''}
          </p>
        </div>
        <div className="flex items-center gap-2">
          <StatusBadge tone={info.tone}>{info.label}</StatusBadge>
          {invoice.status === 'pending' && (
            <>
              <Button size="sm" onClick={onPay} aria-label={`Dar baixa em ${invoice.description}`}>Dar baixa</Button>
              {!hasActivePayment && <Button size="sm" variant="ghost" onClick={onCancel} aria-label={`Cancelar ${invoice.description}`}>Cancelar</Button>}
            </>
          )}
        </div>
      </div>
      {invoice.status === 'pending' && (
        <div className="border-border mt-2 flex flex-col gap-2 border-t pt-2">
          <div className="flex flex-wrap gap-2">
            <Button size="sm" variant="outline" disabled={busy} onClick={() => onCharge('pix')} aria-label={`Gerar PIX de ${invoice.description}`}><QrCode className="size-4" /> Gerar PIX</Button>
            <Button size="sm" variant="outline" disabled={busy} onClick={() => onCharge('link')} aria-label={`Gerar link de pagamento de ${invoice.description}`}><CreditCard className="size-4" /> Link de cartão</Button>
            <Button size="sm" variant="outline" disabled={busy} onClick={onSend} aria-label={`Enviar ${invoice.description} por e-mail`}><Mail className="size-4" /> Enviar por e-mail</Button>
          </div>
          {(invoice.charges ?? []).map((c) => <ChargeBox key={c.uuid} charge={c} />)}
        </div>
      )}
      {invoice.status === 'cancelled' && invoice.cancel_reason && <p className="text-muted-foreground mt-2 text-xs">Motivo: {invoice.cancel_reason}</p>}
      {invoice.payments.length > 0 && (
        <ul className="border-border mt-2 flex flex-col gap-1 border-t pt-2 text-xs" aria-label="Baixas">
          {invoice.payments.map((p) => (
            <li key={p.uuid} className="flex flex-wrap items-center justify-between gap-2">
              <span className={p.reversed ? 'text-muted-foreground line-through' : ''}>
                {money(p.amount)} · {METHOD_LABEL[p.method]} · {date(p.paid_on)}
                {p.note ? ` · ${p.note}` : ''}
              </span>
              {p.reversed ? (
                <span className="text-muted-foreground">Estornada{p.reversal_reason ? `: ${p.reversal_reason}` : ''}</span>
              ) : (
                <Button size="sm" variant="ghost" onClick={() => onReverse(p)} aria-label={`Estornar baixa de ${money(p.amount)}`}>Estornar</Button>
              )}
            </li>
          ))}
        </ul>
      )}
    </li>
  )
}

function PayDialog({ invoice, onClose, onDone }: { invoice: Invoice; onClose: () => void; onDone: (s: Subscription) => void }) {
  const [amount, setAmount] = useState(moneyNumber(invoice.open_amount))
  const [paidOn, setPaidOn] = useState(todayIso())
  const [method, setMethod] = useState<Method>('pix')
  const [note, setNote] = useState('')
  const pay = useMutation({
    mutationFn: () => subscriptionsApi.pay(invoice.uuid, { amount: moneyBody(amount), paid_on: paidOn, method, note: note.trim() || null }),
    onSuccess: onDone,
  })

  return (
    <FormModal id="payment-form" title="Dar baixa" description={`${invoice.description} · falta ${money(invoice.open_amount)}`} submitLabel="Registrar baixa"
      pending={pay.isPending} error={pay.error} onClose={onClose} onSubmit={() => amount > 0 && pay.mutate()}>
      <div className="grid gap-3 sm:grid-cols-2">
        <FormField label="Valor recebido" required>
          <CurrencyInput value={amount} onValueChange={setAmount} autoFocus />
        </FormField>
        <FormField label="Data do pagamento" required>
          <TextInput type="date" required max={todayIso()} value={paidOn} onChange={(e) => setPaidOn(e.target.value)} />
        </FormField>
      </div>
      <FormField label="Forma de pagamento" required>
        <SelectInput value={method} onChange={(e) => setMethod(e.target.value as Method)}>
          {(Object.keys(METHOD_LABEL) as Method[]).map((m) => <option key={m} value={m}>{METHOD_LABEL[m]}</option>)}
        </SelectInput>
      </FormField>
      <FormField label="Observação" hint="Opcional: número do comprovante, banco…">
        <TextInput maxLength={300} value={note} onChange={(e) => setNote(e.target.value)} />
      </FormField>
    </FormModal>
  )
}

function ReasonDialog({ id, title, description, submitLabel, run, onClose, onDone }: {
  id: string
  title: string
  description: string
  submitLabel: string
  run: (reason: string) => Promise<Subscription>
  onClose: () => void
  onDone: (s: Subscription) => void
}) {
  const [reason, setReason] = useState('')
  const mutation = useMutation({ mutationFn: () => run(reason.trim()), onSuccess: onDone })

  return (
    <FormModal id={id} title={title} description={description} submitLabel={submitLabel} pending={mutation.isPending} error={mutation.error}
      onClose={onClose} onSubmit={() => reason.trim().length >= 5 && mutation.mutate()}>
      <FormField label="Motivo" required hint="Mínimo de 5 letras. Fica no registro de auditoria.">
        <TextArea required minLength={5} maxLength={300} rows={3} autoFocus value={reason} onChange={(e) => setReason(e.target.value)} />
      </FormField>
    </FormModal>
  )
}

function DeleteSubscriptionDialog({ uuid, onClose, onDone }: { uuid: string; onClose: () => void; onDone: () => void }) {
  const [reason, setReason] = useState('')
  const remove = useMutation({ mutationFn: () => subscriptionsApi.remove(uuid, reason.trim()), onSuccess: onDone })

  return (
    <FormModal id="delete-subscription" title="Excluir assinatura" description="Sai da lista. As cobranças e baixas ficam guardadas no histórico, e a exclusão é registrada."
      submitLabel="Excluir assinatura" pending={remove.isPending} error={remove.error} onClose={onClose}
      onSubmit={() => reason.trim().length >= 5 && remove.mutate()}>
      <FormField label="Motivo" required hint="Mínimo de 5 letras. Fica no registro de auditoria.">
        <TextArea required minLength={5} maxLength={300} rows={3} autoFocus value={reason} onChange={(e) => setReason(e.target.value)} />
      </FormField>
    </FormModal>
  )
}
