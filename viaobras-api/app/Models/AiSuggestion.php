<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Sugestão da IA aguardando revisão humana (nunca aplicada sozinha). Gravada só pelo módulo de planejamento. */
class AiSuggestion extends Model
{
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'reviewed_at' => 'datetime'];
    }
}
