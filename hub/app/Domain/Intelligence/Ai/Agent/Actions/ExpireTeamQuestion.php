<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Support\PersonalTalk;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Intelligence\Ai\Agent\SalesAgent;
use App\Domain\Intelligence\Ai\Agent\Support\AiServiceMessage;
use App\Domain\Intelligence\Ai\Agent\Support\TeamQuestions;
use App\Domain\Knowledge\Actions\RecordKnowledgeGap;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\OtherAssistant\OtherAssistant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Venció el plazo de una pregunta del agente al equipo y nadie contestó (0.87.0, `igr:agent:team-questions`): el chat pasa a una
 * persona con la pregunta en el resumen y el cliente se entera, sin inventarle nada. Con el candado de las respuestas del chat, para
 * no cruzarse con una que se esté escribiendo; si está ocupado, el minuto siguiente. Si alguien contestó en ese mismo momento, gana
 * la respuesta.
 *
 * Si mientras tanto una persona tomó el chat, se cerró o es alguien a quien la IA no le escribe, la pregunta se cierra en silencio.
 */
final class ExpireTeamQuestion
{
    public function __construct(
        private readonly UpdateConversation $update,
        private readonly AiServiceMessage $messages,
        private readonly RecordKnowledgeGap $gaps,
    ) {}

    /** @return string `handoff`, `closed` (en silencio), `busy` (el agente escribe en ese chat) o `skipped` (ya no esperaba) */
    public function handle(TeamQuestion $question): string
    {
        $lock = Cache::lock('igr-agent:conversation:'.$question->conversation_id, 60);
        if (! $lock->get()) {
            return 'busy';
        }
        try {
            return $this->expire($question);
        } finally {
            $lock->release();
        }
    }

    private function expire(TeamQuestion $question): string
    {
        $c = Conversation::query()->find($question->conversation_id);
        $gone = $c === null || $c->status === 'closed' || $c->isBlocked();
        $silent = $gone || $c->ai_mode !== 'auto' || PersonalTalk::inChat($c) || OtherAssistant::holds($c) || ! ContactRelationship::contactAiReplies(Contact::query()->find($c->contact_id));
        /** @var Collection<int, TeamQuestion> $rows todas las del chat que ya vencieron: el cliente recibe un solo mensaje */
        $rows = DB::transaction(function () use ($question, $gone, $silent): Collection {
            $due = TeamQuestion::query()->where('conversation_id', $question->conversation_id)->where('status', 'pending')
                ->where(fn (Builder $q) => $q->whereNull('due_at')->orWhere('due_at', '<=', now()))->orderBy('id')->lockForUpdate()->get();
            TeamQuestion::query()->whereKey($due->modelKeys())->update(['status' => $gone ? 'canceled' : ($silent ? 'taken' : 'expired')]);

            return $due;
        });
        $first = $rows->first();
        if ($first === null) {
            return 'skipped';
        }
        if ($c === null || $silent) {
            if ($c !== null && ! $gone) {
                TeamQuestions::waits($c, $first->created_at); // lo atiende una persona y el cliente sigue esperando el dato
            }
            if ($c !== null) {
                TeamQuestions::updated($c);
            }

            return 'closed';
        }
        try {
            $this->giveTo($c, $rows, 'agent:question:'.$first->id.':expired');
        } catch (Throwable $e) {
            // El cliente no se enteró o nadie recibió el chat: el minuto siguiente se intenta otra vez. El mensaje lleva su clave y no sale dos veces.
            TeamQuestion::query()->whereKey($rows->pluck('id')->all())->where('status', 'expired')->update(['status' => 'pending']);

            throw $e;
        }
        TeamQuestions::updated($c);
        foreach ($rows as $q) {
            if ($q->reusable) {
                rescue(fn () => $this->gaps->handle($q->workspace_id, $q->question));
            }
        }

        return 'handoff';
    }

    /** @param Collection<int, TeamQuestion> $rows */
    private function giveTo(Conversation $c, Collection $rows, string $key): void
    {
        $wants = $rows->filter(fn (TeamQuestion $q): bool => $q->isApproval());
        $asks = $rows->reject(fn (TeamQuestion $q): bool => $q->isApproval());
        if (SalesAgent::windowOpen($c)) {
            // Lo que pidió permiso para hacer (0.90.0) no es una pregunta: el cliente espera que le confirmen.
            $this->messages->send($c, $asks->isEmpty() ? __('Todavía no me lo confirman. Le pasé tu conversación a una persona del equipo para que lo revise contigo.')
                : __('Todavía no tengo la respuesta. Le pasé tu conversación a una persona del equipo para que te conteste.'), $key);
        }
        foreach ($rows as $q) {
            TeamQuestions::record($q, 'team_question_expired', 'ai');
        }
        $asked = $asks->map(fn (TeamQuestion $q): string => trim('«'.$q->question.'» '.$q->context))->implode("\n");
        $summary = implode("\n", array_filter([
            $asked !== '' ? (string) __('Falta contestarle: :questions', ['questions' => $asked]) : '',
            $wants->isNotEmpty() ? (string) __('No se hizo y falta decidirlo: :actions', ['actions' => $wants->map(fn (TeamQuestion $q): string => '«'.$q->question.'»')->implode(', ')]) : '',
        ], fn (string $line) => $line !== ''));
        // Entre las personas del agente que atendía (0.23.0), si las tiene.
        $agent = $c->ai_agent_id !== null ? AgentProfile::query()->find($c->ai_agent_id) : null;
        $this->update->handoff($c, 'no_team_answer', 'ai', $summary,
            array_values(array_map('strval', (array) ($agent->handoff_assignees ?? []))), $agent?->key, since: $rows->first()?->created_at);
    }
}
