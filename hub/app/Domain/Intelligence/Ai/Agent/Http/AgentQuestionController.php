<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Http;

use App\Domain\Intelligence\Ai\Agent\Actions\AnswerAgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Actions\GenerateAgentQuestions;
use App\Domain\Intelligence\Ai\Agent\Actions\RetireKnowledge;
use App\Domain\Intelligence\Ai\Agent\Jobs\AskOwner;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Queries\AgentFrictions;
use App\Domain\Intelligence\Ai\Agent\Support\FrictionReplies;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * «Te pregunta» (0.13.0, modulos.md M11, inteligencia.md §6.10): lo que el agente con IA le pregunta al dueño para
 * mejorar. Solo quien administra la bandeja las ve y las responde: la respuesta queda en lo que sabe el agente.
 */
final class AgentQuestionController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    /** GET agent/questions?status=pending|answered|dismissed */
    public function index(Request $request, AgentFrictions $frictions): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $ws = $this->current->get();
        $data = $request->validate(['status' => ['nullable', Rule::in(AgentQuestion::STATUSES)]]);
        $status = $data['status'] ?? 'pending';
        $counts = AgentQuestion::query()->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status')->map(fn ($v) => (int) $v)->all();
        $list = AgentQuestion::query()->where('status', $status)
            ->when($status === 'pending', fn ($q) => $q->orderByDesc('asks')->orderByDesc('id'), fn ($q) => $q->orderByDesc('updated_at'))
            ->limit(100)->get();
        // Primero la que más chats frena (0.89.0), con la misma cifra de «Cómo va».
        $chats = $status === 'pending' && $list->isNotEmpty() ? $frictions->chatsByQuestion($ws->id) : [];
        if ($chats !== []) {
            $list = $list->sortByDesc(fn (AgentQuestion $q): int => $chats[$q->id] ?? 0)->values();
        }
        $last = Cache::get(GenerateAgentQuestions::lastRunKey($ws->id));

        return response()->json([
            'ask' => AgentSettings::current($ws->id)->learningRules()['ask'],
            'max_pending' => GenerateAgentQuestions::MAX_PENDING,
            'last_review_at' => is_numeric($last) ? now()->setTimestamp((int) $last)->toIso8601String() : null,
            'counts' => ['pending' => $counts['pending'] ?? 0, 'answered' => $counts['answered'] ?? 0, 'dismissed' => $counts['dismissed'] ?? 0],
            'data' => $list->map(fn (AgentQuestion $q) => self::present($q, $chats[$q->id] ?? 0))->values()->all(),
        ]);
    }

    /** POST agent/questions/{question}/answer {answer, save_as, situation?, profile_key?, replaces?} */
    public function answer(Request $request, string $question, AnswerAgentQuestion $answer, RetireKnowledge $retire): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $ws = $this->current->get();
        $q = AgentQuestion::findByPublicId($question) ?? abort(404);
        $data = $request->validate([
            'answer' => ['nullable', 'string', 'max:5000'],
            'save_as' => ['required', Rule::in(AgentQuestion::SAVE_AS)],
            'situation' => ['nullable', 'string', 'max:500'],
            'profile_key' => ['nullable', Rule::in(AgentSettings::PROFILE_KEYS)],
            ...AgentLessonController::replacesRules(),
        ]);
        $user = (string) $request->user()?->getAuthIdentifier();
        $answer->answer($ws, $q, (string) ($data['answer'] ?? ''), (string) $data['save_as'], $data['situation'] ?? null, $data['profile_key'] ?? null, $user);
        $kept = (string) self::resultId($q);
        $retire->handle($ws, array_values(array_map('strval', (array) ($data['replaces'] ?? []))), $user, [$kept]);

        return response()->json(['data' => self::present($q)]);
    }

    /** POST agent/questions/{question}/dismiss: no aplica o no quiere responderla. */
    public function dismiss(Request $request, string $question, AnswerAgentQuestion $answer): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $ws = $this->current->get();
        $q = AgentQuestion::findByPublicId($question) ?? abort(404);
        $answer->dismiss($ws, $q, (string) $request->user()?->getAuthIdentifier());

        return response()->json(['data' => self::present($q)]);
    }

    /** POST agent/questions/review: que revise ya sus conversaciones (como mucho una vez cada 10 minutos). */
    public function review(): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $ws = $this->current->get();
        if (! Cache::add('igr-agent:questions:manual:'.$ws->id, 1, 600)) {
            return response()->json(['queued' => false, 'message' => __('Ya está revisando. Vuelve en unos minutos.')], 429);
        }
        Cache::forget(GenerateAgentQuestions::lastRunKey($ws->id));
        AskOwner::dispatch($ws->id);

        return response()->json(['queued' => true], 202);
    }

    /**
     * @param  int  $chats  en cuántos chats de los últimos 30 días se quedó sin saberlo (`AgentFrictions`)
     * @return array<string, mixed>
     */
    public static function present(AgentQuestion $q, int $chats = 0): array
    {
        $context = (array) ($q->context ?? []);
        $replies = $q->replyGroups();

        return [
            'id' => $q->publicId(), 'question' => $q->question, 'theme' => $q->theme, 'chats' => $chats, 'kind' => $q->kind, 'target' => $q->target, 'status' => $q->status,
            'why' => isset($context['why']) ? (string) $context['why'] : null,
            'situation' => isset($context['situation']) ? (string) $context['situation'] : null,
            'examples' => array_slice(array_values(array_unique(array_map('strval', [...array_column((array) ($context['samples'] ?? []), 'text'), ...(array) ($context['examples'] ?? [])]))), 0, 5),
            'team' => isset($context['team']) ? (string) $context['team'] : null,
            // Lo que respondió el equipo en esos chats; con más de una, dijo cosas distintas y nadie elige por el dueño.
            'replies' => array_slice($replies, 0, FrictionReplies::MAX_SHOWN), 'differ' => count($replies) > 1,
            'proposed_answer' => $q->proposed_answer, 'answer' => $q->answer, 'saved_as' => $q->saved_as,
            'result_id' => self::resultId($q), 'asks' => $q->asks, 'origin' => $q->origin,
            'created_at' => $q->created_at?->toIso8601String(), 'answered_at' => $q->answered_at?->toIso8601String(),
        ];
    }

    /** El ID público de lo que quedó (la pregunta frecuente o la regla) o la parte de la ficha. */
    private static function resultId(AgentQuestion $q): ?string
    {
        $id = $q->result_id;
        if ($id === null || str_starts_with($id, 'profile:')) {
            return $id;
        }

        return match ($q->saved_as) {
            'faq' => 'kns_'.$id,
            'lesson', 'handoff' => 'agl_'.$id,
            default => null,
        };
    }
}
