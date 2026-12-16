/**
 * As permissões em português, agrupadas por módulo (nunca mostrar os códigos). A lista precisa cobrir todo o
 * catálogo do servidor (PermissionCatalog.php): members.test.ts confere.
 */
export interface PermissionItem {
  name: string
  label: string
  /** Explicação para o que não é óbvio. */
  hint?: string
}

export interface PermissionGroup {
  title: string
  items: PermissionItem[]
}

const pair = (module: string, view = 'Consultar', manage = 'Criar e editar'): PermissionItem[] => [
  { name: `${module}.view`, label: view },
  { name: `${module}.manage`, label: manage },
]

export const PERMISSION_GROUPS: PermissionGroup[] = [
  {
    title: 'Obras',
    items: [
      { name: 'projects.view', label: 'Consultar', hint: 'Só as obras em que a pessoa receber acesso.' },
      { name: 'projects.manage', label: 'Criar e editar', hint: 'Vale para TODAS as obras, mesmo sem acesso liberado em cada uma.' },
    ],
  },
  {
    title: 'Orçamentos',
    items: [...pair('budgets'), { name: 'budgets.approve', label: 'Aprovar', hint: 'Não depende de poder editar.' }],
  },
  { title: 'Planejamento da obra', items: pair('schedules') },
  {
    title: 'Diário de obra (RDO)',
    items: [
      { name: 'diary.view', label: 'Consultar' },
      { name: 'diary.manage', label: 'Preencher e enviar' },
      { name: 'diary.approve', label: 'Aprovar e devolver', hint: 'A aprovação soma o executado ao cronograma.' },
    ],
  },
  { title: 'Contratos', items: pair('contracts') },
  {
    title: 'Medições',
    items: [
      { name: 'measurements.view', label: 'Consultar' },
      { name: 'measurements.manage', label: 'Lançar e enviar' },
      { name: 'measurements.approve', label: 'Aprovar e rejeitar', hint: 'Quem envia uma medição não consegue aprová-la.' },
    ],
  },
  {
    title: 'Financeiro',
    items: [
      { name: 'finance.view', label: 'Consultar', hint: 'Saldos, extrato e fluxo de caixa também exigem ver todas as obras.' },
      { name: 'finance.manage', label: 'Lançar, editar e cancelar' },
      { name: 'finance.pay', label: 'Baixar e estornar' },
      { name: 'finance.all', label: 'Ver o financeiro de todas as obras', hint: 'Para o papel Financeiro: não precisa poder editar todas as obras.' },
    ],
  },
  {
    title: 'Suprimentos',
    items: [
      { name: 'supplies.view', label: 'Consultar' },
      { name: 'supplies.request', label: 'Solicitar materiais' },
      { name: 'supplies.approve', label: 'Aprovar e atender solicitações' },
      { name: 'supplies.quote', label: 'Fazer cotações' },
      { name: 'supplies.order', label: 'Criar e emitir pedidos de compra' },
      { name: 'supplies.order_approve', label: 'Aprovar pedidos de compra' },
      { name: 'supplies.receive', label: 'Receber material e estornar recebimento' },
    ],
  },
  {
    title: 'Estoque',
    items: [
      { name: 'stock.view', label: 'Consultar saldos e movimentações' },
      { name: 'stock.manage', label: 'Dar saída, transferir e cadastrar depósitos' },
      { name: 'stock.adjust', label: 'Ajustar o estoque e aprovar ajustes' },
    ],
  },
  { title: 'Insumos e composições próprias', items: pair('resources') },
  { title: 'Bases de referência (SINAPI)', items: [{ name: 'references.view', label: 'Consultar' }] },
  { title: 'Empresas', items: pair('companies') },
  { title: 'Clientes', items: pair('customers') },
  { title: 'Fornecedores', items: pair('suppliers') },
  { title: 'Unidades de medida', items: pair('units') },
  { title: 'Documentos', items: pair('documents') },
  { title: 'Funcionários, cargos e setores', items: pair('employees', 'Consultar (dados pessoais)') },
  { title: 'Equipamentos', items: pair('equipment') },
  {
    title: 'RH (salários e pagamentos)',
    items: [
      { name: 'hr.view', label: 'Consultar', hint: 'Mostra salários, diárias, dados bancários e o relatório de efetivos.' },
      { name: 'hr.manage', label: 'Alterar salários e dados bancários' },
      { name: 'hr.attendance', label: 'Lançar a presença do dia', hint: 'Controle diário sem ver salários, diárias nem dados bancários (Encarregado).' },
    ],
  },
  {
    title: 'Pessoas e acesso',
    items: [
      { name: 'members.view', label: 'Ver os membros' },
      { name: 'members.invite', label: 'Convidar pessoas' },
      { name: 'members.manage', label: 'Suspender, reativar e remover membros' },
      { name: 'roles.view', label: 'Ver os papéis' },
      { name: 'roles.manage', label: 'Criar papéis e mudar os papéis das pessoas', hint: 'Dá poder sobre o acesso dos outros.' },
    ],
  },
  {
    title: 'Organização',
    items: [
      { name: 'tenant.view', label: 'Ver os dados da organização' },
      { name: 'tenant.update', label: 'Alterar os dados da organização' },
      { name: 'settings.view', label: 'Ver as configurações' },
      { name: 'settings.manage', label: 'Alterar as configurações' },
      { name: 'audit.view', label: 'Ver o histórico de auditoria' },
      { name: 'tokens.manage', label: 'Gerenciar chaves de integração' },
    ],
  },
]

