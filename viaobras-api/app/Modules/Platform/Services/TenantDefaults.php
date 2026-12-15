<?php

namespace App\Modules\Platform\Services;

use App\Models\ReferenceDataset;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\Audit\AuditEvent;
use App\Modules\Audit\AuditLogger;
use App\Modules\Catalog\Services\ReferenceResourceCopier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Dados básicos de toda organização nova: unidades de medida, categorias financeiras, EPIs, motivos de ausência e o catálogo de insumos
 * do SINAPI. São as mesmas listas que a HighTech usa. Só ACRESCENTA o que falta (chave por código/nome): nada que a
 * organização já tenha é alterado, reativado ou apagado, então rodar de novo é seguro.
 */
final class TenantDefaults
{
    /** @var array<string, string> código => nome */
    public const UNITS = [
        'H' => 'Hora', 'MES' => 'Mês', 'KG' => 'Quilograma', 'UN' => 'Unidade', 'M' => 'Metro', 'L' => 'Litro', 'M2' => 'Metro quadrado',
        'CJ' => 'Conjunto', 'M3' => 'Metro cúbico', 'PAR' => 'Par', 'JG' => 'Jogo', 'CENTO' => 'Cento', '310ML' => '310 ml', 'T' => 'Tonelada',
        'SC25KG' => 'Saco de 25 kg', '100M' => '100 metros', 'MIL' => 'Milheiro',
    ];

    public const EXPENSE_CATEGORIES = [
        'Folha de pagamento', 'Adiantamento', 'Ajuda de custo', 'Auxílio transporte', 'Vale alimentação', 'Vale refeição', 'Plano de saúde',
        'Seguro de vida', 'Hospedagem', 'Pagamento de diarista', 'Pagamento semanal', 'Pagamento quinzenal', '13º salário', 'Férias', 'Hora extra',
        'Bônus de produtividade', 'Salário família', 'FGTS', 'INSS', 'Materiais de construção', 'Serviços de terceiros', 'Locação de equipamentos',
        'Ferramentas', 'EPI e uniformes', 'Combustível', 'Fretes e entregas', 'Água, energia e internet', 'Aluguel', 'Impostos e taxas',
        'Despesas administrativas', 'Compra de materiais', 'Impostos sobre vendas', 'Pagamento de serviços', 'Aluguel de equipamentos', 'IR e CSLL',
        'Despesas com vendas', 'Despesas financeiras', 'Pró-labore', 'Outras despesas',
    ];

    public const INCOME_CATEGORIES = [
        'Receitas de obras', 'Venda de imóveis', 'Aluguéis e rendimentos', 'Receitas financeiras', 'Receitas de parcerias', 'Medições',
        'Recebimento de clientes', 'Outras receitas',
    ];

    public const EPIS = [
        'Capacete de segurança', 'Óculos de proteção incolor', 'Óculos de proteção escuro', 'Protetor facial (viseira)', 'Máscara de solda',
        'Protetor auricular tipo plug', 'Protetor auricular tipo concha', 'Respirador descartável PFF1', 'Respirador descartável PFF2',
        'Respirador descartável PFF3', 'Respirador semifacial com filtros', 'Respirador facial inteiro com filtros', 'Luva de raspa',
        'Luva de vaqueta', 'Luva de látex', 'Luva nitrílica', 'Luva anticorte', 'Luva impermeável', 'Mangote de proteção',
        'Botina de segurança com biqueira', 'Botina com solado antiderrapante', 'Bota de PVC', 'Bota impermeável', 'Perneira de proteção',
        'Cinturão de segurança tipo paraquedista', 'Talabarte simples', 'Talabarte duplo em Y', 'Talabarte com absorvedor de energia',
        'Trava-quedas retrátil', 'Trava-quedas para linha de vida', 'Uniforme profissional', 'Colete refletivo', 'Avental de raspa',
        'Avental impermeável', 'Macacão de proteção química', 'Capa de chuva',
    ];

