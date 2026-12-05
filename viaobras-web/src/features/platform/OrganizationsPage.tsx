import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Building2, Loader2 } from 'lucide-react'
import { useState, type ReactNode } from 'react'
import { useToast } from '@/app/providers/ToastProvider'
import { DataTable, Panel, type Column } from '@/components/data-display/DataTable'
import { StatusBadge } from '@/components/data-display/indicators'
import { Alert } from '@/components/feedback/Alert'
import { Modal } from '@/components/feedback/Modal'
import { QueryBoundary } from '@/components/feedback/QueryBoundary'
import { FormField, SelectInput, TextInput } from '@/components/forms/fields'
import { PageHeader } from '@/components/layout/PageHeader'
import { Button } from '@/components/ui/button'
import { ApiError, getErrorMessage } from '@/lib/api-error'
import { organizationsApi, planBody, usage, type Organization, type Plan, type PlanChoice } from './organizations'

const KEY = ['platform', 'organizations']
const date = (iso: string) => new Date(iso).toLocaleDateString('pt-BR')
const errorText = (e: unknown) => {
  const details = e instanceof ApiError ? Object.values(e.details ?? {}).flat() : []
  return details.length ? details.join(' ') : getErrorMessage(e)
}

type Dialog = { kind: 'create' } | { kind: 'plan' | 'invite'; organization: Organization }

/** Plataforma → Organizações: entrada de cliente novo, plano e convite do primeiro administrador. */
export function OrganizationsPage() {
  const client = useQueryClient()
  const { notify } = useToast()
  const query = useQuery({ queryKey: KEY, queryFn: organizationsApi.list })
  const [dialog, setDialog] = useState<Dialog | null>(null)
  const planLabel = (key: string | null) => query.data?.plans.find((p) => p.key === key)?.label ?? 'Sem limite'

  const done = (message: string, sent = true) => {
    setDialog(null)
    client.invalidateQueries({ queryKey: KEY })
    if (sent) notify('success', message)
    else notify('error', 'Convite criado, mas o e-mail não saiu', 'Confira Plataforma → E-mail e use “Reenviar convite”.')
  }

  const columns: Column<Organization>[] = [
    { key: 'name', header: 'Organização', cell: (o) => <span className="font-medium">{o.name}</span>, sortValue: (o) => o.name },
    { key: 'plan', header: 'Plano', cell: (o) => planLabel(o.plan) },
    { key: 'users', header: 'Usuários', cell: (o) => usage(o.active_users, o.max_users) },
    { key: 'projects', header: 'Obras ativas', cell: (o) => usage(o.active_projects, o.max_active_projects) },
    {
      key: 'access',
      header: 'Acesso',
      cell: (o) => {
        if (o.status === 'suspended' || o.status === 'canceled') return <StatusBadge tone="danger">{o.status === 'suspended' ? 'Suspensa' : 'Cancelada'}</StatusBadge>
        if (!o.awaiting_admin) return <StatusBadge tone="success">Em uso</StatusBadge>
        const invitation = o.admin_invitation
        return (
          <span className="flex flex-col items-start gap-1">
            <StatusBadge tone="warning">{!invitation ? 'Sem convite' : invitation.expired ? 'Convite vencido' : 'Aguardando aceite'}</StatusBadge>
            {invitation && <span className="text-muted-foreground text-xs">{invitation.email} · até {date(invitation.expires_at)}</span>}
          </span>
        )
      },
    },
    {
      key: 'actions',
      header: 'Ações',
      align: 'right',
      cell: (o) => (
        <span className="inline-flex gap-1">
          <Button variant="outline" size="sm" onClick={() => setDialog({ kind: 'plan', organization: o })} aria-label={`Alterar o plano de ${o.name}`}>
            Plano
          </Button>
          {o.awaiting_admin && (
            <Button variant="ghost" size="sm" onClick={() => setDialog({ kind: 'invite', organization: o })} aria-label={`Reenviar convite de ${o.name}`}>
              Reenviar convite
            </Button>
          )}
        </span>
      ),
    },
  ]

  return (
    <>
      <PageHeader
        title="Organizações"
        description="Clientes da plataforma: plano contratado, uso e primeiro acesso."
        actions={<Button onClick={() => setDialog({ kind: 'create' })}><Building2 className="size-4" /> Nova organização</Button>}
      />
      <QueryBoundary query={query}>
        {({ data, plans }) => (
          <>
            <Panel>
              <DataTable caption="Organizações" columns={columns} rows={data} rowKey={(o) => o.uuid} pageSize={15} />
            </Panel>
            {dialog?.kind === 'create' && <CreateDialog plans={plans} onClose={() => setDialog(null)} onDone={done} />}
            {dialog?.kind === 'plan' && <PlanDialog plans={plans} organization={dialog.organization} onClose={() => setDialog(null)} onDone={done} />}
            {dialog?.kind === 'invite' && <InviteDialog organization={dialog.organization} onClose={() => setDialog(null)} onDone={done} />}
          </>
        )}
      </QueryBoundary>
    </>
  )
}

