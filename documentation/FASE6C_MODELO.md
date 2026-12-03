# FASE 6C — RDO (DIÁRIO DE OBRA): PROPOSTA DETALHADA

> **Aprovado em 2026-12-03** (D-P139 a D-P150 conforme a recomendação — A-71). Andamento em §11.
>
> **Base:**
> - modelo da Fase 6 ([FASE6_MODELO.md](FASE6_MODELO.md) §3.3, D-P74 a D-P76, já aprovadas);
> - ligação com Suprimentos (D-P111, [FASE7A_MODELO.md](FASE7A_MODELO.md));
> - tela do Brickup ([SCREEN_REFERENCES.md](SCREEN_REFERENCES.md), "RDO — Diário de Obra");
> - o que já existe: cronograma e histórico de avanço (6A), horários e calendário da obra, equipe da obra, equipamentos, solicitações de materiais (7A) e documentos privados.

## 1. Objetivo

Registrar o que aconteceu em cada dia da obra, aprovar o registro e levar o que foi executado ao avanço do cronograma.

### Fora da 6C

Exportação em PDF (há página para impressão), uso sem internet, assinatura do RDO, estoque, notas fiscais e envio por e-mail.

## 2. Fluxo

```
Rascunho ──enviar──▶ Enviado ──aprovar──▶ Aprovado (não muda mais)
   ▲                    │
   └──────devolver──────┘
```

| De → para | Quem | Motivo |
|---|---|---|
| rascunho → enviado | `diary.manage` | — |
| enviado → rascunho (devolver) | `diary.approve` | **obrigatório** |
| enviado → aprovado | `diary.approve` | — |
| rascunho nunca enviado → excluído | `diary.manage` | — |

Só o rascunho é editável. Quem lançou pode aprovar, se tiver a permissão (D-P74); a tela marca "aprovado por quem lançou".

## 3. Tabelas (8 novas + 2 ajustes)

| # | Tabela | Colunas principais | Regras |
|---|---|---|---|
| 1 | `construction_diaries` | `uuid`, `project_id`, `number`, `diary_date`, `weather_morning/afternoon/night`, `workable_morning/afternoon/night`, `productive_hours` (JSON), `status` (`draft`, `submitted`, `approved`), `author_id`, `submitted_at`, `approved_by`, `approved_at`, `notes` | um por obra e data; número único por obra; exclusão lógica |
| 2 | `diary_labor` | `diary_id`, `employee_id` **ou** `job_title_id` + `headcount`, `hours` | exatamente um dos dois (CHECK) |
| 3 | `diary_equipment` | `diary_id`, `equipment_id` **ou** `description`, `hours_used` | |
| 4 | `diary_activities` | `diary_id`, `task_id`, `description` (cópia), `status` (`executed`, `paralyzed`), `mode` (`quantity`, `percent`), `quantity`, `percent`, `applied_percent`, `reason` | motivo obrigatório se paralisada |
| 5 | `diary_materials` | `diary_id`, `movement` (`received`, `used`), `resource_id` ou `description`, `unit_code`, `quantity`, `supplier_id`, `purchase_request_item_id` | descrição e unidade copiadas (D-08) |
| 6 | `diary_occurrences` | `diary_id`, `kind` (`occurrence`, `comment`), `description`, `impact` | |
| 7 | `diary_visits` | `diary_id`, `visitor_name`, `organization`, `purpose`, `arrived_at`, `left_at` | só o necessário (LGPD) |
| 8 | `construction_diary_history` | `diary_id`, `from_status`, `to_status`, `changed_by`, `reason`, `changed_at` | só inclusão |
| ± | `schedule_progress_history` | FK de `diary_id` (a coluna já existe) | |
| ± | `document_links` | aceita `construction_diary` | fotos |

Todas com `tenant_id`, FKs compostas e `RESTRICT`, sem cascata. A tabela 8 é nova em relação ao modelo da Fase 6: sem ela, o motivo da devolução não ficaria registrado.

## 4. Decisões aprovadas

