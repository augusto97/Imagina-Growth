<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Keys\Http;

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Intelligence\Ai\Keys\Jobs\SyncAiModelPricesJob;
use App\Domain\Intelligence\Ai\Keys\Models\AiProviderKey;
use App\Domain\Intelligence\Ai\Keys\Support\AiKeyCheck;
use App\Domain\Intelligence\Ai\Keys\Support\AiKeyMessages;
use App\Domain\Intelligence\Ai\Keys\Support\AiKeyStatus;
use App\Domain\Intelligence\Ai\Keys\Support\AiPrices;
use App\Domain\Intelligence\Ai\Keys\Support\AiProviders;
use App\Domain\Intelligence\Ai\Keys\Support\AiRouting;
use App\Domain\Intelligence\Ai\Support\AiAccess;
use App\Domain\Intelligence\Ai\Support\AiAvailability;
use App\Domain\Intelligence\Ai\Support\AiMeter;
use App\Domain\Intelligence\Ai\Support\AiModels;
use App\Domain\Intelligence\Ai\Support\AiRouter;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Ajustes → IA de un negocio (0.70.0): qué incluye la plataforma, la clave propia por proveedor (Anthropic, OpenAI,
 * Google Gemini u OpenRouter) y qué modelo usa cada cosa con esa clave. Ver: `ws.viewDashboards`; cambiar:
 * `ws.manageWorkspace`. La clave se revisa con el proveedor antes de guardarla, va cifrada y nunca vuelve en la
 * respuesta ni en la auditoría (solo los últimos 4 caracteres).
 */
