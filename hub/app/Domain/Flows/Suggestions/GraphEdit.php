<?php

declare(strict_types=1);

namespace App\Domain\Flows\Suggestions;

use App\Domain\Flows\Graph\Graph;
use App\Domain\Flows\Graph\NodeTypes;
use App\Domain\Flows\Library\LibraryGraph;

/**
 * Un cambio puntual en el recorrido de una automatización (0.89.0): poner, cambiar, mover o quitar un paso dejando todo conectado. No toca la
 * configuración ni las ramas de los demás pasos, y lleva la cuenta de lo que es nuevo, lo que cambió y lo que se quitó, para mostrarlo antes de
 * aplicarlo. Los pasos se corren igual que al agregarlos a mano en el constructor (`builder/edit.ts`); si alguno no tenía lugar, se acomodan
 * todos.
 */
final class GraphEdit
{
    private const DOWN = LibraryGraph::LEVEL_GAP;

    /** Entre un paso y el de al lado. */
    private const ACROSS = 320;

    /** Pasos que solos no hacen nada: si ya no llevan a otro, sobran. */
    private const IDLE = [NodeTypes::WAIT, NodeTypes::WAIT_EVENT, NodeTypes::CONDITION, NodeTypes::AB_SPLIT, NodeTypes::CHANNEL_SPLIT, NodeTypes::COUPON];

    /** @var array<string, array{id: string, type: string, config: array<string, mixed>, position?: array{x: float, y: float}}> */
    private array $nodes;

    /** @var list<array{from: string, to: string, branch: string|null}> */
    private array $edges;

    /** @var list<string> */
    private array $added = [];

    /** @var list<string> */
    private array $changed = [];

    /** @var list<string> */
    private array $removed = [];

    /** @var array<string, true> los que perdieron una salida: solo esos se miran en `prune` */
    private array $loose = [];

    public function __construct(Graph $graph)
    {
        $this->nodes = $graph->nodes;
        $this->edges = $graph->edges;
    }

    /**
     * Un paso nuevo antes de otro: quien llegaba a ese llega a este, y este sigue hacia él por `$branch`.
     *
     * @param  array<string, mixed>  $config
     */
    public function before(string $target, string $type, array $config, string $name, ?string $branch = null): string
    {
        $id = $this->freeId($name);
        $this->edges = array_map(fn (array $e): array => $e['to'] === $target ? ['to' => $id] + $e : $e, $this->edges);
        $this->edges[] = ['from' => $id, 'to' => $target, 'branch' => $branch];
        $this->put($id, $type, $config, $this->makeRoom($target));
        $this->added[] = $id;

        return $id;
    }

    /**
     * Un paso nuevo al lado de otro y con sus mismas salidas; falta conectar cómo se llega.
     *
     * @param  array<string, mixed>  $config
     */
    public function beside(string $of, string $type, array $config, string $name): string
    {
        $id = $this->freeId($name);
        foreach ($this->edges as $edge) {
            if ($edge['from'] === $of) {
                $this->edges[] = ['from' => $id] + $edge;
            }
        }
        $at = $this->nodes[$of]['position'] ?? null;
        $this->put($id, $type, $config, $at === null ? null : ['x' => $at['x'] + self::ACROSS, 'y' => $at['y']]);
        $this->added[] = $id;

        return $id;
    }

    /**
     * Un paso nuevo después de esas salidas. Si alguna llevaba a otro paso («Terminar»), lo nuevo queda en el medio y sigue hacia él por `$out`.
     *
     * @param  list<array{0: string, 1: string|null}>  $ends  cada paso con su rama
     * @param  array<string, mixed>  $config
     */
    public function after(array $ends, string $type, array $config, string $name, ?string $out = null): string
    {
        $id = $this->freeId($name);
        $next = null;
        foreach ($ends as [$from, $branch]) {
            $next ??= $this->target($from, $branch);
            $this->connect($from, $id, $branch);
        }
        if ($next !== null) {
            $this->connect($id, $next, $out);
        }
        $places = array_values(array_filter(array_map(fn (array $end): ?array => $this->nodes[$end[0]]['position'] ?? null, $ends)));
        $at = null;
        if ($places !== [] && count($places) === count($ends)) {
            $at = $next !== null ? $this->makeRoom($next) : ['x' => $places[0]['x'], 'y' => max(array_column($places, 'y')) + self::DOWN];
        }
        $this->put($id, $type, $config, $at);
        $this->added[] = $id;

        return $id;
    }