| ID | Decisão | Recomendação |
|---|---|---|
| **D-P139** | **Datas aceitas** | Hoje ou datas passadas, no fuso da organização. **Data futura é recusada.** Obra concluída ou cancelada não recebe RDO novo, nem envio ou aprovação |
| **D-P140** | **Numeração** | Sequência por obra (Nº 1, 2, 3…), dada na criação e nunca reaproveitada. Um RDO retroativo recebe o próximo número, então a ordem dos números pode diferir da ordem das datas |
| **D-P141** | **Quem edita o rascunho** | Qualquer pessoa com `diary.manage` e acesso de edição à obra, porque o diário é preenchido a várias mãos. A auditoria registra quem fez cada mudança |
| **D-P142** | **Avanço por atividade** | O valor lançado é **o executado no dia**, não o acumulado. Em **%**, soma direto. Em **quantidade**, converte pela quantidade da atividade (só se ela tiver quantidade). Passando de 100%, a aprovação **limita a 100% e avisa**. Preenche o início real, se vazio, e o término real ao chegar a 100%. Etapas não recebem lançamento |
| **D-P143** | **Correção depois de aprovado** | O RDO aprovado não muda (D-P74). Erro de avanço se corrige pelo avanço manual no cronograma; erro de registro, por um comentário num RDO posterior. A tela pede confirmação antes de aprovar, com o resumo do que vai somar ao cronograma |
| **D-P144** | **Excluir atividade do cronograma citada em RDO** | Atividade com avanço continua não podendo ser excluída (regra da 6A). Sem avanço, a exclusão só **solta a ligação**; a descrição fica no RDO |
| **D-P145** | **Mão de obra e equipamentos** | Funcionários **da equipe da obra** naquela data, ou cargo com quantidade. Equipamentos da empresa da obra ou digitados. Botão **"Copiar do último RDO"** para repetir mão de obra e equipamentos |
| **D-P146** | **Dados que aparecem no RDO** | Quem tem `diary.view` vê os **nomes** de funcionários e equipamentos lançados, mesmo sem acesso aos cadastros. Nenhum outro dado do cadastro aparece. Visitante: nome, empresa, motivo e horários, sem documento |
| **D-P147** | **Material recebido × solicitação** (D-P111) | Pode apontar um item de solicitação **aprovada ou atendida da mesma obra**. Só registra a ligação: não atende a solicitação nem movimenta estoque |
| **D-P148** | **Envio de fotos** | Rotas próprias do RDO, liberadas por `diary.manage`, **sem exigir permissão de Documentos**. As fotos ficam em disco privado, com visibilidade restrita, e aparecem pelo RDO conforme o acesso à obra. Quem tem `documents.manage` também as vê em Documentos |
| **D-P149** | **Tamanho das fotos** | **Reduzir no navegador** antes do envio (lado maior até 1.920 px) e **até 30 fotos por RDO**. Foto de celular tem vários MB e todas entram no backup. A redução também descarta a localização gravada na foto. O arquivo original não é guardado. Muda o risco registrado na Fase 6, que deixava a compressão para depois |
| **D-P150** | **Menu "Diário de Obras"** | O item do menu, hoje sem tela, vira a lista dos RDOs das obras que a pessoa pode ver, com os pendentes de aprovação em destaque. Dentro da obra, nova aba **RDO** |

## 5. Permissões (3 novas: 40 → 43)

| Permissão | Uso | Acesso à obra exigido (D-P24) |
|---|---|---|
| `diary.view` | ver RDOs e fotos | ver a obra |
| `diary.manage` | criar, editar, enviar, excluir rascunho, fotos | nível `edit` |
| `diary.approve` | aprovar e devolver | nível `edit` |

- Organizações novas: `admin` recebe as três; `member` recebe só `diary.view`.
- Organizações existentes só mudam com autorização expressa.
- As três precisam aparecer na tela Membros e permissões.

## 6. Segurança e auditoria

- O tenant vem do contexto autenticado. Obra, funcionário, equipamento, atividade, fornecedor, item de solicitação e foto são validados no mesmo tenant e, quando for o caso, na mesma obra.
- Outro tenant ou obra sem acesso → 404.
- Aprovação numa transação com bloqueio do RDO e do cronograma, para o avanço não ser somado duas vezes.
- Auditoria: criação, edição e exclusão (`registry.*`) e cada mudança de situação (`diary.*`).

## 7. Telas

- **Obra → aba RDO:** navegação por data (‹ ›) e lista dos RDOs. Num dia sem RDO, botão para criar.
- **RDO do dia:**
  - cabeçalho com obra, endereço, responsável técnico, encarregado, início e prazo, Nº e situação;
  - blocos Clima, Mão de obra, Equipamento, Horas produtivas (preenchidas pelo horário da obra), Atividades executadas, Atividades paralisadas, Materiais, Ocorrências, Comentários, Visitas e Fotos;
  - botões Enviar, Aprovar e Devolver conforme a pessoa e a situação;
  - histórico.
