# DESIGN_SYSTEM.md

Identidade oficial: **azul-safira** (decisão A-01). Fonte única dos tokens: [`viaobras-web/src/index.css`](../viaobras-web/src/index.css). Componentes **nunca** usam hexadecimal — apenas tokens semânticos (`bg-primary`, `text-muted-foreground`…).

## 1. Paleta oficial

| Token de marca | Hex | Papel |
|---|---|---|
| `--brand-sapphire` | `#0052D4` | Principal: botões primários, links, ícones/estados ativos, seleção |
| `--brand-sapphire-hover` | `#0042AB` | Hover do principal |
| `--brand-deep` | `#0A2E66` | Contraste, textos sobre azul-suave |
| `--brand-soft` | `#EAF1FF` | Destaques, fundos de seleção/hover |
| `--brand-graphite` | `#333333` | Texto e **sidebar** |
| `--brand-gray` | `#F3F4F6` | Fundo da aplicação |
| `--brand-white` | `#FFFFFF` | Cartões/superfícies |
| `--brand-success` | `#00A859` | **Somente** estados positivos/confirmações |

Regras: sem laranja de destaque; sem gradientes excessivos; verde só para sucesso; cartões brancos com detalhes azuis; gráficos em tons de azul + complementares.

## 2. Tokens semânticos

`background, foreground, card, card-foreground, popover, primary, primary-hover, primary-foreground, primary-soft, primary-deep, secondary, muted, muted-foreground, accent, border, input, ring, success(+soft), warning(+soft), destructive(+soft), chart-1…5, sidebar-*`, além de `--radius`, `--shadow-card`, `--shadow-overlay`, `--sidebar-width`, `--sidebar-width-collapsed`, `--topbar-height`.

Para trocar a identidade basta editar os `--brand-*`.

**Contraste (calculado pela fórmula WCAG 2.x):**

| Par (texto / fundo) | Razão | AA texto (4,5) |
|---|---|---|
| Branco / `#0052D4` (botão primário) | 6,65 | ✅ |
| Branco / `#0042AB` (hover) | 8,87 | ✅ |
| `#0052D4` / branco e / `#F3F4F6` (links) | 6,65 · 6,04 | ✅ |
| `#333333` / `#F3F4F6` (texto) | 11,48 | ✅ |
| `#5B6270` / branco · cinza (texto secundário) | 6,13 · 5,57 | ✅ |
| `#0A2E66` / `#EAF1FF` | 11,61 | ✅ |
| `#D5D9E2` / `#333333` (sidebar) | 8,94 | ✅ |
| `#C53030` / `#FDEAEA` (erro) | 4,72 | ✅ |
| `#0B7A4F` (`success-strong`) / `#E6F6EF` | 4,81 | ✅ |
| `#8A5A00` (`warning-strong`) / `#FDF3E0` | 5,38 | ✅ |
| `#00A859` (verde oficial) / branco | 3,11 | ❌ texto · ✅ ícones/preenchimentos (≥ 3:1) |
| `#00A859` / `#E6F6EF` | 2,79 | ❌ **não usar para texto** |

Por isso o verde oficial `#00A859` é usado apenas em preenchimentos e ícones; **texto** de sucesso/aviso usa os tons derivados `success-strong`/`warning-strong`. O botão `success` com texto branco (3,24) não deve ser usado para texto pequeno.

## 3. Tipografia

Geist Variable (sans). Títulos de página `text-2xl font-semibold`; seções `text-sm font-semibold`; corpo `text-sm`; dados numéricos com `tabular-nums`; rótulos auxiliares `text-xs text-muted-foreground`.

## 4. Espaçamento e forma

Escala Tailwind (4 px). Painéis `p-4`; barras de filtro `p-3`; raio `0.5rem`; sombra sutil `shadow-card` em cartões; sombra de overlay só em modais/toasts. Densidade alta em tabelas (`py-2.5`).

## 5. Componentes

| Grupo | Componentes | Local |
|---|---|---|
| Layout | `AppLayout`, `Sidebar`, `Topbar`, `Breadcrumb`, `PageHeader`, `Tabs` | `app/layouts`, `components/layout` |
| Indicadores | `StatCard`, `MetricCard`, `StatusBadge`, `ProgressIndicator`, `DemoBanner` | `components/data-display/indicators.tsx` |
| Formulários | `FormField`, `TextInput`, `SelectInput`, `TextArea`, `SearchInput`, `CurrencyInput` | `components/forms/fields.tsx` |
| Tabelas | `DataTable` (ordenação, paginação), `TablePagination`, `TableToolbar`, `Panel` | `components/data-display/DataTable.tsx` |
| Feedback | `Alert`, `Modal` (centro/lateral), `ConfirmDialog`, `Toast`, `EmptyState`, `LoadingState`, `ErrorState`, `ModuleInPreparation`, `ErrorBoundary`, `QueryBoundary` | `components/feedback`, `app/providers/ToastProvider` |
| Base shadcn | `Button` | `components/ui` |
| Orçamentos | `CostComposition` (painel lateral), editor de grupos/itens, ABC, gráficos | `features/budgets` |

