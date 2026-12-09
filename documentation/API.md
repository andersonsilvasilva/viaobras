# API.md

Base: `/api/v1` · JSON · UTF-8. Todas as rotas são versionadas.

## Convenções

| Item | Regra |
|---|---|
| Versionamento | Prefixo `/api/v1`; mudanças incompatíveis → `/api/v2` |
| Autenticação | Sanctum (cookie SPA ou token Bearer) — *a implementar* |
| Tenant | **Nunca** informado pelo cliente; vem do contexto autenticado |
| Correlação | Header `X-Request-Id` (aceito se `^[A-Za-z0-9\-_]{8,64}$`, senão gerado); sempre devolvido |
| Datas | ISO 8601 UTC |
| Valores monetários | string/decimal com 2 casas na serialização (a definir com o módulo financeiro) |
| Paginação | a definir (`page`, `per_page`, metadados) |

## Formato padrão de erro

```json
{
  "error": {
    "code": "validation_failed",
    "message": "Os dados informados são inválidos.",
    "details": { "email": ["Obrigatório."] },
    "request_id": "64ab0f9e-f096-4a78-b405-81241b633a58"
  }
}
```

`details` só existe em validação (422). Em 5xx com `APP_DEBUG=true` há `debug`; **nunca** em produção.

| HTTP | `code` |
|---|---|
| 400 | `bad_request` |
| 401 | `unauthenticated` |
| 403 | `forbidden` |
| 404 | `not_found` (inclui "pertence a outro tenant") |
| 405 | `method_not_allowed` |
| 409 | `conflict` |
| 403 | `tenant_required` (sem tenant ativo / token sem `tenant_id` em rota de negócio) · `tenant_forbidden` (sem vínculo ativo) · `tenant_suspended` · `tenant_fixed` (token não troca de tenant) · `account_blocked` · `stateful_required` · `privilege_escalation` |
| 409 | `last_admin` · `already_member` · `membership_suspended` · `invitation_pending` · `role_in_use` · `system_role_immutable` · `invalid_membership_state` |
| 410 | `invitation_invalid` · `invitation_expired` |
| 409 | `tenant_mismatch` (se o `X-Tenant-Hint` for aprovado: tenant exibido ≠ tenant da sessão; **sem efeito colateral**) |
| 419 | `session_expired` |
| 422 | `validation_failed` |
| 429 | `too_many_requests` |
| 500 | `server_error` |
| 503 | `service_unavailable` |

## Endpoints atuais

### `GET /api/v1/health` — liveness
Sem dependências. `200`:
```json
{ "status": "ok", "service": "viaobras-api", "version": "v1", "time": "2026-11-12T17:09:04+00:00" }
```

### `GET /api/v1/health/ready` — readiness
Verifica MySQL e Redis. `200` se tudo OK, **`503`** se algum falhar:
```json
{ "status": "degraded", "checks": { "database": "fail", "redis": "fail" }, "time": "..." }
```

### `GET /sanctum/csrf-cookie`
Fornecido pelo Sanctum para o fluxo SPA.

## Endpoints previstos (não implementados)

**Fase 1: implementada** (tabela abaixo). Rotas `auth/*` e `session/tenant` aceitam usuário autenticado **sem** tenant ativo (inclusive token sem `tenant_id`); **todas as demais** (grupo `tenant.required`) exigem tenant ativo validado. `X-Tenant` nunca é lido como autoridade; `X-Tenant-Hint` é só comparado (`409 tenant_mismatch`). Detalhes: [AUTENTICACAO.md](AUTENTICACAO.md).

