import { request } from 'playwright'
import fs from 'node:fs'
export const BASE = 'http://localhost:8000'
const STATE = 'state.json'
export async function connect(email, password) {
  const opts = { baseURL: BASE, extraHTTPHeaders: { Accept: 'application/json', Origin: 'http://localhost:5173', Referer: 'http://localhost:5173/' } }
  let ctx = await request.newContext(fs.existsSync(STATE) ? { ...opts, storageState: STATE } : opts)
  const xsrf = async () => { const st = await ctx.storageState(); const c = st.cookies.find(c => c.name === 'XSRF-TOKEN'); return c ? decodeURIComponent(c.value) : '' }
  const call = async (method, path, data, quiet) => {
    const r = await ctx.fetch('/api/v1' + path, { method, data, headers: { 'X-XSRF-TOKEN': await xsrf(), 'Content-Type': 'application/json' } })
    let body; try { body = await r.json() } catch { body = await r.text() }
    if (!r.ok() && !quiet) console.log(`✗ ${method} ${path} -> ${r.status()}`, JSON.stringify(body).slice(0, 700))
    return { ok: r.ok(), status: r.status(), body }
  }
  const me = await call('GET', '/auth/me', undefined, true)
  if (!me.ok) {
    await ctx.get('/sanctum/csrf-cookie')
    const login = await call('POST', '/auth/login', { email, password })
    if (!login.ok) throw new Error('login falhou')
  }
  await ctx.storageState({ path: STATE })
  return { call, ctx }
}
