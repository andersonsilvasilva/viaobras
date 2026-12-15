/**
 * Passo a passo guiado das telas. Cada guia casa com um endereço e tem passos que destacam um elemento da tela
 * (por seletor e, se preciso, pelo texto do elemento). Passo sem elemento encontrado aparece no centro, sem destaque.
 */

export interface TourTarget {
  selector: string
  /** Entre os elementos do seletor, o primeiro cujo texto casa. */
  text?: RegExp
}

export interface TourStep {
  title: string
  body: string
  target?: TourTarget
}

/** Evento que qualquer botão da tela dispara para abrir o guia da tela atual. */
export const OPEN_TOUR_EVENT = 'viaobras:open-tour'

/** Parte da tela da obra que está aberta (o planejamento é uma aba, sem endereço próprio). */
export type TourHint = 'planning-start' | 'planning'

export interface Tour {
  id: string
  label: string
  /** Endereços (sem barra final) em que o guia vale. */
  paths: string[]
  /** Guia de uma aba da tela de detalhe da obra (/obras/:id): vale quando a aba reconhecida é esta. */
  hint?: TourHint
  steps: TourStep[]
}

export const TOURS: Tour[] = [
  {
    id: 'obras',
    label: 'Obras',
    paths: ['/obras'],
    steps: [
      { title: 'Bem-vindo às Obras', body: 'Em poucos passos você conhece a tela. Pode fechar quando quiser e refazer depois pelo botão “?” no canto da tela.' },
      { title: 'Suas obras', body: 'Aqui ficam as obras que você pode acessar. Cada obra reúne contrato, planejamento, medições, diário e financeiro.', target: { selector: 'main h1' } },
      { title: 'Cadastrar uma obra', body: 'Comece por aqui: informe nome, cliente, responsável técnico, encarregado e endereço. O botão só fica ativo para quem pode gerenciar obras.', target: { selector: 'main button', text: /Adicionar obra/ } },
      { title: 'Situação', body: 'Separe as obras pela situação em que estão.', target: { selector: '[role="tablist"][aria-label="Situação das obras"]' } },
      { title: 'Busca e filtros', body: 'Procure por código ou nome. Os filtros ao lado separam por cliente, responsável técnico e encarregado.', target: { selector: '[aria-label="Buscar obras"]' } },
      { title: 'Indicadores', body: 'Um resumo rápido das obras, sem precisar abrir uma por uma.', target: { selector: '[aria-label="Indicadores"]' } },
      { title: 'Lista ou cards', body: 'Escolha como prefere ver as obras. Clique em uma obra para abrir o contrato, o planejamento, as medições e o diário dela.', target: { selector: 'button[aria-label="Ver em lista"]' } },
    ],
  },
  {
    id: 'orcamentos',
    label: 'Orçamentos',
    paths: ['/orcamentos'],
    steps: [
      { title: 'Bem-vindo aos Orçamentos', body: 'Veja em poucos passos como começar. Você pode refazer este guia pelo botão “?” no canto da tela.' },
      { title: 'Seus orçamentos', body: 'Aqui ficam os orçamentos da empresa, cada um com código, título, obra e situação.', target: { selector: 'main h1' } },
      { title: 'Buscar e filtrar', body: 'Encontre um orçamento pelo nome e use os filtros para separar por situação.', target: { selector: 'main input[type="search"], main input[placeholder^="Buscar"]' } },
      { title: 'Novo orçamento', body: 'Crie um orçamento escolhendo a empresa e o tipo: com base de referência (como o SINAPI) ou com as suas próprias composições.', target: { selector: 'main button', text: /^\s*(Novo|Nova|Adicionar)/ } },
      { title: 'Abrir para montar', body: 'Clique em um orçamento da lista para montar a planilha e acompanhar os custos.', target: { selector: 'main table tbody tr' } },
    ],
  },
  {
    id: 'financeiro',
    label: 'Financeiro',
    paths: ['/financeiro'],
    steps: [
      { title: 'Bem-vindo ao Financeiro', body: 'Um passeio rápido pelas abas. Para rever, use o botão “?” no canto da tela.' },
      { title: 'As abas do Financeiro', body: 'Resumo, lançamentos, contas a pagar e a receber, relatórios, conciliação e cadastros ficam nestas abas.', target: { selector: 'main [role="tablist"]' } },
      { title: 'Resumo', body: 'Saldos, o que vence e o fluxo de caixa em uma tela só.', target: { selector: 'main [role="tab"]', text: /^Resumo/ } },
      { title: 'A pagar', body: 'O que a empresa deve, por vencimento e por obra.', target: { selector: 'main [role="tab"]', text: /^A pagar/ } },
      { title: 'A receber', body: 'O que a empresa tem a receber dos clientes.', target: { selector: 'main [role="tab"]', text: /^A receber/ } },
      { title: 'Contas e categorias', body: 'Antes de lançar, confira as contas bancárias e as categorias. As categorias mais comuns já vêm cadastradas.', target: { selector: 'main [role="tab"]', text: /^Contas e categorias/ } },
    ],
  },
  {
    id: 'diario',
    label: 'Diário de Obras',
    paths: ['/diario-de-obras'],
    steps: [
      { title: 'Bem-vindo ao Diário de Obras', body: 'Veja como funciona o relatório diário (RDO). Para rever, use o botão “?” no canto da tela.' },
      { title: 'Relatório diário', body: 'Cada obra tem um relatório por dia: clima, equipe, atividades, materiais, ocorrências e fotos.', target: { selector: 'main h1' } },
      { title: 'Novo RDO', body: 'Crie o relatório do dia escolhendo a obra e a data.', target: { selector: 'main button', text: /Novo RDO/ } },
      { title: 'Abrir um RDO', body: 'Clique em um relatório da lista para preencher as seções e acompanhar a situação dele.', target: { selector: 'main table tbody tr, main ul li' } },
    ],
  },
  {
    id: 'rh-admissao',
    label: 'Admissão',
    paths: ['/rh/admissao'],
    steps: [
      { title: 'Bem-vindo à Admissão', body: 'Aqui você acompanha admissões, documentação e demissões do pessoal. Para rever, use o botão “?” no canto da tela.' },
      { title: 'Quem está na lista', body: 'Escolha quais pessoas aparecem na lista pela situação do vínculo.', target: { selector: 'main button[aria-pressed]' } },
      { title: 'Buscar por nome', body: 'Digite o nome para encontrar a pessoa mais rápido.', target: { selector: 'main input[aria-label="Buscar por nome"]' } },
      { title: 'Editar a admissão', body: 'Use o lápis de cada linha para abrir e atualizar os dados de admissão daquela pessoa.', target: { selector: 'main button[aria-label^="Editar admissão"]' } },
    ],
  },
  {
    id: 'rh-pagamentos',
    label: 'Pagamentos',
    paths: ['/rh/pagamentos'],
    steps: [
      { title: 'Bem-vindo aos Pagamentos', body: 'Folha, vales e adiantamentos do pessoal. Para rever, use o botão “?” no canto da tela.' },
      { title: 'Novo pagamento', body: 'Comece por aqui para lançar um pagamento. O botão só aparece para quem pode gerenciar o RH.', target: { selector: 'main a', text: /Novo pagamento/ } },
      { title: 'Duas visões', body: 'Veja a lista de pagamentos ou o total por mão de obra.', target: { selector: 'main [role="tablist"]' } },
      { title: 'Tipo e situação', body: 'Filtre por tipo de pagamento e por situação para achar o que procura.', target: { selector: 'main select[aria-label="Tipo"]' } },
      { title: 'Ações do pagamento', body: 'Em cada linha você pode ver o pagamento, finalizar, cancelar ou excluir um cancelado, conforme a situação dele.', target: { selector: 'main button[aria-label="Finalizar o pagamento"], main button[aria-label^="Ver "]' } },
    ],
  },
  {
    id: 'rh-documentos',
    label: 'Documentos do RH',
    paths: ['/rh/documentos'],
    steps: [
      { title: 'Bem-vindo aos Documentos', body: 'Pastas de documentos do RH, com a validade de cada arquivo. Para rever, use o botão “?” no canto da tela.' },
      { title: 'Nova pasta', body: 'Crie uma pasta, por exemplo uma por pessoa, para guardar os documentos dela.', target: { selector: 'main button', text: /Nova pasta/ } },
      { title: 'Filtrar por nome', body: 'Encontre uma pasta pelo nome.', target: { selector: 'main input[aria-label="Filtrar por nome"]' } },
      { title: 'Situação da documentação', body: 'Separe as pastas pela situação da documentação, como a que está com validade vencendo.', target: { selector: 'main select[aria-label="Documentação"]' } },
      { title: 'Ações da pasta', body: 'Em cada pasta você pode renomear, fazer uma cópia, baixar os arquivos ou excluir.', target: { selector: 'main button[aria-label^="Renomear"]' } },
    ],
  },
  {
    id: 'rh-efetivos',
    label: 'Relatório de efetivos',
    paths: ['/rh/efetivos'],
    steps: [
      { title: 'Bem-vindo ao Relatório de efetivos', body: 'Diárias, horas e valores calculados a partir dos diários de obra enviados ou aprovados. Para rever, use o botão “?” no canto da tela.' },
      { title: 'Período', body: 'Escolha o período do relatório nas datas “De” e “Até”.', target: { selector: 'main input[type="date"]' } },
      { title: 'Buscar', body: 'Procure pelo nome da pessoa ou da obra.', target: { selector: 'main input[placeholder="Nome da pessoa ou obra"]' } },
      { title: 'Exportar', body: 'Baixe o relatório para abrir em planilha.', target: { selector: 'main button', text: /Exportar/ } },
      { title: 'Visões do relatório', body: 'Veja por mão de obra, pelo controle diário, por obra ou pelo ponto.', target: { selector: 'main [role="tablist"]' } },
      { title: 'Dias de cada pessoa', body: 'Na visão por mão de obra, o botão de cada linha mostra os dias trabalhados e permite baixar o relatório da pessoa.', target: { selector: 'main button[aria-label^="Ver dias de"]' } },
    ],
  },
  {
    id: 'planejamento-inicio',
    label: 'Planejamento (criação)',
    paths: [],
    hint: 'planning-start',
    steps: [
      { title: 'Planejamento da obra', body: 'Aqui você monta o cronograma da obra: etapas, atividades, prazos e dependências. Escolha como começar. Para rever este guia, use o botão “?” no canto da tela.' },
      { title: 'Com inteligência artificial', body: 'Descreva a obra em poucas linhas e a IA sugere etapas, atividades, durações e dependências. Você revisa e desmarca o que não quiser antes de criar. Disponível a partir do plano Pro.', target: { selector: '[data-tour="planning-start"] button', text: /Inteligência artificial/ } },
      { title: 'Do orçamento aprovado', body: 'As etapas e os itens do orçamento aprovado viram etapas e atividades, já com quantidade e unidade. Depois é só ajustar prazos e ligações.', target: { selector: '[data-tour="planning-start"] button', text: /Do orçamento aprovado/ } },
      { title: 'Importar planilha', body: 'Se você já tem o cronograma em planilha, use o modelo do ViaObras. Há uma pré-visualização antes de gravar.', target: { selector: '[data-tour="planning-start"] button', text: /Importar planilha/ } },
      { title: 'Criar do zero', body: 'Começa vazio: você inclui etapas, atividades e marcos um a um. Qualquer que seja a escolha, tudo pode ser editado depois.', target: { selector: '[data-tour="planning-start"] button', text: /Criar do zero/ } },
    ],
  },
  {
    id: 'planejamento',
    label: 'Planejamento',
    paths: [],
    hint: 'planning',
    steps: [
      { title: 'O planejamento da obra', body: 'À esquerda a tabela de atividades, à direita o gráfico de Gantt. Vamos pelo essencial. Para rever, use o botão “Como funciona?” ou o “?” no canto da tela.' },
      { title: 'Indicadores', body: 'Custo, valor final, início e término do cronograma, percentual executado, atividades, caminho crítico e atrasadas, sempre calculados do que está na tela.', target: { selector: '[data-tour="planning-kpis"]' } },
      { title: 'Incluir atividade', body: 'Atividade é o serviço que tem duração, como “Concretagem do radier”. Só aparece para quem pode editar o planejamento.', target: { selector: 'main button', text: /^\s*Atividade\s*$/ } },
      { title: 'Etapas e marcos', body: 'Etapa agrupa atividades (como “Fundação”) e mostra o período delas. Marco é uma data importante, sem duração, como “Entrega das chaves”.', target: { selector: 'main button', text: /^\s*Etapa\s*$/ } },
      { title: 'Tabela de atividades', body: 'À esquerda fica a tabela e à direita o gráfico. Dê dois cliques numa célula da tabela para editar nome, início ou duração; os ícones de cada linha incluem recursos e subatividades.', target: { selector: '.viaobras-gantt' } },
      { title: 'Barras do Gantt', body: 'Arraste uma barra para mudar a data. Arraste a ponta dela para mudar a duração. O cronograma inteiro é recalculado na hora.', target: { selector: '.viaobras-gantt .wx-bar' } },
      { title: 'Dependências', body: 'Passe o mouse sobre uma barra: aparecem bolinhas nas pontas. Arraste de uma bolinha até outra atividade para dizer que uma só começa depois da outra terminar.', target: { selector: '.viaobras-gantt .wx-bar' } },
      { title: 'Caminho crítico', body: 'Destaca em vermelho as atividades que, se atrasarem, atrasam a obra inteira.', target: { selector: 'main button', text: /Caminho crítico/ } },
      { title: 'Linha de base', body: 'Congela o cronograma de hoje (até 10 versões). Depois use “Comparar com” para ver quanto cada atividade se desviou.', target: { selector: 'main button', text: /Criar linha de base/ } },
      { title: 'BDI e desconto', body: 'Definem o acréscimo e o desconto aplicados ao custo para chegar ao valor final do planejamento.', target: { selector: 'main button', text: /^\s*BDI/ } },
      { title: 'Recursos e custos', body: 'Ligue esta chave para ver o material, a mão de obra e o equipamento de cada atividade, com os custos.', target: { selector: 'main label', text: /Visualizar recursos/ } },
      { title: 'Exportar', body: 'Baixe o planejamento em planilha ou PDF para compartilhar com a equipe ou o cliente.', target: { selector: 'main button', text: /Exportar/ } },
      { title: 'Colunas e zoom', body: 'Escolha as colunas da tabela e mude o zoom do Gantt (dia, semana ou mês) para enxergar a obra do jeito que preferir.', target: { selector: 'button[aria-label="Configurações de visualização"]' } },
    ],
  },
]

