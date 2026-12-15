<?php

namespace App\Modules\Planning\Ai;

use App\Models\Tenant;
use App\Models\User;
use App\Modules\Platform\Services\Ai\AiSettings;
use App\Modules\Shared\Exceptions\ApiException;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Quem pode pedir planejamento à IA: plano com o recurso (a partir do Pro; organização sem plano definido, como a
 * HighTech, não é limitada), chave da IA cadastrada pela plataforma e tetos de uso por usuário e por organização.
 */
final class ScheduleAiGuard
{
    public const FEATURE = 'schedule_plan';

    public function __construct(private readonly AiSettings $settings, private readonly TenantContext $context) {}

    /** @return array{available: bool, reason: ?string, message: ?string} */
    public function availability(): array
    {
        $tenant = Tenant::query()->findOrFail($this->context->idOrFail());
        if ($tenant->plan !== null && config("viaobras.plans.{$tenant->plan}.ai_planning", true) === false) {
            return ['available' => false, 'reason' => 'plan', 'message' => 'O planejamento com IA está disponível a partir do plano Pro.'];
        }
        if (! $this->settings->ready()) {
            return ['available' => false, 'reason' => 'not_configured', 'message' => 'A IA ainda não foi ativada pela plataforma.'];
        }

        return ['available' => true, 'reason' => null, 'message' => null];
    }

    public function assertAvailable(): void
    {
        $state = $this->availability();
        if (! $state['available']) {
            throw ApiException::forbidden($state['reason'] === 'plan' ? 'ai_plan_required' : 'ai_not_configured', $state['message']);
        }
    }

    /** Tetos de segurança (contam também as tentativas que falharam). */
    public function assertWithinLimits(User $user): void
    {
        $org = $this->context->idOrFail();
        $count = fn (string $since, ?int $userId = null): int => DB::table('ai_usage_logs')->where('organization_id', $org)->where('feature', self::FEATURE)
            ->when($userId !== null, fn ($q) => $q->where('user_id', $userId))->where('created_at', '>=', $since)->count();

        $hour = now()->subHour()->toDateTimeString();
        if ($count($hour, $user->getKey()) >= (int) config('viaobras.ai.per_user_per_hour')
            || $count($hour) >= (int) config('viaobras.ai.per_organization_per_hour')
            || $count(now()->subDay()->toDateTimeString()) >= (int) config('viaobras.ai.per_organization_per_day')) {
            throw new ApiException(429, 'ai_limit_reached', 'Muitas gerações em pouco tempo. Aguarde um pouco e tente de novo.');
        }
    }
}
