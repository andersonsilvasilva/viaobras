import {
  BadgeDollarSign,
  BookOpenCheck,
  Calculator,
  ClipboardList,
  Compass,
  CreditCard,
  FolderPlus,
  HardHat,
  IdCard,
  LayoutDashboard,
  Settings,
  UserPlus,
  Warehouse,
  Users,
  type LucideIcon,
} from 'lucide-react'

/**
 * Menu lateral (padrão G2): até 3 níveis. `permission` = permissão de CONSULTA exigida (item some sem ela — T-03);
 * `demo` = tela-protótipo com dados demonstrativos (T-01).
 */
export interface NavNode {
  label: string
  path?: string
  icon?: LucideIcon
  permission?: string
  demo?: boolean
  children?: NavNode[]
}

export const navigation: NavNode[] = [
  { label: 'Primeiros passos', path: '/primeiros-passos', icon: Compass },
  { label: 'Visão geral', path: '/', icon: LayoutDashboard },
  { label: 'Obras', path: '/obras', icon: HardHat, permission: 'projects.view' },
  {
    label: 'Cadastros',
    icon: FolderPlus,
    children: [
      { label: 'Empresas', path: '/cadastros/empresas', permission: 'companies.view' },
      { label: 'Clientes', path: '/cadastros/clientes', permission: 'customers.view' },
      { label: 'Fornecedores', path: '/cadastros/fornecedores', permission: 'suppliers.view' },
      { label: 'Unidades de medida', path: '/cadastros/unidades', permission: 'units.view' },
      {
        label: 'Equipes',
        children: [
          { label: 'Funcionários', path: '/cadastros/funcionarios', permission: 'employees.view' },
          { label: 'Cargo/Função', path: '/cadastros/cargos', permission: 'employees.view' },
          { label: 'Setores', path: '/cadastros/setores', permission: 'employees.view' },
        ],
      },
      {
        label: 'Recursos',
        children: [
          { label: 'Materiais', path: '/cadastros/materiais', permission: 'resources.view' },
          { label: 'Mão de obra', path: '/cadastros/mao-de-obra', permission: 'resources.view' },
          { label: 'Equipamentos (custo)', path: '/cadastros/equipamentos-custo', permission: 'resources.view' },
          { label: 'Serviços', path: '/cadastros/servicos', permission: 'resources.view' },
          { label: 'Composições próprias', path: '/cadastros/composicoes-proprias', permission: 'resources.view' },
          { label: 'Grupos de insumos', path: '/cadastros/grupos-insumos', permission: 'resources.view' },
        ],
      },
      {
        label: 'Patrimônio',
        children: [
          { label: 'Equipamentos', path: '/cadastros/equipamentos', permission: 'equipment.view' },
          { label: 'Grupos de equipamentos', path: '/cadastros/grupos', permission: 'equipment.view' },
        ],
      },
    ],
  },
  { label: 'Orçamentos', path: '/orcamentos', icon: Calculator, permission: 'budgets.view' },
  { label: 'Suprimentos', path: '/suprimentos', icon: ClipboardList, permission: 'supplies.view' },
  { label: 'Estoque', path: '/estoque', icon: Warehouse, permission: 'stock.view' },
  { label: 'Diário de Obras', path: '/diario-de-obras', icon: BookOpenCheck, permission: 'diary.view' },
  {
    label: 'Financeiro',
    icon: BadgeDollarSign,
    children: [
      { label: 'Resumo', path: '/financeiro', permission: 'finance.view' },
      { label: 'Lançamentos', path: '/financeiro/lancamentos', permission: 'finance.view' },
      { label: 'Relatórios personalizados', path: '/financeiro/personalizados', permission: 'finance.view' },
      { label: 'Conciliação', path: '/financeiro/conciliacao', permission: 'finance.view' },
      { label: 'Relatórios gerenciais', path: '/financeiro/relatorios', permission: 'finance.view' },
      { label: 'Contas e categorias', path: '/financeiro/contas', permission: 'finance.view' },
    ],
  },
  {
    label: 'RH',
    icon: IdCard,
    children: [
      { label: 'Admissão', path: '/rh/admissao', permission: 'employees.view' },
      { label: 'Pagamentos', path: '/rh/pagamentos', permission: 'hr.view' },
      { label: 'Documentos', path: '/rh/documentos', permission: 'hr.view' },
      { label: 'Relatório de efetivos', path: '/rh/efetivos', permission: 'hr.view' },
      { label: 'Presença do dia', path: '/rh/presenca', permission: 'hr.attendance' },
      { label: 'EPI', path: '/rh/epi', permission: 'employees.view' },
      { label: 'Justificativas de ausência', path: '/rh/justificativas', permission: 'employees.view' },
    ],
  },
  { label: 'Membros', path: '/membros', icon: Users, permission: 'members.view' },
  { label: 'Convites', path: '/convites', icon: UserPlus, permission: 'members.view' },
  { label: 'Minha assinatura', path: '/minha-assinatura', icon: CreditCard, permission: 'tenant.update' },
  // só o administrador da plataforma (D-P113)
  { label: 'Plataforma', icon: Settings, children: [
    { label: 'Organizações', path: '/plataforma/organizacoes', permission: 'platform.admin' },
    { label: 'Assinaturas', path: '/plataforma/assinaturas', permission: 'platform.admin' },
    { label: 'E-mail', path: '/plataforma/email', permission: 'platform.admin' },
    { label: 'Backup', path: '/plataforma/backup', permission: 'platform.admin' },
    { label: 'WhatsApp', path: '/plataforma/whatsapp', permission: 'platform.admin' },
  ] },
]

