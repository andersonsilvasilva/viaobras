/**
 * Coordenadas a partir do endereço da obra (A-47) pelo Nominatim (OpenStreetMap, serviço público e gratuito).
 * Só roda quando o usuário pede ("Localizar pelo endereço") — política de uso do Nominatim: sem automação em massa
 * (as tentativas são feitas em sequência, com pausa, e só até achar). Chamada direta do navegador, sem cookies nem
 * cabeçalhos do ViaObras. Falha → null.
 *
 * O OpenStreetMap quase nunca tem o NÚMERO da casa no Brasil: o resultado costuma ser a rua. Por isso o retorno diz o
 * nível da precisão (casa, rua ou cidade) e a tela pede para arrastar o pino quando não for casa.
 */
export interface GeoPoint {
  lat: number
  lng: number
}

export interface GeoAddress {
  street?: string | null
  number?: string | null
  district?: string | null
  city?: string | null
  state?: string | null
  postal_code?: string | null
}

export type GeoLevel = 'house' | 'street' | 'city'

const TIMEOUT_MS = 8000
const PAUSE_MS = 1100

const STATES: Record<string, string> = {
  AC: 'Acre', AL: 'Alagoas', AP: 'Amapá', AM: 'Amazonas', BA: 'Bahia', CE: 'Ceará', DF: 'Distrito Federal', ES: 'Espírito Santo',
  GO: 'Goiás', MA: 'Maranhão', MT: 'Mato Grosso', MS: 'Mato Grosso do Sul', MG: 'Minas Gerais', PA: 'Pará', PB: 'Paraíba', PR: 'Paraná',
  PE: 'Pernambuco', PI: 'Piauí', RJ: 'Rio de Janeiro', RN: 'Rio Grande do Norte', RS: 'Rio Grande do Sul', RO: 'Rondônia', RR: 'Roraima',
  SC: 'Santa Catarina', SP: 'São Paulo', SE: 'Sergipe', TO: 'Tocantins',
}

/** Sem acentos nem trema ("Cinqüenta" → "Cinquenta"): a grafia do cadastro raramente é a do mapa. */
const plain = (s: string) => s.normalize('NFD').replace(/\p{M}/gu, '')

interface Hit extends GeoPoint {
  category: string
  addresstype: string
}

async function search(params: Record<string, string>): Promise<Hit | null> {
  const query = new URLSearchParams({ format: 'jsonv2', limit: '5', countrycodes: 'br', ...params })
  const controller = new AbortController()
  const timer = setTimeout(() => controller.abort(), TIMEOUT_MS)
  try {
    const res = await fetch(`https://nominatim.openstreetmap.org/search?${query}`, { signal: controller.signal, credentials: 'omit' })
    if (!res.ok) return null
    const rows = (await res.json()) as { lat: string; lon: string; category?: string; addresstype?: string }[]
    // prefere a casa/prédio, se o mapa tiver; senão o primeiro resultado
    const row = rows.find((r) => r.addresstype === 'house' || r.category === 'building') ?? rows[0]
    return row ? { lat: Number(row.lat), lng: Number(row.lon), category: row.category ?? '', addresstype: row.addresstype ?? '' } : null
  } catch {
    return null
  } finally {
    clearTimeout(timer)
  }
}

/** Casa/prédio, rua (via) ou, para qualquer outra coisa (bairro, cidade, região), "city": o pino precisa ser ajustado. */
const levelOf = (h: Hit): GeoLevel => {
  if (h.addresstype === 'house' || h.category === 'building') return 'house'
  return h.category === 'highway' || ['road', 'residential', 'street'].includes(h.addresstype) ? 'street' : 'city'
}
const pause = () => new Promise((r) => setTimeout(r, PAUSE_MS))

/** Tenta do mais específico ao menos: casa, rua (com e sem acento), bairro/CEP e, por fim, a cidade. */
export async function geocodeAddress(a: GeoAddress): Promise<{ point: GeoPoint; level: GeoLevel; precise: boolean } | null> {
  const street = a.street?.trim() ?? ''
  const number = /\d/.test(a.number ?? '') ? String(a.number).trim() : ''
  const city = a.city?.trim() ?? ''
  const uf = (a.state ?? '').trim().toUpperCase()
  const state = STATES[uf] ?? a.state ?? ''
  const attempts: { params: Record<string, string>; level?: GeoLevel }[] = []

  if (street && city) {
    for (const s of new Set([street, plain(street)])) {
      attempts.push({ params: { street: number ? `${number} ${s}` : s, city, state } })
    }
    const free = [street, number, a.district, city, uf, 'Brasil'].filter(Boolean).join(', ')
    attempts.push({ params: { q: free } }, { params: { q: plain(free) } })
  }
  if (a.postal_code && /\d{5}-?\d{3}/.test(a.postal_code)) attempts.push({ params: { postalcode: a.postal_code, city, state } })
  if (street && city && a.district) attempts.push({ params: { q: plain([a.district, city, uf, 'Brasil'].join(', ')) }, level: 'street' })

  const seen = new Set<string>()
  let first = true
  for (const at of attempts) {
    const key = JSON.stringify(at.params)
    if (seen.has(key)) continue
    seen.add(key)
    if (!first) await pause()
    first = false
    const hit = await search(at.params)
    if (hit) {
      const level = at.level ?? levelOf(hit)
      return { point: { lat: hit.lat, lng: hit.lng }, level, precise: level !== 'city' }
    }
  }
  if (city) {
    if (!first) await pause()
    const hit = await search({ city, state })
    if (hit) return { point: { lat: hit.lat, lng: hit.lng }, level: 'city', precise: false }
  }
  return null
}
