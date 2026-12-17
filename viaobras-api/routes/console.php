<?php

use Illuminate\Support\Facades\Schedule;

// Convites pendentes vencidos viram "expired" (e geram invitation.expired na auditoria).
Schedule::command('viaobras:invitations:expire')->hourly()->withoutOverlapping();

// Assinaturas: emite as cobranças que vencem nos próximos dias (nunca duplica).
Schedule::command('viaobras:subscriptions:issue')->dailyAt('06:00')->timezone('America/Sao_Paulo')->withoutOverlapping();
Schedule::command('viaobras:subscriptions:reconcile')->dailyAt('06:30')->timezone('America/Sao_Paulo')->withoutOverlapping();

// Avisos: resumo do Financeiro (vencidas e a vencer) e limpeza dos lidos antigos.
Schedule::command('viaobras:notifications:daily')->dailyAt('07:00')->timezone('America/Sao_Paulo')->withoutOverlapping();
