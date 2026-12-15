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
import { confirmsName, organizationsApi, planBody, usage, type Organization, type Plan, type PlanChoice } from './organizations'

const KEY = ['platform', 'organizations']
const date = (iso: string) => new Date(iso).toLocaleDateString('pt-BR')
const errorText = (e: unknown) => {
  const details = e instanceof ApiError ? Object.values(e.details ?? {}).flat() : []
  return details.length ? details.join(' ') : getErrorMessage(e)
}

type Dialog = { kind: 'create' } | { kind: 'plan' | 'invite' | 'edit' | 'delete' | 'suspend' | 'reactivate'; organization: Organization }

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
          <Button variant="outline" size="sm" onClick={() => setDialog({ kind: 'edit', organization: o })} aria-label={`Editar ${o.name}`}>
            Editar
          </Button>
          {o.awaiting_admin && (
            <Button variant="ghost" size="sm" onClick={() => setDialog({ kind: 'invite', organization: o })} aria-label={`Reenviar convite de ${o.name}`}>
              Reenviar convite
            </Button>
          )}
          {o.status === 'suspended' ? (
            <Button variant="ghost" size="sm" onClick={() => setDialog({ kind: 'reactivate', organization: o })} aria-label={`Reativar ${o.name}`}>
              Reativar
            </Button>
          ) : (
            o.status !== 'canceled' && (
              <Button variant="ghost" size="sm" onClick={() => setDialog({ kind: 'suspend', organization: o })} aria-label={`Suspender ${o.name}`}>
                Suspender
              </Button>
            )
          )}
          <Button variant="ghost" size="sm" onClick={() => setDialog({ kind: 'delete', organization: o })} aria-label={`Excluir ${o.name}`}>
            Excluir
          </Button>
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
            {dialog?.kind === 'edit' && <EditDialog organization={dialog.organization} onClose={() => setDialog(null)} onDone={done} />}
            {dialog?.kind === 'suspend' && <SuspendDialog organization={dialog.organization} onClose={() => setDialog(null)} onDone={done} />}
            {dialog?.kind === 'reactivate' && <ReactivateDialog organization={dialog.organization} onClose={() => setDialog(null)} onDone={done} />}
            {dialog?.kind === 'delete' && <DeleteDialog organization={dialog.organization} onClose={() => setDialog(null)} onDone={done} />}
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

function EditDialog({ organization, onClose, onDone }: DialogProps & { organization: Organization }) {
  const [name, setName] = useState(organization.name)
  const [email, setEmail] = useState(organization.email ?? '')
  const save = useMutation({
    mutationFn: () => organizationsApi.rename(organization.uuid, name.trim(), email),
    onSuccess: () => onDone('Organização atualizada.'),
  })

  return (
    <FormModal title={`Editar ${organization.name}`} description="Nome e e-mail de contato. O plano, o convite e o e-mail de acesso do administrador têm caminhos próprios." submitLabel="Salvar"
      pending={save.isPending} error={save.error} onClose={onClose} onSubmit={() => save.mutate()}>
      <FormField label="Nome da organização" required>
        <TextInput autoFocus required minLength={3} maxLength={150} value={name} onChange={(e) => setName(e.target.value)} />
      </FormField>
      <FormField label="E-mail de contato" hint="Opcional. É um contato da empresa; não é o e-mail de login de ninguém.">
        <TextInput type="email" maxLength={190} autoComplete="off" value={email} onChange={(e) => setEmail(e.target.value)} />
      </FormField>
    </FormModal>
  )
}

function DeleteDialog({ organization, onClose, onDone }: DialogProps & { organization: Organization }) {
  const [typed, setTyped] = useState('')
  const blocked = organization.delete_block
  const remove = useMutation({
    mutationFn: () => organizationsApi.remove(organization.uuid, typed.trim()),
    onSuccess: () => onDone('Organização excluída.'),
  })

  if (blocked) {
    return (
      <Modal open onClose={onClose} title={`Excluir ${organization.name}`} size="md" footer={<Button onClick={onClose}>Entendi</Button>}>
        <Alert tone="warning">{blocked}</Alert>
      </Modal>
    )
  }

  return (
    <FormModal title={`Excluir ${organization.name}`} description="Só é possível porque a organização nunca foi usada. O convite pendente deixa de valer e a exclusão fica registrada."
      submitLabel="Excluir organização" pending={remove.isPending} error={remove.error} onClose={onClose}
      onSubmit={() => confirmsName(typed, organization.name) && remove.mutate()}>
      <FormField label="Para confirmar, digite o nome da organização" required hint={organization.name}>
        <TextInput autoFocus required autoComplete="off" value={typed} onChange={(e) => setTyped(e.target.value)} />
      </FormField>
    </FormModal>
  )
}

function SuspendDialog({ organization, onClose, onDone }: DialogProps & { organization: Organization }) {
  const [reason, setReason] = useState('')
  const suspend = useMutation({
    mutationFn: () => organizationsApi.suspend(organization.uuid, reason.trim()),
    onSuccess: () => onDone('Organização suspensa.'),
  })

  return (
    <FormModal title={`Suspender ${organization.name}`} description="Todos os usuários perdem o acesso na hora. Nada é apagado, e “Reativar” devolve o acesso."
      submitLabel="Suspender acesso" pending={suspend.isPending} error={suspend.error} onClose={onClose}
      onSubmit={() => reason.trim().length >= 5 && suspend.mutate()}>
      <FormField label="Motivo" required hint="Mínimo de 5 letras. Fica no registro de auditoria.">
        <TextInput autoFocus required minLength={5} maxLength={300} value={reason} onChange={(e) => setReason(e.target.value)} />
      </FormField>
    </FormModal>
  )
}

function ReactivateDialog({ organization, onClose, onDone }: DialogProps & { organization: Organization }) {
  const reactivate = useMutation({
    mutationFn: () => organizationsApi.reactivate(organization.uuid),
    onSuccess: () => onDone('Acesso reativado.'),
  })

  return (
    <FormModal title={`Reativar ${organization.name}`} description="Os usuários voltam a entrar normalmente, com tudo como estava." submitLabel="Reativar acesso"
      pending={reactivate.isPending} error={reactivate.error} onClose={onClose} onSubmit={() => reactivate.mutate()}>
      <p className="text-sm">Confirma a reativação do acesso desta organização?</p>
    </FormModal>
  )
}