    /** Esa salida termina el recorrido: en el «Terminar» que ya hay o en uno nuevo a su lado. */
    public function finish(string $from, ?string $branch): void
    {
        foreach ($this->nodes as $id => $node) {
            if ($node['type'] === NodeTypes::EXIT) {
                $this->connect($from, $id, $branch);

                return;
            }
        }
        $at = $this->nodes[$from]['position'] ?? null;
        $id = $this->freeId('end');
        $this->put($id, NodeTypes::EXIT, [], $at === null ? null : ['x' => $at['x'] + self::ACROSS, 'y' => $at['y'] + self::DOWN]);
        $this->connect($from, $id, $branch);
        $this->added[] = $id;
    }

    /** Un paso que ya existe pasa a estar antes de otro, con su misma configuración. */
    public function move(string $id, string $target): void
    {
        $this->unlink($id);
        $this->edges = array_map(fn (array $e): array => $e['to'] === $target ? ['to' => $id] + $e : $e, $this->edges);
        $this->edges[] = ['from' => $id, 'to' => $target, 'branch' => null];
        $node = $this->nodes[$id];
        unset($this->nodes[$id]);
        $this->put($id, $node['type'], $node['config'], $this->makeRoom($target));
        $this->touch($id);
    }

    /** Conecta una salida; si ya llevaba a otro paso, ahora lleva a este. */
    public function connect(string $from, string $to, ?string $branch = null): void
    {
        $this->edges = array_values(array_filter($this->edges, fn (array $e): bool => $e['from'] !== $from || $e['branch'] !== $branch));
        $this->edges[] = ['from' => $from, 'to' => $to, 'branch' => $branch];
    }

    /** @param  array<string, mixed>  $config  lo que cambia de ese paso; con `null`, se quita */
    public function configure(string $id, array $config): void
    {
        $this->nodes[$id]['config'] = array_filter(array_merge($this->nodes[$id]['config'], $config), fn (mixed $v): bool => $v !== null);
        $this->touch($id);
    }

    /**
     * Un paso pasa a ser de otro tipo; lo que seguía después sigue por esa salida.
     *
     * @param  array<string, mixed>  $config
     */
    public function become(string $id, string $type, array $config, ?string $branch): void
    {
        $this->nodes[$id] = ['type' => $type, 'config' => $config] + $this->nodes[$id];
        $this->edges = array_map(fn (array $e): array => $e['from'] === $id && $e['branch'] === null ? ['branch' => $branch] + $e : $e, $this->edges);
        $this->touch($id);
    }

    /** Quita un paso: quien llegaba a él sigue por su salida normal, si tenía. */
    public function remove(string $id): void
    {
        $this->unlink($id);
        $this->drop($id);
    }

    /** Se van también las esperas, preguntas y cupones que solo existían para lo que se quitó; no lo que sí hace algo. */
    public function prune(): void
    {
        do {
            $before = count($this->nodes);
            foreach (array_keys($this->loose) as $id) {
                if (isset($this->nodes[$id]) && in_array($this->nodes[$id]['type'], self::IDLE, true) && ! $this->leadsSomewhere($id)) {
                    $this->edges = array_values(array_filter($this->edges, fn (array $e): bool => $e['from'] !== $id));
                    $this->remove($id);
                }
            }
        } while (count($this->nodes) < $before);
        $reached = array_column($this->edges, 'to');
        foreach ($this->nodes as $id => $node) {
            if ($node['type'] === NodeTypes::EXIT && ! in_array($id, $reached, true)) {
                $this->drop($id);
            }
        }
    }

