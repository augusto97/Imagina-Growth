<?php

declare(strict_types=1);

namespace App\Domain\Flows\Suggestions\Rules;

use App\Domain\Flows\Graph\NodeTypes;
use App\Domain\Flows\Suggestions\FlowCase;
use App\Domain\Flows\Suggestions\GraphEdit;
use App\Domain\Flows\Suggestions\MessagePath;
use App\Domain\Flows\Suggestions\Proposal;

/**
 * Mensaje que sobra: el último salió 100 veces o más y después nadie logró la meta, compró, hizo clic ni respondió. Lo quita, con la espera y
 * el cupón que eran solo suyos. Sin una meta no se sabe si sirvió, así que no se propone.
 */
final class IdleLast implements SuggestionRule
{
    private const MIN_SENT = 100;

    public function key(): string
    {
        return 'idle_last';
    }

    public function propose(FlowCase $case): ?Proposal
    {
        $turns = $case->path?->turns() ?? [];
        if ($case->flow->goalEvent() === null || count($turns) < 2) {
            return null;
        }
        $last = $turns[count($turns) - 1];
        $sent = 0;
        foreach ($last as $node) {
            $stats = $case->message($node);
            if (! in_array($node['type'], NodeTypes::TEMPLATE_SENDS, true) || ! FlowCase::isMarketing($node) || $stats['won'] + $stats['clicked'] + $stats['replied'] > 0) {
                return null;
            }
            $sent += $stats['sent'];
        }
        if ($sent < self::MIN_SENT || $case->figures->orderedAfter($case->flow->id, array_column($last, 'id'))) {
            return null;
        }
        $edit = new GraphEdit($case->graph);
        foreach ($last as $node) {
            $edit->remove($node['id']);
        }
        $edit->prune();
        $graph = $edit->graph();
        foreach ($graph->nodesOfType(NodeTypes::CHANNEL_SPLIT) as $split) {
            if (count($graph->outgoing($split['id'])) < count($case->graph->outgoing($split['id']))) {
                return null; // la división quedaría a medias: lo que sigue por «ninguno» lo pensó el negocio
            }
        }
        $received = $case->received($last);

        return new Proposal($this->key(), $case, $edit, ['sent' => $sent, 'before' => count($turns), 'after' => count(MessagePath::of($graph)?->turns() ?? []), 'event' => $case->flow->goalEvent()], $received['people'], 0.1);
    }
}
