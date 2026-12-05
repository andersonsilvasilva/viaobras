# Entrada de cliente novo e limites do plano

> **Situação:** desenvolvido em 2026-12-04 no modo "desenvolver e aprovar no final"; **aprovado pelo responsável para publicação em 2026-12-04**.

## O que faz

**Plataforma → Organizações** (só o administrador da plataforma, D-P113): lista os clientes, cria a organização com o plano, envia o convite ao primeiro administrador, reenvia o convite e altera o plano.

## Decisões (aprovadas)

| # | Decisão |
|---|---|
| ON-01 | A tela de organizações substitui, para a entrada de cliente, a decisão de "sem interface de superadmin" da Fase 1. O comando `viaobras:provision` continua valendo |
| ON-02 | A plataforma vê de cada organização só nome, situação, plano, contagem de usuários e obras ativas e o convite do primeiro administrador |
| ON-03 | A plataforma só convida enquanto a organização não tem **nenhum** usuário; depois disso, só o administrador do cliente convida |
| ON-04 | Limites: Start 2 usuários e 2 obras ativas; Pro 5 e 5; Business 15 e 15; Enterprise informado na criação (vazio = sem limite). "Sem limite" para uso interno |
| ON-05 | Os limites ficam gravados na organização: mudar a tabela de preços não altera quem já contratou |
| ON-06 | Organizações que já existem ficam **sem limite** |
| ON-07 | Contam como usuário os vínculos ativos; convite em aberto (não vencido) ocupa vaga. Suspensos e removidos não contam |
| ON-08 | Obra ativa = em planejamento, em andamento, pausada ou atrasada. Concluída, cancelada ou excluída não conta |
| ON-09 | No limite, só o **novo** é bloqueado (convidar, aceitar, reativar usuário; criar ou reabrir obra). O que existe continua funcionando, inclusive após redução de plano |

Fora do escopo: cobrança, assinatura, vencimento, suspensão pela tela (continua `viaobras:tenant:status`).

## Técnica

- Migrations: `tenants` ganha `plan`, `max_users`, `max_active_projects` (NULL = sem limite); `user_invitations.invited_by` passa a aceitar NULL (convite da plataforma; o autor fica na auditoria).
- `App\Modules\Tenancy\PlanLimits` (sempre sob o `TenantLock`); `App\Modules\Platform\Services\OrganizationService`; planos em `config/viaobras.php`.
- Erros 422 `plan_limit_users` e `plan_limit_projects`.
- Publicação: exige `php artisan migrate --force`.
