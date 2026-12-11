import { connect } from './api.mjs'
import { ids, save, d } from './util.mjs'
const { call } = await connect('demo@horizonte.example', process.env.DEMO_PW)
const data = (r) => r.ok ? (r.body?.data ?? r.body) : null
const lista = data(await call('GET', '/purchase-orders'))
const o = data(await call('GET', `/purchase-orders/${lista.find(x => x.status === 'approved').uuid}`))
let r = await call('POST', `/purchase-orders/${o.uuid}/workflow/issue`, {})
console.log('issue', r.status)
const rec = await call('POST', `/purchase-orders/${o.uuid}/receipts`, { warehouse_uuid: ids.almox.uuid, received_on: d(0), invoice_number: '48213', notes: 'Entrega no canteiro, conferida pelo almoxarife', lines: o.items.map((x, i) => ({ order_item_id: x.id, quantity: i === 0 ? Number(x.quantity) : Math.floor(Number(x.quantity) * 0.6) })) })
console.log('receipt', rec.status, JSON.stringify(rec.body).slice(0, 300))
