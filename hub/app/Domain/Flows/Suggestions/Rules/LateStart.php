<?php

declare(strict_types=1);

namespace App\Domain\Flows\Suggestions\Rules;

use App\Domain\Flows\Graph\Durations;
use App\Domain\Flows\Graph\NodeTypes;
use App\Domain\Flows\Suggestions\FlowCase;
use App\Domain\Flows\Suggestions\GraphEdit;
use App\Domain\Flows\Suggestions\MessagePath;
use App\Domain\Flows\Suggestions\Proposal;

/**
 * Llega tarde: el primer mensaje de un carrito o de una compra sin terminar sale 4 horas después o más. Las esperas de antes del primer mensaje
 * quedan en una sola de 1 hora. Si en el medio hay una pregunta o una hora fija, el negocio lo pensó así y no se propone nada.
 */
final class LateStart implements SuggestionRule
{
    private const EVENTS = ['cart.abandoned', 'checkout.started'];

    private const FROM_SECONDS = 4 * 3600;

    private const HOUR = ['value' => 1, 'unit' => 'hours'];

    public function key(): string
    {
        return 'late';
    }

    public function propose(FlowCase $case): ?Proposal
    {
        if (! in_array($case->event(), self::EVENTS, true)) {
            return null;
        }
        $waits = $this->waits($case);
        $seconds = array_sum(array_column($waits ?? [], 'seconds'));
        if ($waits === null || $seconds < self::FROM_SECONDS || $case->entered() < FlowCase::MIN_PEOPLE) {
            return null;
        }
        $edit = new GraphEdit($case->graph);
        // Si una de las esperas mira si la persona compró, esa es la que se queda.
        $keep = array_values(array_filter($waits, fn (array $w): bool => $w['type'] === NodeTypes::WAIT_EVENT))[0] ?? $waits[0];
        $edit->configure($keep['id'], $keep['type'] === NodeTypes::WAIT_EVENT ? ['timeout' => self::HOUR] : ['mode' => 'duration', 'duration' => self::HOUR]);
        foreach ($waits as $wait) {
            if ($wait['id'] !== $keep['id']) {
                $edit->remove($wait['id']);
            }
        }

        return new Proposal($this->key(), $case, $edit, ['seconds' => $seconds, 'entered' => $case->entered(), 'event' => $case->event()], $case->entered(), 0.8);
    }

    /**
     * Las esperas entre el comienzo y el primer mensaje, en línea recta; null si hay otra cosa que decide.
     *
     * @return list<array{id: string, type: string, seconds: int}>|null
     */
    private function waits(FlowCase $case): ?array
    {
        $waits = [];
        $id = $case->graph->entry();
        for ($steps = 0; $id !== null && $steps < 100; $steps++) {
            $node = $case->graph->nodes[$id] ?? null;
            if ($node === null) {
                return null;
            }
            if (in_array($node['type'], [...MessagePath::MESSAGES, NodeTypes::CHANNEL_SPLIT], true)) {
                return $waits;
            }
            if (in_array($node['type'], [NodeTypes::CONDITION, NodeTypes::AB_SPLIT, NodeTypes::EXIT], true)) {
                return null;
            }
            $branch = null;
            if (in_array($node['type'], NodeTypes::WAITS, true)) {
                $event = $node['type'] === NodeTypes::WAIT_EVENT;
                $stop = $event ? $case->graph->node((string) $case->graph->next($id, 'event')) : null;
                $seconds = Durations::seconds($node['config'][$event ? 'timeout' : 'duration'] ?? null);
                if ($seconds === null || (! $event && ($node['config']['mode'] ?? 'duration') !== 'duration') || ($stop !== null && $stop['type'] !== NodeTypes::EXIT)) {
                    return null;
                }
                $waits[] = ['id' => $id, 'type' => $node['type'], 'seconds' => $seconds];
                $branch = $event ? 'timeout' : null;
            }
            $id = $case->graph->next($id, $branch);
        }

        return null;
    }
}
