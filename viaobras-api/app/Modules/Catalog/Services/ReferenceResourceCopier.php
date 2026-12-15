<?php

namespace App\Modules\Catalog\Services;

use App\Models\ReferenceDataset;
use App\Models\Tenant;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Modules\Audit\AuditEvent;
use App\Modules\Audit\AuditLogger;
use App\Modules\References\Console\DryRunRollback;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Copia insumos de uma base de referência (ex.: SINAPI) para o catálogo da organização (Fase 4C, D-P37/D-08):
 * cada insumo vira uma CÓPIA editável (código, descrição, unidade e preço oficial da competência), com a origem nas
 * observações. A base de referência não é alterada. Usada pelo comando `viaobras:catalog:copy-references` e pela carga
 * inicial de organização nova.
 *
 * - Idempotente: insumo com o mesmo código (ativo) ou o mesmo nome no mesmo tipo é ignorado.
 * - Unidades de medida ausentes na organização são criadas (código da base + nome por extenso).
 * - Descrição acima de 200 caracteres: o nome guarda o início e o FIM (onde o SINAPI põe as especificações que
 *   distinguem itens parecidos) e a descrição completa vai para as observações.
 * - Tudo numa transação + auditoria `resource.imported`; `$dry` executa e desfaz.
 */
final class ReferenceResourceCopier
{
    /** Nomes por extenso das unidades publicadas pelo SINAPI (o código é o da base). */
    public const UNIT_NAMES = [
        'UN' => 'Unidade', 'M' => 'Metro', 'M2' => 'Metro quadrado', 'M3' => 'Metro cúbico', 'KG' => 'Quilograma',
        'H' => 'Hora', 'MES' => 'Mês', 'L' => 'Litro', 'CJ' => 'Conjunto', 'PAR' => 'Par', 'CENTO' => 'Cento',
        'JG' => 'Jogo', 'T' => 'Tonelada', 'SC25KG' => 'Saco de 25 kg', 'MIL' => 'Milheiro', '310ML' => '310 ml',
        '100M' => '100 metros', 'KM' => 'Quilômetro', 'DIA' => 'Dia', 'CHP' => 'Hora produtiva', 'CHI' => 'Hora improdutiva',
    ];

    private const NAME_MAX = 200;

    public function __construct(private readonly AuditLogger $audit, private readonly TenantContext $context) {}

    /** Texto que identifica a base copiada (vai para as observações e para a auditoria). */
    public static function label(ReferenceDataset $dataset): string
    {
        return sprintf('%s %s %s (%s), %s', $dataset->source?->code ?? 'Base', $dataset->state, $dataset->version,
            $dataset->location_name, $dataset->charges_regime === 'with_relief' ? 'desonerado' : 'não desonerado');
    }

    /**
     * @param  list<string>  $kinds
     * @return array{total: int, created: int, skip: int, abbreviated: int, by_kind: array<string, int>, units_created: list<string>}
     */
    public function copy(Tenant $tenant, ReferenceDataset $dataset, array $kinds, ?User $user = null, bool $dry = false): array
    {
        $dataset->loadMissing('source');
        $label = self::label($dataset);
        $priceDate = $dataset->version.'-01';

        try {
            return $this->context->run($tenant, fn () => DB::transaction(function () use ($tenant, $user, $dataset, $kinds, $label, $priceDate, $dry) {
                $tenantId = $tenant->getKey();
                $source = DB::table('reference_resources as r')
                    ->join('reference_units as u', 'u.id', '=', 'r.unit_id')
                    ->leftJoin('reference_resource_prices as p', 'p.resource_id', '=', 'r.id')
                    ->where('r.dataset_id', $dataset->getKey())->whereIn('r.kind', $kinds)
                    ->orderBy('r.kind')->orderBy('r.code')
                    ->get(['r.code', 'r.description', 'r.kind', 'u.code as unit', 'p.price']);

                $existingCodes = DB::table('resources')->where('tenant_id', $tenantId)->whereNull('deleted_at')->whereNotNull('code')
                    ->pluck('code')->flip();
                $existingNames = DB::table('resources')->where('tenant_id', $tenantId)->whereNull('deleted_at')->get(['kind', 'name'])
                    ->mapWithKeys(fn ($r) => [$r->kind.'|'.$this->key($r->name) => true]);

                $units = [];
                foreach (UnitOfMeasure::query()->get(['id', 'code']) as $u) {
                    $units[Str::upper($u->code)] = $u->id;
                }
                $unitsCreated = [];
                $now = now();
                $rows = [];
                $skipped = 0;
                $abbreviated = 0;
                $byKind = [];

                foreach ($source as $r) {
                    $name = trim(preg_replace('/\s+/', ' ', $r->description));
                    $short = $this->abbreviate($name);
                    if (isset($existingCodes[$r->code]) || isset($existingNames[$r->kind.'|'.$this->key($short)])) {
                        $skipped++;

                        continue;
                    }
                    $unitCode = Str::upper(trim($r->unit));
                    if (! isset($units[$unitCode])) {
                        $units[$unitCode] = UnitOfMeasure::query()->create([
                            'code' => Str::limit($unitCode, 10, ''), 'name' => self::UNIT_NAMES[$unitCode] ?? $unitCode,
                        ])->id;
                        $unitsCreated[] = $unitCode;
                    }
                    $notes = "Origem: {$label}, código {$r->code}.";
                    if ($short !== $name) {
                        $abbreviated++;
                        $notes .= "\nDescrição completa: {$name}";
                    }
                    $rows[] = [
                        'tenant_id' => $tenantId, 'uuid' => (string) Str::uuid7(), 'kind' => $r->kind, 'code' => $r->code,
                        'name' => $short, 'unit_id' => $units[$unitCode], 'price' => $r->price, 'price_date' => $r->price !== null ? $priceDate : null,
                        'notes' => $notes, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
                    ];
                    $existingCodes[$r->code] = true;
                    $existingNames[$r->kind.'|'.$this->key($short)] = true;
                    $byKind[$r->kind] = ($byKind[$r->kind] ?? 0) + 1;
                }

                foreach (array_chunk($rows, 500) as $chunk) {
                    DB::table('resources')->insert($chunk);
                }

                $summary = ['total' => count($source), 'created' => count($rows), 'skip' => $skipped, 'abbreviated' => $abbreviated,
                    'by_kind' => $byKind, 'units_created' => $unitsCreated];
                $this->audit->record(AuditEvent::RESOURCE_IMPORTED, tenantId: $tenantId, userId: $user?->getKey(), entityType: 'resource',
                    metadata: ['source' => 'reference', 'dataset_id' => $dataset->getKey(), 'dataset' => $label, 'kinds' => $kinds] + $summary);

                if ($dry) {
                    throw new DryRunRollback(json_encode($summary));
                }

                return $summary;
            }), $user);
        } catch (DryRunRollback $e) {
            return json_decode($e->getMessage(), true);
        }
    }

    /** Até NAME_MAX caracteres: início + " … " + fim (o fim distingue variantes da mesma descrição). */
    private function abbreviate(string $name): string
    {
        if (mb_strlen($name) <= self::NAME_MAX) {
            return $name;
        }
        $tail = 57;

        return rtrim(mb_substr($name, 0, self::NAME_MAX - $tail - 3)).' … '.ltrim(mb_substr($name, -$tail));
    }

    private function key(string $s): string
    {
        return Str::lower(trim(preg_replace('/\s+/', ' ', Str::ascii($s))));
    }
}
