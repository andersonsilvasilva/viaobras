<?php

namespace App\Models;

use App\Modules\Registry\Concerns\HasPublicUuid;
use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * RDO — Relatório Diário de Obra (Fase 6C, FASE6C_MODELO.md). Obra, número, data e autor são fixados na criação;
 * situação, envio e aprovação são gravados só pelo ConstructionDiaryWorkflow (não preenchíveis). Só o rascunho muda.
 */
class ConstructionDiary extends Model
{
    use BelongsToTenant, HasPublicUuid, SoftDeletes;

    public const STATUSES = ['draft', 'submitted', 'approved'];

    public const WEATHER = ['clear', 'cloudy', 'rain', 'none'];

    protected $fillable = [
        'weather_morning', 'weather_afternoon', 'weather_night',
        'workable_morning', 'workable_afternoon', 'workable_night', 'productive_hours', 'notes',
    ];

    protected $attributes = ['status' => 'draft', 'workable_morning' => true, 'workable_afternoon' => true, 'workable_night' => true];

    protected function casts(): array
    {
        return [
            'number' => 'integer', 'diary_date' => 'date', 'productive_hours' => 'array',
            'workable_morning' => 'boolean', 'workable_afternoon' => 'boolean', 'workable_night' => 'boolean',
            'submitted_at' => 'datetime', 'approved_at' => 'datetime',
        ];
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    /** D-P74: permitido, mas sempre sinalizado. */
    public function wasApprovedByAuthor(): bool
    {
        return $this->status === 'approved' && (int) $this->approved_by === (int) $this->author_id;
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function labor(): HasMany
    {
        return $this->hasMany(DiaryLabor::class, 'diary_id')->orderBy('id');
    }

    public function absences(): HasMany
    {
        return $this->hasMany(DiaryAbsence::class, 'diary_id')->orderBy('description');
    }

    public function equipment(): HasMany
    {
        return $this->hasMany(DiaryEquipment::class, 'diary_id')->orderBy('id');
    }

    public function activities(): HasMany
    {
        return $this->hasMany(DiaryActivity::class, 'diary_id')->orderBy('id');
    }

    public function materials(): HasMany
    {
        return $this->hasMany(DiaryMaterial::class, 'diary_id')->orderBy('id');
    }

    public function occurrences(): HasMany
    {
        return $this->hasMany(DiaryOccurrence::class, 'diary_id')->orderBy('id');
    }

    public function visits(): HasMany
    {
        return $this->hasMany(DiaryVisit::class, 'diary_id')->orderBy('id');
    }

    public function history(): HasMany
    {
        return $this->hasMany(ConstructionDiaryHistory::class, 'diary_id')->orderBy('changed_at')->orderBy('id');
    }
}