- **Impressão:** página própria, com fotos e espaço para assinaturas.
- **Menu Diário de Obras:** lista com filtros por obra, situação e período.
- **Indicadores:** "RDOs criados" e "Atividades atrasadas" na aba Geral e nos cartões das obras deixam de mostrar "em breve"; o menu ⋮ da obra passa a abrir o RDO.
- Pensado para o **celular**, que é onde o RDO costuma ser preenchido.

## 8. Etapas

1. **Banco e regras:** migrations, modelos, numeração, fluxo, avanço do cronograma e testes.
2. **API:** blocos do RDO, fotos, filtros e indicadores; testes de permissão e de isolamento.
3. **Telas:** aba, RDO do dia, lista, impressão e indicadores; conferência no navegador, em computador e celular.
4. **Testes completos, CI, banco local** (com autorização) e **homologação da 6C**.

## 9. Banco e publicação

- **Banco local `viaobras`** (precisa de autorização): 10 migrations (8 tabelas e 2 ajustes) e, se autorizado, as 3 permissões e os papéis da HighTech. Nenhum RDO é inserido.
- **VPS:** nada é publicado sem pedido expresso. Antes de publicar as fotos, conferir o espaço em disco e o tamanho do backup.

## 10. Riscos

- **Fotos:** o armazenamento e o backup crescem a cada dia. D-P149 reduz o volume; o espaço precisa ser acompanhado.
- **Aprovação sem volta:** um avanço aprovado por engano exige correção manual (D-P143).
- **Internet no canteiro:** sem conexão não se preenche o RDO. O uso sem internet fica fora.
- **Tamanho da parte:** é a maior desde a 6A, com muitos blocos de tela.

## 11. Andamento

### Etapa 1 — banco e regras (2026-12-03)

- **Migrations** `2026_12_03_720001` a `720010`: as 8 tabelas e os 2 ajustes do §3.
- **Serviços** (`Modules/Diary`): `ConstructionDiaryService` (criar, alterar, excluir rascunho e copiar do último RDO) e `ConstructionDiaryWorkflow` (enviar, devolver, aprovar, prévia do avanço, histórico e auditoria `diary.status_changed`). **Quem** pode executar cada ação (permissão e acesso à obra) entra na etapa 2.
- **Além do §3:** mão de obra e equipamentos guardam o **nome copiado** (`description`), para um RDO aprovado não mudar quando o cadastro mudar.
- **Quantidade:** quando a soma das quantidades aprovadas completa a prevista, a atividade fecha em 100%, sem resto de arredondamento.
- **Mudanças em módulos prontos:** excluir atividade ou planejamento solta a ligação dos RDOs (D-P144); alterar os itens de uma solicitação solta a ligação do material recebido.
- **Testes:** `Feature/Diary/ConstructionDiaryTest`. Suíte da API: 594 testes. A aprovação simultânea é protegida por trava, mas **não** há teste com duas aprovações ao mesmo tempo.
- **Banco local `viaobras`:** as 10 migrations **não** foram aplicadas (aguardam autorização).

### Etapa 2 — API e permissões (2026-12-03)

- **Permissões:** `diary.view`, `diary.manage` e `diary.approve` no catálogo (43). O `member` de organizações novas recebe `diary.view`.
- **Quem pode:** classe única `DiaryAccess` (permissão + acesso à obra).
- **Rotas** em `/api/v1/diaries`: lista (`project_uuid`, `status`, `from`, `to`), `summary`, `options?project_uuid=&date=` (listas do formulário), ver (com cabeçalho da obra e RDO anterior/seguinte), criar, alterar, excluir, `copy-previous`, `progress-preview`, `workflow/{action}` e `photos` (listar, enviar, abrir, remover).
- **Indicadores:** `diaries_count` e `late_tasks` na resposta das obras, cada um só para quem tem a permissão do módulo.
- **Definido na implementação:**
  - remover foto desfaz o vínculo e **arquiva** o documento; o arquivo continua armazenado, como nos demais documentos;
  - foto de RDO não pode ganhar versão nem ser desvinculada pelas rotas de Documentos;
  - fornecedor do material recebido precisa ser da empresa da obra;
  - ligar material do catálogo exige `resources.view` e ligar item de solicitação exige `supplies.view`; o que já está no RDO pode ser reenviado sem elas.