| Método e rota | Permissão | Descrição |
|---|---|---|
| `POST /auth/login` | pública (SPA, throttle 5/min) | Login por sessão; 1 vínculo ativo ⇒ seleciona o tenant |
| `POST /auth/forgot-password` · `POST /auth/reset-password` | pública (throttle 3/min) | Recuperação; resposta igual exista ou não a conta |
| `POST /auth/logout` · `GET /auth/me` · `GET /auth/tenants` · `POST /auth/logout-others` | autenticado | Sessão/token; vínculos ativos; encerrar outras sessões |
| `POST /session/tenant` | autenticado (sessão) | Seleção/troca explícita do tenant (audita `tenant.selected`) |
| `POST /invitations/accept` | pública (throttle) | Aceite de convite (o token do e-mail é a credencial) |
| `GET /tenant` | `tenant.view` | Tenant ativo e papéis do usuário |
| `GET /tenant/settings` · `PUT /tenant/settings/{key}` | `settings.view` · `settings.manage` | Configurações do tenant (dado de negócio de exemplo) |
| `GET /tokens` · `POST /tokens` · `DELETE /tokens/{id}` | `tokens.manage` | Tokens de API do tenant ativo. Corpo: `name`, `expires_in_days` (1–90, obrigatório) e `abilities` (obrigatórias, sem curinga, sem gestão de acesso) |
| `GET /members` | `members.view` | Membros e papéis |
| `GET /members/{id}/projects` | `members.view` | Obras do membro e nível, só as que quem consulta também pode ver (`all`: quem gerencia obras vê todas) |
| `POST /members/{id}/suspend` · `…/reactivate` · `DELETE /members/{id}` | `members.manage` | Ciclo de vida do vínculo (último admin protegido; nunca sobre a própria conta; sobre um administrador, só outro administrador) |
| `POST /members/{id}/roles` · `DELETE /members/{id}/roles/{roleId}` | `roles.manage` | Atribuir/retirar papel (nunca os próprios; dar **ou retirar** exige possuir as permissões do papel) |
| `GET /roles` · `GET /roles/{id}` · `GET /permissions` | `roles.view` | Papéis do tenant e catálogo global |
| `POST /roles` · `PUT /roles/{id}` · `DELETE /roles/{id}` | `roles.manage` | Papéis do tenant (os de sistema são imutáveis) |
| `GET /invitations` | `members.view` | Convites do tenant |
| `POST /invitations` · `DELETE /invitations/{id}` | `members.invite` | Criar (o token só vai por e-mail) / revogar |
| `GET /audit-logs` | `audit.view` | Trilha do tenant ativo (somente leitura; filtros `event`, `entity_type`, `user_id`) |

**Fases seguintes:** empresas, clientes, fornecedores, obras, orçamentos (versões, itens, composições, aprovação), contratos, medições, financeiro, compras, estoque, documentos. Cada módulo documenta seus recursos aqui ao ser implementado.

## Fase 2 — Cadastros (implementado)

Todas as rotas exigem sessão/token **com tenant ativo** (`tenant.required`) e a permissão indicada. Detalhes e regras: [FASE2_MODELO.md](FASE2_MODELO.md) §Etapa 4.

| Recurso | Rotas | Permissão |
|---|---|---|
| Unidades | `GET/POST /units`, `PUT /units/{id}` | `units.view` / `units.manage` |
| Empresas | `GET/POST /companies`, `GET/PUT/DELETE /companies/{uuid}` | `companies.view` / `companies.manage` |
| Filiais | `GET/POST /companies/{uuid}/branches`, `GET/PUT/DELETE /branches/{id}` | `companies.*` |
| Clientes / Fornecedores | `GET/POST /customers`, `GET/PUT/DELETE /customers/{uuid}` (idem `/suppliers`) | `customers.*` / `suppliers.*` |
| Endereços / Contatos | `GET/POST /{companies\|branches\|customers\|suppliers}/{owner}/{addresses\|contacts}`, `PUT/DELETE …/{id}` | do módulo do dono |
| Categorias de documento | `GET/POST /document-categories`, `PUT /document-categories/{id}` | `documents.view` / `documents.manage` |
| Documentos | `GET/POST /documents`, `GET/PUT /documents/{uuid}`, `POST /documents/{uuid}/versions`, `POST /documents/{uuid}/versions/{n}/url`, `POST/DELETE /documents/{uuid}/links[/{id}]`, `PUT /documents/{uuid}/permissions` | `documents.view` + acesso por documento |

Listagens: `?q=` (busca; números também no documento), `?status=`, `?per_page=` (máx. 100); resposta `{data, meta}`. Documentos: upload multipart (`file`, tipo verificado pelo conteúdo: PDF, PNG, JPEG, WebP, DOCX, XLSX; limite `DOCUMENTS_MAX_KB`). O download é por **URL assinada** (5 min) em `/files/documents/…`; a chave de armazenamento nunca é exposta.

## Fase 3 — Equipes e Obras (implementado)

