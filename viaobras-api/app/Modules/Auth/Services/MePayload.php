<?php

namespace App\Modules\Auth\Services;

use App\Enums\MembershipStatus;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Modules\Platform\PlatformAdmin;
use App\Modules\Platform\Services\Billing\AccountBilling;
use App\Modules\Shared\Exceptions\ApiException;
use App\Modules\Tenancy\ActiveTenantResolver;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Http\Request;

/** Monta a resposta de /auth/me e do login: usuário, vínculos ativos, tenant ativo e permissões nele. */
final class MePayload
{
    public function __construct(
        private readonly ActiveTenantResolver $resolver,
        private readonly TenantContext $context,
    ) {}

    /** @return array<string, mixed> */
    public function build(Request $request, User $user): array
    {
        $memberships = TenantUser::query()
            ->with('tenant')
            ->where('user_id', $user->getKey())
            ->where('membership_status', MembershipStatus::Active->value)
            ->get()
            ->filter(fn (TenantUser $m) => $m->tenant !== null);

        $active = null;
        $permissions = null;
        $billing = null;

        try {
            [$tenant] = $this->resolver->resolve($request, $user);
            $active = $this->tenantArray($tenant);
            $billing = AccountBilling::state((int) $tenant->getKey());
            $permissions = $this->context->run(
                $tenant,
                fn () => $user->effectivePermissionNames(),
                $user,
            );
        } catch (ApiException) {
            // sem tenant ativo válido: /me continua respondendo (é rota de `auth/*`)
        }

        return [
            'user' => ['uuid' => $user->uuid, 'name' => $user->name, 'email' => $user->email],
            'tenants' => $memberships->map(fn (TenantUser $m) => $this->tenantArray($m->tenant))->values()->all(),
            'active_tenant' => $active,
            'permissions' => $permissions,
            // situação de cobrança da organização ativa (aviso de atraso e modo somente consulta); sem valores
            'billing' => $billing,
            'preferences' => ['menu_order' => $user->menu_order ?? []],
            'is_platform_admin' => ! $this->resolver->isTokenRequest($user) && PlatformAdmin::is($user),
        ];
    }

    /** @return array<string, mixed> */
    private function tenantArray(Tenant $tenant): array
    {
        return ['uuid' => $tenant->uuid, 'name' => $tenant->name, 'slug' => $tenant->slug, 'status' => $tenant->status->value];
    }
}
