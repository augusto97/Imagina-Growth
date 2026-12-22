<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Http;

use App\Domain\Intelligence\Ai\Agent\Actions\DraftAgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Actions\SaveAgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Jobs\SuggestAgentProcedures;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Intelligence\Ai\Agent\Queries\ProcedureStats;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConditions;
use App\Domain\Intelligence\Ai\Agent\Support\DraftConflict;
use App\Domain\Intelligence\Ai\Agent\Support\ProcedureLimits;
use App\Domain\Intelligence\Ai\Agent\Support\ProcedureTemplates;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Messaging\Models\Conversation;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Procedimientos del agente (0.17.0, inteligencia.md §6.14, modulos.md M11 «Procedimientos»): la lista del borrador con lo
 * que logró cada uno, las plantillas del tipo de negocio, crear, cambiar, prender, apagar y borrar (todo en el borrador:
 * se publica con «Publicar»), y las propuestas de la IA («Convertir en procedimiento» desde un chat y «Sugerir
 * procedimientos desde mis chats»), que esperan en «Por revisar». Ver: `ws.useInbox`; cambiar: `ws.manageInbox`.
 */
final class AgentProcedureController
{
    /** Días de los chats que cuentan para lo que logró cada procedimiento. */
    public const STATS_DAYS = 30;

    public function __construct(private readonly CurrentWorkspace $current, private readonly ProcedureLimits $limits) {}

    public function index(AiGateway $ai): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $ws = $this->current->get();
        $stats = ProcedureStats::for($ws->id, self::STATS_DAYS);
        $rows = AgentProcedure::query()->where('reviewed', true)->orderBy('position')->orderBy('created_at')->get();