Todas as rotas em `tenant.required`; entidades por uuid (funcionários, equipamentos, obras), catálogos e detalhes por id. Mesmo formato de lista (`{data, meta}`, `?q=`, `?per_page=`) e de erro. Regra de negócio violada → **422 `domain_rule`**; CHECK violado que escape da validação → **422 `constraint_violation`**; duplicidade → 409 `duplicate`; em uso → 409 `in_use`.

| Recurso | Rotas | Permissão |
|---|---|---|
| Cargos / Setores | `GET/POST /job-titles`, `PUT/DELETE /job-titles/{id}`; idem `/departments` | `employees.view` / `employees.manage` |
| Funcionários | `GET/POST /employees`, `GET/PUT/DELETE /employees/{uuid}` (filtros `company_uuid`, `job_title_id`, `department_id`, `labor_type`, `contract_type`, `status`) | `employees.view` / `employees.manage` |
| Certificações | `GET/POST /employees/{uuid}/certifications`, `PUT/DELETE …/{id}` (`document_uuid` opcional) | idem |
| Grupos de recursos | `GET/POST /resource-groups`, `PUT/DELETE /resource-groups/{id}` (só `equipment` nesta fase; 2 níveis) | `equipment.view` / `equipment.manage` |
| Equipamentos | `GET/POST /equipment`, `GET/PUT/DELETE /equipment/{uuid}` (filtros `company_uuid`, `group_id`, `unit_id`, `ownership`, `status`) | `equipment.view` / `equipment.manage` |
| Obras | `GET/POST /projects` (`code` vazio ⇒ automático `OB-NNN/AAAA`, sequência por ano da data de início), `GET /projects/next-code?start_date=`, `GET/PUT/DELETE /projects/{uuid}` (filtros `status`, `company_uuid`, `customer_uuid`) | `projects.view` + nível na obra; criar/excluir `projects.manage` |
| Status da obra | `POST /projects/{uuid}/status` `{status, reason?}`, `GET …/status-history` | nível `edit` / `view` |
| Endereço, fases, equipe | `GET/POST /projects/{uuid}/addresses`, `PUT/DELETE …/{id}`; `POST /projects/{uuid}/phases`, `PUT/DELETE …/{id}`; `POST /projects/{uuid}/members`, `PUT/DELETE …/{id}` | leitura `view`, escrita `edit` |
| Acesso por obra | `GET/POST /projects/{uuid}/access` `{user_uuid, access_level}`, `DELETE …/access/{userUuid}` | nível `manage` |
| Documentos | `POST /documents/{uuid}/links` aceita `linkable_type` `employee`, `equipment`, `project` (chave = uuid) | além do documento: `employees.view` / `equipment.view` / nível `edit` na obra |

**Regras de visibilidade:**
- **Obras (D-P24):** quem tem `projects.manage` vê todas. Os demais veem só as obras liberadas, e o nível (`view` < `edit` < `manage`) limita a ação. Obra sem acesso → **404**.
- **Tokens (D-29):** sem `projects.manage` no token, vale o acesso por obra até para o admin.
- **Nível na resposta:** cada obra traz `access_level`, o nível de quem consulta, para o frontend habilitar ações.
- **CPF (D-P21):** CPF do funcionário completo só com `employees.manage`; os demais recebem `***.982.247-**`.
- **Status da obra (D-P27):** não é aceito no `PUT`. As transições permitidas estão em `Project::TRANSITIONS`.

## Fase 4A — Referências técnicas (implementado)

Dados **globais e somente leitura** (D-P29), iguais para todos os tenants. As rotas ficam em `tenant.required` e exigem `references.view`. Não há rota de escrita: as bases entram só pelo comando `viaobras:references:import` (D-P30).

| Rota | Retorno |
|---|---|
| `GET /references/datasets` | Bases ativas: fonte, competência, UF, localidade, regime de encargos e contagens. Filtros `state`, `charges_regime`, `include_superseded=1` |
| `GET /references/datasets/{id}/resources` | Insumos paginados: `q` (código por prefixo ou palavras da descrição) e `kind` (`material`, `labor`, `equipment`, `service`, `none`). Cada insumo traz preço e origem do preço publicados |
| `GET /references/datasets/{id}/resources/{code}` | Insumo e a base de origem |
| `GET /references/datasets/{id}/compositions` | Composições paginadas: `q`, `class_code` |
| `GET /references/datasets/{id}/compositions/{code}` | Composição com decomposição de custos, classe, tipo, agrupador e itens: insumo **ou** composição filha, coeficiente com 7 casas, preço unitário, custo e origem |

