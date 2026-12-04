import { useMutation, useQuery } from '@tanstack/react-query'
import { Loader2 } from 'lucide-react'
import { useEffect, useState } from 'react'
import { Alert } from '@/components/feedback/Alert'
import { Modal } from '@/components/feedback/Modal'
import { FormField, SearchInput, SelectInput, TextArea, TextInput } from '@/components/forms/fields'
import { Button } from '@/components/ui/button'
import { useAuth } from '@/features/auth/auth-context'
import { budgetsApi, regimeLabel, type RefResult } from '@/features/budgets/api'
import { catalogApi } from '@/features/catalog/api'
import { api as registry } from '@/features/registry/api'
import { ApiError, getErrorMessage } from '@/lib/api-error'
import { formatCurrency } from '@/utils/format'
import { contractsApi, type ContractItem } from './api'
import { parseNumber, priceInput, suggestCode, withBdi } from './itemForm'

type Source = 'catalog' | 'compositions' | 'resources'

const sourceLabel: Record<Source, string> = { catalog: 'Catálogo da empresa', compositions: 'Composições SINAPI', resources: 'Insumos SINAPI' }

interface Props {
  contractUuid: string
  items: ContractItem[]
  /** Item em edição; sem ele, é um item novo. */
  item?: ContractItem
  onClose: () => void
  /** keepOpen = "Criar e adicionar outro". */
  onSaved: (keepOpen: boolean) => void
}

const errorText = (e: unknown) => {
  const details = e instanceof ApiError ? Object.values(e.details ?? {}).flat() : []
  return details.length ? details.join(' ') : getErrorMessage(e)
}

/**
 * Item do contrato com preenchimento assistido: busca no catálogo da empresa e na base SINAPI, código sugerido,
 * unidades cadastradas e total calculado na hora. Tudo continua editável.
 */
export function ContractItemModal({ contractUuid, items, item, onClose, onSaved }: Props) {
  const blank = (codes: (string | null)[]) => ({ code: suggestCode(codes), unit_code: '', description: '', quantity: '', unit_price: '' })
  const [form, setForm] = useState(() =>
    item
      ? { code: item.code ?? '', unit_code: item.unit_code, description: item.description, quantity: priceInput(item.quantity).replace(/,00$/, ''), unit_price: priceInput(item.unit_price) }
      : blank(items.map((i) => i.code)),
  )
  const [invalid, setInvalid] = useState<string | null>(null)
  const set = (key: keyof typeof form) => (e: { target: { value: string } }) => setForm((f) => ({ ...f, [key]: e.target.value }))
  const units = useQuery({ queryKey: ['units', 'all'], queryFn: () => registry.units.list({ per_page: 100 }), staleTime: 300_000 })

  const save = useMutation({
    mutationFn: async ({ body }: { body: Record<string, unknown>; keepOpen: boolean }) => {
      if (item) await contractsApi.items.update(contractUuid, item.id, body)
      else await contractsApi.items.create(contractUuid, body)
    },
    onSuccess: (_, { keepOpen }) => {
      if (keepOpen) setForm(blank([...items.map((i) => i.code), form.code || null]))
      onSaved(keepOpen)
    },
  })

  const quantity = parseNumber(form.quantity, 4)
  const price = parseNumber(form.unit_price, 2)
  const submit = (keepOpen: boolean) => {
    if (!form.unit_code.trim() || !form.description.trim()) return setInvalid('Informe a unidade e a descrição.')
    if (quantity === null || Number(quantity) <= 0) return setInvalid('Quantidade maior que zero, com até 4 casas.')
    if (price === null) return setInvalid('Preço unitário com até 2 casas.')
    setInvalid(null)
    save.mutate({ keepOpen, body: { code: form.code.trim() || null, unit_code: form.unit_code.trim(), description: form.description.trim(), quantity, unit_price: price } })
  }

  return (
    <Modal
      open
      onClose={onClose}
      title={item ? 'Editar item' : 'Adicionar item'}
      size="xl"
      footer={
        <>
          <Button variant="outline" size="lg" onClick={onClose}>
            Cancelar
          </Button>
          {!item && (
            <Button variant="outline" size="lg" disabled={save.isPending} onClick={() => submit(true)}>
              Criar e adicionar outro
            </Button>
          )}
          <Button size="lg" disabled={save.isPending} onClick={() => submit(false)}>
            {save.isPending && <Loader2 className="size-4 animate-spin" />} {item ? 'Salvar' : 'Criar'}
          </Button>
        </>
      }
    >
      {(invalid || save.isError) && (
        <Alert tone="danger" className="mb-3">
          {invalid ?? errorText(save.error)}
        </Alert>
      )}
      {!item && <FillFrom onPick={(picked) => setForm((f) => ({ ...f, ...picked }))} />}

      <div className="grid gap-3 sm:grid-cols-2">
        <FormField label="Código" hint={item ? undefined : 'Sugerido na sequência; pode trocar'}>
          <TextInput value={form.code} maxLength={30} onChange={set('code')} />
        </FormField>
        <FormField label="Unidade" required>
          <TextInput value={form.unit_code} maxLength={20} list="contract-item-units" placeholder="Escolha ou digite: m², m³, un, VB…" onChange={set('unit_code')} />
        </FormField>
        <datalist id="contract-item-units">
          {(units.data?.data ?? []).map((u) => (
            <option key={u.id} value={u.code}>
              {u.name}
            </option>
          ))}
        </datalist>
        <FormField label="Descrição" required className="sm:col-span-2">
          <TextArea value={form.description} maxLength={2000} onChange={set('description')} />
        </FormField>
        <FormField label="Quantidade" required>
          <TextInput inputMode="decimal" value={form.quantity} onChange={set('quantity')} />
        </FormField>
        <FormField label="Preço unitário (R$)" required>
          <TextInput inputMode="decimal" value={form.unit_price} onChange={set('unit_price')} />
        </FormField>
      </div>
      <p className="mt-3 text-right text-sm" aria-live="polite">
        Total do item: <strong className="tabular-nums">{quantity && price ? formatCurrency(Number(quantity) * Number(price)) : '—'}</strong>
      </p>
    </Modal>
  )
}

