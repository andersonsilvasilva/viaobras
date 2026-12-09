# ROADMAP.md

> Ordem proposta; **cada fase exige aprovação expressa** antes de iniciar ([AGENTS.md](AGENTS.md)). A numeração é a mesma de [DB_MIGRATION_PLAN.md](DB_MIGRATION_PLAN.md).

| Fase | Entrega | Estado |
|---|---|---|
| **0 — Fundação** | API Laravel, SPA React, infraestrutura, CI, documentação, identidade visual, protótipo navegável | ✅ |
| **0.5 — Modelo de dados** | Modelagem completa ([DATABASE.md](DATABASE.md)) | ✅ proposta entregue |
| **1 — Identidade, tenancy e acesso** | 15 tabelas ([FASE1_MODELO.md](FASE1_MODELO.md)); autenticação Sanctum (SPA + token por tenant); seleção e troca de tenant; Spatie Teams sem papéis globais; auditoria de acesso; testes de isolamento. **Decisões D-P01 aprovada.** | ✅ **Implementada** (15 migrations, autenticação, tenancy, Spatie Teams, convites, provisionamento, auditoria; 180 + 14 testes). **Homologada** (CI verde em MySQL 8.0/8.4) — [FASE1_RELATORIO.md](FASE1_RELATORIO.md) |
| **2 — Cadastros** | Unidades, empresas, filiais, clientes, fornecedores, contatos/endereços, documentos (disco privado + URL assinada; S3 por configuração) | ✅ **Implementada** (18 tabelas, API, permissões, auditoria; 286 testes; CI verde 8.0/8.4) — **Homologada** ([FASE2_RELATORIO.md](FASE2_RELATORIO.md)) |
| **3 — Equipes e Obras** | Funcionários, equipamentos, obras, membros, fases, acesso por obra | ✅ **Implementada** (13 tabelas, acesso por obra, API com 46 rotas, auditoria; 364 testes; CI verde 8.0/8.4) — **Homologada** em 2026-11-16 ([FASE3_RELATORIO.md](FASE3_RELATORIO.md)); banco `obraflow` migrado (47) e papéis da HighTech alinhados ([FASE3_MODELO.md](FASE3_MODELO.md)) |
| **Telas (Fases 1–3)** | Login, organização, moldura no padrão de layout, cadastros das Fases 2 e 3, obras | ✅ **Homologada** em 2026-11-17 ([TELAS_PLANO.md](TELAS_PLANO.md)) |
| **4 — Referências e Orçamentos (prioritário)** | Bases técnicas (SINAPI/SUDECAP) importadas com rastreio; versões, composições, BDI, encargos, Curva ABC, aprovação, importações. **Só após D-P02 e D-P03** | ✅ **Homologada** em 2026-11-17: 4A (referências SINAPI), 4B (orçamentos: versões, BDI, encargos, Curva ABC, aprovação) e 4C (catálogo de insumos com 4.443 insumos copiados da base SINAPI). O banco `obraflow` está migrado (70). Composições próprias (D-P42) ficam adiadas ([FASE4_MODELO.md](FASE4_MODELO.md), [FASE4C_MODELO.md](FASE4C_MODELO.md)) |
| **4D — Relatório do orçamento** | PDF (Chrome headless), XLSX e DOCX premium: capa, resumo, sintético, analítico, BDI, curva ABC, fechamento | ✅ **Homologada** em 2026-11-18 (A-56) — [FASE4D_MODELO.md](FASE4D_MODELO.md) |
| **5 — Contratos e Medições** | Contratos, aditivos, medições com aprovação | 🟡 **Em andamento** — modelo aprovado (D-P44…D-P56); **5A (Contratos) homologada** em 2026-11-17; 5B (Medições) publicada em 2026-12-03 — [FASE5_MODELO.md](FASE5_MODELO.md) |
| **6 — Planejamento e Diário** | Cronograma, dependências, linha de base, diário de obras, ponto, alocações | 🟡 **Em andamento** — modelo aprovado (D-P65…D-P76); **6A (Cronograma) homologada** em 2026-11-17; **6B (Recursos e orçamento sintético) homologada** em 2026-11-23; **6C (RDO) homologada** em 2026-12-03 — [FASE6_MODELO.md](FASE6_MODELO.md) |
| **7 — Estoque e Compras** | Solicitação → Cotação → Pedido → Recebimento; movimentações de estoque | 🟡 **Antecipada** em 2026-11-25 (A-62) — **7A (solicitações e aprovação) homologada** em 2026-11-25 (A-64) — [FASE7A_MODELO.md](FASE7A_MODELO.md) — **7B (cotações e pedidos) homologada em 2026-12-09** — **7C (recebimento e estoque) desenvolvida em 2026-12-09, aguardando aprovação:** [FASE7C_MODELO.md](FASE7C_MODELO.md) — [FASE7B_MODELO.md](FASE7B_MODELO.md) |
| **8 — Financeiro** | Títulos, movimentações, conciliação, fluxo de caixa | 🟡 8A publicada em 2026-12-03 ([FASE8_MODELO.md](FASE8_MODELO.md)). Conciliação e anexos ficam para a 8B |
| **9 — IA assistiva** | Orçamento inteligente com revisão humana, trilha e limites de uso | ⏸️ **Adiada** pelo responsável em 2026-12-03; retirada do menu |
| **10 — Plataforma** | Planos, assinaturas, cobrança, MFA, notificações, observabilidade, administração de plataforma, hardening de produção | 🟡 Entrada de cliente e limites do plano publicados em 2026-12-04 ([ONBOARDING_MODELO.md](ONBOARDING_MODELO.md)); o restante ⏳ |

## Visão geral com dados reais (2026-12-03)

A tela deixou de usar números de demonstração e mostra só o que o sistema registra (`GET /api/v1/overview`, ver [API.md](API.md)). Os itens ainda sem tela (Planejamento, Medições, Compras, Estoque, Financeiro, Documentos, Relatórios) saíram do menu e continuam neste roteiro. Cada módulo novo acrescenta o próprio bloco à Visão geral. O Financeiro (8A) já acrescentou o seu bloco.

## Decisões pendentes de negócio

| ID | Estado | Quando |
|---|---|---|
| D-P01 tenant ativo | **Aprovada** (híbrido) | — |
| D-P02 BDI e custos indiretos | Adiada (recomendação mantida; fórmula e incidência do desconto **não** aprovadas) | Início da Fase 4 |
| D-P03 encargos sociais | Adiada (`with_relief`/`without_relief`/`not_applicable`; sem cálculo próprio no MVP) | Início da Fase 4 |
| D-P04…D-P10 | Em aberto ([DB_DECISIONS.md](DB_DECISIONS.md)) | Conforme a fase |

## Pendências transversais

TLS/CSP/backup; rate limiting; relatórios/exportações; internacionalização; retenção e particionamento de auditoria (D-P06); política LGPD (D-P07).