Base em importação ou com falha → 404. Base substituída continua consultável pelo `id`, para manter rastreáveis os orçamentos antigos.

## Fase 4B — Orçamentos (implementado)

As rotas ficam em `tenant.required`, com as permissões `budgets.view`, `budgets.manage` e `budgets.approve`. Num orçamento de obra vale também o **acesso por obra** (D-P24): ver e aprovar exigem nível `view` na obra; editar exige `edit`. Orçamento invisível → 404. Cada orçamento traz `abilities: {edit, approve}`, para o frontend habilitar as ações.

| Rota | Uso |
|---|---|
| `GET/POST /budgets`; `GET/PUT/DELETE /budgets/{uuid}` | Orçamento. Na criação: `company_uuid`, `code`, `title`, `mode` (`customer`/`manual`/`reference`), `reference_dataset_id` (UF e regime vêm da base), `project_uuid`, `customer_uuid`. Orçamento com versão aprovada não é excluído (409 `budget_approved`) |
| `GET /budgets/{uuid}/versions/{n}` | Versão completa: totais, etapas, itens, BDI, indiretos |
| `PUT /budgets/{uuid}/versions/{n}` | `label`, `discount_percent` (desconto global) |
| `POST /budgets/{uuid}/versions` | Nova versão, copiada da corrente aprovada ou rejeitada |
| `POST/PUT/DELETE …/versions/{n}/groups[/{id}]` | Etapas (até 4 níveis) |
| `POST …/items`; `POST …/items/reference`; `PUT/DELETE …/items/{id}` | Item manual; item de referência (`reference_dataset_id`, `type` composition/resource, `code`, `group_id`, `quantity`); ao alterar o preço, um item oficial passa a `custom` |
| `GET …/items/{id}/composition` | Composição copiada (itens diretos) e insumos finais |
| `PUT …/bdi` | `scope` global/group/item, `method` informed (`percent`) ou tcu (`components` ac, s, r, g, df, l, i); `remove: true` remove |
| `POST/PUT/DELETE …/indirect-costs[/{id}]` | Custos indiretos: `fixed` (`amount`) ou `percent_of_direct` (`percent`) |
| `GET …/abc?type=services\|resources` | Curva ABC |
| `POST /budgets/{uuid}/workflow/{submit\|withdraw\|approve\|reject\|reopen}` | Fluxo da versão corrente. `reject` exige `comment`. Aprovar recalcula, bloqueia e grava o `totals_hash` |
| `GET /budgets/{uuid}/history` | Histórico de status e decisões (com o `totals_hash`) |

Edição só em **rascunho**; versão em revisão, rejeitada ou aprovada → 422 `domain_rule`. Transição inválida → 422 `invalid_transition`. Enviar sem itens → 422 `empty_budget`.

## Fase 7B — Cotações e pedidos de compra (desenvolvido, aguardando aprovação)

Todas em `tenant.required` + `supplies.view`; o que cada pessoa pode fazer depende da permissão, da situação e do acesso à obra (`abilities` na resposta). Valores e preços em texto exato.

| Método e rota | O que faz | Permissão da ação |
|---|---|---|
| `GET /quotations`, `GET /quotations/{uuid}` | lista e detalhe (matriz de preços por item e fornecedor, menor preço, totais, pedidos gerados) | `supplies.view` |
| `POST /quotations` (`request_uuid`) | abre cotação de solicitação aprovada (vira *Em cotação*) | `supplies.quote` |
| `PUT /quotations/{uuid}/suppliers` | grava a proposta de um fornecedor (`supplier_uuid`, `prices[]`, prazo, pagamento) | `supplies.quote` |
| `DELETE /quotations/{uuid}/suppliers/{supplierUuid}` | remove a proposta | `supplies.quote` |
| `POST /quotations/{uuid}/cancel` (`reason`) | cancela e devolve a solicitação a *Aprovada* | `supplies.quote` |
| `POST /quotations/{uuid}/order` (`choices[]` item → fornecedor) | gera um pedido em rascunho por fornecedor e encerra a cotação | `supplies.order` |
| `GET /purchase-orders`, `GET /purchase-orders/summary`, `GET /purchase-orders/{uuid}` | lista, indicadores (inclui `two_level_limit`) e detalhe | `supplies.view` |
| `POST /purchase-orders` | pedido direto, sem cotação (um fornecedor, todos os itens aprovados) | `supplies.order` |
| `PUT` / `DELETE /purchase-orders/{uuid}` | edita (preços, prazo, pagamento, observações) ou exclui o rascunho nunca enviado | `supplies.order` |
| `POST /purchase-orders/{uuid}/workflow/{action}` | `submit`, `approve`, `send_back`, `reject`, `issue`, `cancel` | `submit/issue/cancel`: `supplies.order`; `approve/send_back/reject`: `supplies.order_approve` |
| `POST /purchase-orders/{uuid}/title` (`due_date`, `category_uuid`) | lança a conta a pagar do pedido no Financeiro (uma vez) | `supplies.order` + `finance.manage` |

