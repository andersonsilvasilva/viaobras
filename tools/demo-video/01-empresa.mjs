import { connect } from './api.mjs'
import { cnpj, cpf, ids, save, d } from './util.mjs'
const { call } = await connect('demo@horizonte.example', process.env.DEMO_PW)
const post = async (path, body, key) => { const r = await call('POST', path, body); const b = r.body?.data ?? r.body; if (r.ok && key) ids[key] = b; return r.ok ? b : null }

const empresa = await post('/companies', { legal_name: 'Construtora Horizonte Ltda', trade_name: 'Construtora Horizonte', document_number: cnpj(1) }, 'empresa')
console.log('empresa', empresa?.uuid, JSON.stringify(empresa).slice(0, 300))
save()
