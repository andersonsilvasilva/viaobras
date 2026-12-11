import { connect } from './api.mjs'
import { ids, save, d } from './util.mjs'
const { call } = await connect('demo@horizonte.example', process.env.DEMO_PW)
const post = async (path, body) => { const r = await call('POST', path, body); return r.ok ? (r.body?.data ?? r.body) : null }
const U = (c) => ids.units[c].id
const mats = [
 ['Cimento CP-II 50 kg','sc',38.9],['Areia média lavada','m3',118],['Brita 1','m3',132],['Aço CA-50 10 mm','kg',7.8],['Tijolo cerâmico 9x19x19','un',1.15],
 ['Tinta acrílica premium 18 L','un',389],['Fio flexível 2,5 mm² (rolo 100 m)','un',289],['Tubo PVC esgoto 100 mm (barra 6 m)','un',96],['Argamassa colante AC-II 20 kg','sc',31.5],['Porcelanato 80x80 cm','m2',89.9],
]
ids.insumos = []
for (const [name, u, price] of mats) {
  const r = await post('/resources', { kind: 'material', name, unit_id: U(u), unit_cost: price, cost: price, price }); if (r) ids.insumos.push(r)
}
console.log('insumos', ids.insumos.length, JSON.stringify(ids.insumos[0] ?? {}).slice(0, 300))
save()
