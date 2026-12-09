# FASE7C_MODELO.md — Recebimento e estoque (Suprimentos, parte 7C)

> **Situação:** proposta APROVADA em 2026-12-09; **desenvolvida, publicada (1cb745e) e HOMOLOGADA em 2026-12-09** (migrations 2026_12_11_*, módulos `Stock` e `Supplies`, telas Estoque e Recebimento; testes em `GoodsReceiptApiTest`). Continua a [FASE7B_MODELO.md](FASE7B_MODELO.md) (cotações e pedidos, homologada).

## 1. Objetivo

Fechar o ciclo da compra: registrar o que **chegou** na obra (total ou em partes), conferir com o pedido, guardar no **estoque** da obra e dar baixa quando o material for usado. Com isso a solicitação passa a ser "Atendida" sozinha, sem o botão manual da 7A.

## 2. Fluxo

```
Pedido emitido ──receber──▶ Recebimento (NF, data, quantidades, estado)
                                  │
                       pedido: Emitido ▶ Recebido em parte ▶ Recebido
                                  │              (todos os pedidos recebidos ▶ solicitação Atendida)
                                  ▼
                       Estoque da obra (depósito) ──saída/uso──▶ baixa
                                  ├─ transferência entre depósitos
                                  └─ ajuste (contagem, perda, avaria), com aprovação
```

- **Recebimento:** escolhe o pedido emitido, informa nota fiscal, data e, por item, a quantidade que chegou e o estado (ok, avariado, recusado). Pode haver vários recebimentos do mesmo pedido. Recebimento lançado pode ser **estornado** com motivo.
- **Estoque:** o saldo nunca é digitado: é a soma das movimentações (entrada, saída, transferência, ajuste, estorno). Movimentações só se acrescentam, nunca se apagam.
- **Alerta:** material com saldo abaixo do mínimo aparece em destaque e na Visão geral.

## 3. Tabelas novas (9)

`warehouses` (depósitos), `inventory_items` (ficha de estoque do material), `goods_receipts`, `goods_receipt_items`, `inventory_movements`, `inventory_movement_items`, `inventory_balances` (saldo calculado, reconstruível), `stock_adjustments`, mais ajuste em `purchase_orders` (situações `partially_received` e `received`) e em `purchase_order_items` (`quantity_received`). Todas com `tenant_id`, chaves compostas, `RESTRICT`, quantidades em decimal com 4 casas.

## 4. Decisões para aprovação

| # | Decisão | Recomendação |
|---|---|---|
| **D-P161** | Escopo | Recebimento, depósitos, saldo, saída, transferência e ajuste. **Fora:** reservas de material, endereço dentro do depósito, código de barras, custo médio em relatório (fica para Relatórios) |
| **D-P162** | Depósito | Um depósito por obra, criado sozinho ("Almoxarifado — nome da obra"), mais depósitos extras da empresa (ex.: pátio central). O usuário escolhe o destino no recebimento |
| **D-P163** | O que entra no estoque | **Material do catálogo** (Insumos). Item digitado na solicitação, sem catálogo, é recebido e **não** vai para o estoque, a menos que se vincule a um material no recebimento |
| **D-P164** | Recebimento parcial e excesso | Parcial permitido. **Não** aceitar mais do que o pedido (excesso exige corrigir o pedido). Item "avariado" entra no estoque marcado e "recusado" não entra |
| **D-P165** | Solicitação atendida | Passa a **Atendida** sozinha quando todos os pedidos vivos da solicitação estiverem recebidos. O botão manual continua só para solicitações sem pedido (compras antigas) |
| **D-P166** | Estorno | Recebimento pode ser estornado com motivo, **se** o material ainda estiver no saldo (sem saldo negativo) |
| **D-P167** | Saldo negativo | **Proibido.** Saída maior que o saldo é barrada |
| **D-P168** | Uso do material | Saída manual por obra e atividade, com quem retirou. **RDO não baixa o estoque sozinho nesta parte** (evita contar duas vezes, D-P111); a ligação fica como melhoria posterior |
| **D-P169** | Ajuste | Contagem, perda, avaria ou correção, **sempre com motivo**; acima de um valor ou de qualquer perda, precisa de aprovação de quem tem a permissão de aprovar |
| **D-P170** | Permissões novas | `supplies.receive` (receber e estornar), `stock.view` (ver saldo e extrato), `stock.manage` (saída, transferência, depósitos), `stock.adjust` (ajustes e aprovação). `admin` recebe todas; `member` só `stock.view`. Papéis das organizações existentes só mudam com autorização |
| **D-P171** | Financeiro | Sem mudança: o pagamento segue pelo botão "Lançar no Financeiro" do pedido (7B). Recebimento não gera conta a pagar |
| **D-P172** | Anexos | Nota fiscal e fotos do recebimento anexáveis (com o olhinho para ver na tela) |

## 5. Segurança e auditoria

Tenant sempre do contexto; pedido, depósito, material e anexo validados no mesmo tenant e obra; obra sem acesso → 404. Recebimento e movimentação em transação com linha travada (sem saldo negativo nem recebimento em dobro). Auditoria de cada recebimento, estorno, movimentação e ajuste.

## 6. Etapas

1. Depósitos, ficha de estoque e saldo (API e telas).
2. Recebimento do pedido (parcial/total), estorno e atendimento automático da solicitação.
3. Saída, transferência, ajuste e alerta de mínimo, com Visão geral.
4. Testes, documentação e revisão final.

## 7. Banco e publicação

Migrations novas; permissões novas exigem `viaobras:sync-permissions` e a sincronização dos papéis, com autorização. Banco local só migra com autorização.
