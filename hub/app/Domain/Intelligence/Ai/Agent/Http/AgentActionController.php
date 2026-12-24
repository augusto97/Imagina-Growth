<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Http;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Agent\Actions\SaveAgentAction;
use App\Domain\Intelligence\Ai\Agent\Actions\TestAgentAction;
use App\Domain\Intelligence\Ai\Agent\Data\ActionCall;
use App\Domain\Intelligence\Ai\Agent\Data\ActionOutcome;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentActionRun;
use App\Domain\Intelligence\Ai\Agent\Runners\ActionRunners;
use App\Domain\Intelligence\Ai\Agent\Runners\ShowsCall;
use App\Domain\Intelligence\Ai\Agent\Support\ActionHealth;
use App\Domain\Intelligence\Ai\Agent\Support\ActionTemplate;
use App\Domain\Intelligence\Ai\Agent\Support\OwnThings;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Acciones propias del agente (0.22.0, docs/diseno/acciones-revisor.md §3.4, modulos.md M11 «Acciones»): la lista con
 * sus topes y las variables del chat, crear, editar, borrar, probar, activar (solo con la prueba de la versión actual) y
 * pausar, y lo que pasó con cada una. Ver: `ws.useInbox`; cambiar y probar: `ws.manageWorkspace` (conectan sistemas del
 * negocio con secretos); el detalle de una ejecución (con lo que se mandó y lo que volvió): `ws.manageInbox`. El secreto
 * nunca sale: solo si hay uno y sus últimos 4 caracteres si es largo.
 */
final class AgentActionController
{
    /** Con menos caracteres, ni los últimos 4 se muestran. */
    private const HINT_MIN_LENGTH = 12;

    public function __construct(private readonly CurrentWorkspace $current) {}

    public function index(SaveAgentAction $save): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $ws = $this->current->get();
        $actions = AgentAction::query()->with('sheetLink')->orderBy('created_at')->orderBy('id')->get();
        $uses = AgentActionRun::query()->where('is_test', false)->where('created_at', '>=', now()->subDays(30))
            ->whereNotIn('status', ['simulated', 'rejected'])->groupBy('action_id')->selectRaw('action_id, count(*) as c')->pluck('c', 'action_id')->all();