    /**
     * Cargos e funções da construção civil na obra.
     *
     * @var list<string>
     */
    public const JOB_TITLES = [
        'Engenheiro Civil',
        'Engenheiro de Segurança do Trabalho',
        'Arquiteto',
        'Técnico em Edificações',
        'Técnico em Segurança do Trabalho',
        'Mestre de Obras',
        'Encarregado',
        'Encarregado de Turma',
        'Contramestre',
        'Apontador',
        'Almoxarife',
        'Auxiliar de Almoxarife',
        'Topógrafo',
        'Auxiliar de Topografia',
        'Pedreiro',
        'Meio Oficial de Pedreiro',
        'Servente',
        'Ajudante',
        'Carpinteiro',
        'Armador',
        'Ferreiro',
        'Eletricista',
        'Encanador',
        'Bombeiro Hidráulico',
        'Pintor',
        'Gesseiro',
        'Azulejista',
        'Ladrilhista',
        'Impermeabilizador',
        'Serralheiro',
        'Vidraceiro',
        'Marceneiro',
        'Soldador',
        'Montador de Estruturas',
        'Operador de Betoneira',
        'Operador de Escavadeira',
        'Operador de Retroescavadeira',
        'Operador de Rolo Compactador',
        'Operador de Motoniveladora',
        'Guincheiro',
        'Motorista de Caminhão',
        'Operador de Grua',
        'Calceteiro',
        'Pavimentador',
        'Jardineiro',
        'Vigia',
        'Auxiliar Administrativo',
        'Técnico Administrativo de Obra',
        'Aprendiz',
    ];

    /**
     * Motivos de ausência (RH): nome => [exige documento, abona a falta], com yes / no / review ("a definir"). São as regras que a
     * HighTech usa hoje; as marcadas "review" aguardam a decisão da empresa (e do contador).
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const ABSENCE_REASONS = [
        'Atestado médico' => ['yes', 'yes'],
        'Declaração de comparecimento médico' => ['yes', 'review'],
        'Consulta médica' => ['yes', 'yes'],
        'Exame médico' => ['review', 'review'],
        'Acidente de trabalho' => ['yes', 'review'],
        'Acidente de trajeto' => ['yes', 'review'],
        'Afastamento por doença' => ['review', 'review'],
        'Licença-maternidade' => ['yes', 'review'],
        'Licença-paternidade' => ['yes', 'review'],
        'Falecimento de familiar' => ['yes', 'review'],
        'Casamento' => ['yes', 'yes'],
        'Nascimento de filho' => ['yes', 'review'],
        'Doação voluntária de sangue' => ['yes', 'yes'],
        'Convocação judicial' => ['yes', 'yes'],
        'Serviço militar obrigatório' => ['yes', 'review'],
        'Acompanhamento de familiar em consulta médica' => ['review', 'review'],
        'Emergência familiar' => ['review', 'review'],
        'Problemas de saúde sem atestado' => ['review', 'review'],
        'Problemas de transporte' => ['review', 'review'],
        'Falta de transporte público' => ['review', 'review'],
        'Condições climáticas adversas' => ['review', 'review'],
        'Interdição de acesso à obra' => ['review', 'review'],
        'Paralisação das atividades' => ['review', 'review'],
        'Suspensão das atividades por segurança' => ['review', 'review'],
        'Falta justificada mediante autorização' => ['review', 'yes'],
        'Compensação de horas' => ['review', 'review'],
        'Folga programada' => ['review', 'review'],
        'Férias' => ['yes', 'review'],
        'Licença não remunerada' => ['review', 'review'],
        'Ausência autorizada pela empresa' => ['review', 'review'],
        'Treinamento externo' => ['yes', 'review'],
        'Participação em curso de capacitação' => ['yes', 'review'],
        'Comparecimento a órgão público' => ['review', 'review'],
        'Greve ou paralisação' => ['review', 'review'],
        'Ausência por motivo pessoal' => ['review', 'review'],
        'Outras justificativas' => ['review', 'review'],
    ];

    /** Tipos de insumo copiados do SINAPI e regime de encargos da base escolhida (a mesma que a HighTech usa). */
    public const REFERENCE_KINDS = ['material', 'labor', 'equipment', 'service'];

