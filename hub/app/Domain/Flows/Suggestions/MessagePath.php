<?php

declare(strict_types=1);

namespace App\Domain\Flows\Suggestions;

use App\Domain\Flows\Graph\Graph;
use App\Domain\Flows\Graph\NodeTypes;

/**
 * Qué mensajes recibe una persona y en qué orden (0.89.0). Un **turno** son los pasos que le escriben en el mismo momento: el WhatsApp y el
 * correo que sale si no lo acepta, o las dos ramas de una división por canal. Se cuenta por el camino más largo; lo que sigue por «Si no se
 * envía» no suma, porque esa persona no recibió nada. Un recorrido que da la vuelta no se lee así (`of` da null) y no se le propone nada.
 */
final class MessagePath
{
    /** Los pasos que le escriben a la persona. El aviso del navegador no cuenta: es un toque aparte que no pasa por un canal. */
    public const MESSAGES = [...NodeTypes::TEMPLATE_SENDS, NodeTypes::LEAD_FOLLOWUP, NodeTypes::AI_REACTIVATE, NodeTypes::CHAT_REPLY, NodeTypes::CHAT_FORM];

    /** @param  array<string, int>  $turn  cuántos mensajes recibió antes de cada uno */
    private function __construct(private readonly Graph $graph, private readonly array $turn) {}

    public static function of(Graph $graph): ?self
    {
        $start = $graph->triggerId();
        $order = $start === null ? null : self::order($graph, $start);
        if ($order === null) {
            return null;
        }
        $before = [$start => 0];
        foreach ($order as $id) {
            $writes = in_array($graph->nodes[$id]['type'], self::MESSAGES, true);
            foreach ($graph->outgoing($id) as $edge) {
                $before[$edge['to']] = max($before[$edge['to']] ?? 0, ($before[$id] ?? 0) + ($writes && $edge['branch'] !== 'failed' ? 1 : 0));
            }
        }

        return new self($graph, array_filter($before, fn (int $n, string $id): bool => in_array($graph->nodes[$id]['type'] ?? '', self::MESSAGES, true), ARRAY_FILTER_USE_BOTH));
    }

    /** @return list<list<array{id: string, type: string, config: array<string, mixed>, position?: array{x: float, y: float}}>> */
    public function turns(): array
    {
        $out = [];
        foreach ($this->graph->nodes as $id => $node) {
            if (isset($this->turn[$id])) {
                $out[$this->turn[$id]][] = $node;
            }
        }
        ksort($out);

        return array_values($out);
    }

    /**
     * Los pasos en orden, cada uno después de todos los que llevan a él; null si alguno vuelve atrás.
     *
     * @return list<string>|null
     */
    private static function order(Graph $graph, string $start): ?array
    {
        $state = [];
        $out = [];
        $visit = function (string $id) use (&$visit, &$state, &$out, $graph): bool {
            $state[$id] = 1;
            foreach ($graph->outgoing($id) as $edge) {
                $seen = $state[$edge['to']] ?? 0;
                if ($seen === 1 || ($seen === 0 && $graph->node($edge['to']) !== null && ! $visit($edge['to']))) {
                    return false;
                }
            }
            $state[$id] = 2;
            $out[] = $id;

            return true;
        };

        return $visit($start) ? array_reverse($out) : null;
    }
}