### Pendentes do PROMPT 002 §5
`DatePicker` (usa `<input type="date">` nativo), `DropdownMenu` e `Pagination` como componente isolado (paginação existe em `TablePagination`), `TableFilters`/`TableActions` dedicados (filtros via `TableToolbar`+`FormField`), `BudgetSummary`/`BudgetGroup`/`BudgetActivity`/`ResourceTable`/`ABCCurve`/`BudgetCharts` como componentes isolados (hoje compostos dentro das páginas). Foram adiados para não criar abstrações sem uso repetido.

### Padrão de layout das telas

O **padrão de layout e apresentação** (moldura, sidebar, listagens, formulários, modais e configurações) definido pelo responsável em 2026-11-16 está em [SCREEN_REFERENCES.md](SCREEN_REFERENCES.md) §"Padrão de layout e apresentação" e é normativo. Cores e tokens continuam os deste documento.

## 6. Estados

Toda tela de dados trata **carregando** (`LoadingState`), **vazio** (`EmptyState`), **erro** (`ErrorState` com retry) e **sucesso** (toast). Módulos não desenvolvidos mostram `ModuleInPreparation`, sem simular funcionalidade. Dados fictícios são sinalizados por `DemoBanner`.

## 7. Responsividade

Desktop-first. `lg+`: sidebar fixa (recolhível, preferência em `localStorage` com *try/catch*). `<lg`: sidebar vira gaveta (botão no Topbar). Seletores de empresa/obra aparecem em `lg`/`xl`. Tabelas rolam horizontalmente (`overflow-x-auto`, `min-w-max`) sem espremer colunas. Formulários passam de 2 colunas para 1.

## 8. Acessibilidade

Link "Ir para o conteúdo"; `nav` com `aria-label`; foco visível global (`:focus-visible`); `FormField` liga `label`/erro/dica via `htmlFor`, `aria-invalid`, `aria-describedby`; `Modal` sobre `<dialog>` (foco preso, ESC); `Tabs` com `role=tab` e setas; tabelas com `caption` (sr-only), `scope="col"` e `aria-sort`; `role="progressbar"`, `role="status"/"alert"`; ícones decorativos `aria-hidden`; gráficos com `role="img"` e `aria-label`. **Pendência:** alternativa tabular dos gráficos e teste com leitor de tela.

## Logomarca (2026-11-17)

Arquivos enviados pelo responsável. Os originais ficam em `documentation/marca/`; as cópias usadas pelo sistema ficam em `viaobras-web/public/brand/`:

| Arquivo no sistema | Original | Uso |
|---|---|---|
| `favicon.png` (70×67) | `Favicon ViaObras.png` | ícone da aba do navegador |
| `logo-simbolo.png` (217×185) | `logo ViaObras.png` | símbolo (capacete + prédios): menu lateral e ícone no celular (`apple-touch-icon`) |
| `logo-completa.png` (477×109, transparente) | `logo ViaObras_transparente.png` | símbolo + "ViaObras": tela de login |
| `logo-completa-grande.png` (790×217) | `logo ViaObras_gde.png` | impressão e relatórios |

- O símbolo tem azul-marinho, azul-safira e amarelo (capacete). Sobre o menu grafite, ele fica num fundo claro (`--card`) arredondado, porque o azul-marinho não tem contraste direto sobre o grafite.
- O amarelo do capacete é da marca. Na interface, a cor de destaque continua sendo o azul-safira (sem laranja nem amarelo nos componentes).

## Tema claro e escuro (A-67, 2026-11-25)

- **Opções:** Claro (padrão, mesmo com o aparelho no escuro), Escuro e Automático. A escolha fica no navegador (`viaobras:theme`).
- **Como funciona:** a classe `.dark` no `<html>` redefine os tokens semânticos em `src/index.css`. Componentes continuam usando só tokens; as utilidades `dark:` seguem essa classe, não o aparelho. `public/theme-init.js` aplica o tema antes da primeira pintura.
- **Azul no escuro:** mais claro, para ter contraste como link; o texto sobre o botão azul fica escuro.
- **Texto em azul-marinho:** usar `text-secondary-foreground` (no claro é o azul-marinho). `--primary-deep` é preenchimento.
- **Logomarca:** usar o componente `BrandLogo` (no escuro, a versão negativa). Os arquivos não têm transparência: o símbolo precisa de fundo branco (`--brand-white`).
- **Contraste:** `src/lib/theme.test.ts` confere os pares principais de texto e fundo nos dois temas (WCAG AA). Cor nova entra nos dois blocos.
- **Fora:** a página inicial, a de planos (estilos próprios) e os relatórios em PDF, XLSX e DOCX.

## Links (2026-12-09)

Todo link de texto (número, nome, "voltar") usa a classe `link-text` (azul, sublinhado, mais grosso ao passar o mouse): o usuário precisa perceber que pode clicar e seguir para a próxima informação. Botões (`buttonVariants`), itens do menu e linhas inteiras clicáveis têm estilo próprio. Um teste (`components/links.test.ts`) barra link de texto sem essa classe.
