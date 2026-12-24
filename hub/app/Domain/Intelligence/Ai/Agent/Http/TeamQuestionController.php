<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Http;

use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Inbox\Queries\InboxQuery;
use App\Domain\Intelligence\Ai\Agent\Actions\AnswerTeamQuestion;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Intelligence\Ai\Agent\Support\TeamQuestionConflict;
use App\Domain\Intelligence\Ai\Agent\Support\TeamQuestions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * La tarjeta «La IA te pregunta» del chat (0.87.0, docs/diseno/agente-pregunta-equipo.md §2). Con los permisos del chat
 * (`InboxAccess`): quien puede responderle al cliente puede contestarle a la IA. Quien llega tarde recibe 409 con lo que pasó.
 */
final class TeamQuestionController
{
    public function __construct(private readonly InboxAccess $access, private readonly InboxQuery $query) {}

    /** POST inbox/conversations/{id}/ai-question/{question}/answer {answer, remember?} */
    public function answer(Request $request, string $conversation, string $question, AnswerTeamQuestion $answer): JsonResponse
    {
        $c = $this->access->open($request, $conversation);
        $q = TeamQuestion::query()->where('conversation_id', $c->id)->whereKey((string) TeamQuestions::decode($question))->first() ?? abort(404);
        $data = $request->validate(['answer' => ['required', 'string', 'max:'.TeamQuestion::ANSWER_MAX], 'remember' => ['sometimes', 'boolean']]);
        try {
            $answer->handle($q, (string) $data['answer'], InboxAccess::userId($request), ! empty($data['remember']), Gate::allows('ws.manageInbox'));
        } catch (TeamQuestionConflict $e) {
            return response()->json(['message' => $e->getMessage(), 'error' => 'resolved', 'status' => $e->question->status, 'answer' => $e->answer], 409);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($this->query->detail($c->refresh()));
    }
}
