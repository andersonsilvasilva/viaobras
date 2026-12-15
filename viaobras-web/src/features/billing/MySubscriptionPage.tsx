import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Copy, CreditCard, Mail, QrCode } from 'lucide-react'
import { useToast } from '@/app/providers/ToastProvider'
import { StatusBadge, type StatusTone } from '@/components/data-display/indicators'
import { Panel } from '@/components/data-display/DataTable'
import { Alert } from '@/components/feedback/Alert'
import { QueryBoundary } from '@/components/feedback/QueryBoundary'
import { PageHeader } from '@/components/layout/PageHeader'
import { Button } from '@/components/ui/button'
import { ApiError, getErrorMessage } from '@/lib/api-error'
import { formatCurrency } from '@/utils/format'
import { billingNotice, accountApi, type AccountCharge, type AccountInvoice } from './account'
import { useAuth } from '@/features/auth/auth-context'

const KEY = ['account', 'subscription']
const date = (iso: string) => iso.split('-').reverse().join('/')
const money = (value: string) => formatCurrency(Number(value))
const errorText = (e: unknown) => {
  const details = e instanceof ApiError ? Object.values(e.details ?? {}).flat() : []
  return details.length ? details.join(' ') : getErrorMessage(e)
}

const SITUATION: Record<AccountInvoice['situation'], (i: AccountInvoice) => { label: string; tone: StatusTone }> = {
  paid: () => ({ label: 'Paga', tone: 'success' }),
  cancelled: () => ({ label: 'Cancelada', tone: 'neutral' }),
  overdue: (i) => ({ label: `Vencida há ${i.days_overdue} ${i.days_overdue === 1 ? 'dia' : 'dias'}`, tone: 'danger' }),
  pending: () => ({ label: 'Em aberto', tone: 'warning' }),
}

const METHOD: Record<string, string> = { pix: 'Pix', card: 'Cartão', boleto: 'Boleto', transfer: 'Transferência', cash: 'Dinheiro', other: 'Outra forma' }

