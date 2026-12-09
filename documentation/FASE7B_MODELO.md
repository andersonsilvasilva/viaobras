# FASE7B_MODELO.md — Cotações e pedidos de compra (Suprimentos, parte 7B)

> **Situação:** DESENVOLVIDA em 2026-12-09 (decisões D-P151…D-P160 aprovadas), aguardando aprovação final do responsável. Nada foi publicado nem migrado no banco local; ver o andamento no fim do documento. Continua a [FASE7A_MODELO.md](FASE7A_MODELO.md) (solicitações e aprovação, homologada).

## 1. Objetivo

Da solicitação aprovada ao pedido de compra: pedir preço a fornecedores, comparar, escolher, gerar o pedido, aprovar conforme o valor e, quando o responsável quiser, lançar a conta a pagar no Financeiro.

## 2. Fluxo

```
Solicitação aprovada ──abrir cotação──▶ Em cotação ──escolher fornecedor──▶ Pedido (rascunho)
                                                                              │ enviar
                                         Pedido aprovado ◀──aprovar──── Pendente de aprovação
                                              │
                                   marcar como emitido ──▶ Emitido ──▶ (7C: recebimento)
```

- **Cotação:** pertence a uma solicitação aprovada. Tem um ou mais fornecedores; para cada item da solicitação, o preço unitário, o prazo e as condições de cada fornecedor. A tela compara lado a lado e destaca o menor preço por item e o menor total.
- **Escolha:** por fornecedor inteiro ou item a item (pode gerar mais de um pedido, um por fornecedor).
- **Pedido de compra:** copia fornecedor, itens, quantidades aprovadas e preços escolhidos. Número único na organização.
- **Aprovação por valor:** até o limite da organização, um nível; acima dele, dois níveis (aprovadores diferentes).
- Cada mudança fica no histórico (só inclusão), com motivo quando for recusa, devolução ou cancelamento.

## 3. Tabelas (6 novas + 2 ajustes)

`quotations`, `quotation_suppliers`, `quotation_prices` (preço de cada fornecedor por item), `purchase_orders`, `purchase_order_items`, `purchase_approvals`, `purchase_order_history`. `purchase_requests.status` ganha `quoting` e `ordered`; `document_links` aceita `purchase_order`. Todas com `tenant_id`, FKs compostas, `RESTRICT`, valores em decimal, exclusão lógica só de rascunhos.

## 4. Decisões para aprovação

| # | Decisão | Recomendação |
|---|---|---|
| **D-P151** | Escopo desta parte | **Cotação e pedido com aprovação.** Recebimento e estoque ficam para a 7C |
| **D-P152** | Quem pode cotar e pedir | Três permissões novas: `supplies.quote`, `supplies.order`, `supplies.order_approve`. Organizações novas: `admin` recebe as três; `member` só consulta. Papéis das organizações existentes só mudam com autorização |
| **D-P153** | Limite de dois níveis | **Valor configurável por organização** (padrão R$ 10.000,00; vazio = sempre um nível). Acima dele, são necessários dois aprovadores diferentes |
| **D-P154** | Aprovar o próprio pedido | **Permitir em um nível**, com a marca "aprovado por quem criou" (mesmo critério da 7A, D-P103). **Nunca** no segundo nível: ele exige outra pessoa |
| **D-P155** | Envio ao fornecedor | **Manual nesta parte:** o pedido sai em PDF/impressão para o comprador enviar. E-mail automático ao fornecedor fica para depois, porque produção ainda não tem fila de e-mails |
| **D-P156** | Financeiro | **Botão "Lançar no Financeiro"** no pedido aprovado, criando uma conta a pagar do valor total, como nas medições (D-F11). Nunca automático |
| **D-P157** | Fornecedor fora do cadastro | **Não.** O fornecedor precisa estar no cadastro de Fornecedores |
| **D-P158** | Preço sem cotação | **Permitir** criar pedido direto de uma solicitação aprovada, com um só fornecedor (compra emergencial), marcado "sem cotação" |
| **D-P159** | Desfazer | Pedido **emitido** só é cancelado com motivo; pedido **aprovado e já lançado no Financeiro** só se o título for cancelado antes |
| **D-P160** | Painel em quadro (C5) e avisos por e-mail (C6) | **Fora desta parte** |

## 5. Segurança e auditoria

Tenant sempre do contexto autenticado; solicitação, fornecedor, item e anexo validados no mesmo tenant e obra; obra sem acesso → 404. Mudanças de situação numa transação com linha travada. Auditoria de criação, edição, cada mudança de situação, aprovação e lançamento no Financeiro.

## 6. Etapas

1. Cotação: tabelas, API, tela de comparação.
2. Pedido e aprovação por valor.
3. PDF do pedido, ligação com o Financeiro e a Visão geral (pedidos aguardando a minha aprovação).
4. Testes, documentação e revisão final.

## 7. Banco e publicação

Migrations novas; permissões novas exigem `viaobras:sync-permissions` e a sincronização dos papéis, com autorização. Banco local só migra com autorização.

## 8. Andamento (2026-12-09)

Desenvolvido, com testes, e ainda **não** publicado, **não** migrado no banco local e **sem commit**:

- **API:** 9 migrations (7 tabelas novas: `quotations`, `quotation_suppliers`, `quotation_prices`, `purchase_orders`, `purchase_order_items`, `purchase_approvals`, `purchase_order_history`; ajustes em `purchase_requests` e `document_links`); rotas `/quotations` e `/purchase-orders`; permissões `supplies.quote`, `supplies.order`, `supplies.order_approve`; limite de dois aprovadores na configuração `purchasing.two_level_limit` (padrão R$ 10.000,00; vazio = sempre um aprovador).
- **Regras confirmadas em teste:** cotação com comparação por item; pedido por fornecedor (itens divididos) ou direto "sem cotação"; um ou dois níveis, com o segundo nível sempre por pessoa diferente de quem criou e de quem aprovou o primeiro; recusar ou cancelar o pedido devolve a solicitação a *Aprovada*; lançamento no Financeiro só por botão, uma vez, e cancelar com título vigente é barrado; fornecedor tem de ser da empresa da obra; isolamento entre organizações.
- **Tela:** Suprimentos com abas *Solicitações* e *Pedidos de compra*; painel *Compras* na solicitação; tela da cotação (comparação, proposta por fornecedor, gerar pedidos, cancelar); detalhe do pedido (aprovações, anexos, histórico, Financeiro, impressão/PDF pelo navegador); limite de dois aprovadores para quem pode configurar; selo de pendências no menu.
- **Para publicar:** exige autorização expressa, migrations no banco da VPS, `viaobras:sync-permissions` e a sincronização dos papéis da HighTech (`viaobras:system-roles:sync hightech --role=admin --role=member --dry-run`, depois `--yes`).
- **Ponto de atenção:** em organização com uma pessoa só, pedido acima do limite não consegue o segundo nível (mesma situação das medições, D-P56). Solução: deixar o limite em branco ou cadastrar um segundo aprovador.
