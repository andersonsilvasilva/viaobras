import { afterEach, describe, expect, it, vi } from 'vitest'
import { geocodeAddress } from '@/utils/geocode'
import { applyMask, validateMask } from '@/utils/masks'
import { newProjectDefaults, projectBody } from './form'

afterEach(() => vi.unstubAllGlobals())

describe('cadastro da obra (A-47)', () => {
  it('CNO: máscara 00.000.00000/00 e 12 dígitos', () => {
    expect(applyMask('cno', '123456789012')).toBe('12.345.67890/12')
    expect(validateMask('cno', '12.345.67890/12')).toBe(true)
    expect(validateMask('cno', '12.345.6789')).toBe('CNO deve ter 12 dígitos.')
  })

  it('campos do endereço vão para site_address; sem logradouro, o endereço não é enviado', () => {
    const body = projectBody({ name: 'DEMO', postal_code: '78068-727', street: 'Rua DEMO', number: '10', complement: null, district: 'Centro', city: 'Cuiabá', state: 'MT' })
    expect(body).toEqual({ name: 'DEMO', site_address: { postal_code: '78068-727', street: 'Rua DEMO', number: '10', complement: null, district: 'Centro', city: 'Cuiabá', state: 'MT' } })
    expect(projectBody({ name: 'DEMO', street: null, city: 'Cuiabá' })).toEqual({ name: 'DEMO' })
  })

  it('obra nova já vem com progresso 0 e encargo sem desoneração (aceitos pela API)', () => {
    expect(newProjectDefaults).toEqual({ progress: '0', social_charges_regime: 'without_relief' })
  })

  it('localização: número antes da rua, estado por extenso, sem cookies; o nível diz a precisão', async () => {
    const spy = vi.fn().mockResolvedValueOnce(Response.json([{ lat: '-15.6', lon: '-56.1', category: 'highway', addresstype: 'road' }]))
    vi.stubGlobal('fetch', spy)
    expect(await geocodeAddress({ street: 'Rua Cinqüenta', number: '250', city: 'Cuiabá', state: 'MT' })).toEqual({ point: { lat: -15.6, lng: -56.1 }, level: 'street', precise: true })
    const url = String(spy.mock.calls[0][0])
    expect(url).toContain('nominatim.openstreetmap.org/search?')
    expect(url).toContain('street=250+Rua+Cinq%C3%BCenta')
    expect(url).toContain('state=Mato+Grosso')
    expect((spy.mock.calls[0][1] as RequestInit).credentials).toBe('omit')

    vi.stubGlobal('fetch', vi.fn().mockResolvedValueOnce(Response.json([{ lat: '-15.7', lon: '-56.2', category: 'building', addresstype: 'house' }])))
    expect((await geocodeAddress({ street: 'Rua DEMO', number: '10', city: 'Cuiabá', state: 'MT' }))?.level).toBe('house')
  })

  it('localização: tenta a rua sem acento e, por fim, a cidade; falha de rede → nada', async () => {
    vi.useFakeTimers()
    const spy = vi.fn().mockImplementation(() => Promise.resolve(Response.json(spy.mock.calls.length >= 4 ? [{ lat: '-15.6', lon: '-56.1', category: 'boundary', addresstype: 'city' }] : [])))
    vi.stubGlobal('fetch', spy)
    const done = geocodeAddress({ street: 'Rua Cinqüenta', number: '250', city: 'Cuiabá', state: 'MT' })
    await vi.runAllTimersAsync()
    expect(await done).toEqual({ point: { lat: -15.6, lng: -56.1 }, level: 'city', precise: false })
    expect(spy.mock.calls.some((c) => String(c[0]).includes('street=250+Rua+Cinquenta'))).toBe(true)
    vi.useRealTimers()

    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new TypeError('offline')))
    expect(await geocodeAddress({ city: 'Cuiabá', state: 'MT' })).toBeNull()
  })
})
