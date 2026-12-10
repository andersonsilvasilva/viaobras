import { Eye } from 'lucide-react'
import { useState } from 'react'
import { Link } from 'react-router-dom'
import { Button, buttonVariants } from '@/components/ui/button'
import { formatDateOrDash } from '@/utils/format'
import type { Timesheet } from './api'

/** Efetivos de uma obra, dia a dia: quantos e quem. */
export function ProjectDays({ project, entries }: { project: string; entries: Timesheet['daily'] }) {
  const [open, setOpen] = useState<string | null>(null)
  const dates = [...new Set(entries.map((e) => e.date))].sort().reverse()

  return (
    <div className="space-y-2">
      <ul className="bg-card divide-y rounded-lg border">
        {dates.map((date) => {
          const people = entries.filter((e) => e.date === date)
          return (
            <li key={date} className="px-3 py-2 text-sm">
              <div className="flex items-center gap-4">
                <span className="w-28 font-medium">{formatDateOrDash(date)}</span>
                <span className="flex-1">Total efetivo: {people.length}</span>
                <Button variant="ghost" size="icon-sm" aria-label={`Ver quem trabalhou em ${formatDateOrDash(date)}`} aria-expanded={open === date} onClick={() => setOpen(open === date ? null : date)}>
                  <Eye />
                </Button>
              </div>
              {open === date && (
                <ul className="text-muted-foreground mt-1 text-xs">
                  {people.map((p) => (
                    <li key={p.employee_uuid}>
                      {p.employee}
                      {p.job_title ? ` (${p.job_title})` : ''}
                    </li>
                  ))}
                </ul>
              )}
            </li>
          )
        })}
      </ul>
      <Link to={`/obras/${project}`} className={buttonVariants({ variant: 'outline', size: 'sm' })}>
        Abrir a obra
      </Link>
    </div>
  )
}
