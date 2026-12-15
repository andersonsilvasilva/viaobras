<?php

namespace App\Modules\Tenancy\Http\Middleware;

use App\Modules\Platform\Services\Billing\AccountBilling;
use App\Modules\Shared\Exceptions\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Organização com cobrança vencida além da tolerância fica SOMENTE PARA CONSULTA: leituras seguem, qualquer gravação é
 * recusada (403 `subscription_overdue`). Nada é apagado e pagar libera na hora. Só a área "Minha assinatura" continua
 * gravável, para a pessoa conseguir pagar. Roda depois do SetTenantContext (grupo `tenant.required`).
 */
class EnforceSubscriptionState
{
    private const READ_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    public function handle(Request $request, Closure $next): Response
    {
        if (in_array($request->method(), self::READ_METHODS, true) || str_starts_with((string) $request->route()?->getName(), 'v1.account.subscription.')) {
            return $next($request);
        }

        $tenant = $request->attributes->get('tenant');
        if ($tenant !== null && AccountBilling::isReadOnly((int) $tenant->getKey())) {
            throw ApiException::forbidden('subscription_overdue', 'A assinatura desta organização está em atraso e ela está somente para consulta. Regularize o pagamento em Minha assinatura para voltar a editar.');
        }

        return $next($request);
    }
}
