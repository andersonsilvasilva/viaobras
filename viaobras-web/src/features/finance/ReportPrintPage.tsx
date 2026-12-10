import { useQuery } from '@tanstack/react-query'
import { Link, useSearchParams } from 'react-router-dom'
import { useState } from 'react'
import { QueryBoundary } from '@/components/feedback/QueryBoundary'
import { Button } from '@/components/ui/button'
import { hasPeriod, reportDefaults, reportKinds, reportQuery, ReportView } from './report'
import { monthName } from './ResultTable'

/** Folha do relatório para imprimir ou salvar em PDF, sem o menu do app. */
export function ReportPrintPage() {
  const [params] = useSearchParams()
  const [issuedOn] = useState(() => new Date().toLocaleDateString('pt-BR'))
  const filters = Object.fromEntries(Object.entries(reportDefaults).map(([key, value]) => [key, params.get(key) ?? value])) as typeof reportDefaults
  const query = useQuery(reportQuery(filters))

  return (
    <div className="mx-auto max-w-[100rem] p-4 print:p-0">
      <style>{'@page { size: A4 landscape; margin: 10mm }'}</style>
      <div className="mb-4 flex justify-between gap-2 print:hidden">
        <Link to="/financeiro?aba=relatorios" className="link-text text-sm">Voltar aos relatórios</Link>
        <Button onClick={() => window.print()}>Imprimir ou salvar em PDF</Button>
      </div>
      <h1 className="text-lg font-semibold">
        {reportKinds[filters.kind]}
        {hasPeriod(filters.kind) && ` — ${monthName(filters.from)} a ${monthName(filters.to)}`}
      </h1>
      <p className="text-muted-foreground mb-4 text-sm">
        {filters.kind === 'result' ? (filters.basis === 'cash' ? 'Por caixa: valores pagos e recebidos.' : 'Por competência, só lançamentos confirmados.') : filters.kind === 'custom' ? `Por ${{ confirmation: 'confirmação', competence: 'competência', due: 'vencimento' }[filters.date_by] ?? 'competência'}, só lançamentos confirmados.` : `Emitido em ${issuedOn}.`}
      </p>
      <QueryBoundary query={query}>{(report) => <ReportView data={report} view={filters.view} />}</QueryBoundary>
    </div>
  )
}