        return response()->json([
            'procedures' => $rows->map(fn (AgentProcedure $p) => self::present($p, $stats))->values(),
            'suggestions' => AgentProcedure::query()->where('reviewed', false)->count(),
            'usage' => $this->limits->usage($ws),
            'tools' => SaveAgentProcedure::toolChoicesFor($ws->id),
            'stats_days' => self::STATS_DAYS,
            'suggesting' => Cache::has(SuggestAgentProcedures::runningKey($ws->id)),
            'suggest_result' => Cache::get(SuggestAgentProcedures::resultKey($ws->id)),
            'ai_available' => $ai->available($ws->id),
            'can_manage' => Gate::allows('ws.manageInbox'),
        ]);
    }

    public function templates(): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $ws = $this->current->get();
        $used = AgentProcedure::query()->whereNotNull('template_key')->where('pending_delete', false)->pluck('template_key')->all();

        return response()->json(['templates' => array_map(fn (array $t) => $t + ['added' => in_array($t['key'], $used, true)], ProcedureTemplates::for($ws))]);
    }

    public function store(Request $request, SaveAgentProcedure $save): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $ws = $this->current->get();
        $procedure = $save->create($ws, $this->validated($request, true), 'own', self::user($request));

        return response()->json(['procedure' => self::present($procedure)], 201);
    }

    public function fromTemplate(Request $request, SaveAgentProcedure $save): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $data = $request->validate(['template' => ['required', 'string', Rule::in(ProcedureTemplates::keys())]]);
        $procedure = $save->fromTemplate($this->current->get(), (string) $data['template'], self::user($request));

        return response()->json(['procedure' => self::present($procedure)], 201);
    }

    public function update(Request $request, string $procedure, SaveAgentProcedure $save): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $model = self::find($procedure);
        // El editor manda el procedimiento completo y, en `seen`, de cuándo es el que abrió (0.77.0): si cambió después, no se pisa.
        $seen = $request->validate(['seen' => ['sometimes', 'nullable', 'string', 'max:40']])['seen'] ?? null;
        if ($seen !== null && $seen !== $model->updated_at?->toIso8601String()) {
            return response()->json((new DraftConflict(['procedure']))->body() + ['procedure' => self::present($model)], 409);
        }
        $updated = $save->update($this->current->get(), $model, $this->validated($request, false), self::user($request));

        return response()->json(['procedure' => self::present($updated)]);
    }

    public function status(Request $request, string $procedure, SaveAgentProcedure $save): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $data = $request->validate(['status' => ['required', Rule::in(AgentProcedure::STATUSES)]]);
        $model = $save->setStatus($this->current->get(), self::find($procedure), (string) $data['status'], self::user($request));

        return response()->json(['procedure' => self::present($model)]);
    }

    public function destroy(Request $request, string $procedure, SaveAgentProcedure $save): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $model = self::find($procedure);
        $save->delete($this->current->get(), $model, self::user($request));
        $fresh = AgentProcedure::query()->find($model->id);

        return response()->json(['procedure' => $fresh !== null ? self::present($fresh) : null]);
    }

    public function restore(Request $request, string $procedure, SaveAgentProcedure $save): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $model = $save->restore($this->current->get(), self::find($procedure), self::user($request));

        return response()->json(['procedure' => self::present($model)]);
    }

    /** Las propuestas de la IA que esperan en «Por revisar». */
    public function suggestions(): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $ws = $this->current->get();
        $rows = AgentProcedure::query()->where('reviewed', false)->orderByDesc('created_at')->get();

        return response()->json([
            'suggestions' => $rows->map(fn (AgentProcedure $p) => self::present($p))->values(),
            'suggesting' => Cache::has(SuggestAgentProcedures::runningKey($ws->id)),
            'suggest_result' => Cache::get(SuggestAgentProcedures::resultKey($ws->id)),
        ]);
    }

    /** Aprobar una propuesta (con lo que el dueño le cambió): se publica en el momento. */
    public function accept(Request $request, string $procedure, SaveAgentProcedure $save): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $model = self::find($procedure, false);
        $data = $this->validated($request, false);
        $activate = (bool) ($request->validate(['activate' => ['sometimes', 'boolean']])['activate'] ?? true);
        $accepted = $save->accept($this->current->get(), $model, $data, $activate, self::user($request));

        return response()->json(['procedure' => self::present($accepted)]);
    }

    public function dismiss(Request $request, string $procedure, SaveAgentProcedure $save): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $save->dismiss($this->current->get(), self::find($procedure, false), self::user($request));

        return response()->json(['ok' => true]);
    }

    /** «Sugerir procedimientos desde mis chats»: en cola; las propuestas llegan a «Por revisar». */
    public function suggest(Request $request, AiGateway $ai): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $ws = $this->current->get();
        if (! $ai->available($ws->id)) {
            return response()->json(['message' => __('La IA no está disponible ahora. Inténtalo en un rato.')], 422);
        }
        Cache::put(SuggestAgentProcedures::runningKey($ws->id), true, 600);
        Cache::forget(SuggestAgentProcedures::resultKey($ws->id));
        SuggestAgentProcedures::dispatch($ws->id, self::user($request));

        return response()->json(['queued' => true], 202);
    }

    /** «Convertir en procedimiento» desde un chat de la bandeja: la propuesta queda en «Por revisar». */
    public function fromChat(Request $request, DraftAgentProcedure $draft): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $data = $request->validate(['conversation' => ['required', 'string', 'max:40']]);
        $conversation = Conversation::findByPublicId((string) $data['conversation']) ?? abort(404);
        $procedure = $draft->fromChat($this->current->get(), $conversation, self::user($request));

        return response()->json(['procedure' => self::present($procedure)], 201);
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'name' => [$required, 'string', 'max:'.AgentProcedure::NAME_MAX],
            'key' => ['sometimes', 'nullable', 'string', 'max:40'],
            'trigger' => [$required, 'string', 'max:'.AgentProcedure::TRIGGER_MAX],
            'steps' => [$required, 'string', 'max:'.AgentProcedure::STEPS_MAX],
            'cautions' => ['sometimes', 'nullable', 'string', 'max:'.AgentProcedure::CAUTIONS_MAX],
            'handoff' => ['sometimes', 'nullable', 'string', 'max:'.AgentProcedure::HANDOFF_MAX],
            'example' => ['sometimes', 'nullable', 'string', 'max:'.AgentProcedure::EXAMPLE_MAX],
            'tools' => ['sometimes', 'array'],
            'tools.*' => ['string', Rule::in(SaveAgentProcedure::toolChoicesFor($this->current->get()->id))],
            'conditions' => ['sometimes', 'nullable', 'array'],
            'conditions.hours' => ['sometimes', Rule::in(AgentConditions::HOURS)],
            'conditions.channels' => ['sometimes', 'array'],
            'conditions.channels.*' => [Rule::in(AgentConditions::CHANNELS)],
            'conditions.customer' => ['sometimes', Rule::in(AgentConditions::CUSTOMER)],
            'conditions.source' => ['sometimes', Rule::in(AgentConditions::SOURCE)],
            'status' => ['sometimes', Rule::in(AgentProcedure::STATUSES)],
            // Varios agentes (0.23.0): para qué agentes es (claves, `main` para el principal; null = todos).
            'agents' => ['sometimes', 'nullable', 'array', 'max:'.AgentProfile::MAX_KEYS],
            'agents.*' => ['string', 'regex:'.AgentProfile::KEY],
        ], [
            'steps.max' => __('Los pasos pueden tener hasta :max caracteres: deja lo esencial y lo largo pásalo a «Lo que sabe».', ['max' => number_format(AgentProcedure::STEPS_MAX, 0, ',', '.')]),
        ]);
    }

    private static function find(string $publicId, bool $reviewed = true): AgentProcedure
    {
        $model = AgentProcedure::findByPublicId($publicId);
        if ($model === null || $model->reviewed !== $reviewed) {
            abort(404);
        }

        return $model;
    }

    private static function user(Request $request): ?string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_string($id) ? $id : null;
    }

    /**
     * @param  array<string, array{chats: int, handoffs: int, orders: int, revenue: string}>  $stats
     * @return array<string, mixed>
     */
    public static function present(AgentProcedure $p, array $stats = []): array
    {
        $published = is_array($p->published);

        return [
            'id' => $p->publicId(), 'key' => $p->key, 'name' => $p->name, 'trigger' => $p->trigger, 'steps' => $p->steps,
            'cautions' => $p->cautions, 'handoff' => $p->handoff, 'tools' => array_values((array) ($p->tools ?? [])),
            'conditions' => AgentConditions::normalize($p->conditions), 'condition_text' => AgentConditions::describe($p->conditions),
            'agents' => AgentProcedure::normalizeAgents($p->agents),
            'status' => $p->status, 'origin' => $p->origin, 'template_key' => $p->template_key, 'example' => $p->example,
            'position' => $p->position, 'uses_count' => $p->uses_count, 'last_used_at' => $p->last_used_at?->toIso8601String(),
            'reviewed' => $p->reviewed, 'placeholders' => $p->placeholders(),
            // Borrador y publicar: si el agente ya lo usa y qué cambia al publicar (added, changed, removed o null).
            'published' => $published, 'live' => $published && ($p->published['status'] ?? null) === 'active',
            'pending' => ! $p->hasPendingChange() ? null : ($p->pending_delete ? 'removed' : ($published ? 'changed' : 'added')),
            'stats' => $stats[$p->key] ?? ['chats' => 0, 'handoffs' => 0, 'orders' => 0, 'revenue' => '0.00'],
            'updated_at' => $p->updated_at?->toIso8601String(),
        ];
    }
}
