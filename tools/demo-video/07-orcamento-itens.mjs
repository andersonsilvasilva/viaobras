import { connect } from './api.mjs'
import { ids, save } from './util.mjs'
const { call } = await connect('demo@horizonte.example', process.env.DEMO_PW)
const post = async (path, body) => { const r = await call('POST', path, body); return r.ok ? (r.body?.data ?? r.body) : null }
const g = await call('GET', `/budgets/${ids.orcamento.uuid}`, undefined, true); console.log('GET budget', g.status, JSON.stringify(g.body).slice(0, 300))
const base = `/budgets/${ids.orcamento.uuid}/versions/1`
const grupos = {}
for (const [code, name] of [['01','Serviços preliminares e fundações'],['02','Estrutura e alvenaria'],['03','Instalações'],['04','Acabamentos']]) {
  const r = await post(`${base}/groups`, { code, name }); if (r) grupos[code] = r
}
console.log('grupos', Object.keys(grupos).length, JSON.stringify(grupos['01'] ?? {}))
const R = (n) => ids.insumos.find(i => i.name.startsWith(n)).uuid
const itens = [
 ['01','Brita 1',420],['01','Areia média lavada',380],['01','Cimento CP-II',2600],['01','Aço CA-50',18500],
 ['02','Tijolo cerâmico',64000],['02','Cimento CP-II',3200],['02','Areia média',520],['02','Aço CA-50',32000],
 ['03','Fio flexível',140],['03','Tubo PVC',320],
 ['04','Porcelanato',4100],['04','Argamassa colante',1900],['04','Tinta acrílica',260],
]
let ok = 0
for (const [gcode, n, q] of itens) { const r = await post(`${base}/items/catalog`, { resource_uuid: R(n), group_id: grupos[gcode].id, quantity: q }); if (r) ok++ }
console.log('itens', ok)
ids.orcGrupos = grupos; save()
