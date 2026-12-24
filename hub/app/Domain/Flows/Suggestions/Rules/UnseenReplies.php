<?php

declare(strict_types=1);

namespace App\Domain\Flows\Suggestions\Rules;

use App\Domain\Flows\Graph\Durations;
use App\Domain\Flows\Graph\NodeTypes;
use App\Domain\Flows\Suggestions\FlowCase;
use App\Domain\Flows\Suggestions\GraphEdit;
use App\Domain\Flows\Suggestions\Proposal;
use App\Domain\Flows\Support\TemplateRef;

/**
 * Responden y nadie se entera: 5 personas o más respondieron sus WhatsApp y pasó un día sin que nadie les contestara. Agrega el aviso al equipo
 * cuando alguien responde, y esa persona deja de recibir los mensajes que siguen: ya está hablando con el negocio. Con un correo conectado el
 * aviso le llega al dueño por correo; sin él, el chat le queda a alguien del equipo.
 *
 * Solo si después de cada WhatsApp se puede esperar la respuesta: con uno que quede por fuera, seguiría habiendo quien responde sin que nadie
 * se entere.
 */
final class UnseenReplies implements SuggestionRule
{
    private const MIN_PEOPLE = 5;

    /** Cuánto se espera una respuesta al último mensaje. */
    private const LAST_WAIT = ['value' => 3, 'unit' => 'days'];

    private const REPLIES = ['message.replied', 'whatsapp.inbound', 'email.inbound'];

    /** El tope de «Esperar a que pase algo». */
    private const MAX_WAIT = 90 * 86400;

    public function key(): string
    {
        return 'unseen_replies';
    }

    public function propose(FlowCase $case): ?Proposal
    {
        if ($case->path === null || ! $case->has(NodeTypes::SEND_WHATSAPP) || $case->has(NodeTypes::NOTIFY_TEAM, NodeTypes::ASSIGN_AGENT, NodeTypes::CRM_TASK, NodeTypes::CHAT_REPLY, NodeTypes::CHAT_FORM)) {
            return null;
        }
        // Las que ya terminan cuando la persona escribe: ahí falta el aviso, sigan a un WhatsApp o no.
        $exits = [];
        foreach ($case->graph->nodesOfType(NodeTypes::WAIT_EVENT) as $wait) {
            $stop = $case->graph->node((string) $case->graph->next($wait['id'], 'event'));
            if (in_array($wait['config']['event'] ?? null, self::REPLIES, true) && ($stop === null || $stop['type'] === NodeTypes::EXIT)) {
                $exits[] = $wait['id'];
            }
        }
        $waits = $ends = [];
        foreach ($case->graph->nodesOfType(NodeTypes::SEND_WHATSAPP) as $message) {
            [$at, $wait] = $case->waitAfter($message['id']);
            if ($at === null) {
                return null;
            }
            if ($wait === null) {
                $ends[] = [$at, null];
            } elseif (! in_array($wait['id'], $exits, true)) {
                $seconds = Durations::seconds($wait['config']['duration'] ?? null);
                if ($wait['type'] !== NodeTypes::WAIT || ($wait['config']['mode'] ?? 'duration') !== 'duration' || $seconds === null || $seconds > self::MAX_WAIT) {
                    return null;
                }
                $waits[$wait['id']] = (array) $wait['config']['duration'];
            }
        }
        $waiting = $case->figures->leftWaiting($case->flow->id);
        if ($waiting < self::MIN_PEOPLE) {
            return null;
        }

        $edit = new GraphEdit($case->graph);
        foreach ($waits as $id => $duration) {
            $edit->become($id, NodeTypes::WAIT_EVENT, self::reply($case, $duration), 'timeout');
        }
        $fresh = array_keys($waits);
        if ($ends !== []) {
            $fresh[] = $edit->after($ends, NodeTypes::WAIT_EVENT, self::reply($case, self::LAST_WAIT), 'w', 'timeout');
        }
        // El aviso queda entre la respuesta y «Terminar», si ya terminaba ahí.
        $answers = array_map(fn (string $wait): array => [$wait, 'event'], [...$exits, ...$fresh]);
        $case->email
            ? $edit->after($answers, NodeTypes::NOTIFY_TEAM, ['channel' => 'email', 'to_owners' => true, 'template_key' => TemplateRef::TEAM_ALERT, 'message' => __('Respondió a uno de los mensajes de esta automatización. Contéstale en Conversaciones.')], 'team')
            : $edit->after($answers, NodeTypes::ASSIGN_AGENT, ['mode' => 'auto'], 'asg');
        $edit->prune();

        return new Proposal($this->key(), $case, $edit, ['people' => $waiting, 'email' => $case->email, 'more' => count($case->path->turns()) > 1], $waiting, 4.0);
    }

    /**
     * Esperar a que respondan un mensaje de esta automatización.
     *
     * @param  array<string, mixed>  $timeout
     * @return array<string, mixed>
     */
    private static function reply(FlowCase $case, array $timeout): array
    {
        return ['event' => 'message.replied', 'timeout' => $timeout, 'filters' => [['prop' => 'flow_id', 'operator' => 'eq', 'value' => $case->flow->publicId()]]];
    }
}
