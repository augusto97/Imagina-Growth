<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Http;

use App\Domain\Intelligence\Ai\Agent\Gallery\ActionGallery;
use App\Domain\Intelligence\Ai\Agent\Gallery\AppActions;
use App\Domain\Intelligence\Ai\Agent\Gallery\AppProblem;
use App\Domain\Intelligence\Ai\Agent\Gallery\GalleryApp;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Las acciones listas para elegir (0.90.0, docs/diseno/conexiones-abiertas.md §3): la lista, lo que hay para elegir en esa app, probar antes de
 * guardar, crear y cambiar. Todo con `ws.manageWorkspace`: se pega una clave del negocio. Lo demás (encender, pausar, borrar y el historial) es
 * de `AgentActionController`, igual que en las demás.
 *
 * Un problema con la otra app contesta 422 con su motivo, qué pasó y qué lo arregla (`problem`, `AppProblem`).
 */
final class AppActionController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly AppActions $apps) {}

    /** GET agent/action-gallery */
    public function index(): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');

        return response()->json(['apps' => array_values(array_map(fn (GalleryApp $a): array => $a->present(), ActionGallery::all()))]);
    }

    /** POST agent/app-actions/options {template, input, inputs, query?, action?}: lo que hay para elegir, o las columnas (`input: columns`). */
    public function options(Request $request): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');

        return $this->answer(fn (): array => $this->apps->options($this->current->get(), $request->all(), self::edited($request)));
    }

    /** POST agent/app-actions/test {…borrador, values, action?} */
    public function test(Request $request): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $data = $request->validate(['values' => ['sometimes', 'nullable', 'array', 'max:'.AgentAction::FIELDS_MAX]]);

        return $this->answer(fn (): array => $this->apps->test($this->current->get(), $request->all(), self::edited($request), (array) ($data['values'] ?? [])));
    }

    /** POST agent/app-actions {…borrador, activate?} */
    public function store(Request $request): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');

        return $this->save($request, null, 201);
    }

    /** PUT agent/app-actions/{action} {…borrador, activate?} */
    public function update(Request $request, string $action): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');

        return $this->save($request, self::find($action), 200);
    }

    private function save(Request $request, ?AgentAction $action, int $status): JsonResponse
    {
        $id = $request->user()?->getAuthIdentifier();

        return $this->answer(fn (): array => ['action' => AgentActionController::present($this->apps->save($this->current->get(), $action, $request->all(), $request->boolean('activate'), is_string($id) ? $id : null))], $status);
    }

    /** La que se está cambiando: de ella salen las claves que no se vuelven a pegar. */
    private static function edited(Request $request): ?AgentAction
    {
        $data = $request->validate(['action' => ['sometimes', 'nullable', 'string', 'regex:/^aga_[0-9A-Z]{26}$/']]);

        return is_string($data['action'] ?? null) ? self::find($data['action']) : null;
    }

    private static function find(string $publicId): AgentAction
    {
        return AgentAction::findByPublicId($publicId) ?? abort(404);
    }

    /** @param callable(): array<string, mixed> $do */
    private function answer(callable $do, int $status = 200): JsonResponse
    {
        try {
            return response()->json($do(), $status);
        } catch (AppProblem $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => 'app_'.$e->reason, 'problem' => $e->toArray()], 422);
        }
    }
}