const trim = (path: string) => (path.length > 1 ? path.replace(/\/+$/, '') : path)

/** Tela de detalhe de uma obra (/obras/:id), onde as abas não mudam o endereço. */
export const isProjectDetail = (pathname: string): boolean => /^\/obras\/[^/]+$/.test(trim(pathname))

/**
 * Qual parte do planejamento está na tela: a aba "Planejamento" selecionada e, nela, a escolha do formato de criação
 * (obra sem planejamento) ou o cronograma. Sem um dos dois (carregando, outra aba) não há guia.
 */
export function detectHint(selectedTab: string | null, hasStartPanel: boolean, hasToolbar: boolean): TourHint | null {
  if (!selectedTab || !/^\s*Planejamento/.test(selectedTab)) return null
  if (hasStartPanel) return 'planning-start'
  return hasToolbar ? 'planning' : null
}

/**
 * Guia da tela atual: o endereço é igual ou é uma aba dele (/financeiro/pagar). Na tela de uma obra, só há guia
 * para a aba do planejamento (`hint`). Demais telas de detalhe não têm guia.
 */
export function tourFor(pathname: string, hint: TourHint | null = null): Tour | null {
  const path = trim(pathname)
  if (isProjectDetail(path)) return hint ? (TOURS.find((t) => t.hint === hint) ?? null) : null
  return TOURS.find((t) => t.paths.some((p) => path === p || (t.id === 'financeiro' && path.startsWith(`${p}/`)))) ?? null
}

