import { connect } from './api.mjs'
import { ids, save, d } from './util.mjs'
const { call } = await connect('demo@horizonte.example', process.env.DEMO_PW)
const E = ids.funcionarios
const hr = await call('POST', '/hr/payments', { paid_on: d(-6), competence: '2026-11', type: 'payroll', items: E.slice(0, 12).map((e, i) => ({ employee_uuid: e.uuid, amount: [9800,9200,5200,4900,3100,3100,3000,2200,2200,3600,3300,4300][i] })) })
console.log('hr', hr.status, JSON.stringify(hr.body).slice(0, 300)); save()
