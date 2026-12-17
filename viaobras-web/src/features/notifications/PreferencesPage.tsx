import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Loader2, MessageCircle, Send } from 'lucide-react'
import { useState } from 'react'
import { useToast } from '@/app/providers/ToastProvider'
import { Panel } from '@/components/data-display/DataTable'
import { Alert } from '@/components/feedback/Alert'
import { QueryBoundary } from '@/components/feedback/QueryBoundary'
import { FormField, TextInput } from '@/components/forms/fields'
import { PageHeader } from '@/components/layout/PageHeader'
import { Button } from '@/components/ui/button'
import { ApiError, getErrorMessage } from '@/lib/api-error'
import { preferencesApi, toggleKind, type NoticePreferences } from './api'

const KEY = ['notifications', 'preferences']
const errorText = (e: unknown) => {
  const details = e instanceof ApiError ? Object.values(e.details ?? {}).flat() : []
  return details.length ? details.join(' ') : getErrorMessage(e)
}

/** Meus avisos: o sino é de todos; por WhatsApp só chega o que a pessoa escolher, no celular que ela informar. */
export function PreferencesPage() {
  const query = useQuery({ queryKey: KEY, queryFn: preferencesApi.get })
  return (
    <div className="space-y-6">
      <PageHeader title="Meus avisos" description="Escolha o que você quer receber também pelo WhatsApp. No sistema, os avisos aparecem sempre no sino." />
      <QueryBoundary query={query}>{(prefs) => <Form key={`${prefs.whatsapp_phone}|${prefs.whatsapp_types.join(',')}`} prefs={prefs} />}</QueryBoundary>
    </div>
  )
}

function Form({ prefs }: { prefs: NoticePreferences }) {
  const client = useQueryClient()
  const { notify } = useToast()
  const [phone, setPhone] = useState(prefs.whatsapp_phone)
  const [types, setTypes] = useState(prefs.whatsapp_types)
  const save = useMutation({
    mutationFn: () => preferencesApi.save({ whatsapp_phone: phone, whatsapp_types: types }),
    onSuccess: (saved) => {
      client.setQueryData(KEY, saved)
      notify('success', 'Avisos salvos')
    },
  })
  const test = useMutation({
    mutationFn: preferencesApi.test,
    onSuccess: () => notify('success', 'Mensagem de teste enviada', 'Confira o seu WhatsApp.'),
    onError: (e) => notify('error', 'Não foi possível testar', errorText(e)),
  })
  const dirty = phone !== prefs.whatsapp_phone || types.join(',') !== prefs.whatsapp_types.join(',')
  const hasPhone = phone.trim() !== ''

  return (
    <Panel title="WhatsApp">
      <div className="p-4">
      {!prefs.whatsapp_available && <Alert tone="warning" className="mb-4">O envio por WhatsApp ainda não foi ligado neste sistema. Você já pode salvar o celular e as escolhas; os avisos passam a chegar quando for ligado.</Alert>}
      {save.isError && <Alert tone="danger" className="mb-4">{errorText(save.error)}</Alert>}
      <div className="max-w-xl space-y-4">
        <FormField label="Seu celular com WhatsApp" hint="Com DDD, por exemplo (47) 99999-8888. Deixe em branco para não receber por WhatsApp.">
          <TextInput inputMode="tel" autoComplete="tel" maxLength={30} value={phone} onChange={(e) => setPhone(e.target.value)} placeholder="(47) 99999-8888" />
        </FormField>
        <fieldset className="space-y-2" disabled={!hasPhone}>
          <legend className="mb-1 text-sm font-medium">Quero receber por WhatsApp</legend>
          {prefs.options.map((o) => (
            <label key={o.key} className="flex cursor-pointer items-start gap-2 text-sm">
              <input type="checkbox" className="mt-1" checked={types.includes(o.key)} onChange={(e) => setTypes(toggleKind(types, o.key, e.target.checked))} />
              <span>{o.label}</span>
            </label>
          ))}
          {!hasPhone && <p className="text-muted-foreground text-xs">Informe o celular para escolher.</p>}
        </fieldset>
        <div className="flex flex-wrap gap-2">
          <Button disabled={!dirty || save.isPending} onClick={() => save.mutate()}>
            {save.isPending ? <Loader2 className="size-4 animate-spin" /> : <MessageCircle className="size-4" />} Salvar
          </Button>
          <Button variant="outline" disabled={dirty || !prefs.whatsapp_phone || test.isPending} onClick={() => test.mutate()} title={dirty ? 'Salve antes de testar' : undefined}>
            {test.isPending ? <Loader2 className="size-4 animate-spin" /> : <Send className="size-4" />} Enviar mensagem de teste
          </Button>
        </div>
      </div>
      </div>
    </Panel>
  )
}
