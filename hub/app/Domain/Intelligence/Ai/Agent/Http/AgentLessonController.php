<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Http;

use App\Domain\Intelligence\Ai\Agent\Actions\RetireKnowledge;
use App\Domain\Intelligence\Ai\Agent\Actions\SaveAgentLesson;
use App\Domain\Intelligence\Ai\Agent\Models\AgentLesson;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * «Lo que aprendió» el agente con IA (0.12.0, modulos.md M11, inteligencia.md §6.9): las lecciones que sacó de cómo
 * respondió el equipo y las que le enseñaron. Ver: quien usa la bandeja (el ejemplo con lo que escribió el cliente, solo
 * quien la administra); aprobar, cambiar, descartar o enseñar una nueva: quien administra la bandeja.
 */
final class AgentLessonController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    /** GET agent/lessons?status=active|pending|dismissed */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $ws = $this->current->get();
        $data = $request->validate(['status' => ['nullable', Rule::in(AgentLesson::STATUSES)]]);
        $manage = Gate::allows('ws.manageInbox');
        $counts = AgentLesson::query()->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status')->map(fn ($v) => (int) $v)->all();
        $list = AgentLesson::query()->when(isset($data['status']), fn ($q) => $q->where('status', $data['status']), fn ($q) => $q->whereIn('status', ['active', 'pending']))
            ->orderByRaw("case status when 'pending' then 0 when 'active' then 1 else 2 end")->orderByDesc('updated_at')->limit(200)->get();

        return response()->json([
            'learning' => AgentSettings::current($ws->id)->learningRules(),
            'max_active' => (int) config('igr-ai.learning.max_active', 40),
            'counts' => ['active' => $counts['active'] ?? 0, 'pending' => $counts['pending'] ?? 0, 'dismissed' => $counts['dismissed'] ?? 0],
            'data' => $list->map(fn (AgentLesson $l) => self::present($l, $manage))->values()->all(),
        ]);
    }

    /**
     * POST agent/lessons {lesson, replaces?}: una lección escrita por alguien del equipo (activa desde ya). Con `replaces`
     * (0.14.0), lo que chocaba o se repetía deja de usarse (RetireKnowledge).
     */
    public function store(Request $request, SaveAgentLesson $save, RecordAuditLog $audit, RetireKnowledge $retire): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $ws = $this->current->get();
        $data = $request->validate(['lesson' => ['required', 'string', 'max:'.AgentLesson::MAX_CHARS], ...self::replacesRules()]);
        $user = (string) $request->user()?->getAuthIdentifier();
        $lesson = $save->create($ws->id, (string) $data['lesson'], 'active', 'manual', null, null, null, null, $user);
        $audit->handle('agent.lesson_created', null, ['lesson' => $lesson->publicId(), 'source' => 'manual'], $ws->id, null, $user);
        $retire->handle($ws, array_values(array_map('strval', (array) ($data['replaces'] ?? []))), $user, [$lesson->publicId()]);

        return response()->json(['data' => self::present($lesson, true)], 201);
    }

    /** PATCH agent/lessons/{lesson} {lesson?, status?, replaces?}: aprobar, descartar, volver a activar o cambiar el texto. */
    public function update(Request $request, string $lesson, SaveAgentLesson $save, RecordAuditLog $audit, RetireKnowledge $retire): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $ws = $this->current->get();
        $l = AgentLesson::findByPublicId($lesson) ?? abort(404);
        $data = $request->validate([
            'lesson' => ['sometimes', 'string', 'max:'.AgentLesson::MAX_CHARS],
            'status' => ['sometimes', Rule::in(AgentLesson::STATUSES)],
            ...self::replacesRules(),
        ]);
        $user = (string) $request->user()?->getAuthIdentifier();
        $before = $l->status;
        $save->update($l, isset($data['lesson']) ? (string) $data['lesson'] : null, $data['status'] ?? null, $user);
        $audit->handle('agent.lesson_updated', null, ['lesson' => $l->publicId(), 'status' => ['before' => $before, 'after' => $l->status],
            'text_changed' => isset($data['lesson'])], $ws->id, null, $user);
        $retire->handle($ws, array_values(array_map('strval', (array) ($data['replaces'] ?? []))), $user, [$l->publicId()]);

        return response()->json(['data' => self::present($l, true)]);
    }

    /**
     * Lo que reemplaza lo nuevo (0.14.0): hasta 5 preguntas frecuentes, textos o reglas que chocaban o se repetían.
     *
     * @return array<string, list<string>>
     */
    public static function replacesRules(): array
    {
        return ['replaces' => ['sometimes', 'array', 'max:5'], 'replaces.*' => ['string', 'max:40']];
    }

    /** @return array<string, mixed> */
    public static function present(AgentLesson $l, bool $withExample): array
    {
        $example = $withExample && is_array($l->example) ? array_intersect_key($l->example, array_flip(['customer', 'ai', 'team'])) : null;

        return [
            'id' => $l->publicId(), 'lesson' => $l->lesson, 'kind' => $l->kind, 'status' => $l->status, 'source' => $l->source,
            'times' => $l->times, 'example' => $example !== [] ? $example : null,
            'conversation_id' => $withExample && $l->conversation_id !== null ? 'cnv_'.$l->conversation_id : null,
            'created_at' => $l->created_at?->toIso8601String(), 'updated_at' => $l->updated_at?->toIso8601String(),
        ];
    }
}