Anexos do pedido: `linkable_type = purchase_order` em `/documents`. Detalhe da solicitação passa a trazer `purchasing` (cotações, pedidos e o que a pessoa pode iniciar).

## Fase 7C — Recebimento e estoque (desenvolvido, aguardando aprovação)

Recebimentos: `tenant.required` + `supplies.view`. Estoque: `tenant.required` + `stock.view`. O que cada pessoa pode fazer depende da permissão e do acesso à obra do pedido ou do depósito (`abilities`). Quantidades e custos em texto exato. Saldo nunca fica negativo (422 `domain_rule`).

| Método e rota | O que faz | Permissão da ação |
|---|---|---|
| `POST /purchase-orders/{uuid}/receipts` (`received_on`, `invoice_number`, `warehouse_uuid`, `lines[]` com `order_item_id`, `quantity`, `condition` = `ok`/`damaged`/`rejected`, `resource_uuid`) | registra recebimento (total ou em partes) de pedido emitido; entra no estoque o material do catálogo; recusado não entra nem conta; acima do pedido → 422 | `supplies.receive` + obra |
| `GET /receipts`, `GET /receipts/{uuid}` | lista e detalhe do recebimento | `supplies.view` |
| `POST /receipts/{uuid}/cancel` (`reason`) | estorna o recebimento (só se o material ainda estiver no saldo); pedido e solicitação voltam | `supplies.receive` + obra |
| `GET /warehouses`, `POST /warehouses`, `PUT /warehouses/{uuid}` | depósitos (o da obra nasce no primeiro recebimento; extras são da empresa; inativa em vez de excluir) | `stock.view` / `stock.manage` |
| `GET /stock/balances`, `GET /stock/movements`, `GET /stock/summary` | saldos (filtros `warehouse_uuid`, `project_uuid`, `q`, `below_minimum`), movimentações e números do menu | `stock.view` |
| `PUT /stock/items/{uuid}` (`min_stock`) | estoque mínimo | `stock.manage` |
| `POST /stock/issues` | saída para a obra (`withdrawn_by` obrigatório) | `stock.manage` |
| `POST /stock/transfers` | transferência entre depósitos da mesma empresa | `stock.manage` |
| `GET /stock/adjustments`, `POST /stock/adjustments` | ajuste por diferença (`delta`) ou contagem (`counted_quantity`), sempre com `notes`; perda, avaria ou diferença negativa ficam *pending* | `stock.manage` |
| `POST /stock/adjustments/{uuid}/decide` (`approve`, `note`) | aprova (movimenta) ou recusa; quem pediu pode aprovar (sinalizado) | `stock.adjust` |

Pedido ganha `partially_received` e `received`, `items[].quantity_received` e `receipts[]`. Quando todos os pedidos vivos da solicitação são recebidos por inteiro, ela vira *Atendida*; estorno a devolve a *Com pedido*. Anexos do recebimento: `linkable_type = goods_receipt` em `/documents`.

## Visão geral (implementado)

`GET /api/v1/overview` (sessão + organização ativa). Só números do que o sistema registra. Cada bloco segue a permissão e o acesso por obra do próprio módulo; sem a permissão, o bloco vem `null`.

