import { describe, expect, it } from 'vitest'
import { filterNavigation, navigation } from '@/app/navigation'
import type { Diary } from './api'
import { addDays, changes, formProblems, toForm, today, type DiaryForm } from './form'
import { fitSize } from './image'

const diary = {
  weather_morning: 'clear',
  weather_afternoon: null,
  weather_night: null,
  workable_morning: true,
  workable_afternoon: true,
  workable_night: true,
  notes: null,
  productive_hours: [{ start: '07:00', end: '11:00' }],
  labor: [
    { employee_uuid: 'func-1', job_title_id: null, description: 'DEMO Ana', headcount: 1, hours: '8.00' },
    { employee_uuid: null, job_title_id: 3, description: 'DEMO Servente', headcount: 4, hours: null },
  ],
  absences: [],
  equipment: [{ equipment_uuid: null, description: 'DEMO Andaime', hours_used: '2.50' }],
  activities: [
    { task_id: 10, description: '1.1 DEMO Alvenaria', status: 'executed', mode: 'quantity', quantity: '1500.0000', percent: null, applied_percent: null, reason: null, unit_code: 'M2' },
    { task_id: null, description: '1.2 DEMO Excluída', status: 'executed', mode: 'percent', quantity: null, percent: '10.00', applied_percent: null, reason: null, unit_code: null },
  ],
  materials: [
    { movement: 'received', resource_uuid: 'mat-1', description: 'DEMO Cimento', unit_code: 'SC', quantity: '40.0000', supplier: { uuid: 'forn-1', name: 'DEMO Depósito' }, purchase_request_item_id: 9, purchase_request_code: 'SM-001' },
  ],
  occurrences: [],
  visits: [{ visitor_name: 'DEMO Fiscal', organization: null, purpose: null, arrived_at: '09:00', left_at: null }],
} as unknown as Diary

const edit = (change: (form: DiaryForm) => void) => {
  const form = structuredClone(toForm(diary))
  change(form)
  return form
}

describe('o que o rascunho manda para a API', () => {
  it('não manda nada quando nada mudou', () => {
    expect(changes(toForm(diary), toForm(diary))).toEqual({})
  })

  it('manda só o que mudou, para não apagar o bloco lançado por outra pessoa', () => {
    const form = edit((f) => {
      f.weather.afternoon = 'rain'
      f.workable.afternoon = false
      f.labor[1].hours = '7,5'
    })

    expect(changes(toForm(diary), form)).toEqual({
      weather_afternoon: 'rain',
      workable_afternoon: false,
      labor: [
        { employee_uuid: 'func-1', hours: '8' },
        { job_title_id: 3, headcount: '4', hours: '7.5' },
      ],
    })
  })

  it('manda a quantidade em ponto e deixa fora a atividade excluída do planejamento', () => {
    const form = edit((f) => {
      f.activities[0].value = '1.600,5'
    })

    expect(changes(toForm(diary), form)).toEqual({ activities: [{ task_id: 10, status: 'executed', mode: 'quantity', quantity: '1600.5' }] })
  })

  it('material utilizado não leva fornecedor nem solicitação', () => {
    const form = edit((f) => {
      f.materials[0].movement = 'used'
    })

    expect(changes(toForm(diary), form)).toEqual({ materials: [{ movement: 'used', resource_uuid: 'mat-1', quantity: '40' }] })
  })

  it('bloco esvaziado vai como lista vazia', () => {
    expect(changes(toForm(diary), edit((f) => (f.visits = [])))).toEqual({ visits: [] })
  })
})

describe('o que falta antes de salvar', () => {
  it('rascunho carregado da API não tem pendência', () => {
    expect(formProblems(toForm(diary))).toEqual([])
  })

  it('aponta bloco e linha do que está errado', () => {
    const form = edit((f) => {
      f.hours = [{ start: '13:00', end: '12:00' }]
      f.labor[1].headcount = '0'
      f.labor[0].hours = '25'
      f.activities.push({ task_id: 11, description: 'DEMO Reboco', status: 'paralyzed', mode: 'percent', value: '', reason: ' ' })
      f.activities[0].value = ''
      f.visits[0].left_at = '08:00'
    })

    expect(formProblems(form)).toEqual([
      'Horas produtivas, linha 1: informe início e término, com o término depois do início.',
      'Mão de obra, linha 1: as horas ficam entre 0 e 24.',
      'Mão de obra, linha 2: informe quantas pessoas.',
      'Atividades executadas, linha 1: informe a quantidade executada no dia.',
      'Atividades paralisadas, linha 1: informe o motivo da paralisação.',
      'Visitas, linha 1: a saída não pode ser antes da chegada.',
    ])
  })
})

describe('datas e foto', () => {
  it('anda um dia atravessando o mês e o ano', () => {
    expect(addDays('2026-12-31', 1)).toBe('2027-01-01')
    expect(addDays('2026-03-01', -1)).toBe('2026-02-28')
  })

  it('usa o dia do aparelho, não o de Greenwich', () => {
    expect(today(new Date(2026, 11, 3, 23, 30))).toBe('2026-12-03')
  })

  it('reduz o lado maior para 1920 mantendo a proporção e não amplia foto pequena (D-P149)', () => {
    expect(fitSize(4000, 3000)).toEqual({ width: 1920, height: 1440 })
    expect(fitSize(3000, 4000)).toEqual({ width: 1440, height: 1920 })
    expect(fitSize(800, 600)).toEqual({ width: 800, height: 600 })
  })
})

it('o menu Diário de Obras só aparece para quem tem diary.view', () => {
  const labels = (permissions: string[]) => filterNavigation(navigation, (p) => permissions.includes(p)).map((n) => n.label)

  expect(labels(['diary.view'])).toContain('Diário de Obras')
  expect(labels([])).not.toContain('Diário de Obras')
})