    public function graph(): Graph
    {
        $edges = array_map(fn (array $e): array => array_filter($e, fn (?string $v): bool => $v !== null), $this->edges);
        $placed = array_filter($this->nodes, fn (array $n): bool => isset($n['position']));

        return Graph::fromArray(['nodes' => count($placed) === count($this->nodes) ? array_values($this->nodes) : LibraryGraph::layout(array_values($this->nodes), $edges), 'edges' => $edges]);
    }

    /** @return array{added: list<string>, changed: list<string>, removed: list<string>} */
    public function marks(): array
    {
        return ['added' => $this->added, 'changed' => $this->changed, 'removed' => $this->removed];
    }

    private function target(string $from, ?string $branch): ?string
    {
        foreach ($this->edges as $edge) {
            if ($edge['from'] === $from && $edge['branch'] === $branch) {
                return $edge['to'];
            }
        }

        return null;
    }

    /** Une a quien llegaba con lo que seguía, o lo deja sin salida. */
    private function unlink(string $id): void
    {
        $next = $this->target($id, null);
        $edges = [];
        foreach ($this->edges as $edge) {
            if ($edge['from'] === $id) {
                continue;
            }
            if ($edge['to'] === $id) {
                if ($next === null) {
                    $this->loose[$edge['from']] = true;

                    continue;
                }
                $edge['to'] = $next;
            }
            $edges[] = $edge;
        }
        $this->edges = $edges;
    }

    private function drop(string $id): void
    {
        unset($this->nodes[$id]);
        $this->changed = array_values(array_diff($this->changed, [$id]));
        if (in_array($id, $this->added, true)) {
            $this->added = array_values(array_diff($this->added, [$id]));
        } else {
            $this->removed[] = $id;
        }
    }

    private function touch(string $id): void
    {
        if (! in_array($id, [...$this->added, ...$this->changed], true)) {
            $this->changed[] = $id;
        }
    }

    /** ¿Alguna salida lleva a algo más que «Terminar»? */
    private function leadsSomewhere(string $id): bool
    {
        foreach ($this->edges as $edge) {
            if ($edge['from'] === $id && ($this->nodes[$edge['to']]['type'] ?? NodeTypes::EXIT) !== NodeTypes::EXIT) {
                return true;
            }
        }

        return false;
    }

    /**
     * El lugar de un paso, después de bajar un nivel ese y todo lo que está a su altura o más abajo.
     *
     * @return array{x: float, y: float}|null
     */
    private function makeRoom(string $target): ?array
    {
        $at = $this->nodes[$target]['position'] ?? null;
        if ($at === null) {
            return null;
        }
        foreach ($this->nodes as $id => $node) {
            if (isset($node['position']) && $node['position']['y'] >= $at['y'] - 1) {
                $this->nodes[$id]['position'] = ['x' => $node['position']['x'], 'y' => $node['position']['y'] + self::DOWN];
            }
        }

        return $at;
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array{x: float, y: float}|null  $at
     */
    private function put(string $id, string $type, array $config, ?array $at): void
    {
        while ($at !== null && $this->taken($at)) {
            $at['x'] += self::ACROSS;
        }
        $this->nodes[$id] = ['id' => $id, 'type' => $type, 'config' => $config] + ($at === null ? [] : ['position' => $at]);
    }

    /** @param  array{x: float, y: float}  $at */
    private function taken(array $at): bool
    {
        foreach ($this->nodes as $node) {
            if (isset($node['position']) && abs($node['position']['x'] - $at['x']) < self::ACROSS - 30 && abs($node['position']['y'] - $at['y']) < self::DOWN - 80) {
                return true;
            }
        }

        return false;
    }

    /** `wa1`, `wa2`…: el primero que no usa ningún paso, tampoco uno que se quitó. */
    private function freeId(string $name): string
    {
        $name = substr($name, 0, 28) ?: 'p';
        for ($i = 1; isset($this->nodes[$name.$i]) || in_array($name.$i, $this->removed, true); $i++);

        return $name.$i;
    }
}
