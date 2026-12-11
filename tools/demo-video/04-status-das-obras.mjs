import { connect } from './api.mjs'
import { ids, save } from './util.mjs'
const { call } = await connect('demo@horizonte.example', process.env.DEMO_PW)
for (const o of ids.obras) { for (const s of ['in_progress','active','execution']) { const r = await call('POST', `/projects/${o.uuid}/status`, { status: s }, true); console.log(o.name, s, r.status, r.ok ? '' : JSON.stringify(r.body).slice(0,200)); if (r.ok) break } }