| Bloco | Permissão | Conteúdo |
|---|---|---|
| `projects` | `projects.view` ou `projects.manage` | totais, em andamento, concluídas, em atraso, por situação e até 8 obras em aberto (atrasadas primeiro) |
| `schedule` | `schedules.view` | atividades vencidas (término planejado passado e menos de 100%) |
| `budgets` | `budgets.view` | total, em revisão, aprovados e soma do preço final das versões aprovadas |
| `contracts` | `contracts.view` | quantidade e valor dos contratos ativos, por cliente e fornecedor |
| `supplies` | `supplies.view` | solicitações pendentes, atrasadas, urgentes e aguardando a minha aprovação |
| `measurements` | `measurements.view` | enviadas, aguardando a minha aprovação e (com `finance.manage`) aprovadas fora do Financeiro |
| `finance` | `finance.view` | contas a pagar e a receber (em aberto, vencidas, 7 dias) e saldo (só para quem vê todas as obras) |
| `diaries` | `diary.view` | RDOs em rascunho, enviados, aguardando a minha aprovação e obras em andamento sem o RDO de hoje |

Obra em atraso: situação "Em atraso" ou previsão de término vencida. "Hoje" é a data no fuso da organização.

## Fase 8A — Financeiro (implementado)

Todas as rotas exigem sessão, organização ativa e `finance.view`. `{direction}` = `payables` ou `receivables`. Valores como texto. Regras e decisões em [FASE8_MODELO.md](FASE8_MODELO.md).

| Rota | Permissão extra | Uso |
|---|---|---|
| `GET /api/v1/finance/summary` | — | totais; saldo e fluxo de caixa só para quem vê todas as obras |
| `GET /api/v1/finance/options` | — | listas dos formulários |
| `GET /api/v1/finance/accounts` · `GET .../categories` | — | contas (com saldo) e categorias |
| `POST` e `PUT .../accounts[/{uuid}]` · `.../categories[/{uuid}]` | `finance.manage` | cadastro |
| `GET /api/v1/finance/{direction}` | — | filtros `q`, `status` (`unsettled`, `overdue`, `open`, `partial`, `paid`, `canceled`), `from`, `to`, `project_uuid` |
| `POST /api/v1/finance/{direction}` | `finance.manage` | `amount` é o total, dividido em `installments` |
| `GET` e `PUT .../{direction}/{uuid}` | `finance.manage` no `PUT` | detalhe e edição |
| `POST .../{direction}/{uuid}/cancel` | `finance.manage` | `reason` obrigatório |
| `POST .../{direction}/{uuid}/settlements` | `finance.pay` | `account_uuid`, `amount`, `interest`, `penalty`, `discount`, `occurred_on`, `method` |
| `GET /api/v1/finance/transactions` | vê todas as obras | extrato |
| `POST /api/v1/finance/transactions/{uuid}/reversal` | `finance.pay` | estorno com `reason` |

## Fase 5B — Medições (implementado)

Sessão, organização ativa, `measurements.view` e acesso à obra do contrato. Regras em [FASE5_MODELO.md](FASE5_MODELO.md) §11.

| Rota | Permissão extra | Uso |
|---|---|---|
| `GET /api/v1/contracts/{uuid}/measurements` | — | lista; `meta` com valor do contrato, medido e saldo |
| `POST /api/v1/contracts/{uuid}/measurements` | `measurements.manage` | `period_start`, `period_end`, `notes` |
| `GET /api/v1/measurements/{uuid}` | — | boletim, histórico e o que a pessoa pode fazer |
| `PUT /api/v1/measurements/{uuid}` · `.../items` | `measurements.manage` | cabeçalho; `items: [{contract_item_id, quantity}]` substitui o rascunho |
| `POST /api/v1/measurements/{uuid}/workflow/{action}` | `manage` (`submit`, `reopen`, `cancel`) ou `approve` (`approve`, `reject`) | `reason` obrigatório em `reject` e `cancel` |
| `POST /api/v1/measurements/{uuid}/title` | `finance.manage` | `due_date`, `category_uuid` |

## Plataforma — Organizações (implementado)

Só o administrador da plataforma, por sessão. Modelo em [ONBOARDING_MODELO.md](ONBOARDING_MODELO.md).

| Método e rota | O que faz |
|---|---|
| `GET /platform/organizations` | organizações (plano, uso, convite pendente) e a tabela de planos |
| `POST /platform/organizations` | cria (`name`, `admin_email`, `plan`, `max_users`, `max_active_projects`) e convida |
| `PUT /platform/organizations/{uuid}/plan` | altera o plano |
| `POST /platform/organizations/{uuid}/admin-invitation` | reenvia o convite (`email`), só se não houver usuário |

Limites do plano respondem 422 `plan_limit_users` ou `plan_limit_projects`.