/** Minha assinatura: o administrador da organização vê o plano, as cobranças e pega a segunda via (PIX e link). */
export function MySubscriptionPage() {
  const query = useQuery({ queryKey: KEY, queryFn: accountApi.get })
  const client = useQueryClient()
  const { notify } = useToast()
  const { can } = useAuth()

  const done = (message: string) => (data: Awaited<ReturnType<typeof accountApi.get>>) => {
    client.setQueryData(KEY, data)
    client.invalidateQueries({ queryKey: ['auth', 'me'] })
    notify('success', message)
  }
  const charge = useMutation({
    mutationFn: ({ invoice, kind }: { invoice: string; kind: 'pix' | 'link' }) => accountApi.charge(invoice, kind),
    onSuccess: (data, v) => done(v.kind === 'pix' ? 'PIX gerado.' : 'Link de pagamento gerado.')(data),
    onError: (e) => notify('error', 'Não foi possível gerar', errorText(e)),
  })
  const send = useMutation({
    mutationFn: (invoice: string) => accountApi.send(invoice),
    onSuccess: (data) => done('Cobrança enviada para o e-mail de contato da organização.')(data),
    onError: (e) => notify('error', 'Não foi possível enviar', errorText(e)),
  })
  const busy = charge.isPending || send.isPending

  return (
    <>
      <PageHeader title="Minha assinatura" description="Plano contratado, cobranças e segunda via de pagamento." />
      <QueryBoundary query={query}>
        {(data) => {
          const notice = billingNotice(data.billing, can('tenant.update'))
          const sub = data.subscription
          if (!sub) {
            return (
              <Panel>
                <p className="p-4 text-sm">Esta organização não tem assinatura com cobrança. Em caso de dúvida, fale com a equipe do ViaObras.</p>
              </Panel>
            )
          }
          return (
            <div className="flex flex-col gap-4">
              {notice && <Alert tone={notice.tone === 'danger' ? 'danger' : 'warning'}>{notice.title}. {notice.text}</Alert>}
              <Panel>
                <dl className="grid gap-4 p-4 sm:grid-cols-4">
                  <Item label="Plano" value={sub.plan_label} />
                  <Item label="Cobrança" value={sub.cycle === 'annual' ? 'Anual' : 'Mensal'} />
                  <Item label="Valor" value={money(sub.amount)} />
                  <Item label="Vencimento" value={`Todo dia ${sub.due_day}`} />
                </dl>
              </Panel>
              <ul className="flex flex-col gap-3" aria-label="Cobranças">
                {sub.invoices.map((i) => {
                  const info = SITUATION[i.situation](i)
                  return (
                    <li key={i.uuid} className="border-border bg-card rounded-lg border p-3">
                      <div className="flex flex-wrap items-center justify-between gap-2">
                        <div>
                          <p className="text-sm font-medium">{i.description}</p>
                          <p className="text-muted-foreground text-xs">
                            Vence em {date(i.due_on)} · {money(i.amount)}
                            {i.status === 'paid' && i.paid_on ? ` · paga em ${date(i.paid_on)}` : ''}
                          </p>
                        </div>
                        <StatusBadge tone={info.tone}>{info.label}</StatusBadge>
                      </div>
                      {i.payments.length > 0 && (
                        <ul className="text-muted-foreground mt-2 text-xs" aria-label="Pagamentos">
                          {i.payments.map((p, n) => <li key={n}>{money(p.amount)} · {METHOD[p.method] ?? p.method} · {date(p.paid_on)}</li>)}
                        </ul>
                      )}
                      {i.status === 'pending' && (
                        <div className="border-border mt-2 flex flex-col gap-2 border-t pt-2">
                          <div className="flex flex-wrap gap-2">
                            <Button size="sm" disabled={busy} onClick={() => charge.mutate({ invoice: i.uuid, kind: 'pix' })} aria-label={`Gerar PIX de ${i.description}`}><QrCode className="size-4" /> Pagar com PIX</Button>
                            <Button size="sm" variant="outline" disabled={busy} onClick={() => charge.mutate({ invoice: i.uuid, kind: 'link' })} aria-label={`Gerar link de pagamento de ${i.description}`}><CreditCard className="size-4" /> Cartão ou outros meios</Button>
                            <Button size="sm" variant="outline" disabled={busy} onClick={() => send.mutate(i.uuid)} aria-label={`Enviar ${i.description} por e-mail`}><Mail className="size-4" /> Enviar por e-mail</Button>
                          </div>
                          {i.charges.map((c) => <ChargeBox key={c.kind} charge={c} />)}
                        </div>
                      )}
                    </li>
                  )
                })}
              </ul>
              <p className="text-muted-foreground text-xs">Depois do pagamento, a baixa é automática e a organização é liberada na hora.</p>
            </div>
          )
        }}
      </QueryBoundary>
    </>
  )
}

function Item({ label, value }: { label: string; value: string }) {
  return (
    <div>
      <dt className="text-muted-foreground text-xs">{label}</dt>
      <dd className="text-sm font-medium">{value}</dd>
    </div>
  )
}

function CopyButton({ value, label }: { value: string; label: string }) {
  const { notify } = useToast()

  return (
    <Button size="sm" variant="ghost" aria-label={label} onClick={() => navigator.clipboard.writeText(value).then(() => notify('success', 'Copiado.'), () => notify('error', 'Não foi possível copiar.'))}>
      <Copy className="size-4" /> Copiar
    </Button>
  )
}

function ChargeBox({ charge }: { charge: AccountCharge }) {
  const until = charge.expires_at ? new Date(charge.expires_at).toLocaleString('pt-BR') : null

  return (
    <div className="bg-muted/40 rounded-md p-2 text-xs">
      <p className="font-medium">{charge.kind === 'pix' ? 'PIX' : 'Link de pagamento'}{until ? ` · válido até ${until}` : ''}</p>
      {charge.kind === 'pix' && charge.qr_code && (
        <div className="mt-1 flex flex-wrap items-center gap-3">
          {charge.qr_code_base64 && <img className="size-28 rounded bg-white p-1" alt="QR Code do PIX" src={`data:image/png;base64,${charge.qr_code_base64}`} />}
          <div className="min-w-0 flex-1">
            <p className="font-mono break-all">{charge.qr_code}</p>
            <CopyButton value={charge.qr_code} label="Copiar código PIX" />
          </div>
        </div>
      )}
      {charge.kind === 'link' && charge.checkout_url && (
        <div className="mt-1 flex flex-wrap items-center gap-2">
          <a className="text-primary break-all underline" href={charge.checkout_url} target="_blank" rel="noopener noreferrer">{charge.checkout_url}</a>
          <CopyButton value={charge.checkout_url} label="Copiar link de pagamento" />
        </div>
      )}
    </div>
  )
}
