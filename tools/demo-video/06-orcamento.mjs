import { connect } from './api.mjs'
import { ids, save, d } from './util.mjs'
const { call } = await connect('demo@horizonte.example', process.env.DEMO_PW)
const post = async (path, body) => { const r = await call('POST', path, body); return r.ok ? (r.body?.data ?? r.body) : null }
const b = await post('/budgets', { company_uuid: ids.empresa.uuid, title: 'Orçamento executivo — Residencial Parque das Acácias', mode: 'manual', project_uuid: ids.obras[0].uuid, customer_uuid: ids.clientes[0].uuid, state: 'MG', reference_date: d(-160), social_charges_regime: 'without_relief' })
console.log(JSON.stringify(b).slice(0, 500))
ids.orcamento = b; save()