export const ALL_PERMISSIONS = PERMISSION_GROUPS.flatMap((g) => g.items.map((i) => i.name))

/** O que uma permissão precisa ter junto para fazer sentido (marcar uma marca as outras). */
export function requiredBy(name: string): string[] {
  const [module = '', action = ''] = name.split('.')
  const required: string[] = []
  const view = `${module}.view`
  // hr.attendance NÃO exige hr.view: a presença do dia não mostra valores
  if (action !== 'view' && name !== 'hr.attendance' && ALL_PERMISSIONS.includes(view)) required.push(view)
  if (name === 'tenant.update') required.push('tenant.view')
  if (name === 'members.invite' || name === 'roles.manage') required.push('members.view', 'roles.view') // as telas precisam das duas listas
  return [...new Set(required)]
}

/** Marca ou desmarca mantendo a coerência: marcar leva o que é exigido; desmarcar tira o que dependia. */
export function togglePermission(selected: readonly string[], name: string, checked: boolean): string[] {
  const set = new Set(selected)
  if (checked) {
    set.add(name)
    requiredBy(name).forEach((p) => set.add(p))
  } else {
    set.delete(name)
    for (const other of [...set]) if (requiredBy(other).includes(name)) set.delete(other)
  }
  return ALL_PERMISSIONS.filter((p) => set.has(p))
}

/** Resumo legível: só os grupos em que há alguma permissão. */
export function describePermissions(permissions: readonly string[]): { title: string; labels: string[] }[] {
  const set = new Set(permissions)
  return PERMISSION_GROUPS.map((g) => ({ title: g.title, labels: g.items.filter((i) => set.has(i.name)).map((i) => i.label) })).filter(
    (g) => g.labels.length > 0,
  )
}

/** Consulta do dia a dia: igual ao papel "Membro" do servidor. */
const CONSULTATION = [
  'tenant.view', 'members.view', 'roles.view', 'settings.view', 'units.view', 'companies.view', 'customers.view', 'suppliers.view',
  'documents.view', 'equipment.view', 'projects.view', 'references.view', 'budgets.view', 'resources.view', 'contracts.view',
  'measurements.view', 'schedules.view', 'supplies.view', 'stock.view', 'diary.view',
]

/** Pontos de partida (D-P136): nada é criado sozinho; a lista é conferida na tela antes de salvar. */
export const ROLE_TEMPLATES: { id: string; name: string; description: string; permissions: string[] }[] = [
  { id: 'budgeting', name: 'Orçamentista', description: 'Consulta, mais criar e editar orçamentos.', permissions: [...CONSULTATION, 'budgets.manage'] },
  {
    id: 'engineering',
    name: 'Engenheiro de obra',
    description: 'Consulta, mais orçamentos, planejamento, medições, diário (e aprovação) e materiais. Sem RH nem Financeiro.',
    permissions: [...CONSULTATION, 'budgets.manage', 'schedules.manage', 'measurements.manage', 'diary.manage', 'diary.approve', 'supplies.request', 'supplies.approve', 'documents.manage'],
  },
  {
    id: 'foreman',
    name: 'Encarregado',
    description: 'Diário de obra, pedidos de material e presença do dia. Não vê valores.',
    permissions: ['tenant.view', 'units.view', 'equipment.view', 'documents.view', 'projects.view', 'schedules.view', 'supplies.view', 'supplies.request', 'stock.view', 'diary.view', 'diary.manage', 'hr.attendance'],
  },
  {
    id: 'finance',
    name: 'Financeiro',
    description: 'Contas a pagar e receber de todas as obras, com baixa e estorno.',
    permissions: ['tenant.view', 'units.view', 'companies.view', 'customers.view', 'suppliers.view', 'documents.view', 'documents.manage', 'projects.view', 'budgets.view', 'contracts.view', 'measurements.view', 'finance.view', 'finance.manage', 'finance.pay', 'finance.all'],
  },
  {
    id: 'hr',
    name: 'RH',
    description: 'Funcionários, salários, pagamentos, documentos e presença.',
    permissions: ['tenant.view', 'units.view', 'companies.view', 'documents.view', 'documents.manage', 'equipment.view', 'projects.view', 'employees.view', 'employees.manage', 'hr.view', 'hr.manage', 'hr.attendance'],
  },
  {
    id: 'purchasing',
    name: 'Compras',
    description: 'Consulta, mais fornecedores, cotações e pedidos de compra.',
    permissions: [...CONSULTATION, 'suppliers.manage', 'supplies.quote', 'supplies.order'],
  },
  {
    id: 'storekeeper',
    name: 'Almoxarife',
    description: 'Consulta, mais recebimento de material e movimentos de estoque.',
    permissions: [...CONSULTATION, 'supplies.receive', 'stock.manage'],
  },
]