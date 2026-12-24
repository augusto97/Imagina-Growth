<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\ChatPreview;
use App\Domain\Inbox\Support\InboxAlerts;
use App\Domain\Inbox\Support\TeamStatus;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Agent\Support\TeamQuestions;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Models\Workspace;

/**
 * El agente le pregunta al equipo (0.87.0, docs/diseno/agente-pregunta-equipo.md §2): guarda lo que preguntó en el turno con su
 * plazo (contado en el horario del negocio), lo deja en la historia del chat y le avisa a quien lo tiene; sin dueño, al equipo de la
 * cola o a quienes ven todos los chats. La IA sigue atendiendo.
 *
 * El aviso lleva la pregunta y abre el chat con la tarjeta y el cursor en la respuesta. No usa la etiqueta de los avisos del chat: un
 * mensaje nuevo del cliente no puede taparlo.
 */
final class AskTeam
{
    public function handle(AgentRun $run, AgentTurn $turn, Conversation $conversation): void
    {
        $due = TeamQuestions::dueAt($run->workspace, $run->settings->teamQuestionRules()['wait_minutes']);
        $targets = self::whoAnswers($run->workspace, $conversation);
        $ids = [];
        foreach ($run->teamAsks as $ask) {
            $question = TeamQuestion::query()->create([
                'workspace_id' => $conversation->workspace_id, 'conversation_id' => $conversation->id, 'contact_id' => $conversation->contact_id, 'turn_id' => $turn->id,
                'question' => $ask['question'], 'context' => $ask['context'], 'options' => $ask['options'] !== [] ? $ask['options'] : null, 'reusable' => $ask['reusable'],
                'status' => 'pending', 'due_at' => $due,
            ]);
            $ids[] = $question->publicId();
            TeamQuestions::record($question, 'team_question', 'ai');
            if ($targets !== []) {
                DeliverTeamNotice::for($run->workspace, new TeamNotice(
                    kind: 'agent.question', group: 'conversations', title: __(':name pregunta algo que la IA no sabe', ['name' => ChatPreview::name($conversation)]),
                    body: $ask['question'], path: 'bandeja/'.$conversation->publicId().'?accion=contestar', dedupe: 'conversation:'.$conversation->id.':question:'.$question->id,
                    subjectType: 'conversation', subjectId: $conversation->id, userIds: $targets, contactId: $conversation->contact_id,
                    pushActions: [['action' => 'answer', 'title' => __('Responder')]], privateBody: true,
                ));
            }
        }
        $turn->forceFill(['validation' => [...(array) ($turn->validation ?? []), 'team_questions' => $ids]]);
        event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'question', $conversation->assignee_id));
    }

    /**
     * A quién le llega: a quien lleva el chat. Si está en pausa, almorzando o «No disponible» (0.88.0, `TeamStatus`), también a quienes
     * se enterarían de un chat sin dueño y lo pueden abrir: el cliente no espera a que vuelva.
     *
     * @return list<string>
     */
    private static function whoAnswers(Workspace $workspace, Conversation $c): array
    {
        $targets = InboxAlerts::targets($workspace, $c->assignee_id, $c->team_id);
        if ($c->assignee_id !== null && TeamStatus::isOut($workspace->id, $c->assignee_id)) {
            array_push($targets, ...array_filter(InboxAlerts::targets($workspace, null, $c->team_id), fn (string $user): bool => InboxAlerts::canSee($workspace, $c, $user)));
        }

        return array_values(array_unique($targets));
    }
}
