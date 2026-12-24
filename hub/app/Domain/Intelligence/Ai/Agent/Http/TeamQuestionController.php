<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Http;

use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Inbox\Queries\InboxQuery;
use App\Domain\Intelligence\Ai\Agent\Actions\AnswerTeamQuestion;
use App\Domain\Intelligence\Ai\Agent\Actions\DecideApproval;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Intelligence\Ai\Agent\Support\ApprovalProblem;
use App\Domain\Intelligence\Ai\Agent\Support\TeamQuestionConflict;
use App\Domain\Intelligence\Ai\Agent\Support\TeamQuestions;
use App\Domain\Messaging\Models\Conversation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * La tarjeta «La IA te pregunta» del chat (0.87.0, docs/diseno/agente-pregunta-equipo.md §2). Con los permisos del chat
 * (`InboxAccess`): quien puede responderle al cliente puede contestarle a la IA. Quien llega tarde recibe 409 con lo que pasó.
 *
 * Y «La IA pide permiso» (0.90.0, docs/diseno/conexiones-abiertas.md §5): «Hacerlo», «Cambiar algo» o «No». Lo que no se hizo vuelve
 * con `error` (`Support\ApprovalProblem`) y con qué sigue: nunca un error suelto.
 */
final class TeamQuestionController
{
    public function __construct(private readonly InboxAccess $access, private readonly InboxQuery $query) {}

    /** POST inbox/conversations/{id}/ai-question/{question}/answer {answer, remember?} */
    public function answer(Request $request, string $conversation, string $question, AnswerTeamQuestion $answer): JsonResponse
    {
        [$c, $q] = $this->find($request, $conversation, $question, 'question');
        $data = $request->validate(['answer' => ['required', 'string', 'max:'.TeamQuestion::ANSWER_MAX], 'remember' => ['sometimes', 'boolean']]);
        try {
            $answer->handle($q, (string) $data['answer'], InboxAccess::userId($request), ! empty($data['remember']), Gate::allows('ws.manageInbox'));
        } catch (TeamQuestionConflict $e) {
            return self::late($e);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($this->query->detail($c->refresh()));
    }

    /** POST inbox/conversations/{id}/ai-question/{question}/allow {changes?, seen?}: hacerlo tal cual se vio o con lo que cambió. */
    public function allow(Request $request, string $conversation, string $question, DecideApproval $decide): JsonResponse
    {
        [$c, $q] = $this->find($request, $conversation, $question, 'approval');
        $data = $request->validate(['changes' => ['sometimes', 'array', 'max:20'], 'changes.*' => ['nullable', fn (string $name, mixed $value, \Closure $fail) => is_scalar($value) && mb_strlen((string) $value) <= 2000 ? null : $fail(__('Ese dato no se puede cambiar aquí.'))],
            'seen' => ['sometimes', 'nullable', 'string', 'max:40']]);
        try {
            $decide->allow($q, InboxAccess::userId($request), (array) ($data['changes'] ?? []), $data['seen'] ?? null);
        } catch (TeamQuestionConflict $e) {
            return self::late($e);
        } catch (ApprovalProblem $e) {
            return response()->json(array_filter(['message' => $e->getMessage(), 'error' => $e->error, 'field' => $e->field, 'seen' => $e->messageId], fn ($v) => $v !== null), $e->status());
        }

        return response()->json($this->query->detail($c->refresh()));
    }

    /** POST inbox/conversations/{id}/ai-question/{question}/deny {why?} */
    public function deny(Request $request, string $conversation, string $question, DecideApproval $decide): JsonResponse
    {
        [$c, $q] = $this->find($request, $conversation, $question, 'approval');
        $data = $request->validate(['why' => ['sometimes', 'nullable', 'string', 'max:'.DecideApproval::WHY_MAX]]);
        try {
            $decide->deny($q, InboxAccess::userId($request), $data['why'] ?? null);
        } catch (TeamQuestionConflict $e) {
            return self::late($e);
        }

        return response()->json($this->query->detail($c->refresh()));
    }

    /**
     * Un dato lo puede contestar también a quien solo nombraron con «@» en ese chat; autorizar algo, solo quien lo lleva.
     *
     * @return array{0: Conversation, 1: TeamQuestion}
     */
    private function find(Request $request, string $conversation, string $question, string $kind): array
    {
        $c = $kind === 'question' ? $this->access->open($request, $conversation) : $this->access->find($request, $conversation);

        return [$c, TeamQuestion::query()->where('conversation_id', $c->id)->where('kind', $kind)->whereKey((string) TeamQuestions::decode($question))->first() ?? abort(404)];
    }

    private static function late(TeamQuestionConflict $e): JsonResponse
    {
        return response()->json(['message' => $e->getMessage(), 'error' => 'resolved', 'status' => $e->question->status, 'answer' => $e->answer], 409);
    }
}