        return response()->json([
            'actions' => $actions->map(fn (AgentAction $a) => self::present($a, (int) ($uses[$a->id] ?? 0)))->values(),
            'limits' => ['max' => $save->max($ws), 'used' => $save->used($ws)],
            'variables' => ActionTemplate::CONTEXT_VARIABLES,
        ]);
    }

    public function store(Request $request, SaveAgentAction $save): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $action = $save->handle($this->current->get(), null, $request->all(), self::user($request));

        return response()->json(['action' => self::present($action)], 201);
    }

    public function update(Request $request, string $action, SaveAgentAction $save): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $model = $save->handle($this->current->get(), self::find($action), $request->all(), self::user($request));

        return response()->json(['action' => self::present($model)]);
    }

    public function destroy(Request $request, string $action, SaveAgentAction $save): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $save->delete($this->current->get(), self::find($action), self::user($request));

        return response()->json(['deleted' => true]);
    }

    /** POST agent/actions/{id}/test {values, use_test_url?}: la llamada real (o a la dirección de prueba) con valores de ejemplo. */
    public function test(Request $request, string $action, TestAgentAction $test): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $model = self::find($action);
        $data = $request->validate(['values' => ['sometimes', 'nullable', 'array', 'max:'.AgentAction::FIELDS_MAX], 'use_test_url' => ['sometimes', 'boolean']]);
        $outcome = $test->handle($this->current->get(), $model, (array) ($data['values'] ?? []), (bool) ($data['use_test_url'] ?? true), self::user($request));

        return response()->json(self::outcome($outcome) + ['action' => self::present($model->refresh())]);
    }

    public function activate(Request $request, string $action, RecordAuditLog $audit, ActionRunners $runners): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $model = self::find($action);
        $runner = $runners->for($model);
        if ($runner === null || ($runner->mustBeTested($model) && ! $model->testedCurrent())) {
            return response()->json(['message' => __('Prueba la acción como está ahora y, si sale bien, actívala.'), 'code' => 'untested', 'error' => 'untested'], 422);
        }

        return response()->json(['action' => self::present($this->setStatus($model, 'active', $request, $audit))]);
    }

    public function pause(Request $request, string $action, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');

        return response()->json(['action' => self::present($this->setStatus(self::find($action), 'paused', $request, $audit))]);
    }

    /** GET agent/actions/{id}/runs?cursor=: lo que pasó con la acción, lo más nuevo primero (sin lo que se mandó). */
    public function runs(string $action): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $model = self::find($action);
        $page = AgentActionRun::query()->where('action_id', $model->id)->orderByDesc('id')->cursorPaginate(25);
        $conversations = self::conversationIds(array_values(array_map(fn (AgentActionRun $r) => $r->conversation_id, $page->items())));
        $people = self::names(array_values(array_map(fn (AgentActionRun $r) => $r->decided_by, $page->items())));

        return response()->json([
            'runs' => array_map(fn (AgentActionRun $r) => [
                'id' => $r->publicId(), 'status' => $r->status, 'created_at' => $r->created_at?->toIso8601String(), 'ms' => $r->ms,
                'http_status' => $r->http_status, 'error' => $r->error, 'conversation_id' => $conversations[$r->conversation_id ?? ''] ?? null, 'is_test' => (bool) $r->is_test,
                // 0.90.0: quién del equipo la autorizó o dijo que no; null si la decidió el cliente o la hizo la IA sola.
                'decided_by' => $people[$r->decided_by ?? ''] ?? null,
            ], $page->items()),
            'next_cursor' => $page->nextCursor()?->encode(),
        ]);
    }

    /** GET agent/actions/runs/{run}: una ejecución con lo que se mandó y lo que volvió. */
    public function run(string $run): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $model = AgentActionRun::findByPublicId($run) ?? abort(404);
        $action = $model->action_id !== null ? AgentAction::withTrashed()->find($model->action_id) : null;
        // Lo que la IA ya sabía hacer (un cobro, mover una cita) no tiene fila propia (0.90.0): no está borrado, y sus datos van como se leían.
        $own = $model->action_id === null ? OwnThings::keyOf($model->action_key) : null;

        return response()->json(['run' => [
            'id' => $model->publicId(),
            'action' => ['id' => $model->action_id !== null ? PrefixedId::encode(AgentAction::ID_PREFIX, $model->action_id) : null, 'key' => $model->action_key, 'name' => $model->action_name,
                'deleted' => $own === null && ($action?->trashed() ?? true)],
            'kind' => $model->kind, 'status' => $model->status, 'is_test' => (bool) $model->is_test,
            'created_at' => $model->created_at?->toIso8601String(), 'expires_at' => $model->expires_at?->toIso8601String(),
            'confirmed_at' => $model->confirmed_at?->toIso8601String(), 'executed_at' => $model->executed_at?->toIso8601String(),
            'ms' => $model->ms, 'http_status' => $model->http_status, 'error' => $model->error, 'error_text' => self::errorText($model->error),
            'conversation_id' => self::conversationIds([$model->conversation_id])[$model->conversation_id ?? ''] ?? null,
            'decided_by' => self::names([$model->decided_by])[$model->decided_by ?? ''] ?? null,
            'input' => $own === null ? (array) ($model->input ?? []) : self::ownInput($own, $model), 'output' => (array) ($model->output ?? []),
        ]]);
    }

    /** @return array<string, string> «Qué se cobra» => «Consulta inicial»: los mismos datos que vio quien la autorizó */
    private static function ownInput(string $key, AgentActionRun $run): array
    {
        $action = OwnThings::action($key, $run->decided_by !== null ? 'team' : 'customer');
        $runner = app(ActionRunners::class)->for($action);
        $call = ActionCall::for($action, (array) ($run->input ?? []), Contact::withTrashed()->find($run->contact_id), Conversation::query()->find($run->conversation_id));

        return $runner instanceof ShowsCall ? array_column($runner->fields($call), 'text', 'label') : [];
    }

    /**
     * @return array<string, mixed>
     */
    public static function present(AgentAction $a, ?int $uses = null): array
    {
        $secret = (string) ($a->auth_secret ?? '');
        $runner = app(ActionRunners::class)->for($a);
        // Los encabezados siempre como objeto `{nombre: valor}` (vacío, `{}` y no `[]`).
        $request = $a->requestSpec();
        $request['headers'] = (object) $request['headers'];

        return [
            'id' => $a->publicId(),
            'key' => $a->key,
            // Quién la hace, con quién habla y lo propio de ese tipo (0.90.0); `mode`: su permiso o «Apagada».
            'type' => $a->type,
            'system' => $runner?->system($a),
            'detail' => (object) ($runner?->present($a) ?? []),
            'name' => $a->name,
            'kind' => $a->kind,
            'permission' => $a->permission,
            'mode' => $a->mode(),
            'status' => $a->status,
            'when' => $a->when,
            'fields' => $a->fieldList(),
            'request' => $request,
            'auth_type' => $a->auth_type,
            'auth_header' => $a->auth_header,
            'auth_configured' => $secret !== '',
            'auth_hint' => mb_strlen($secret) >= self::HINT_MIN_LENGTH ? mb_substr($secret, -4) : null,
            'response_fields' => $a->responseFieldList(),
            'confirm_template' => $a->confirm_template,
            'done_template' => $a->done_template,
            'tested_at' => $a->tested_at?->toIso8601String(),
            'test_result' => $a->test_result,
            'tested_current' => $a->testedCurrent(),
            'uses_30d' => $uses ?? AgentActionRun::query()->where('action_id', $a->id)->where('is_test', false)->where('created_at', '>=', now()->subDays(30))
                ->whereNotIn('status', ['simulated', 'rejected'])->count(),
            'last_used_at' => $a->last_used_at?->toIso8601String(),
            // Pausada sola porque su sistema falla (0.87.0): desde cuándo, hasta qué hora no se ofrece y qué revisar.
            'down' => ActionHealth::view($a),
        ];
    }

    /** @return array{ok: bool, http_status: int|null, ms: int, values: array<string, mixed>, error: string|null, error_text: string|null, preview: string|null} */
    private static function outcome(ActionOutcome $o): array
    {
        return ['ok' => $o->ok, 'http_status' => $o->httpStatus, 'ms' => $o->ms, 'values' => $o->values, 'error' => $o->error,
            'error_text' => $o->ok ? null : ActionOutcome::errorText($o->error), 'preview' => $o->preview];
    }

    private static function errorText(?string $error): ?string
    {
        if ($error === 'not_from_customer') {
            return __('El dato no lo escribió el cliente: no se llamó al sistema.');
        }
        if ($error === 'already_done') {
            return __('Eso mismo ya había quedado hecho para esa persona: no se repitió.');
        }

        return ActionOutcome::errorText($error);
    }

    private function setStatus(AgentAction $model, string $status, Request $request, RecordAuditLog $audit): AgentAction
    {
        if ($model->status !== $status) {
            $before = $model->status;
            // Lo decidió una persona: las fallas de antes ya no cuentan (0.87.0).
            $model->forceFill(['status' => $status, 'updated_by' => self::user($request)] + ActionHealth::CLEAN)->save();
            if ($status !== 'active') {
                // Pausada: lo que esperaba la confirmación del cliente ya no se hace.
                SaveAgentAction::expirePending($model);
            }
            $audit->handle('agent.action_status', $model, ['before' => ['status' => $before], 'after' => ['status' => $status]], $model->workspace_id, null, self::user($request));
        }

        return $model;
    }

    /**
     * @param  list<string|null>  $ids
     * @return array<string, string> id interno → id público
     */
    private static function conversationIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));

        return $ids === [] ? [] : Conversation::query()->whereIn('id', $ids)->pluck('id')
            ->mapWithKeys(fn ($id) => [(string) $id => PrefixedId::encode(Conversation::ID_PREFIX, (string) $id)])->all();
    }

    /**
     * @param  list<string|null>  $ids
     * @return array<string, string> quién del equipo lo decidió
     */
    private static function names(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));

        return $ids === [] ? [] : array_map('strval', User::query()->whereKey($ids)->pluck('name', 'id')->all());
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