final class AiSettingsController
{
    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly AiRouter $router,
    ) {}

    /** GET ai/settings */
    public function show(AiAvailability $availability, AiMeter $meter, Entitlements $entitlements): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');

        return response()->json($this->data($availability, $meter, $entitlements));
    }

    /** POST ai/keys {provider, key}: conectar (o cambiar) la clave de un proveedor. */
    public function connect(Request $request, AiKeyCheck $check, RecordAuditLog $audit, AiAvailability $availability, AiMeter $meter, Entitlements $entitlements): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        if (! AiAccess::ownKeysAllowed()) {
            abort(403, __('La plataforma no permite conectar claves propias de IA.'));
        }
        $data = $request->validate([
            'provider' => ['required', Rule::in(AiProviders::ALL)],
            'key' => ['required', 'string', 'min:8', 'max:300', 'regex:/^\S+$/'],
        ]);
        $provider = (string) $data['provider'];
        $secret = trim((string) $data['key']);
        $result = $check->check($provider, $secret);
        if (! $result['ok']) {
            throw ValidationException::withMessages(['key' => $result['message'].($result['detail'] !== null ? ' ('.$result['detail'].')' : '')]);
        }
        $workspace = $this->current->get();
        $key = AiProviderKey::query()->firstOrNew(['provider' => $provider]);
        $created = ! $key->exists;
        $key->fill([
            'workspace_id' => $workspace->id, 'secret' => $secret, 'hint' => mb_substr($secret, -4), 'models' => $result['models'],
            'status' => 'active', 'last_error' => null, 'checked_at' => now(), 'failed_at' => null,
            'created_by' => $key->created_by ?? (string) $request->user()?->getAuthIdentifier(),
        ])->save();
        AiRouter::forget($workspace->id);
        // 0.71.0: sin la lista de precios (o vieja), se trae ya para estimar lo que gaste con OpenAI o Gemini.
        if (AiPrices::estimated($provider) && SyncAiModelPricesJob::stale()) {
            SyncAiModelPricesJob::dispatch();
        }
        $audit->handle($created ? 'ai.key_connected' : 'ai.key_updated', $key, ['provider' => $provider, 'hint' => $key->hint, 'models' => count($result['models'])],
            $workspace->id, null, (string) $request->user()?->getAuthIdentifier());

        return response()->json($this->data($availability, $meter, $entitlements), $created ? 201 : 200);
    }

    /** POST ai/keys/{provider}/check: vuelve a probar la clave guardada y actualiza su lista de modelos. */
    public function check(string $provider, AiKeyCheck $check, AiAvailability $availability, AiMeter $meter, Entitlements $entitlements): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $key = AiProviderKey::query()->where('provider', $provider)->first() ?? abort(404);
        $result = $check->check($key->provider, $key->secret);
        $key->forceFill($result['ok']
            ? ['status' => 'active', 'last_error' => null, 'models' => $result['models'], 'checked_at' => now(), 'failed_at' => null]
            : ['status' => 'error', 'last_error' => mb_substr((string) $result['code'].' · '.($result['detail'] ?? $result['message']), 0, 400), 'checked_at' => now(), 'failed_at' => now()]
        )->save();
        AiRouter::forget($key->workspace_id);

        return response()->json(['ok' => $result['ok'], 'message' => $result['message']] + $this->data($availability, $meter, $entitlements));
    }

    /** DELETE ai/keys/{provider}: quita la clave; lo que usaba ese proveedor vuelve a lo de la plataforma. */
    public function disconnect(Request $request, string $provider, RecordAuditLog $audit, AiAvailability $availability, AiMeter $meter, Entitlements $entitlements): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $key = AiProviderKey::query()->where('provider', $provider)->first() ?? abort(404);
        $workspace = $this->current->get();
        DB::transaction(function () use ($key, $workspace, $provider): void {
            $key->delete();
            $choices = AiRouting::read($workspace->settings);
            $keep = fn (?array $c): ?array => $c !== null && $c['provider'] === $provider ? null : $c;
            $this->saveChoices($workspace, ['main' => $keep($choices['main']), 'fast' => $keep($choices['fast']),
                'features' => array_filter($choices['features'], fn (array $c) => $c['provider'] !== $provider)]);
        });
        AiRouter::forget($workspace->id);
        $audit->handle('ai.key_disconnected', $key, ['provider' => $provider, 'hint' => $key->hint], $workspace->id, null, (string) $request->user()?->getAuthIdentifier());

        return response()->json($this->data($availability, $meter, $entitlements));
    }

    /**
     * PUT ai/models {main, fast, features: {función: elección|null}}: qué modelo usa cada cosa. Cada elección es
     * `{provider, model, effort}` con un proveedor conectado y un modelo de su lista, o `{provider: "platform"}`; null es
     * «como su grupo» (en una función) o «lo de la plataforma» (en un grupo).
     */
    public function models(Request $request, RecordAuditLog $audit, AiAvailability $availability, AiMeter $meter, Entitlements $entitlements): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $request->validate([
            'main' => ['nullable', 'array'],
            'fast' => ['nullable', 'array'],
            'features' => ['nullable', 'array'],
        ]);
        $workspace = $this->current->get();
        $keys = $this->router->keys($workspace->id);
        $features = AiModels::features();
        $clean = ['main' => $this->choice($request->input('main'), 'main', $keys), 'fast' => $this->choice($request->input('fast'), 'fast', $keys), 'features' => []];
        foreach ((array) $request->input('features', []) as $feature => $choice) {
            if (! is_string($feature) || ! isset($features[$feature])) {
                throw ValidationException::withMessages(['features' => __('No existe la función «:feature».', ['feature' => (string) $feature])]);
            }
            $value = $this->choice($choice, "features.{$feature}", $keys);
            if ($value !== null) {
                $clean['features'][$feature] = $value;
            }
        }
        $this->saveChoices($workspace, $clean);
        AiRouter::forget($workspace->id);
        $this->forgetUnusedModels($workspace->id);
        $audit->handle('ai.models_updated', $workspace, [
            'main' => self::label($clean['main']), 'fast' => self::label($clean['fast']),
            'features' => array_map(fn (array $c) => self::label($c), $clean['features']),
        ], $workspace->id, null, (string) $request->user()?->getAuthIdentifier());

        return response()->json($this->data($availability, $meter, $entitlements));
    }

    /** PUT ai/budget {monthly_usd: número|null}: el tope mensual opcional de la clave propia (0.78.0); null lo quita. */
    public function budget(Request $request, RecordAuditLog $audit, AiAvailability $availability, AiMeter $meter, Entitlements $entitlements): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $data = $request->validate(['monthly_usd' => ['present', 'nullable', 'numeric', 'min:1', 'max:100000']]);
        $workspace = $this->current->get();
        $limit = $data['monthly_usd'] === null ? null : round((float) $data['monthly_usd'], 2);
        $before = $meter->ownBudget($workspace);
        $settings = $workspace->settings ?? [];
        data_set($settings, AiMeter::OWN_BUDGET, $limit);
        $workspace->settings = $settings;
        $workspace->save();
        AiRouter::forget($workspace->id);
        $audit->handle('ai.own_budget_updated', $workspace, ['before_usd' => $before, 'after_usd' => $limit], $workspace->id, null, (string) $request->user()?->getAuthIdentifier());

        return response()->json($this->data($availability, $meter, $entitlements));
    }

    /**
     * @param  array<string, array{status: string, hint: string|null, last_error: string|null, models: list<string>}>  $keys
     * @return array{provider: string, model: string, effort: string|null}|null
     */
    private function choice(mixed $input, string $field, array $keys): ?array
    {
        if ($input === null || $input === []) {
            return null;
        }
        $choice = AiRouting::clean($input);
        if ($choice === null) {
            throw ValidationException::withMessages([$field => __('Elige un proveedor y un modelo válidos.')]);
        }
        if ($choice['provider'] === AiRouting::PLATFORM) {
            if (! AiAccess::platformPays()) {
                throw ValidationException::withMessages([$field => __('La plataforma no incluye IA: elige un modelo de tu clave.')]);
            }

            return $choice;
        }
        $key = $keys[$choice['provider']] ?? null;
        if ($key === null) {
            throw ValidationException::withMessages([$field => __('Conecta primero tu clave de :provider.', ['provider' => AiProviders::label($choice['provider'])])]);
        }
        if (! AiProviders::offers($choice['provider'], $choice['model'], $key['models'])) {
            throw ValidationException::withMessages([$field => __('Tu clave de :provider no tiene el modelo :model. Vuelve a probar la clave para actualizar la lista.', [
                'provider' => AiProviders::label($choice['provider']), 'model' => $choice['model'],
            ])]);
        }
        $wanted = is_array($input) && is_string($input['effort'] ?? null) && $input['effort'] !== '' ? $input['effort'] : null;
        if ($wanted !== null && $choice['effort'] === null) {
            throw ValidationException::withMessages([$field => __('El modelo :model no admite ese esfuerzo.', ['model' => $choice['model']])]);
        }

        return $choice;
    }

    /** El problema era de un modelo que ya nadie usa: se quita el error y la próxima respuesta avisa que quedó resuelto (0.77.0). */
    private function forgetUnusedModels(string $workspaceId): void
    {
        $used = [];
        foreach (array_keys(AiModels::features()) as $feature) {
            $route = $this->router->route($workspaceId, $feature);
            if ($route !== null && $route->own) {
                $used[$route->provider.'|'.$route->model] = true;
            }
        }
        foreach (AiProviderKey::query()->where('status', 'error')->get() as $key) {
            $problem = AiKeyStatus::problem($key->alert_state);
            if ($problem !== null && in_array($problem['code'], AiKeyStatus::MODEL_SIDE, true) && ! isset($used[$key->provider.'|'.$problem['model']])) {
                $key->forceFill(['status' => 'active', 'last_error' => null, 'failed_at' => null])->save();
                AiRouter::forget($workspaceId);
            }
        }
    }

    /** @param array{main: array<string, mixed>|null, fast: array<string, mixed>|null, features: array<string, array<string, mixed>>} $choices */
    private function saveChoices(Workspace $workspace, array $choices): void
    {
        $settings = $workspace->settings ?? [];
        data_set($settings, AiRouting::SETTING, $choices);
        $workspace->settings = $settings;
        $workspace->save();
    }

    /** @param array{provider: string, model: string, effort: string|null}|null $choice */
    private static function label(?array $choice): ?string
    {
        if ($choice === null) {
            return null;
        }

        return $choice['provider'] === AiRouting::PLATFORM ? 'platform' : $choice['provider'].':'.$choice['model'].($choice['effort'] !== null ? ':'.$choice['effort'] : '');
    }

    /** @return array<string, mixed> */
    private function data(AiAvailability $availability, AiMeter $meter, Entitlements $entitlements): array
    {
        $workspace = $this->current->get();
        $keys = $this->router->keys($workspace->id);
        $rows = AiProviderKey::query()->get()->keyBy('provider');
        $providers = [];
        foreach (AiProviders::ALL as $provider) {
            $row = $rows->get($provider);
            $key = $keys[$provider] ?? null;
            $providers[] = [
                'key' => $provider,
                'label' => AiProviders::label($provider),
                'connected' => $row instanceof AiProviderKey,
                'hint' => $row?->hint,
                'status' => $row?->status,
                'error' => $row !== null && $row->status === 'error' ? $this->keyError($provider, $row->last_error) : null,
                'checked_at' => $row?->checked_at?->toIso8601String(),
                'models' => $provider === AiProviders::ANTHROPIC ? AiModels::ids() : ($key['models'] ?? []),
                'efforts' => AiProviders::efforts($provider, ''),
            ];
        }
        $features = [];
        foreach (AiModels::features() as $feature => $tier) {
            $platform = AiModels::resolve($feature);
            $route = $this->router->route($workspace->id, $feature);
            $features[] = [
                'key' => $feature, 'tier' => $tier,
                'platform' => ['model' => $platform['model'], 'effort' => $platform['effort']],
                'effective' => $route === null ? null : ['provider' => $route->own ? $route->provider : AiRouting::PLATFORM, 'model' => $route->model, 'effort' => $route->effort, 'own' => $route->own],
            ];
        }
        $models = [];
        foreach (AiModels::catalog() as $id => $entry) {
            $price = (array) config("igr-ai.pricing.{$id}", []);
            $models[] = ['id' => $id, 'efforts' => $entry['efforts'], 'input_usd' => (float) ($price['input'] ?? 0), 'output_usd' => (float) ($price['output'] ?? 0)];
        }

        return [
            'access' => [
                'enabled' => AiAccess::enabled(),
                'billing' => AiAccess::billing(),
                'platform_pays' => AiAccess::platformPays(),
                'own_keys' => AiAccess::ownKeysAllowed(),
            ],
            'platform' => [
                'main' => array_intersect_key(AiModels::resolve('sales_agent'), ['model' => 1, 'effort' => 1]),
                'fast' => array_intersect_key(AiModels::resolve('inbound_classifier'), ['model' => 1, 'effort' => 1]),
                'budget_usd' => round($meter->budget($workspace->id), 2),
                'spent_usd' => round($meter->spentThisMonth($workspace->id), 4),
            ],
            'own_spent_usd' => round($meter->ownSpentThisMonth($workspace->id), 4),
            'own_budget_usd' => $meter->ownBudget($workspace->fresh()),
            'reason' => $availability->reason($workspace->id),
            'providers' => $providers,
            'choices' => AiRouting::read($workspace->fresh()?->settings),
            'features' => $features,
            'claude_models' => $models,
            'can_manage' => Gate::allows('ws.manageWorkspace'),
            'mcp' => [
                'in_plan' => $entitlements->allows($workspace, 'mcp'),
                'url' => rtrim((string) config('app.url'), '/').'/api/mcp',
                // Cada persona conecta el suyo (0.90.0): los pasos están en el estudio del agente, que abre quien usa la bandeja.
                'can_connect' => Gate::allows('ws.useInbox'),
            ],
        ];
    }

    /**
     * El motivo guardado («auth · 401 · …») en palabras para el negocio, con el detalle técnico aparte.
     *
     * @return array{code: string, message: string, detail: string|null}
     */
    private function keyError(string $provider, ?string $stored): array
    {
        $stored = (string) $stored;
        $code = trim((string) strtok($stored, '·'));

        return ['code' => $code !== '' ? $code : 'other', 'message' => AiKeyMessages::for($provider, $code !== '' ? $code : 'other'),
            'detail' => trim(mb_substr($stored, strlen($code) + 2)) ?: null];
    }
}
