<?php

declare(strict_types=1);

namespace App\Domain\Flows\Suggestions\Rules;

use App\Domain\Flows\Graph\NodeTypes;
use App\Domain\Flows\Suggestions\FlowCase;
use App\Domain\Flows\Suggestions\GraphEdit;
use App\Domain\Flows\Suggestions\NewMessages;
use App\Domain\Flows\Suggestions\Proposal;

/**
 * Nadie abre: menos de 15 de cada 100 personas abren un correo con 100 envíos o más. Prueba otro asunto con la mitad. El asunto lo escribe la IA
 * al final, solo si esta es la mejora de la semana (`SubjectWriter`): aquí queda el lugar.
 */
final class NoOpens implements SuggestionRule
{
    private const MIN_SENT = 100;

    private const MAX_OPENED = 0.15;

    public function key(): string
    {
        return 'no_opens';
    }

    public function propose(FlowCase $case): ?Proposal
    {
        if (! $case->email || $case->has(NodeTypes::AB_SPLIT) || ! $case->has(NodeTypes::SEND_EMAIL) || ! $case->figures->tracksOpens()) {
            return null;
        }
        $worst = null;
        foreach ($case->graph->nodesOfType(NodeTypes::SEND_EMAIL) as $node) {
            $stats = $case->message($node);
            $template = $case->template($node);
            if ($stats['sent'] >= self::MIN_SENT && $stats['opened'] / $stats['sent'] < self::MAX_OPENED && trim((string) $template?->subject) !== '' && $stats['sent'] > ($worst['stats']['sent'] ?? 0)) {
                $worst = ['node' => $node, 'stats' => $stats, 'template' => $template];
            }
        }
        if ($worst === null || $worst['template'] === null) {
            return null;
        }
        $id = $worst['node']['id'];
        $edit = new GraphEdit($case->graph);
        $split = $edit->before($id, NodeTypes::AB_SPLIT, ['variants' => [['key' => 'a', 'weight' => 50], ['key' => 'b', 'weight' => 50]]], 'ab', 'a');
        $copy = $edit->beside($id, NodeTypes::SEND_EMAIL, ['template_id' => NewMessages::ref(1)] + array_diff_key($worst['node']['config'], ['template_id' => 1, 'template_key' => 1]), 'em');
        $edit->connect($split, $copy, 'b');
        $received = $case->received([$worst['node']]);

        return new Proposal($this->key(), $case, $edit, ['sent' => $worst['stats']['sent'], 'opened' => $worst['stats']['opened'], 'subject' => (string) $worst['template']->subject, 'a' => $id, 'b' => $copy, 'split' => $split],
            $received['people'], 0.2, [NewMessages::subject(1, $worst['template'], '')]);
    }
}
