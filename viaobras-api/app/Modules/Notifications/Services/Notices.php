<?php

namespace App\Modules\Notifications\Services;

use App\Models\AccountPayable;
use App\Models\AccountReceivable;
use App\Models\Measurement;
use App\Models\User;
use App\Models\UserInvitation;
use App\Modules\Contracts\Services\ContractAccess;
use App\Modules\Finance\Models\AccountTitle;
use App\Modules\Finance\Services\FinanceAccess;
use App\Modules\Supplies\Services\LocalDay;

/**
 * Os avisos do sistema, um método por situação. Todos usam a organização ativa e nunca lançam erro.
 */
final class Notices
{
    /** Dias de antecedência do aviso de contas a pagar. */
    public const DUE_SOON_DAYS = 3;

    public function __construct(
        private readonly Notifier $notifier,
        private readonly ContractAccess $contracts,
        private readonly FinanceAccess $finance,
    ) {}

    /** Medição enviada: avisa quem pode aprová-la nesta obra (menos quem a enviou). */
    public function measurementSubmitted(Measurement $measurement, User $actor): void
    {
        $contract = $measurement->contract()->with('project:id,uuid,name')->first();
        if ($contract === null) {
            return;
        }
        $link = $this->measurementLink($measurement, $contract);
        $users = $this->notifier->usersWith('measurements.approve', fn (User $u) => $this->contracts->onProject($u, $contract, 'edit'), $actor->getKey());
        foreach ($users as $user) {
            $this->notifier->send($user, 'measurement.submitted', "Medição nº {$measurement->number} aguardando aprovação",
                "Contrato {$contract->code}".($contract->project ? " · {$contract->project->name}" : ''), $link, "measurement-submitted:{$measurement->uuid}:".$measurement->submitted_at?->timestamp);
        }
    }

    /** Medição aprovada ou reprovada: avisa quem a enviou. */
    public function measurementDecided(Measurement $measurement, string $action, ?string $reason): void
    {
        $sender = $measurement->submitted_by ? $this->notifier->activeMember((int) $measurement->submitted_by) : null;
        $contract = $measurement->contract()->with('project:id,uuid,name')->first();
        if ($sender === null || $contract === null) {
            return;
        }
        $approved = $action === 'approve';
        $this->notifier->send($sender, $approved ? 'measurement.approved' : 'measurement.rejected',
            "Medição nº {$measurement->number} ".($approved ? 'aprovada' : 'reprovada'),
            $approved ? "Contrato {$contract->code}" : "Contrato {$contract->code}. Motivo: {$reason}", $this->measurementLink($measurement, $contract));
    }

    /** Convite aceito: avisa quem convidou. */
    public function invitationAccepted(UserInvitation $invitation, User $accepted): void
    {
        $inviter = $invitation->invited_by ? $this->notifier->activeMember((int) $invitation->invited_by) : null;
        if ($inviter === null || $inviter->getKey() === $accepted->getKey()) {
            return;
        }
        $this->notifier->send($inviter, 'invitation.accepted', "{$accepted->name} aceitou o convite", 'A pessoa já pode entrar na organização.', '/membros');
    }

    /**
     * Resumo diário do Financeiro: contas a pagar vencidas ou a vencer e contas a receber atrasadas, só do que a
     * pessoa pode ver. Um aviso por pessoa por dia; nada a avisar, nenhum aviso. Devolve quantos avisos criou.
     */
    public function financeDue(): int
    {
        $today = LocalDay::today();
        $until = date('Y-m-d', strtotime($today.' +'.self::DUE_SOON_DAYS.' days'));
        $created = 0;

        foreach ($this->notifier->usersWith('finance.view') as $user) {
            $overdue = $this->count(AccountPayable::query(), $user, '<', $today);
            $soon = $this->countBetween(AccountPayable::query(), $user, $today, $until);
            $late = $this->count(AccountReceivable::query(), $user, '<', $today);
            $parts = array_filter([
                $overdue ? $this->plural($overdue, 'conta a pagar vencida', 'contas a pagar vencidas') : null,
                $soon ? $this->plural($soon, 'conta a pagar vence', 'contas a pagar vencem').' nos próximos '.self::DUE_SOON_DAYS.' dias' : null,
                $late ? $this->plural($late, 'conta a receber atrasada', 'contas a receber atrasadas') : null,
            ]);
            if ($parts === []) {
                continue;
            }
            $notification = $this->notifier->send($user, 'finance.due', 'Contas para acompanhar hoje', ucfirst(implode('; ', $parts)).'.', '/financeiro/lancamentos', "finance-due:{$today}");
            $created += $notification ? 1 : 0;
        }

        return $created;
    }

    private function count($query, User $user, string $operator, string $date): int
    {
        return $this->finance->visible($query, $user)->whereIn('status', AccountTitle::OPEN_STATUSES)->where('due_date', $operator, $date)->count();
    }

    private function countBetween($query, User $user, string $from, string $to): int
    {
        return $this->finance->visible($query, $user)->whereIn('status', AccountTitle::OPEN_STATUSES)->whereBetween('due_date', [$from, $to])->count();
    }

    private function plural(int $n, string $one, string $many): string
    {
        return $n === 1 ? "1 {$one}" : "{$n} {$many}";
    }

    private function measurementLink(Measurement $measurement, $contract): ?string
    {
        return $contract->project ? "/obras/{$contract->project->uuid}/contratos/{$contract->uuid}/medicoes/{$measurement->uuid}" : null;
    }
}
