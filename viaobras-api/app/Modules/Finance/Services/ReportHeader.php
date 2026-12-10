<?php

namespace App\Modules\Finance\Services;

use App\Models\Company;
use App\Models\User;
use App\Modules\Supplies\Services\LocalDay;
use App\Modules\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/**
 * Cabeçalho dos relatórios impressos e do Excel: dados da empresa escolhida (ou a única que houver) e quem gerou, com
 * data e hora no fuso da organização.
 */
final class ReportHeader
{
    public function __construct(private readonly TenantContext $context) {}

    /** @return array{name: string, lines: list<string>, issued: string} */
    public function for(?string $companyUuid, User $user): array
    {
        $companies = Company::query()->with('addresses')->orderBy('legal_name')->get();
        $company = $companyUuid ? $companies->firstWhere('uuid', $companyUuid) : ($companies->count() === 1 ? $companies->first() : null);
        $now = CarbonImmutable::now(LocalDay::timezone());
        $issued = "Gerado por {$user->name} em {$now->format('d/m/Y')} às {$now->format('H:i')}";

        if ($company === null) {
            $names = $companies->map(fn (Company $c) => $c->trade_name ?: $c->legal_name)->implode(', ');

            return ['name' => (string) $this->context->tenant()?->name, 'lines' => array_values(array_filter([$names === '' ? null : "Todas as empresas: {$names}"])), 'issued' => $issued];
        }

        $address = $company->addresses->firstWhere('kind', 'main');
        $document = preg_replace('/^(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})$/', '$1.$2.$3/$4-$5', (string) $company->document_number);

        return ['name' => $company->legal_name, 'lines' => array_values(array_filter([
            implode(' · ', array_filter([
                $company->trade_name && $company->trade_name !== $company->legal_name ? $company->trade_name : null,
                $document ? "CNPJ {$document}" : null,
                $company->state_registration ? "IE {$company->state_registration}" : null,
            ])),
            $address === null ? null : implode(', ', array_filter([
                $address->street, $address->number, $address->complement, $address->district, "{$address->city}/{$address->state}",
                $address->postal_code ? 'CEP '.preg_replace('/^(\d{5})(\d{3})$/', '$1-$2', $address->postal_code) : null,
            ])),
            implode(' · ', array_filter([$company->phone, $company->email])),
        ])), 'issued' => $issued];
    }
}