    public const REFERENCE_REGIME = 'with_relief';

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ReferenceResourceCopier $copier,
    ) {}

    /**
     * Unidades, categorias, EPIs e motivos de ausência (pequenos: cabem na transação de quem chama).
     *
     * @return array{units: int, categories: int, epis: int, absence_reasons: int, job_titles: int}
     */
    public function applyLists(Tenant $tenant, ?User $actor = null): array
    {
        $id = $tenant->getKey();
        $now = now();

        $units = 0;
        $haveUnits = DB::table('units_of_measure')->where('tenant_id', $id)->pluck('code')->map(fn ($c) => Str::upper($c))->flip();
        foreach (self::UNITS as $code => $name) {
            if (! isset($haveUnits[$code])) {
                DB::table('units_of_measure')->insert(['tenant_id' => $id, 'code' => $code, 'name' => $name, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
                $units++;
            }
        }

        $categories = 0;
        $have = DB::table('financial_categories')->where('tenant_id', $id)->get(['kind', 'name'])->mapWithKeys(fn ($c) => [$c->kind.'|'.Str::lower($c->name) => true]);
        foreach (['income' => self::INCOME_CATEGORIES, 'expense' => self::EXPENSE_CATEGORIES] as $kind => $names) {
            foreach ($names as $name) {
                if (! isset($have[$kind.'|'.Str::lower($name)])) {
                    DB::table('financial_categories')->insert(['tenant_id' => $id, 'uuid' => (string) Str::uuid7(), 'name' => $name, 'kind' => $kind, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
                    $categories++;
                }
            }
        }

        $epis = 0;
        $haveEpis = DB::table('epi_items')->where('tenant_id', $id)->pluck('name')->map(fn ($n) => Str::lower($n))->flip();
        foreach (self::EPIS as $name) {
            if (! isset($haveEpis[Str::lower($name)])) {
                DB::table('epi_items')->insert(['tenant_id' => $id, 'name' => $name, 'unit' => 'und', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
                $epis++;
            }
        }

        $reasons = 0;
        $haveReasons = DB::table('absence_reasons')->where('tenant_id', $id)->pluck('name')->map(fn ($n) => Str::lower($n))->flip();
        foreach (self::ABSENCE_REASONS as $name => [$document, $excuses]) {
            if (! isset($haveReasons[Str::lower($name)])) {
                DB::table('absence_reasons')->insert(['tenant_id' => $id, 'name' => $name, 'requires_document' => $document, 'excuses_absence' => $excuses, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
                $reasons++;
            }
        }

        $titles = 0;
        $haveTitles = DB::table('job_titles')->where('tenant_id', $id)->pluck('name')->map(fn ($n) => Str::lower($n))->flip();
        foreach (self::JOB_TITLES as $name) {
            if (! isset($haveTitles[Str::lower($name)])) {
                DB::table('job_titles')->insert(['tenant_id' => $id, 'name' => $name, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
                $titles++;
            }
        }

        $summary = ['units' => $units, 'categories' => $categories, 'epis' => $epis, 'absence_reasons' => $reasons, 'job_titles' => $titles];
        if ($units + $categories + $epis + $reasons + $titles > 0) {
            $this->audit->record(AuditEvent::TENANT_DEFAULTS_APPLIED, tenantId: $id, userId: $actor?->getKey(), entityType: 'tenant', entityId: $id,
                new: $summary, metadata: ['source' => $actor === null ? 'artisan' : 'platform', 'part' => 'lists']);
        }

        return $summary;
    }

    /**
     * Catálogo de insumos a partir da base de referência mais recente com o regime padrão. Sem base carregada no
     * servidor, não faz nada (devolve null).
     *
     * @return array{dataset: string, created: int, skip: int}|null
     */
    public function applyReferences(Tenant $tenant, ?User $actor = null): ?array
    {
        $dataset = $this->dataset();
        if ($dataset === null) {
            return null;
        }

        $copied = $this->copier->copy($tenant, $dataset, self::REFERENCE_KINDS, $actor);

        return ['dataset' => ReferenceResourceCopier::label($dataset), 'created' => $copied['created'], 'skip' => $copied['skip']];
    }

    /** A base ativa mais recente com o regime padrão de encargos. */
    public function dataset(): ?ReferenceDataset
    {
        return ReferenceDataset::query()->with('source')->where('status', 'active')->where('charges_regime', self::REFERENCE_REGIME)
            ->orderByDesc('version')->orderByDesc('id')->first();
    }
}
