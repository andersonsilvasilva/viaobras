# Roteiro de teste antes de vender

Marque cada linha. Se algo não bater, anote a tela, o que fez e o que apareceu (uma foto da tela resolve).
Para os itens 1 a 5, use dados de teste: um funcionário, uma obra e um extrato que possam ser apagados.

## 1. Justificativas e faltas

- [ ] **RH → Justificativas de ausência:** marcar uma como "Sim" (abona) e outra como "Não".
- [ ] **Diário de Obras → abrir um RDO:** no bloco "Ausências do dia", lançar um funcionário com a justificativa "Não" em um dia e outro com a justificativa "Sim" em outro. Enviar o RDO.
- [ ] A mesma pessoa não pode ficar em "Mão de obra" e em "Ausências" no mesmo RDO.
- [ ] No RDO enviado, o PDF mostra o bloco "Ausências" com o motivo e **não** mostra a observação.
- [ ] **RH → Relatório de efetivos → aba Controle diário:** as duas ausências aparecem com a justificativa.

## 2. Pagamento

- [ ] **RH → Pagamentos → Novo pagamento:** a coluna "Faltas no mês" mostra as faltas lançadas.
- [ ] Falta não abonada: desconta salário ÷ 30 por dia. Conferir a conta na calculadora.
- [ ] Falta abonada de quem recebe diária: soma a diária.
- [ ] Gerar o pagamento e conferir o valor em **Financeiro → A pagar**.
- [ ] Cancelar o pagamento e depois excluir pelo ícone da lixeira.

## 3. Conciliação bancária

- [ ] **Financeiro → Conciliação:** escolher a conta e importar um arquivo `.ofx` do banco.
- [ ] As linhas que já existem no sistema conciliam com o título certo.
- [ ] "Adicionar" cria o lançamento de uma linha que não existia.
- [ ] "Desconciliar" desfaz.
- [ ] "Finalizar" fecha o extrato e "Reabrir" abre de novo.
- [ ] O saldo da conta bate com o do banco.

## 4. Lançamentos e relatórios

- [ ] **Financeiro → Lançamentos:** filtrar por período, categoria e obra; conferir a aba "Centro de custos".
- [ ] **Financeiro → Relatórios gerenciais:** abrir a DRE e conferir os totais com um mês conhecido.
- [ ] Baixar em Excel e abrir: cabeçalho, colunas e valores certos.
- [ ] "PDF / imprimir": sai sem o menu do sistema e cabe na página.
- [ ] **RH → Relatório de efetivos:** abas "Mão de obra", "Obras" e "Ponto"; imprimir uma folha de ponto.

## 5. Celular

- [ ] Repetir no celular: lançar um RDO com ausência, foto e impressão.

## 6. Cliente novo, do começo ao fim

Use um segundo e-mail seu. A organização de teste continua na lista depois (a tela não exclui), então dê o nome "TESTE".

- [ ] **Site → Planos → botão do plano:** enviar o pedido de proposta e conferir se chegou.
- [ ] **Plataforma → Organizações → Nova organização:** plano Start, "Criar e convidar".
- [ ] O e-mail do convite chega (olhar também o spam).
- [ ] O link abre, cria a senha e entra em "Primeiros passos".
- [ ] A organização nova não mostra **nenhum** dado da sua.
- [ ] Cadastrar empresa, cliente, obra e orçamento.
- [ ] No Start: a 3ª obra ativa e o 3º usuário são bloqueados com uma mensagem clara.
- [ ] Sair e usar "Esqueci minha senha".

## Resultado

| Item | Funcionou? | Observação |
|---|---|---|
| 1. Faltas | | |
| 2. Pagamento | | |
| 3. Conciliação | | |
| 4. Relatórios | | |
| 5. Celular | | |
| 6. Cliente novo | | |
