# Fase 8 — Financeiro (modelo)

> **Situação:** implementado em modo "desenvolver e aprovar no final" (autorização do responsável em 2026-12-03). **Nada foi commitado, publicado nem migrado em bancos existentes.** As decisões **D-F01 a D-F10** abaixo foram tomadas pelo desenvolvimento e aguardam aprovação.
> Base: [DATABASE.md](DATABASE.md) §2.11 e [DB_DECISIONS.md](DB_DECISIONS.md) D-07, D-09 e D-12.

## 1. Parte 8A — o que entra

Contas financeiras (banco, caixa, cartão), categorias de receita e despesa, **contas a pagar** e **contas a receber** com parcelas, **baixas** (pagamento e recebimento, inclusive parcial, com juros, multa e desconto), **estorno**, extrato, resumo com fluxo de caixa mensal e o bloco do Financeiro na Visão geral.

**Fica para depois (8B em diante):** anexos (boleto, nota), centros de custo e rateio, transferência entre contas, conciliação, formas de pagamento cadastráveis, categorias em árvore, geração automática de títulos a partir de contratos e medições, impostos, boleto/PIX.

## 2. Tabelas (todas com `tenant_id`, FKs compostas e `RESTRICT`)

| Tabela | Conteúdo | Regras no banco |
|---|---|---|
| `financial_categories` | nome, tipo (`income`, `expense`), situação | nome único por tipo |
| `financial_accounts` | empresa, nome, tipo (`bank`, `cash`, `card`), saldo inicial e data, situação | nome único por empresa |
| `accounts_payable` | empresa, fornecedor, obra e contrato opcionais, categoria, descrição, documento, parcela (grupo, número, total), emissão, vencimento, valor, juros, multa, desconto, pago, situação (`open`, `partial`, `paid`, `canceled`) | valores ≥ 0; saldo nunca negativo; cancelado exige motivo e nada pago |
| `accounts_receivable` | igual, com cliente no lugar do fornecedor | idem |
| `financial_transactions` | conta, tipo (`payment`, `receipt`, `reversal`), sentido (`in`, `out`), título, forma, valor, juros, multa, desconto, data, estorno de | **só inserção**; um título por movimento; um estorno por movimento |

Saldo da conta = saldo inicial + entradas − saídas. Nada é guardado em cache: saldo e fluxo de caixa são calculados das movimentações (D-09).

## 3. Decisões a aprovar

| ID | Decisão tomada | Alternativa |
|---|---|---|
| **D-F01** | Dividir: **8A** (o item 1) primeiro; o resto depois | Entregar o Financeiro inteiro de uma vez |
| **D-F02** | Três permissões: `finance.view` (consultar), `finance.manage` (lançar, editar, cancelar, contas e categorias), `finance.pay` (baixar e estornar). Só o **administrador** recebe por padrão; o papel Membro **não vê** o Financeiro | Membro consultando, como nos outros módulos |
| **D-F03** | Título ligado a uma obra segue o **acesso por obra** (como contratos). **Saldos, extrato e fluxo de caixa** são da organização inteira e exigem também ver todas as obras (`projects.manage`) | Financeiro ver tudo, sem olhar o acesso por obra |
| **D-F04** | Parcelas: valor total dividido por igual (centavos que sobram vão para a última), vencimentos mensais; até 120 parcelas | Informar cada parcela |
| **D-F05** | Título **sem movimentação**: tudo editável. **Com movimentação**: só vencimento, categoria, documento e observações. Nunca se exclui: **cancela com motivo**, e só sem valor pago | Permitir excluir lançamento sem baixa |
| **D-F06** | Baixa parcial permitida. Saldo = valor + juros + multa − desconto − pago, nunca negativo. Data da baixa não pode ser futura | — |
| **D-F07** | Estorno: motivo obrigatório, uma vez por movimento, com a data de hoje; o movimento original permanece | Apagar a baixa |
| **D-F08** | A conta usada na baixa precisa ser da **mesma empresa** do título | Permitir conta de outra empresa |
| **D-F09** | Forma de pagamento é lista fixa (PIX, boleto, transferência, cartão, dinheiro, cheque) | Tabela `payment_methods` desde já |
| **D-F10** | A conta financeira pode ficar com saldo negativo (cheque especial, lançamento fora de ordem) | Bloquear pagamento sem saldo |

## 4. Para entrar em produção (depois da aprovação)

5 migrations; 3 permissões novas (`viaobras:sync-permissions`); para organizações já existentes, `viaobras:system-roles:sync <slug> --role=admin` (só com autorização expressa).
