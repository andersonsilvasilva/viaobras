import { connect } from './api.mjs'
import { ids, save, d } from './util.mjs'
const { call } = await connect('demo@horizonte.example', process.env.DEMO_PW)
const data = (r) => r.ok ? (r.body?.data ?? r.body) : null
const list = data(await call('GET', '/purchase-orders'))
console.log('pedidos', list.length, list.map(o => o.code + ':' + o.status).join(' '))
for (const o of list) {
  for (const a of ['submit','approve']) { const r = await call('POST', `/purchase-orders/${o.uuid}/workflow/${a}`, {}); if (!r.ok) break } // acima do limite do pedido, fica 'pendente' (2º nível): bom para a demo
}
const full = []
for (const o of list) full.push(data(await call('GET', `/purchase-orders/${o.uuid}`)))
console.log(JSON.stringify(full[0]).slice(0, 900))
ids.ordens = full.map(o => o.uuid); save()
