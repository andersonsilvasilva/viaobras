<?php

namespace App\Modules\Projects\Http\Resources;

use App\Models\Project;
use App\Modules\Registry\Http\Resources\AddressResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Obra. `access_level` = nível efetivo do usuário que consulta (o frontend habilita/desabilita ações por ele).
 * Equipe mostra só nome, função e período (sem CPF/contatos do funcionário).
 *
 * @mixin Project
 */
class ProjectResource extends JsonResource
{
    /** Nível efetivo de quem consulta (view/edit/manage); definido pelo controller. */
    public ?string $viewerLevel = null;

    public function withViewerLevel(?string $level): static
    {
        $this->viewerLevel = $level;

        return $this;
    }

    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'code' => $this->code,
            'name' => $this->name,
            'description' => $this->description,
            'status' => $this->status,
            'progress' => $this->progress,
            'contract_value' => $this->contract_value,
            'built_area' => $this->built_area,
            'duration_months' => $this->duration_months,
            'cno' => $this->cno,
            'social_charges_regime' => $this->social_charges_regime,
            'site_address' => $this->whenLoaded('siteAddress', fn () => $this->siteAddress ? new AddressResource($this->siteAddress) : null),
            'start_date' => $this->start_date?->toDateString(),
            'expected_end_date' => $this->expected_end_date?->toDateString(),
            'actual_end_date' => $this->actual_end_date?->toDateString(),
            'access_level' => $this->when($this->viewerLevel !== null, fn () => $this->viewerLevel),
            'company' => $this->whenLoaded('company', fn () => ['uuid' => $this->company->uuid, 'legal_name' => $this->company->legal_name]),
            'customer' => $this->whenLoaded('customer', fn () => $this->customer?->only(['uuid', 'name'])),
            'technical_manager' => $this->whenLoaded('technicalManager', fn () => $this->technicalManager?->only(['uuid', 'name'])),
            'foreman' => $this->whenLoaded('foreman', fn () => $this->foreman?->only(['uuid', 'name'])),
            // painel de obras (A-46): efetivos = equipe com vínculo em aberto; dias decorridos desde o início até hoje (ou o término real)
            'active_members' => $this->when($this->active_members !== null, fn () => (int) $this->active_members),
            'elapsed_days' => $this->elapsedDays(),
            // 6C: RDOs criados (exige diary.view) e atividades atrasadas (exige schedules.view)
            'diaries_count' => $this->when($this->diaries_count !== null, fn () => (int) $this->diaries_count),
            'late_tasks' => $this->when($this->late_tasks !== null, fn () => (int) $this->late_tasks),
            // custos da obra (exige finance.view): total, pago, vencendo hoje e pago hoje, em texto exato
            'cost_total' => $this->when($this->cost_total !== null, fn () => number_format((float) $this->cost_total, 2, '.', '')),
            'cost_paid' => $this->when($this->cost_paid !== null, fn () => number_format((float) $this->cost_paid, 2, '.', '')),
            'due_today' => $this->when($this->due_today !== null, fn () => number_format((float) $this->due_today, 2, '.', '')),
            'paid_today' => $this->when($this->paid_today !== null, fn () => number_format((float) $this->paid_today, 2, '.', '')),
            'addresses' => AddressResource::collection($this->whenLoaded('addresses')),
            'phases' => $this->whenLoaded('phases', fn () => $this->phases->sortBy(['sort_order', 'id'])->values()->map(fn ($p) => [
                'id' => $p->id, 'parent_id' => $p->parent_id, 'name' => $p->name, 'sort_order' => $p->sort_order,
                'planned_start' => $p->planned_start?->toDateString(), 'planned_end' => $p->planned_end?->toDateString(),
            ])),
            'members' => $this->whenLoaded('members', fn () => $this->members->map(fn ($m) => [
                'id' => $m->id, 'employee' => $m->employee?->only(['uuid', 'name']), 'role' => $m->role,
                'started_on' => $m->started_on?->toDateString(), 'ended_on' => $m->ended_on?->toDateString(),
            ])),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    private function elapsedDays(): int
    {
        if ($this->start_date === null || $this->start_date->isFuture()) {
            return 0;
        }
        $end = $this->actual_end_date ?? now()->startOfDay();

        return max(0, (int) $this->start_date->diffInDays($end));
    }
}
