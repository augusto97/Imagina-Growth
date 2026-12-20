<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Keys\Http;

use App\Domain\Intelligence\Ai\Keys\Actions\SaveOwnAiPrice;
use App\Domain\Intelligence\Ai\Keys\Actions\SyncAiModelPrices;
use App\Domain\Intelligence\Ai\Keys\Support\AiPrices;
use App\Domain\Intelligence\Ai\Keys\Support\AiProviders;
use App\Domain\Intelligence\Ai\Support\AiRouter;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Los precios de los modelos para un negocio (0.71.0, Ajustes → IA): la lista con la que se calcula lo que va del mes
 * con su clave y la calculadora, y el precio propio de un modelo de OpenAI o Gemini. Ver: `ws.viewDashboards`;
 * cambiar: `ws.manageWorkspace`.
 */
final class AiPricesController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly AiRouter $router) {}

    /** GET ai/prices */
    public function show(): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');

        return response()->json($this->data());
    }

    /** PUT ai/prices {provider, model, input, output, cache_read?} — USD por millón de tokens. */
    public function save(Request $request, SaveOwnAiPrice $action, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $data = $request->validate([
            'provider' => ['required', Rule::in(AiPrices::ESTIMATED)],
            'model' => ['required', 'string', 'max:160', 'regex:/^[\w.:\/-]+$/'],
            'input' => ['required', 'numeric', 'min:0', 'max:'.AiPrices::MAX_PRICE],
            'output' => ['required', 'numeric', 'min:0', 'max:'.AiPrices::MAX_PRICE],
            'cache_read' => ['nullable', 'numeric', 'min:0', 'max:'.AiPrices::MAX_PRICE],
        ]);
        $workspace = $this->current->get();
        $price = AiPrices::clean($data) ?? ['input' => 0.0, 'output' => 0.0, 'cache_read' => null];
        $updated = $action->save($workspace, (string) $data['provider'], (string) $data['model'], $price);
        $audit->handle('ai.price_saved', $workspace, ['provider' => $data['provider'], 'model' => $data['model']] + $price,
            $workspace->id, null, (string) $request->user()?->getAuthIdentifier());

        return response()->json(['recalculated' => $updated] + $this->data());
    }

    /** DELETE ai/prices {provider, model}: vuelve al precio de la lista pública. */
    public function remove(Request $request, SaveOwnAiPrice $action, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $data = $request->validate([
            'provider' => ['required', Rule::in(AiPrices::ESTIMATED)],
            'model' => ['required', 'string', 'max:160'],
        ]);
        $workspace = $this->current->get();
        if (! isset(AiPrices::own($workspace->settings)[AiPrices::key((string) $data['provider'], (string) $data['model'])])) {
            abort(404);
        }
        $updated = $action->remove($workspace, (string) $data['provider'], (string) $data['model']);
        $audit->handle('ai.price_removed', $workspace, ['provider' => $data['provider'], 'model' => $data['model']],
            $workspace->id, null, (string) $request->user()?->getAuthIdentifier());

        return response()->json(['recalculated' => $updated] + $this->data());
    }

    /** @return array<string, mixed> */
    private function data(): array
    {
        $workspace = $this->current->get();
        $keys = $this->router->keys($workspace->id);
        // Claude, OpenAI y Gemini siempre (para comparar antes de conectar); OpenRouter, solo los modelos de su clave.
        $providers = [AiProviders::ANTHROPIC, AiProviders::OPENAI, AiProviders::GEMINI];
        $only = [];
        if (isset($keys[AiProviders::OPENROUTER])) {
            $providers[] = AiProviders::OPENROUTER;
            $only[AiProviders::OPENROUTER] = $keys[AiProviders::OPENROUTER]['models'];
        }
        $own = [];
        foreach (AiPrices::own($workspace->fresh()?->settings) as $key => $price) {
            [$provider, $model] = explode(':', $key, 2) + [1 => ''];
            $list = AiPrices::list($provider, $model);
            $own[] = ['provider' => $provider, 'model' => $model, ...$price, 'list' => $list === null ? null : ['input' => $list['input'], 'output' => $list['output'], 'cache_read' => $list['cache_read']]];
        }
        /** @var array{ok?: bool, at?: string}|null $status */
        $status = Cache::get(SyncAiModelPrices::STATUS_KEY);

        return [
            'catalog' => AiPrices::catalog($providers, $only),
            'own' => $own,
            'connected' => array_keys($keys),
            'estimated' => AiPrices::ESTIMATED,
            'synced_at' => is_array($status) && ($status['ok'] ?? false) ? ($status['at'] ?? null) : null,
            'can_manage' => Gate::allows('ws.manageWorkspace'),
        ];
    }
}