/** Remove o que o usuário não pode consultar e grupos que ficaram vazios. */
export function filterNavigation(nodes: NavNode[], can: (permission: string) => boolean): NavNode[] {
  return nodes.flatMap((node) => {
    if (node.permission && !can(node.permission)) return []
    if (!node.children) return [node]
    const children = filterNavigation(node.children, can)
    return children.length ? [{ ...node, children }] : []
  })
}

/** Primeiro caminho navegável de um nó (usado no menu recolhido). */
export function firstPath(node: NavNode): string | undefined {
  return node.path ?? node.children?.map(firstPath).find(Boolean)
}

/** Nome amigável por segmento de rota, usado pelo Breadcrumb. */
export const routeLabels: Record<string, string> = {
  'primeiros-passos': 'Primeiros passos',
  configuracoes: 'Configurações',
  'minha-assinatura': 'Minha assinatura',
  rh: 'RH',
  admissao: 'Admissão',
  efetivos: 'Relatório de efetivos',
  epi: 'EPI',
  justificativas: 'Justificativas de ausência',
  cadastros: 'Cadastros',
  empresas: 'Empresas',
  clientes: 'Clientes',
  fornecedores: 'Fornecedores',
  unidades: 'Unidades de medida',
  funcionarios: 'Funcionários',
  cargos: 'Cargo/Função',
  setores: 'Setores',
  equipamentos: 'Equipamentos',
  grupos: 'Grupos de equipamentos',
  materiais: 'Materiais',
  'mao-de-obra': 'Mão de obra',
  'equipamentos-custo': 'Equipamentos (custo)',
  servicos: 'Serviços',
  'composicoes-proprias': 'Composições próprias',
  'grupos-insumos': 'Grupos de insumos',
  obras: 'Obras',
  contratos: 'Contratos',
  orcamentos: 'Orçamentos',
  'orcamento-inteligente': 'Orçamento inteligente (IA)',
  planejamento: 'Planejamento',
  'diario-de-obras': 'Diário de Obras',
  impressao: 'Impressão',
  medicoes: 'Medições',
  compras: 'Compras',
  suprimentos: 'Suprimentos',
  convites: 'Convites',
  plataforma: 'Plataforma',
  organizacoes: 'Organizações',
  assinaturas: 'Assinaturas',
  email: 'E-mail',
  backup: 'Backup',
  whatsapp: 'WhatsApp',
  'meus-avisos': 'Meus avisos',
  estoque: 'Estoque',
  financeiro: 'Financeiro',
  lancamentos: 'Lançamentos',
  conciliacao: 'Conciliação',
  personalizados: 'Relatórios personalizados',
  contas: 'Contas e categorias',
  documentos: 'Documentos',
  relatorios: 'Relatórios',
}