interface DialogProps {
  onClose: () => void
  onDone: (message: string, sent?: boolean) => void
}

function FormModal({ title, description, submitLabel, pending, error, onClose, onSubmit, children }: {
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
          <Button variant="outline" onClick={onClose}>Cancelar</Button>
          <Button type="submit" form="organization-form" disabled={pending}>
            {pending && <Loader2 className="size-4 animate-spin" />} {submitLabel}
          </Button>
        </>
      }
    >
      <form
        id="organization-form"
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

function PlanFields({ plans, value, onChange }: { plans: Plan[]; value: PlanChoice; onChange: (v: PlanChoice) => void }) {
  const limits = (p: Plan) => (p.max_users === null ? 'limites sob medida' : `${p.max_users} usuários, ${p.max_active_projects} obras ativas`)
  return (
    <>
      <FormField label="Plano" required>
        <SelectInput value={value.plan} onChange={(e) => onChange({ ...value, plan: e.target.value })}>
          {plans.map((p) => (
            <option key={p.key} value={p.key}>
              {p.label} — {limits(p)}
            </option>
          ))}
          <option value="">Sem limite (uso interno)</option>
        </SelectInput>
      </FormField>
      {value.plan === 'enterprise' && (
        <div className="grid gap-3 sm:grid-cols-2">
          <FormField label="Usuários" hint="Vazio = sem limite">
            <TextInput inputMode="numeric" value={value.max_users} onChange={(e) => onChange({ ...value, max_users: e.target.value })} />
          </FormField>
          <FormField label="Obras ativas" hint="Vazio = sem limite">
            <TextInput inputMode="numeric" value={value.max_active_projects} onChange={(e) => onChange({ ...value, max_active_projects: e.target.value })} />
          </FormField>
        </div>
      )}
    </>
  )
}

function CreateDialog({ plans, onClose, onDone }: DialogProps & { plans: Plan[] }) {
  const [name, setName] = useState('')
  const [email, setEmail] = useState('')
  const [plan, setPlan] = useState<PlanChoice>({ plan: plans[0]?.key ?? '', max_users: '', max_active_projects: '' })
  const create = useMutation({
    mutationFn: () => organizationsApi.create({ name: name.trim(), admin_email: email.trim(), ...planBody(plan) }),
    onSuccess: (r) => onDone(`Organização criada. Convite enviado para ${email.trim()}.`, r.email_sent),
  })

  return (
    <FormModal title="Nova organização" description="O administrador recebe um e-mail para criar a senha e entrar." submitLabel="Criar e convidar"
      pending={create.isPending} error={create.error} onClose={onClose} onSubmit={() => create.mutate()}>
      <FormField label="Nome da organização" required>
        <TextInput autoFocus required minLength={3} maxLength={150} value={name} onChange={(e) => setName(e.target.value)} />
      </FormField>
      <FormField label="E-mail do administrador" required>
        <TextInput type="email" required maxLength={190} autoComplete="off" value={email} onChange={(e) => setEmail(e.target.value)} />
      </FormField>
      <PlanFields plans={plans} value={plan} onChange={setPlan} />
    </FormModal>
  )
}

function PlanDialog({ plans, organization, onClose, onDone }: DialogProps & { plans: Plan[]; organization: Organization }) {
  const [plan, setPlan] = useState<PlanChoice>({
    plan: organization.plan ?? '',
    max_users: String(organization.max_users ?? ''),
    max_active_projects: String(organization.max_active_projects ?? ''),
  })
  const save = useMutation({
    mutationFn: () => organizationsApi.changePlan(organization.uuid, planBody(plan)),
    onSuccess: () => onDone('Plano atualizado.'),
  })

  return (
    <FormModal title={`Plano de ${organization.name}`} description="O que já existe continua funcionando; o limite impede só novos usuários e obras."
      submitLabel="Salvar" pending={save.isPending} error={save.error} onClose={onClose} onSubmit={() => save.mutate()}>
      <PlanFields plans={plans} value={plan} onChange={setPlan} />
    </FormModal>
  )
}

function InviteDialog({ organization, onClose, onDone }: DialogProps & { organization: Organization }) {
  const [email, setEmail] = useState(organization.admin_invitation?.email ?? '')
  const send = useMutation({
    mutationFn: () => organizationsApi.invite(organization.uuid, email.trim()),
    onSuccess: (r) => onDone(`Convite enviado para ${email.trim()}.`, r.email_sent),
  })

  return (
    <FormModal title={`Convite de ${organization.name}`} description="Um novo link é enviado e o anterior deixa de valer." submitLabel="Enviar convite"
      pending={send.isPending} error={send.error} onClose={onClose} onSubmit={() => send.mutate()}>
      <FormField label="E-mail do administrador" required>
        <TextInput type="email" required maxLength={190} autoComplete="off" autoFocus value={email} onChange={(e) => setEmail(e.target.value)} />
      </FormField>
    </FormModal>
  )
}
