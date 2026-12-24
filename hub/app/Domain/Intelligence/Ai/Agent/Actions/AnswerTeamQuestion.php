<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Intelligence\Ai\Agent\Jobs\TellTeamAnswer;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Intelligence\Ai\Agent\Support\AgentLessons;
use App\Domain\Intelligence\Ai\Agent\Support\TeamQuestionConflict;
use App\Domain\Intelligence\Ai\Agent\Support\TeamQuestions;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Knowledge\Actions\SaveKnowledgeSource;
use App\Domain\Knowledge\Support\KnowledgeLimits;
use App\Domain\Knowledge\Support\KnowledgeText;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Una persona del equipo contesta lo que preguntó el agente (0.87.0, docs/diseno/agente-pregunta-equipo.md §2). La primera
 * respuesta gana: a quien llega después se le dice quién contestó y qué (`TeamQuestionConflict`). El agente vuelve al chat con ella
 * (`TellTeamAnswer`); si ahora no puede (la ventana de 24 horas cerró, la IA está apagada ahí o sin cupo), queda lista para que la
 * mande una persona.
 *
 * Con `remember`, sirve para otros clientes: quien administra el agente la guarda de una vez como pregunta frecuente; si contesta un
 * asesor, queda propuesta en «Pregúntame». Que no se pueda guardar no frena la respuesta al cliente.
 */
final class AnswerTeamQuestion
{
    public function __construct(
        private readonly SaveKnowledgeSource $sources,
        private readonly KnowledgeLimits $limits,
        private readonly RecordAuditLog $audit,
    ) {}

    /**
     * @param  bool  $teaches  administra el agente (`ws.manageInbox`)
     *
     * @throws TeamQuestionConflict si ya no espera respuesta
     * @throws InvalidArgumentException si la respuesta está vacía o es muy larga
     */
    public function handle(TeamQuestion $question, string $answer, string $userId, bool $remember = false, bool $teaches = false): TeamQuestion
    {
        $answer = trim($answer);
        if ($answer === '' || mb_strlen($answer) > TeamQuestion::ANSWER_MAX) {
            throw new InvalidArgumentException(__('Escribe la respuesta: hasta :max caracteres.', ['max' => number_format(TeamQuestion::ANSWER_MAX, 0, ',', '.')]));
        }
        $new = DB::transaction(function () use ($question, $answer, $userId): bool {
            $row = TeamQuestion::query()->whereKey($question->id)->lockForUpdate()->firstOrFail();
            // Dos toques en el botón, o la app que reintenta sin señal: es la misma respuesta de la misma persona.
            if ($row->status === 'answered' && $row->answered_by === $userId && $row->answer === $answer) {
                return false;
            }
            if ($row->status !== 'pending') {
                throw new TeamQuestionConflict($row);
            }

            return $row->forceFill(['status' => 'answered', 'answer' => $answer, 'answered_by' => $userId, 'answered_at' => now()])->save();
        });
        $question->refresh();
        $conversation = Conversation::query()->find($question->conversation_id);
        if (! $new || $conversation === null) {
            return $question;
        }
        TeamQuestions::record($question, 'team_answered', $userId);
        if ($remember) {
            rescue(fn () => $this->learn($question, $userId, $teaches));
        }
        // Lo que se sabe desde ya que la IA no puede dar queda para la persona en este momento, no en unos segundos.
        $why = TellTeamAnswer::blocked($conversation);
        $why !== null ? TellTeamAnswer::leave($conversation, $why) : TellTeamAnswer::dispatch($question->workspace_id, $question->id);
        event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'question', $conversation->assignee_id));

        return $question->refresh();
    }

    /** Que lo sepa para otros clientes: una pregunta frecuente o, si contesta un asesor (o no caben más), una propuesta. */
    private function learn(TeamQuestion $question, string $userId, bool $teaches): void
    {
        $workspace = Workspace::query()->findOrFail($question->workspace_id);
        [$text, $answer] = [$question->question, (string) $question->answer];
        if (PiiScrubber::scrub($text."\n".$answer) !== $text."\n".$answer) {
            return; // trae un teléfono o un correo: no es algo para todos
        }
        if ($teaches && ! self::names($question, $text.' '.$answer) && $this->limits->canAddSources($workspace)) {
            $source = $this->sources->create($workspace, 'faq', ['question' => $text, 'body' => $answer], null, $userId);
            $this->audit->handle('agent.taught', null, ['question' => $question->publicId(), 'source' => $source->publicId()], $workspace->id, null, $userId);
            $question->forceFill(['learned' => 'saved', 'learned_id' => $source->publicId()])->save();

            return;
        }
        $proposed = $this->propose($question, $text, $answer, $userId);
        if ($proposed !== null) {
            $question->forceFill(['learned' => 'proposed', 'learned_id' => $proposed->publicId()])->save();
        }
    }

    private function propose(TeamQuestion $question, string $text, string $answer, string $userId): ?AgentQuestion
    {
        $hash = AgentLessons::hash($text);
        $name = User::query()->whereKey($userId)->value('name');
        $fields = ['proposed_answer' => $answer, 'context' => ['why' => is_string($name) ? __('Un cliente lo preguntó y :name le contestó esto.', ['name' => $name]) : __('Un cliente lo preguntó y tu equipo le contestó esto.'), 'team' => mb_substr($answer, 0, 600)]];
        $existing = AgentQuestion::query()->where('question_hash', $hash)->first();
        if ($existing === null) {
            try {
                return AgentQuestion::query()->create(['workspace_id' => $question->workspace_id, 'question' => $text, 'kind' => 'confirm', 'target' => 'faq', 'status' => 'pending',
                    'refs' => ['turns' => array_values(array_filter([$question->turn_id]))], 'asks' => 1, 'origin' => 'team', 'question_hash' => $hash] + $fields);
            } catch (UniqueConstraintViolationException) {
                $existing = AgentQuestion::query()->where('question_hash', $hash)->first();
            }
        }
        // Ya la tenía por preguntar: ahora trae la respuesta. Lo que el dueño ya contestó o descartó no se vuelve a abrir.
        if ($existing === null || $existing->status !== 'pending') {
            return null;
        }
        $existing->forceFill($fields + ['asks' => $existing->asks + 1])->save();

        return $existing;
    }

    /** ¿Dice el nombre del cliente? Entonces no se guarda para todos sin que alguien lo mire. */
    private static function names(TeamQuestion $question, string $text): bool
    {
        $contact = $question->contact_id !== null ? Contact::query()->find($question->contact_id) : null;
        $name = array_filter(preg_split('/\s+/u', KnowledgeText::normalize(trim(($contact->first_name ?? '').' '.($contact->last_name ?? '')))) ?: [], fn (string $w) => mb_strlen($w) >= 3);

        return $name !== [] && array_intersect($name, preg_split('/[^\pL\pN]+/u', KnowledgeText::normalize($text)) ?: []) !== [];
    }
}
