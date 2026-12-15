# Dashboard avançado (Pro) e assinaturas

> **Situação:** parte B (dashboard) aprovada e publicada em 2026-12-14. Parte A (assinaturas): etapa 1 (assinatura, cobrança e baixa manual) desenvolvida em 2026-12-15, ainda sem commit e sem publicação; etapas 2 (Mercado Pago) e 3 (atraso, somente consulta e "Minha assinatura") não iniciadas.

## Parte A — Assinaturas (controle, emissão e baixa)

### O que faz
- **Plataforma → Assinaturas** (só o administrador da plataforma): por cliente, plano, ciclo (mensal ou anual), valor contratado, dia de vencimento, situação e cobranças.
- **Emissão:** a cobrança é gerada sozinha antes do vencimento, com opção de gerar à mão. Implantação de R$ 1.199 como cobrança única no plano mensal; isenta no anual.
- **Envio:** e-mail com a cobrança e o meio de pagamento; lembrete no atraso.
- **Baixa:** automática pelo aviso do provedor de pagamento; manual com data, valor e forma, para o que vier por fora. Estorno da baixa e cancelamento com motivo, tudo auditado.
- **Cliente:** tela "Minha assinatura" (só o administrador da organização) com plano, cobranças e segunda via.
- **Atraso:** aviso no sistema a partir do vencimento; após o prazo de tolerância, a organização fica somente para consulta; o pagamento libera. Nada é apagado.

### Decisões
| # | Decisão | Recomendação |
|---|---|---|
| AS-01 | Como cobrar | **Decidido pelo responsável (2026-12-14): Mercado Pago, por token, como no Zeloo.net.** PIX (QR e copia e cola) e, para cartão, link de pagamento hospedado no Mercado Pago; baixa manual também disponível |
| AS-02 | Tolerância antes de ficar somente consulta | 10 dias |
| AS-03 | Valor | Congelado na assinatura; mudar a tabela não altera quem já contratou |
| AS-04 | Organizações atuais (HighTech) | Sem assinatura: nunca são cobradas nem bloqueadas |
| AS-05 | Nota fiscal de serviço | Fora desta etapa |
| AS-06 | Período de teste grátis | Fora desta etapa |

### Técnica
- Tabelas de plataforma (base: fase 10 de [DATABASE.md](DATABASE.md)): `subscriptions`, `invoices`, `payments`. Os planos continuam em `config/viaobras.php`.
- Produção não executa o agendador hoje: incluir o serviço do agendador no Docker.
- **Token:** informado pelo responsável numa tela da Plataforma, guardado cifrado, exibido mascarado, fora da auditoria e do repositório. O mesmo para o segredo do aviso (webhook). Sem dados de cartão no sistema.
- **Referência:** `D:\dev\Zeloo.net` (`src/lib/mercadopago/mercadopago-client.ts`, `app/api/webhooks/mercadopago/route.ts`, `src/modules/platform/billing/`). Reescrito em PHP, sem dependência nova (cliente HTTP do Laravel).
- **Diferenças em relação à cobrança de plataforma do Zeloo:** (1) enviar o endereço de aviso em cada cobrança; (2) recusar aviso sem assinatura válida, inclusive antes de o segredo ser cadastrado; (3) chave de idempotência fixa por cobrança e tentativa, para não duplicar; (4) antes de dar baixa, consultar o pagamento e conferir situação, valor e referência; (5) rotina diária que confere as cobranças pendentes, caso o aviso não chegue; (6) cancelar a cobrança não apaga o registro.
- **A confirmar na documentação do Mercado Pago antes de programar:** validade do PIX (e como gerar de novo depois de vencido) e campos do link de cartão.
- **Etapa 1 pronta (local):** tabelas `subscriptions`, `subscription_invoices`, `subscription_payments` (ligadas por `organization_id`, nada é apagado); tela Plataforma → Assinaturas; emissão automática diária (`viaobras:subscriptions:issue`, 10 dias antes do vencimento, nunca duplica) e botão "Emitir próxima cobrança"; baixa manual parcial ou total, estorno e cancelamento com motivo, tudo auditado (`billing.*`); serviço `scheduler` no `docker-compose.yml` (a validar no servidor antes de publicar). Sem e-mail ao cliente nesta etapa (vem com o Mercado Pago).
- **Etapa 2 desenvolvida (16/12/2026, só local):** credenciais do Mercado Pago na tela Assinaturas → "Mercado Pago" (token e segredo cifrados, mascarados, fora da auditoria); PIX (copia e cola e QR, validade até o fim da tolerância, entre 1 e 29 dias) e link de pagamento hospedado por cobrança, reaproveitados enquanto valem; e-mail da cobrança à organização (modelo editável "Cobrança da assinatura", enviado uma vez pela rotina diária das 06:30 ou pelo botão); aviso em `POST /api/v1/webhooks/mercadopago` recusado (401) sem segredo cadastrado ou sem assinatura válida; antes da baixa o pagamento é consultado na API e conferidos situação aprovada, valor exato e referência; número do pagamento único (nunca baixa em dobro); devolução/contestação estorna a baixa; divergência fica na auditoria sem baixa; a mesma rotina confere no Mercado Pago o que o aviso não trouxe e marca PIX/links vencidos. Chave de idempotência fixa por cobrança, tipo e tentativa.
- Ordem: (1) assinatura, cobrança e baixa manual; (2) integração com o Mercado Pago; (3) atraso, somente consulta e "Minha assinatura".

## Parte B — Dashboard avançado (Pro, Business e Enterprise)

A Visão geral atual continua para todos. O avançado é uma aba a mais, só com dados que o sistema já registra:

- Filtros por período e por obra, com comparação ao período anterior.
- Quadro por obra com semáforo: prazo (planejado × realizado), custo (orçado × realizado) e avanço físico × financeiro.
- Curva S de todas as obras.
- Fluxo de caixa previsto para 30, 60 e 90 dias.
- Custos por categoria e por obra, com os maiores fornecedores.
- Compras, estoque e mão de obra: pedidos em aberto, valor em estoque e custo de diárias no mês.
- Impressão em PDF.

| # | Decisão | Recomendação |
|---|---|---|
| DA-01 | Quem vê | Pro em diante; no Start aparece o convite para mudar de plano. Organizações sem plano veem tudo |
| DA-02 | Permissão | Cada bloco segue a permissão do módulo, como na Visão geral |

Depois de publicado: no site, "Dashboard avançado" passa para o Pro e perde o asterisco. No Business continuam marcados "Visão consolidada" e "Relatórios avançados".

## Ordem sugerida
B (menor e não depende de ninguém), depois A.
