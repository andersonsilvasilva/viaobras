<?php

namespace App\Modules\Notifications\Services;

use App\Enums\MembershipStatus;
use App\Models\Notification;
use App\Models\TenantUser;
use App\Models\User;
use App\Modules\Tenancy\TenantContext;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Cria avisos para pessoas da organização ATIVA. Aviso nunca atrapalha a operação que o gerou: qualquer falha
 * é registrada no log e a operação segue. Com `dedupeKey`, o mesmo aviso não se repete para a mesma pessoa.
 */
final class Notifier
{
    public function send(User $user, string $type, string $title, ?string $body = null, ?string $link = null, ?string $dedupeKey = null): ?Notification
    {
        try {
            if ($dedupeKey !== null && Notification::query()->where('user_id', $user->getKey())->where('dedupe_key', $dedupeKey)->exists()) {
                return null;
            }
            $notification = new Notification;
            $notification->forceFill([
                'user_id' => $user->getKey(), 'type' => $type, 'title' => mb_substr($title, 0, 200),
                'body' => $body === null ? null : mb_substr($body, 0, 500), 'link' => $link, 'dedupe_key' => $dedupeKey,
            ])->save();

            return $notification;
        } catch (QueryException $e) {
            // outra execução criou o mesmo aviso no mesmo instante
            if ($dedupeKey === null) {
                report($e);
            }

            return null;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Pessoas com vínculo ativo na organização ativa que têm a permissão (e passam no filtro, se houver).
     *
     * @param  (Closure(User): bool)|null  $filter
     * @return Collection<int, User>
     */
    public function usersWith(string $permission, ?Closure $filter = null, ?int $exceptUserId = null): Collection
    {
        $ids = TenantUser::query()->where('tenant_id', app(TenantContext::class)->idOrFail())
            ->where('membership_status', MembershipStatus::Active->value)->pluck('user_id');

        return User::query()->whereIn('id', $ids)->when($exceptUserId !== null, fn ($q) => $q->where('id', '!=', $exceptUserId))
            ->orderBy('id')->get()
            ->filter(fn (User $u) => $u->isActive() && $u->can($permission) && ($filter === null || $filter($u)))->values();
    }

    /** Pessoa com vínculo ativo na organização ativa (ou null). */
    public function activeMember(int $userId): ?User
    {
        $isMember = TenantUser::query()->where('tenant_id', app(TenantContext::class)->idOrFail())
            ->where('user_id', $userId)->where('membership_status', MembershipStatus::Active->value)->exists();
        $user = $isMember ? User::query()->find($userId) : null;

        return $user?->isActive() ? $user : null;
    }
}
