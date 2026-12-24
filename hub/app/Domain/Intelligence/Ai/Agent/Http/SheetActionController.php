<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Http;

use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Sheets\SheetActions;
use App\Domain\Intelligence\Ai\Agent\Sheets\SheetDraft;
use App\Domain\Intelligence\Ai\Agent\Sheets\SheetProblem;
use App\Domain\Sheets\Support\SheetTable;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Las acciones que usan una hoja del negocio (0.90.0, docs/diseno/conexiones-abiertas.md §2.3 y §2.4): ver la hoja, probar antes de guardar,
 * crear, cambiar y leerla ahora. Todo con `ws.manageWorkspace`. Lo demás (la lista, encender, pausar, borrar y el historial) es de
 * `AgentActionController`, igual que en las demás.
 *
 * Un problema con la hoja contesta 422 con su motivo, qué pasó y qué lo arregla (`problem`, `SheetProblem`).
 */
final class SheetActionController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly SheetActions $sheets) {}

    /** GET agent/sheet-actions/table?file=&tab=&row=&now=&action=: los títulos, las primeras filas y qué se propone para cada columna. */
    public function table(Request $request): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $data = $request->validate([
            'file' => ['required', 'string', 'max:128'], 'tab' => ['required', 'integer', 'min:0'],
            'row' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:'.(SheetTable::HEADER_ROWS - 1)], 'now' => ['sometimes', 'boolean'],
            'action' => ['sometimes', 'nullable', 'string', 'regex:/^aga_[0-9A-Z]{26}$/'],
        ]);
        $action = isset($data['action']) ? self::find((string) $data['action']) : null;

        return $this->answer(fn (): array => ['table' => $this->sheets->table($this->current->get(), (string) $data['file'], (int) $data['tab'], isset($data['row']) ? (int) $data['row'] : null, $request->boolean('now'), $action)]);
    }

    /** POST agent/sheet-actions/search {…borrador, query}: qué encontraría el agente. */
    public function search(Request $request): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $data = $request->validate(['query' => ['required', 'string', 'max:200']]);

        return $this->answer(fn (): array => $this->sheets->search($this->current->get(), SheetDraft::read(['type' => 'sheet_lookup'] + $request->all(), false), (string) $data['query']));
    }

    /** POST agent/sheet-actions/note {…borrador, values, write?}: cómo quedaría la fila; con `write`, una de prueba en la hoja. */
    public function note(Request $request): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $data = $request->validate(['values' => ['sometimes', 'nullable', 'array', 'max:'.AgentAction::FIELDS_MAX], 'write' => ['sometimes', 'boolean']]);

        return $this->answer(fn (): array => $this->sheets->note($this->current->get(), SheetDraft::read(['type' => 'sheet_append'] + $request->all(), false), (array) ($data['values'] ?? []), $request->boolean('write')));
    }

    /** POST agent/sheet-actions/unnote {…borrador, code}: quita la fila de prueba. */
    public function unnote(Request $request): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $data = $request->validate(['code' => ['required', 'string', 'max:16']]);

        return $this->answer(fn (): array => ['removed' => $this->sheets->unnote($this->current->get(), SheetDraft::read(['type' => 'sheet_append'] + $request->all(), false), (string) $data['code'])]);
    }

    /** POST agent/sheet-actions {…borrador, activate?} */
    public function store(Request $request): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');

        return $this->save($request, null, 201);
    }

    /** PUT agent/sheet-actions/{action} {…borrador, activate?} */
    public function update(Request $request, string $action): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');

        return $this->save($request, self::find($action), 200);
    }

    /** POST agent/actions/{action}/refresh: «Leer ahora». */
    public function refresh(Request $request, string $action): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $model = self::find($action);
        abort_unless(in_array($model->type, ['sheet_lookup', 'sheet_append'], true), 404);
        $result = $this->sheets->refresh($this->current->get(), $model, self::user($request));

        return response()->json($result + ['action' => AgentActionController::present($model->refresh()->load('sheetLink'))]);
    }

    private function save(Request $request, ?AgentAction $action, int $status): JsonResponse
    {
        return $this->answer(fn (): array => ['action' => AgentActionController::present(
            $this->sheets->save($this->current->get(), $action, SheetDraft::read($request->all()), $request->boolean('activate'), self::user($request)))], $status);
    }

    /** @param callable(): array<string, mixed> $do */
    private function answer(callable $do, int $status = 200): JsonResponse
    {
        try {
            return response()->json($do(), $status);
        } catch (SheetProblem $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => 'sheets_'.$e->reason, 'problem' => SheetActions::problem($e)], 422);
        }
    }

    private static function find(string $publicId): AgentAction
    {
        return AgentAction::findByPublicId($publicId) ?? abort(404);
    }

    private static function user(Request $request): ?string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_string($id) ? $id : null;
    }
}
