import { connect } from './api.mjs'
import { ids, save, d } from './util.mjs'
const { call } = await connect('demo@horizonte.example', process.env.DEMO_PW)
const data = (r) => r.ok ? (r.body?.data ?? r.body) : null
const E = ids.funcionarios
for (const [i, e] of E.slice(2, 12).entries()) await call('POST', `/projects/${ids.obras[0].uuid}/members`, { employee_uuid: e.uuid, role: ['Mestre de obras','Mestre de obras','Pedreiro','Pedreiro','Pedreiro','Servente','Servente','Eletricista','Almoxarife','Segurança do trabalho'][i], started_on: d(-140) })
ids.rdos = []
for (const [i, dia] of [-3, -2, -1].entries()) {
  const r = await call('POST', '/diaries', { project_uuid: ids.obras[0].uuid, date: d(dia), weather_morning: ['clear','clear','cloudy'][i], weather_afternoon: ['clear','cloudy','rain'][i], weather_night: 'none', workable_morning: true, workable_afternoon: i < 2, workable_night: false, notes: ['Concretagem da laje do 3º pavimento concluída. Cura iniciada.', 'Início da alvenaria do 3º pavimento; entrega de tijolos conferida.', 'Chuva forte à tarde: serviços externos paralisados, equipe liberada às 15h.'][i],
    productive_hours: [{ start: '07:00', end: '11:30' }, { start: '12:30', end: i < 2 ? '17:00' : '15:00' }],
    labor: E.slice(2, 10).map((e) => ({ employee_uuid: e.uuid, hours: 8 })), equipment: [{ description: 'Betoneira 400 L', hours_used: 6 }] })
  const diary = data(r); if (diary) { ids.rdos.push(diary.uuid); if (i < 2) { await call('POST', `/diaries/${diary.uuid}/workflow/submit`, {}); await call('POST', `/diaries/${diary.uuid}/workflow/approve`, {}) } }
}
console.log('rdos', ids.rdos.length); save()
