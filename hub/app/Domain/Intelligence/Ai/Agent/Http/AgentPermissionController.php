<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Http;

use App\Domain\Intelligence\Ai\Agent\Actions\SetAgentPermission;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Support\AgentPermissions;
use App\Domain\Intelligence\Ai\Agent\Support\OwnThings;
use App\Domain\Intelligence\Ai\Agent\Support\PermissionProblem;
use App\Domain\SalesQuotes\Totals\QuoteLine;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * El permiso de cada cosa que hace el agente (0.90.0, docs/diseno/conexiones-abiertas.md §5): «La usa sola», «Le pide confirmación al
 * cliente», «Le pregunta a tu equipo» o «Apagada». Cambia solo eso y vale en el momento: una acción no vuelve a borrador y lo que
 * estaba sin publicar sigue sin publicar. Ver: `ws.useInbox`; cambiarlo: `ws.manageWorkspace`, como las acciones.
 */
final class AgentPermissionController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly AgentPermissions $list) {}

    /** GET agent/permissions: lo que el agente ya sabía hacer. Las acciones del negocio llevan el suyo en `agent/actions`. */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('ws.useInbox');

        return response()->json($this->own($request));
    }

    /**
     * PUT agent/permissions/{what} {mode, understood?, limit?, when?}: `what` es una acción (`aga_…`) o algo de siempre (`OwnThings::BORN`). `limit`,
     * solo para cotizar (0.92.0): hasta cuánto manda una sin que el equipo la vea. `when`, solo para abrir casos (0.92.0): cuándo lo hace.
     */
    public function update(Request $request, string $what, SetAgentPermission $set): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $data = $request->validate(['mode' => ['required', Rule::in([...AgentAction::PERMISSIONS, OwnThings::OFF])], 'understood' => ['sometimes', 'boolean'],
            'limit' => ['sometimes', 'nullable', 'numeric', 'decimal:0,2', 'gt:0', 'max:'.QuoteLine::MAX_PRICE],
            'when' => ['sometimes', 'nullable', 'string', 'max:'.OwnThings::CASE_WHEN_MAX]], ['limit' => __('Escribe un valor mayor que cero.')]);
        [$mode, $understood, $action] = [(string) $data['mode'], (bool) ($data['understood'] ?? false), null];
        try {
            if (isset(OwnThings::BORN[$what])) {
                $set->own($this->current->get(), $what, $mode, self::user($request)->id, $understood, isset($data['limit']) ? (string) $data['limit'] : null,
                    array_key_exists('when', $data) ? (string) $data['when'] : null);
            } else {
                $action = $set->action(AgentAction::findByPublicId($what) ?? abort(404), $mode, self::user($request)->id, $understood);
            }
        } catch (PermissionProblem $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => $e->reason, 'error' => $e->reason], 422);
        }

        return response()->json($this->own($request) + ($action !== null ? ['action' => AgentActionController::present($action)] : []));
    }

    /** @return array{items: list<array<string, mixed>>, alone_understood: bool, can_manage: bool} */
    private function own(Request $request): array
    {
        $ws = $this->current->get();

        return ['items' => $this->list->rows($ws), 'alone_understood' => SetAgentPermission::understood($ws->id, self::user($request)->id), 'can_manage' => Gate::allows('ws.manageWorkspace')];
    }

    private static function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
