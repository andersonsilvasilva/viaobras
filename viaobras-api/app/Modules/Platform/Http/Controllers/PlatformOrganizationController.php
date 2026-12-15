<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Modules\Platform\Services\OrganizationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PlatformOrganizationController extends Controller
{
    public function __construct(private readonly OrganizationService $organizations) {}

    public function index(): JsonResponse
    {
        // ponytail: contagens por organização; paginar e agregar quando passar de algumas centenas
        $data = Tenant::query()->orderBy('name')->get()->map(fn (Tenant $t) => $this->organizations->summary($t))->values();
        $plans = collect(config('viaobras.plans'))->map(fn (array $plan, string $key) => ['key' => $key, ...$plan])->values();

        return response()->json(['data' => $data, 'plans' => $plans]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:150'],
            'admin_email' => ['required', 'string', 'email', 'max:190'],
            ...$this->planRules(),
        ]);

        [$tenant, $sent] = $this->organizations->create($request->user(), $data['name'], $data['admin_email'], $this->plan($data));

        return response()->json(['data' => $this->organizations->summary($tenant), 'email_sent' => $sent], 201);
    }

    public function update(Request $request, string $uuid): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'min:3', 'max:150'], 'email' => ['nullable', 'string', 'email', 'max:190']]);
        $tenant = $this->find($uuid);
        $this->organizations->rename($request->user(), $tenant, $data['name'], $data['email'] ?? null);

        return response()->json(['data' => $this->organizations->summary($tenant->refresh())]);
    }

    public function destroy(Request $request, string $uuid): JsonResponse
    {
        $data = $request->validate(['confirm_name' => ['required', 'string', 'max:150']]);
        $this->organizations->delete($request->user(), $this->find($uuid), $data['confirm_name']);

        return response()->json(['message' => 'Organização excluída.']);
    }

    public function suspend(Request $request, string $uuid): JsonResponse
    {
        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:300']])['reason'];
        $tenant = $this->find($uuid);
        $this->organizations->setAccess($request->user(), $tenant, false, trim($reason));

        return response()->json(['data' => $this->organizations->summary($tenant->refresh())]);
    }

    public function reactivate(Request $request, string $uuid): JsonResponse
    {
        $tenant = $this->find($uuid);
        $this->organizations->setAccess($request->user(), $tenant, true, null);

        return response()->json(['data' => $this->organizations->summary($tenant->refresh())]);
    }

    public function updatePlan(Request $request, string $uuid): JsonResponse
    {
        $tenant = $this->find($uuid);
        $this->organizations->changePlan($request->user(), $tenant, $this->plan($request->validate($this->planRules())));

        return response()->json(['data' => $this->organizations->summary($tenant->refresh())]);
    }

    public function inviteAdmin(Request $request, string $uuid): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'email', 'max:190']]);
        $tenant = $this->find($uuid);
        $sent = $this->organizations->inviteAdmin($request->user(), $tenant, $data['email']);

        return response()->json(['data' => $this->organizations->summary($tenant), 'email_sent' => $sent], 201);
    }

    private function find(string $uuid): Tenant
    {
        return Tenant::query()->where('uuid', $uuid)->firstOrFail();
    }

    /** @return array<string, array<int, mixed>> */
    private function planRules(): array
    {
        return [
            'plan' => ['present', 'nullable', Rule::in(array_keys(config('viaobras.plans')))],
            'max_users' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'max_active_projects' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{plan: ?string, max_users: ?int, max_active_projects: ?int}
     */
    private function plan(array $data): array
    {
        return [
            'plan' => $data['plan'],
            'max_users' => isset($data['max_users']) ? (int) $data['max_users'] : null,
            'max_active_projects' => isset($data['max_active_projects']) ? (int) $data['max_active_projects'] : null,
        ];
    }
}
