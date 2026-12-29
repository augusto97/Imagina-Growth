<?php

declare(strict_types=1);

namespace App\Domain\Billing\Http;

use App\Domain\Billing\Models\Plan;
use App\Domain\Billing\Plans\PlanCatalog;
use App\Domain\Billing\Plans\SavePlan;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Planes en el panel de la plataforma (solo superadmin): crear, editar, archivar y restaurar. No se borran: hay
 * cuentas y facturas que los nombran. Un plan archivado no se asigna a cuentas nuevas ni se muestra al cliente.
 */
final class PlatformPlansController
{
    /** Los topes que se editan; `ai_agents` (0.23.0): agentes con una función además del principal. */
    public const LIMITS = ['emails', 'ai_budget_usd', 'users', 'api_requests_per_minute', 'ai_agents'];

    public function __construct(private readonly SavePlan $save, private readonly RecordAuditLog $audit) {}

    /** GET /api/platform/plans */
    public function index(): JsonResponse
    {
        $counts = Account::query()->whereNotNull('plan_id')->selectRaw('plan_id, COUNT(*) AS n')->groupBy('plan_id')->pluck('n', 'plan_id');
        $noPlan = PlanCatalog::noPlanId();

        return response()->json([
            'plans' => Plan::query()->orderByRaw('archived_at IS NOT NULL')->orderBy('price_usd')->get()->map(fn (Plan $p) => $p->toPublicArray() + [
                'public' => $p->public, 'no_plan' => $p->id === $noPlan, 'accounts' => (int) ($counts[$p->id] ?? 0),
            ])->all(),
            'modules' => PlanCatalog::modules(),
            'limits' => self::LIMITS,
        ]);
    }

    /** POST /api/platform/plans */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['id' => ['required', 'string', 'max:40', 'regex:/^[a-z0-9_]+$/', Rule::unique('plans', 'id')]] + self::rules());
        $plan = $this->save->create($data['id'], self::payload($data), self::actor($request));

        return response()->json(['plan' => $plan->toPublicArray() + ['public' => $plan->public, 'accounts' => 0]], 201);
    }

    /** PATCH /api/platform/plans/{plan} */
    public function update(Request $request, string $plan): JsonResponse
    {
        $model = Plan::query()->findOrFail($plan);
        $data = $request->validate(self::rules());
        $model = $this->save->update($model, self::payload($data), self::actor($request));

        return response()->json(['plan' => $model->toPublicArray() + ['public' => $model->public]]);
    }

    /**
     * POST /api/platform/plans/sync: crea los planes incluidos que falten, sin pisar los editados (lo de
     * `igr:plans:sync --missing`, sin consola).
     */
    public function syncMissing(Request $request, PlanCatalog $catalog): JsonResponse
    {
        $created = $catalog->sync(false);
        if ($created > 0) {
            $this->audit->handle('platform.plans_synced', null, ['created' => $created], null, null, self::actor($request)?->id);
        }

        return response()->json(['created' => $created] + $this->index()->getData(true));
    }

    /** POST /api/platform/plans/{plan}/archive | restore */
    public function archive(Request $request, string $plan, string $action): JsonResponse
    {
        $model = Plan::query()->findOrFail($plan);
        $model->forceFill(['archived_at' => $action === 'archive' ? now() : null])->save();
        $this->audit->handle('platform.plan_'.($action === 'archive' ? 'archived' : 'restored'), $model, ['id' => $model->id], null, null, self::actor($request)?->id);

        return response()->json(['plan' => $model->toPublicArray() + ['public' => $model->public]]);
    }

    /** @return array<string, mixed> */
    private static function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:80'],
            'metric' => ['required', Rule::in(Plan::METRICS)],
            'included' => ['required', 'integer', 'min:0', 'max:100000000'],
            'included_contacts' => ['nullable', 'required_if:metric,'.Plan::EITHER, 'integer', 'min:0', 'max:100000000'],
            'modules' => ['present', 'array'],
            'modules.*' => ['string', Rule::in(PlanCatalog::modules())],
            'limits' => ['present', 'array'],
            'limits.emails' => ['nullable', 'integer', 'min:0'],
            'limits.ai_budget_usd' => ['nullable', 'numeric', 'min:0'],
            'limits.users' => ['nullable', 'integer', 'min:1'],
            'limits.api_requests_per_minute' => ['nullable', 'integer', 'min:1'],
            'limits.ai_agents' => ['nullable', 'integer', 'min:0', 'max:'.max(0, (int) config('igr-ai.agents.max', 10))],
            'price_usd' => ['required', 'numeric', 'min:0'],
            'price_cop' => ['nullable', 'numeric', 'min:0'],
            // Plan de agencia (0.72.0): clientes incluidos en el precio y lo que paga cada uno más.
            'clients_included' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'extra_client_usd' => ['nullable', 'required_with:clients_included', 'numeric', 'min:0'],
            'extra_client_cop' => ['nullable', 'numeric', 'min:0'],
            'ai_by_consumption' => ['nullable', 'boolean'],
            'plus_tax' => ['sometimes', 'boolean'],
            'public' => ['required', 'boolean'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{name: string, metric: string, included: int, modules: list<string>, limits: array<string, int|float|null>, price_usd: float|int|string, price_cop: float|int|string|null, included_contacts: int|null, clients_included: int|null, extra_client_usd: string|null, extra_client_cop: string|null, ai_by_consumption: bool, plus_tax?: bool, public: bool}
     */
    private static function payload(array $data): array
    {
        $agency = isset($data['clients_included']);
        $limits = [];
        foreach (self::LIMITS as $key) {
            $value = $data['limits'][$key] ?? null;
            $limits[$key] = $value === null || $value === '' ? null : ($key === 'ai_budget_usd' ? (float) $value : (int) $value);
        }

        return [
            'name' => (string) $data['name'],
            'metric' => (string) $data['metric'],
            'included' => (int) $data['included'],
            'included_contacts' => $data['metric'] === Plan::EITHER ? (int) $data['included_contacts'] : null,
            'modules' => array_values(array_map('strval', (array) $data['modules'])),
            'limits' => $limits,
            'price_usd' => (string) $data['price_usd'],
            'price_cop' => isset($data['price_cop']) ? (string) $data['price_cop'] : null,
            'clients_included' => $agency ? (int) $data['clients_included'] : null,
            'extra_client_usd' => $agency ? (string) $data['extra_client_usd'] : null,
            'extra_client_cop' => $agency && isset($data['extra_client_cop']) ? (string) $data['extra_client_cop'] : null,
            'ai_by_consumption' => (bool) ($data['ai_by_consumption'] ?? false),
            'public' => (bool) $data['public'],
        ] + (isset($data['plus_tax']) ? ['plus_tax' => (bool) $data['plus_tax']] : []);
    }

    private static function actor(Request $request): ?User
    {
        $user = $request->user();

        return $user instanceof User ? $user : null;
    }
}
