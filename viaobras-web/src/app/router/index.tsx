import { createBrowserRouter, Navigate } from 'react-router-dom'
import { AppLayout } from '@/app/layouts/AppLayout'
import { ErrorState } from '@/components/feedback/states'
import { AcceptInvitationPage } from '@/features/auth/AcceptInvitationPage'
import { AuthRoot } from '@/features/auth/AuthRoot'
import { ResetPasswordPage } from '@/features/auth/ResetPasswordPage'
import { ConfirmEmailPage } from '@/features/auth/ConfirmEmailPage'
import { GuestOnly, RequireAuth } from '@/features/auth/guards'
import { LoginPage } from '@/features/auth/LoginPage'
import { NoPermissionPage } from '@/features/auth/NoPermissionPage'
import { SelectTenantPage } from '@/features/auth/SelectTenantPage'
import { BudgetDetailPage } from '@/features/budgets/BudgetDetailPage'
import { BudgetsListPage } from '@/features/budgets/BudgetsListPage'
import { SmartBudgetPage } from '@/features/budgets/SmartBudgetPage'
import { GettingStartedPage } from '@/features/onboarding/GettingStartedPage'
import { RequirePermission } from '@/features/auth/guards'
import { AdvancedPrintPage } from '@/features/dashboard/AdvancedPrintPage'
import { DashboardPage } from '@/features/dashboard/DashboardPage'
import { DiaryDetailPage } from '@/features/diary/DiaryDetailPage'
import { DiaryPage } from '@/features/diary/DiaryPage'
import { DiaryPrintPage } from '@/features/diary/DiaryPrintPage'
import { PunchPrintPage } from '@/features/hr/PunchPrintPage'
import { InvitationsPage } from '@/features/members/InvitationsPage'
import { MembersPage } from '@/features/members/MembersPage'
import { FinancePage } from '@/features/finance/FinancePage'
import { ReportPrintPage } from '@/features/finance/ReportPrintPage'
import { EmailSettingsPage } from '@/features/platform/EmailSettingsPage'
import { OrganizationsPage } from '@/features/platform/OrganizationsPage'
import { SubscriptionsPage } from '@/features/platform/SubscriptionsPage'
import { PreferencesPage } from '@/features/notifications/PreferencesPage'
import { BackupPage } from '@/features/platform/BackupPage'
import { WhatsappPage } from '@/features/platform/WhatsappPage'
import { registryRoutes } from '@/features/registry/routes'
import { RequestDetailPage } from '@/features/supplies/RequestDetailPage'
import { MySubscriptionPage } from '@/features/billing/MySubscriptionPage'
import { SettingsPage } from '@/features/settings/SettingsPage'
import { StockPage } from '@/features/stock/StockPage'
import { OrderDetailPage } from '@/features/supplies/OrderDetailPage'
import { ReceiptPage } from '@/features/supplies/ReceiptPage'
import { QuotationPage } from '@/features/supplies/QuotationPage'
import { SuppliesPage } from '@/features/supplies/SuppliesPage'


export const router = createBrowserRouter([
  {
    element: <AuthRoot />,
    errorElement: <ErrorState error={new Error('Página não encontrada ou erro inesperado.')} />,
    children: [
      { element: <GuestOnly />, children: [{ path: '/login', element: <LoginPage /> }] },
      { path: '/organizacao', element: <SelectTenantPage /> },
      // destinos dos links de e-mail: valem com ou sem sessão
      { path: '/reset-password', element: <ResetPasswordPage /> },
      { path: '/confirm-email', element: <ConfirmEmailPage /> },
      { path: '/accept-invitation', element: <AcceptInvitationPage /> },
      {
        element: <RequireAuth />,
        children: [
          { path: '/dashboard-avancado/impressao', element: <AdvancedPrintPage /> },
          // folha de impressão do RDO: sem menu nem barra do app
          {
            element: <RequirePermission permission="diary.view" />,
            children: [{ path: '/diario-de-obras/:uuid/impressao', element: <DiaryPrintPage /> }],
          },
          {
            element: <RequirePermission permission="finance.view" />,
            children: [{ path: '/financeiro/relatorios/impressao', element: <ReportPrintPage /> }],
          },
          {
            element: <RequirePermission permission="hr.view" />,
            children: [{ path: '/rh/ponto/:uuid/:month/impressao', element: <PunchPrintPage /> }],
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
              { path: 'configuracoes', element: <SettingsPage /> },
              { path: 'meus-avisos', element: <PreferencesPage /> },
              {
                element: <RequirePermission permission="tenant.update" />,
                children: [{ path: 'minha-assinatura', element: <MySubscriptionPage /> }],
              },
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
                  { path: 'plataforma/assinaturas', element: <SubscriptionsPage /> },
                  { path: 'plataforma/backup', element: <BackupPage /> },
                  { path: 'plataforma/whatsapp', element: <WhatsappPage /> },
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
              { path: 'contratos', element: <Navigate to="/obras" replace /> },
              { path: 'planejamento', element: <Navigate to="/obras" replace /> },
              {
                element: <RequirePermission permission="diary.view" />,
                children: [
                  { path: 'diario-de-obras', element: <DiaryPage /> },
                  { path: 'diario-de-obras/:uuid', element: <DiaryDetailPage /> },
                ],
              },
              { path: 'medicoes', element: <Navigate to="/obras" replace /> },
              { path: 'compras', element: <Navigate to="/suprimentos" replace /> },
              {
                element: <RequirePermission permission="stock.view" />,
                children: [{ path: 'estoque', element: <StockPage /> }],
              },
              {
                element: <RequirePermission permission="finance.view" />,
                children: [{ path: 'financeiro/:aba?', element: <FinancePage /> }],
              },
              { path: 'documentos', element: <Navigate to="/" replace /> },
              { path: 'relatorios', element: <Navigate to="/" replace /> },
              { path: 'sem-permissao', element: <NoPermissionPage /> },
              { path: '*', element: <ErrorState error={new Error('Página não encontrada.')} /> },
            ],
          },
        ],
      },
    ],
  },
])
