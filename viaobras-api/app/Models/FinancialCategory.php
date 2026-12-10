<?php

namespace App\Models;

use App\Modules\Registry\Concerns\HasPublicUuid;
use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Categoria de receita ou despesa (Fase 8A). Sem exclusão: fica inativa. */
class FinancialCategory extends Model
{
    use BelongsToTenant, HasPublicUuid;

    public const KINDS = ['income', 'expense'];

    public const MAX_LEVELS = 3;

    protected $fillable = ['parent_id', 'name', 'kind', 'status'];

    protected $attributes = ['status' => 'active'];

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** 1 para a categoria principal. */
    public function level(): int
    {
        return $this->parent_id === null ? 1 : $this->parent->level() + 1;
    }

    /**
     * Os ids pedidos mais os de todas as subcategorias deles.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    public static function withDescendants(array $ids): array
    {
        $found = $ids;
        while ($ids !== []) {
            $ids = self::query()->whereIn('parent_id', $ids)->pluck('id')->all();
            $found = [...$found, ...$ids];
        }

        return $found;
    }

    /** @return array<string, mixed> */
    public function summary(): array
    {
        return [...$this->only(['uuid', 'name', 'kind', 'status']), 'parent_uuid' => $this->parent?->uuid];
    }
}
