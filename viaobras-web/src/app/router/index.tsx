import { createBrowserRouter } from 'react-router-dom'
import { AppLayout } from '@/app/layouts/AppLayout'
import { ErrorState } from '@/components/feedback/states'
import { AcceptInvitationPage } from '@/features/auth/AcceptInvitationPage'
import { AuthRoot } from '@/features/auth/AuthRoot'
import { ResetPasswordPage } from '@/features/auth/ResetPasswordPage'
import { GuestOnly, RequireAuth } from '@/features/auth/guards'
import { LoginPage } from '@/features/auth/LoginPage'
import { NoPermissionPage } from '@/features/auth/NoPermissionPage'
import { SelectTenantPage } from '@/features/auth/SelectTenantPage'
import { BudgetDetailPage } from '@/features/budgets/BudgetDetailPage'
import { BudgetsListPage } from '@/features/budgets/BudgetsListPage'
import { SmartBudgetPage } from '@/features/budgets/SmartBudgetPage'
import { GettingStartedPage } from '@/features/onboarding/GettingStartedPage'
import { RequirePermission } from '@/features/auth/guards'
import { DashboardPage } from '@/features/dashboard/DashboardPage'
import { DiaryDetailPage } from '@/features/diary/DiaryDetailPage'
import { DiaryPage } from '@/features/diary/DiaryPage'
import { DiaryPrintPage } from '@/features/diary/DiaryPrintPage'
import { InvitationsPage } from '@/features/members/InvitationsPage'
import { MembersPage } from '@/features/members/MembersPage'
import { FinancePage } from '@/features/finance/FinancePage'
import { ModulePage } from '@/features/modules/ModulePage'
import { EmailSettingsPage } from '@/features/platform/EmailSettingsPage'
import { OrganizationsPage } from '@/features/platform/OrganizationsPage'
import { registryRoutes } from '@/features/registry/routes'
import { RequestDetailPage } from '@/features/supplies/RequestDetailPage'
import { StockPage } from '@/features/stock/StockPage'
import { OrderDetailPage } from '@/features/supplies/OrderDetailPage'
import { ReceiptPage } from '@/features/supplies/ReceiptPage'
import { QuotationPage } from '@/features/supplies/QuotationPage'
import { SuppliesPage } from '@/features/supplies/SuppliesPage'

const m = (title: string, description: string) => <ModulePage title={title} description={description} />

export const router = createBrowserRouter([
  {
    element: <AuthRoot />,
    errorElement: <ErrorState error={new Error('Página não encontrada ou erro inesperado.')} />,
    children: [
      { element: <GuestOnly />, children: [{ path: '/login', element: <LoginPage /> }] },
      { path: '/organizacao', element: <SelectTenantPage /> },
      // destinos dos links de e-mail: valem com ou sem sessão
      { path: '/reset-password', element: <ResetPasswordPage /> },
      { path: '/accept-invitation', element: <AcceptInvitationPage /> },
      {
        element: <RequireAuth />,
        children: [
          // folha de impressão do RDO: sem menu nem barra do app
          {
            element: <RequirePermission permission="diary.view" />,
            children: [{ path: '/diario-de-obras/:uuid/impressao', element: <DiaryPrintPage /> }],
          },
          {
            path: '/',
            element: <AppLayout />,
            children: [
              { index: true, element: <DashboardPage /> },
              ...registryRoutes,
              {
                element: <RequirePermission permission="budgets.view" />,
                children: [
                  { path: 'orcamentos', element: <BudgetsListPage /> },
                  { path: 'orcamentos/:uuid', element: <BudgetDetailPage /> },
                ],
              },
              { path: 'orcamento-inteligente', element: <SmartBudgetPage /> },
              { path: 'primeiros-passos', element: <GettingStartedPage /> },
              {
                element: <RequirePermission permission="members.view" />,
                children: [
                  { path: 'membros', element: <MembersPage /> },
                  { path: 'convites', element: <InvitationsPage /> },
                ],
              },
              {
                element: <RequirePermission permission="platform.admin" />,
                children: [
                  { path: 'plataforma/email', element: <EmailSettingsPage /> },
                  { path: 'plataforma/organizacoes', element: <OrganizationsPage /> },
                ],
              },
              {
                element: <RequirePermission permission="supplies.view" />,
                children: [
                  { path: 'suprimentos', element: <SuppliesPage /> },
                  { path: 'suprimentos/:uuid', element: <RequestDetailPage /> },
                  { path: 'suprimentos/cotacoes/:uuid', element: <QuotationPage /> },
                  { path: 'suprimentos/pedidos/:uuid', element: <OrderDetailPage /> },
                  { path: 'suprimentos/recebimentos/:uuid', element: <ReceiptPage /> },
                ],
              },
              { path: 'contratos', element: m('Contratos', 'Contratos com clientes e fornecedores.') },
              { path: 'planejamento', element: m('Planejamento', 'Cronogramas, dependências e linha de base.') },
              {
                element: <RequirePermission permission="diary.view" />,
                children: [
                  { path: 'diario-de-obras', element: <DiaryPage /> },
                  { path: 'diario-de-obras/:uuid', element: <DiaryDetailPage /> },
                ],
              },
              { path: 'medicoes', element: m('Medições', 'Medições físicas e contratuais.') },
              { path: 'compras', element: m('Compras', 'Cotações, pedidos de compra e recebimentos.') },
              {
                element: <RequirePermission permission="stock.view" />,
                children: [{ path: 'estoque', element: <StockPage /> }],
              },
              {
                element: <RequirePermission permission="finance.view" />,
                children: [{ path: 'financeiro', element: <FinancePage /> }],
              },
              { path: 'documentos', element: m('Documentos', 'Documentos versionados por obra e contrato.') },
              { path: 'relatorios', element: m('Relatórios', 'Relatórios gerenciais e operacionais.') },
              { path: 'sem-permissao', element: <NoPermissionPage /> },
              { path: '*', element: <ErrorState error={new Error('Página não encontrada.')} /> },
            ],
          },
        ],
      },
    ],
  },
])