/** Busca que preenche descrição, unidade e preço. O preço de referência é custo: o BDI informado é somado. */
function FillFrom({ onPick }: { onPick: (values: { description: string; unit_code: string; unit_price?: string }) => void }) {
  const { can } = useAuth()
  const sources: Source[] = [...(can('resources.view') ? (['catalog'] as const) : []), ...(can('references.view') ? (['compositions', 'resources'] as const) : [])]
  const [source, setSource] = useState<Source | null>(sources.includes('compositions') ? 'compositions' : (sources[0] ?? null))
  const [dataset, setDataset] = useState<number | null>(null)
  const [term, setTerm] = useState('')
  const [q, setQ] = useState('')
  const [bdi, setBdi] = useState('')
  const [chosen, setChosen] = useState<RefResult | null>(null)
  const isCatalog = source === 'catalog'

  useEffect(() => {
    const t = setTimeout(() => setQ(term.trim()), 300)
    return () => clearTimeout(t)
  }, [term])

  const datasets = useQuery({ queryKey: ['reference-datasets'], queryFn: () => budgetsApi.references.datasets(), staleTime: 300_000, enabled: can('references.view') })
  const ds = dataset ?? datasets.data?.[0]?.id ?? null
  const results = useQuery({
    queryKey: ['contract-item-search', source, isCatalog ? null : ds, q],
    queryFn: async (): Promise<RefResult[]> => {
      if (source === 'catalog') {
        const page = await catalogApi.list({ q, status: 'active', per_page: 15 })
        return page.data.map((r) => ({ code: r.uuid, label: r.code ?? '', description: r.name, unit: r.unit?.code ?? '', price: r.price, kind: r.kind }))
      }
      return (await budgetsApi.references.search(ds!, source!, q)).data
    },
    enabled: source !== null && q.length >= 2 && (isCatalog || ds !== null),
  })

  if (!source) return null

  const cost = (r: RefResult) => r.total_cost ?? r.price ?? null
  const apply = (r: RefResult, percent: string) => {
    const value = cost(r)
    onPick({ description: r.description, unit_code: r.unit, ...(value ? { unit_price: priceInput(withBdi(value, percent)) } : {}) })
  }

  return (
    <fieldset className="mb-4 rounded-lg border p-3">
      <legend className="px-1 text-sm font-semibold">Preencher a partir de</legend>
      <div className="grid gap-3 sm:grid-cols-[14rem_1fr_7rem]">
        <FormField label="Origem">
          <SelectInput
            value={source}
            onChange={(e) => {
              setSource(e.target.value as Source)
              setChosen(null)
            }}
          >
            {sources.map((s) => (
              <option key={s} value={s}>
                {sourceLabel[s]}
              </option>
            ))}
          </SelectInput>
        </FormField>
        <FormField label="Buscar">
          <SearchInput placeholder="Palavras da descrição ou código" value={term} onChange={(e) => setTerm(e.target.value)} autoFocus />
        </FormField>
        <FormField label="BDI (%)">
          <TextInput
            inputMode="decimal"
            placeholder="0"
            value={bdi}
            onChange={(e) => {
              setBdi(e.target.value)
              if (chosen) apply(chosen, e.target.value)
            }}
          />
        </FormField>
      </div>
      {!isCatalog && (datasets.data?.length ?? 0) > 1 && (
        <FormField label="Base" className="mt-3">
          <SelectInput value={ds ?? ''} onChange={(e) => setDataset(Number(e.target.value))}>
            {datasets.data!.map((d) => (
              <option key={d.id} value={d.id}>
                {d.source?.code} {d.state} {d.competency} — {regimeLabel[d.charges_regime]}
              </option>
            ))}
          </SelectInput>
        </FormField>
      )}
      {q.length >= 2 && (
        <div className="mt-3 max-h-44 overflow-y-auto rounded-lg border">
          {results.isPending ? (
            <p className="text-muted-foreground p-3 text-sm">Buscando…</p>
          ) : results.isError ? (
            <p className="text-destructive p-3 text-sm">{getErrorMessage(results.error)}</p>
          ) : results.data.length === 0 ? (
            <p className="text-muted-foreground p-3 text-sm">Nada encontrado.</p>
          ) : (
            <ul className="divide-y">
              {results.data.map((r) => (
                <li key={r.code}>
                  <button
                    type="button"
                    aria-pressed={chosen?.code === r.code}
                    className="hover:bg-primary-soft/50 aria-pressed:bg-primary-soft flex w-full items-start gap-3 px-3 py-2 text-left text-sm"
                    onClick={() => {
                      setChosen(r)
                      apply(r, bdi)
                    }}
                  >
                    <span className="flex-1">{r.description}</span>
                    <span className="text-muted-foreground w-10 shrink-0">{r.unit}</span>
                    <span className="w-24 shrink-0 text-right tabular-nums">{cost(r) ? formatCurrency(Number(cost(r))) : 'sem preço'}</span>
                  </button>
                </li>
              ))}
            </ul>
          )}
        </div>
      )}
      <p className="text-muted-foreground mt-2 text-xs">Clique em um resultado para preencher. O valor da lista é custo; informe o BDI para somar ao preço.</p>
    </fieldset>
  )
}
