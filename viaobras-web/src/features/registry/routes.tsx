import { Outlet, type RouteObject } from 'react-router-dom'
import { RequirePermission } from '@/features/auth/guards'
import { ContractDetailPage } from '@/features/contracts/ContractDetailPage'
import { MeasurementPage } from '@/features/contracts/MeasurementPage'
import { CatalogGroupsPage, EquipmentCostPage, LaborPage, MaterialsPage, OwnCompositionsPage, ServicesPage } from '@/features/catalog/pages'
import { ProjectDetailPage } from '@/features/projects/ProjectDetailPage'
import { ProjectsListPage } from '@/features/projects/ProjectsListPage'
import { AdmissionPage } from '@/features/hr/AdmissionPage'
import { DocumentsPage } from '@/features/hr/DocumentsPage'
import { FolderPage } from '@/features/hr/FolderPage'
import { NewPaymentPage } from '@/features/hr/NewPaymentPage'
import { PaymentsPage } from '@/features/hr/PaymentsPage'
import { AttendancePage } from '@/features/hr/AttendancePage'
import { TimesheetPage } from '@/features/hr/TimesheetPage'
import { AbsenceReasonsPage, CompaniesPage, EpiPage, CustomersPage, DepartmentsPage, EmployeesPage, EquipmentPage, GroupsPage, JobTitlesPage, SuppliersPage, UnitsPage } from './pages'

const p = (permission: string, path: string, element: React.ReactNode): RouteObject => ({
  element: <RequirePermission permission={permission} />,
  children: [{ path, element }],
})

/** Rotas dos cadastros (Fases 2 e 3) e das obras; cada uma exige a permissão de consulta (T-03). */
export const registryRoutes: RouteObject[] = [
  {
    path: 'cadastros',
    element: <Outlet />,
    children: [
      p('companies.view', 'empresas', <CompaniesPage />),
      p('customers.view', 'clientes', <CustomersPage />),
      p('suppliers.view', 'fornecedores', <SuppliersPage />),
      p('units.view', 'unidades', <UnitsPage />),
      p('employees.view', 'funcionarios', <EmployeesPage />),
      p('employees.view', 'cargos', <JobTitlesPage />),
      p('employees.view', 'setores', <DepartmentsPage />),
      p('equipment.view', 'equipamentos', <EquipmentPage />),
      p('equipment.view', 'grupos', <GroupsPage />),
      p('resources.view', 'materiais', <MaterialsPage />),
      p('resources.view', 'composicoes-proprias', <OwnCompositionsPage />),
      p('resources.view', 'mao-de-obra', <LaborPage />),
      p('resources.view', 'equipamentos-custo', <EquipmentCostPage />),
      p('resources.view', 'servicos', <ServicesPage />),
      p('resources.view', 'grupos-insumos', <CatalogGroupsPage />),
    ],
  },
  p('employees.view', 'rh/admissao', <AdmissionPage />),
  p('hr.view', 'rh/documentos', <DocumentsPage />),
  p('hr.view', 'rh/documentos/:uuid', <FolderPage />),
  p('hr.view', 'rh/efetivos', <TimesheetPage />),
  p('hr.attendance', 'rh/presenca', <AttendancePage />),
  p('hr.view', 'rh/pagamentos', <PaymentsPage />),
  p('hr.manage', 'rh/pagamentos/novo', <NewPaymentPage />),
  p('employees.view', 'rh/epi', <EpiPage />),
  p('employees.view', 'rh/justificativas', <AbsenceReasonsPage />),
  p('projects.view', 'obras', <ProjectsListPage />),
  p('projects.view', 'obras/:uuid', <ProjectDetailPage />),
  p('contracts.view', 'obras/:uuid/contratos/:contractUuid', <ContractDetailPage />),
  p('measurements.view', 'obras/:uuid/contratos/:contractUuid/medicoes/:measurementUuid', <MeasurementPage />),
]