/** Primeiro elemento (na ordem da tela) cujo texto casa; sem `text`, o primeiro. -1 se nenhum. */
export function pickIndex(texts: string[], text?: RegExp): number {
  if (!text) return texts.length > 0 ? 0 : -1
  return texts.findIndex((t) => text.test(t))
}

const key = (userId: string, tourId: string) => `viaobras:tour:${userId}:${tourId}`

export function tourSeen(storage: Pick<Storage, 'getItem'>, userId: string, tourId: string): boolean {
  try {
    return storage.getItem(key(userId, tourId)) !== null
  } catch {
    return true // sem armazenamento, não insiste
  }
}

export function markTourSeen(storage: Pick<Storage, 'setItem'>, userId: string, tourId: string, outcome: 'done' | 'skipped'): void {
  try {
    storage.setItem(key(userId, tourId), outcome)
  } catch {
    // armazenamento indisponível: o guia pode aparecer de novo
  }
}

/** Posição do balão: abaixo do elemento se couber, senão acima, senão no centro; sempre dentro da tela. */
export function placePopover(
  rect: { top: number; left: number; width: number; height: number } | null,
  pop: { width: number; height: number },
  view: { width: number; height: number },
  gap = 12,
): { top: number; left: number } {
  const margin = 12
  const clamp = (v: number, min: number, max: number) => Math.max(min, Math.min(v, max))
  if (!rect) return { top: Math.max(margin, (view.height - pop.height) / 2), left: Math.max(margin, (view.width - pop.width) / 2) }

  const left = clamp(rect.left + rect.width / 2 - pop.width / 2, margin, Math.max(margin, view.width - pop.width - margin))
  const below = rect.top + rect.height + gap
  if (below + pop.height <= view.height - margin) return { top: below, left }
  const above = rect.top - gap - pop.height
  if (above >= margin) return { top: above, left }
  return { top: clamp(view.height - pop.height - margin, margin, view.height), left }
}
