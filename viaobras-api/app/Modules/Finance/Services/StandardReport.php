<?php

namespace App\Modules\Finance\Services;

use App\Models\FinancialCategory;
use App\Models\ReportLayout;

/**
 * Modelo padrão (formato de DRE) que toda organização tem pronto. Fica sempre completo: categoria principal que não
 * está em grupo nenhum entra no grupo dela (pelo nome) ou, sem nome conhecido, em despesas operacionais ou outras
 * receitas. As subcategorias somam na principal. Pode ser editado, mas não renomeado nem excluído.
 */
final class StandardReport
{
    public const NAME = 'DRE Gerencial (padrão)';

    private const REVENUE = 'Receita bruta';

    private const DEDUCTIONS = 'Deduções da receita bruta';

    private const COSTS = 'Custo das vendas';

    private const OPERATING = 'Despesas operacionais';

    private const FINANCIAL = 'Receitas/Despesas financeiras';

    private const OTHER = 'Outras receitas e despesas';

    private const TAXES = 'Impostos';

    /** Em ordem; `true` marca a linha de resultado (soma de tudo o que vem acima). */
    private const GROUPS = [
        self::REVENUE => false, self::DEDUCTIONS => false, 'Receita líquida' => true, self::COSTS => false,
        'Resultado operacional bruto' => true, self::OPERATING => false, self::FINANCIAL => false, self::OTHER => false,
        'Resultado operacional antes dos impostos' => true, self::TAXES => false, 'Resultado líquido do exercício' => true,
    ];

    private const CATEGORIES = [
        self::REVENUE => ['Recebimento de clientes', 'Medições', 'Receitas de obras', 'Venda de imóveis', 'Aluguéis e rendimentos', 'Receitas de parcerias'],
        self::DEDUCTIONS => ['Impostos sobre vendas'],
        self::COSTS => [
            'Materiais de construção', 'Compra de materiais', 'Serviços de terceiros', 'Pagamento de serviços', 'Locação de equipamentos',
            'Aluguel de equipamentos', 'Ferramentas', 'EPI e uniformes', 'Combustível', 'Fretes e entregas', 'Mão de obra', 'Materiais',
            'Folha de pagamento', 'Adiantamento', 'Ajuda de custo', 'Auxílio transporte', 'Vale alimentação', 'Vale refeição', 'Plano de saúde',
            'Seguro de vida', 'Hospedagem', 'Pagamento de diarista', 'Pagamento semanal', 'Pagamento quinzenal', '13º salário', 'Férias',
            'Hora extra', 'Bônus de produtividade', 'Salário família', 'FGTS', 'INSS',
        ],
        self::OPERATING => ['Despesas com vendas', 'Despesas administrativas', 'Pró-labore', 'Aluguel', 'Água, energia e internet', 'Impostos e taxas'],
        self::FINANCIAL => ['Despesas financeiras', 'Receitas financeiras'],
        self::OTHER => ['Outras receitas', 'Outras despesas'],
        self::TAXES => ['IR e CSLL'],
    ];

    /** Cria o modelo se faltar e inclui nele o que foi cadastrado depois. */
    public function sync(): void
    {
        $layout = ReportLayout::query()->firstOrNew(['name' => self::NAME]);
        $structure = $layout->exists ? $layout->structure : $this->skeleton();
        $assigned = collect($structure)->flatMap(fn (array $g) => [$g, ...$g['children'] ?? []])->flatMap(fn (array $n) => $n['categories'])->flip();

        foreach (FinancialCategory::query()->whereNull('parent_id')->orderBy('id')->get() as $category) {
            if ($assigned->has($category->uuid)) {
                continue;
            }
            $wanted = collect(self::CATEGORIES)->search(fn (array $names) => in_array($category->name, $names, true))
                ?: ($category->kind === 'income' ? self::OTHER : self::OPERATING);
            // grupo renomeado: vai para o primeiro grupo de soma
            $index = collect($structure)->search(fn (array $g) => $g['name'] === $wanted && $g['kind'] === 'sum');
            $index = $index !== false ? $index : collect($structure)->search(fn (array $g) => $g['kind'] === 'sum');
            if ($index !== false) {
                $structure[$index]['categories'][] = $category->uuid;
            }
        }

        $layout->structure = $structure;
        if ($layout->isDirty()) {
            $layout->save();
        }
    }

    /** @return list<array<string, mixed>> */
    private function skeleton(): array
    {
        $taxes = fn (string $prefix) => array_map(fn (string $tax) => "{$prefix}:{$tax}", array_keys(TaxRetention::LABELS));

        return array_map(fn (string $name, bool $result) => [
            'name' => $name,
            'kind' => $result ? 'result' : 'sum',
            'categories' => [],
            'taxes' => match ($name) {
                self::DEDUCTIONS => $taxes('retained'),
                self::TAXES => $taxes('due'),
                default => [],
            },
            'children' => [],
        ], array_keys(self::GROUPS), array_values(self::GROUPS));
    }
}