- **Tela Membros:** grupo "Diário de obra (RDO)"; o ponto de partida "Engenharia de obra" passou a incluir preencher o RDO.
- **Testes:** `Feature/Diary/DiaryApiTest`. Suíte da API 605/605; frontend 141/141.
- **Banco local `viaobras`:** migrations e permissões **não** instaladas (aguardam autorização).

### Etapa 3 — telas (2026-12-03)

- **Telas** (`viaobras-web/src/features/diary`): aba **RDO** da obra (navegação por dia, resumo e lista), RDO do dia (rascunho editável; enviado e aprovado só para leitura; fotos, histórico e ações), folha de **impressão** própria (`/diario-de-obras/{uuid}/impressao`, com assinaturas), menu **Diário de Obras** com filtros e aviso de pendências, e os indicadores "RDOs criados" e "Atividades atrasadas" nas obras.
- **Definido na implementação:**
  - o "Salvar rascunho" envia **só o que mudou**, para não apagar o bloco que outra pessoa lançou; se duas pessoas mudarem o **mesmo** bloco, vale a última gravação;
  - enviar e aprovar ficam travados com alteração não salva, e sair da tela pede confirmação;
  - lançamento de atividade excluída do planejamento aparece no rascunho com aviso e é retirado se o bloco de atividades for salvo de novo;
  - a impressão é sempre clara; salvar em PDF é o do próprio navegador.
- **Produção (corrigido e publicado em 2026-12-03, só o nginx):** o nginx não encaminhava `/files/` à API, e o link de download de arquivos devolvia a página do app. Vale para anexos de documentos e para as fotos do RDO. Validado com `nginx -t` na VPS; depois disso, um anexo real baixou pelo link assinado (200, tamanho igual ao gravado) e o link adulterado foi recusado. Cópia anterior em `/opt/viaobras/backup/pre-nginx-files-20261203-144009/`. O restante da 6C **não** foi publicado.
- **Testes:** `features/diary/diary.test.ts`; frontend 152/152, `tsc` e build sem erro. Percurso no navegador (banco `viaobras_testing`, dados "DEMO"): criar, preencher, foto (4000×3000 gravada em 1920×1440), enviar, devolver, aprovar com o avanço no cronograma, copiar do último, excluir rascunho, impressão em PDF, largura de celular e tema escuro. **Não** testado no navegador: usuário com permissões parciais (coberto na API) e foto tirada em um celular de verdade.
- **Banco local `viaobras`:** em 2026-12-03, com cópia antes, as 10 migrations e as 3 permissões foram instaladas (papéis da HighTech atualizados). Substitui o aviso das etapas 1 e 2.

### Etapa 4 — verificação (2026-12-03, concluída)

- Ajustes pedidos na homologação: rótulos fixos nos campos do rascunho; barra de salvar na cor da marca (`components/feedback/SaveBar.tsx`).
- Corrigido: excluir um rascunho com alteração não salva pedia "Sair sem salvar?" depois de excluir.
- Suíte da API 605/605; frontend 152/152, `tsc`, build e Pint sem erro.
- **Commit:** `60949e1`, igual ao que foi publicado. **Homologada** pelo responsável em 2026-12-03, no celular, em produção: cadastro, foto e impressão. **Publicado em produção** em 2026-12-03, a pedido do responsável (antes da homologação e do commit): 10 migrations, 3 permissões e papéis da HighTech; cópia anterior em `/opt/viaobras/backup/pre-6c-20261203-152303/` e imagens `:pre-6c`.
- **Limite de envio (2026-12-03):** a imagem da API usava o padrão do PHP (2 MB por arquivo, 8 MB por requisição), abaixo dos 20 MB que o app aceita em documentos. `viaobras-api/docker/php/uploads.ini` passa a 22 MB e 25 MB (o nginx do app e o da VPS já aceitavam 25 MB). Publicado em produção no mesmo dia (commit `278fec8`); retorno: imagem `viaobras-api:pre-uploads`. Conferidos os limites no PHP do servidor; **não** testado o envio de um arquivo grande por um usuário.
- **CI:** ficou vermelho de 2026-11-18 a 2026-12-03 (o Chrome do runner abortava sem `CHROME_NO_SANDBOX`; depois, o `composer audit` apontou falhas no Laravel e no Symfony). Corrigido; verde em `c0bb11f`. A correção das bibliotecas ainda não foi publicada.
