<?php

declare(strict_types=1);

namespace App\Domain\Agency\Rollout;

use App\Domain\Agency\Portable\AgentTravel;
use App\Domain\Agency\Portable\PortableExporter;
use App\Domain\Flows\Graph\NodeTypes;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;

/**
 * Lo que un cliente tendría si se le suma lo nuevo (0.94.0): su paquete con las partes elegidas ({@see PieceMerge}) de la versión de la
 * agencia. Sigue siendo un paquete, sin lo propio de nadie; {@see Arrival} lo pone en su pieza de verdad.
 *
 * @phpstan-type Bundle array<string, mixed>
 */
final class PieceBundle
{
    /** @return Bundle */
    public static function blank(string $kind): array
    {
        return ['format' => PortableExporter::FORMAT, 'kind' => $kind, 'name' => '', 'item' => [], 'templates' => [], 'segments' => []];
    }

    /**
     * El agente como sale de fábrica, para comparar contra él al de un cliente que nunca recibió nada de la agencia: lo que tenga distinto lo
     * escribió su equipo.
     *
     * @return Bundle
     */
    public static function factoryAgent(): array
    {
        $photo = AgentConfig::snapshot('00000000000000000000000000'); // de nadie: solo lo que trae por defecto

        return ['item' => ['schema' => $photo['schema'], 'settings' => AgentTravel::settings($photo['settings']), 'procedures' => [], 'agents' => [], 'routing' => [], 'knowledge' => []]] + self::blank('agent');
    }

    /**
     * Otra numeración para sus referencias («s1» → «new:s1»): dos paquetes juntos no se confunden.
     *
     * @param  Bundle  $bundle
     * @return Bundle
     */
    public static function tagged(array $bundle, string $tag): array
    {
        $walk = function (mixed $v) use (&$walk, $tag): mixed {
            if (! is_array($v)) {
                return $v;
            }
            if (isset($v['$ref'], $v['key'])) {
                return ['key' => $tag.$v['key']] + $v;
            }

            return array_map($walk, $v);
        };
        $bundle['item'] = $walk((array) ($bundle['item'] ?? []));
        foreach (['templates', 'segments'] as $table) {
            $out = [];
            foreach ((array) ($bundle[$table] ?? []) as $key => $row) {
                $out[$tag.$key] = $walk($row);
            }
            $bundle[$table] = $out;
        }

        return $bundle;
    }

    /**
     * Los pasos nuevos de la agencia con otro número: «n1» puede ser en ese cliente un paso que él agregó.
     *
     * @param  Bundle  $bundle
     * @param  array<string, string>  $names  paso de la agencia → cómo se llama en ese cliente
     * @return Bundle
     */
    public static function renamed(array $bundle, array $names): array
    {
        if ($names === [] || ! is_array($bundle['item']['graph'] ?? null)) {
            return $bundle;
        }
        $of = fn (mixed $id): mixed => is_string($id) ? ($names[$id] ?? $id) : $id;
        foreach ((array) ($bundle['item']['graph']['nodes'] ?? []) as $i => $node) {
            $bundle['item']['graph']['nodes'][$i]['id'] = $of($node['id'] ?? null);
        }
        foreach ((array) ($bundle['item']['graph']['edges'] ?? []) as $i => $edge) {
            $bundle['item']['graph']['edges'][$i] = ['from' => $of($edge['from'] ?? null), 'to' => $of($edge['to'] ?? null)] + (array) $edge;
        }

        return $bundle;
    }

    /**
     * El paquete de ese cliente con las partes elegidas de la versión nueva. Los dos con sus referencias aparte ({@see tagged}).
     *
     * @param  Bundle  $has  lo que tiene
     * @param  Bundle  $new  lo que trae
     * @param  list<string>  $take  las partes que toma ({@see PieceMerge})
     * @return Bundle
     */
    public static function with(array $has, array $new, array $take): array
    {
        if (($has['kind'] ?? null) === 'flow' && ($start = PieceParts::triggerId($has)) !== ($other = PieceParts::triggerId($new))) {
            $new = self::renamed($new, [$other => $start]);
        }
        $out = $has;
        $out['templates'] = (array) ($has['templates'] ?? []) + (array) ($new['templates'] ?? []);
        $out['segments'] = (array) ($has['segments'] ?? []) + (array) ($new['segments'] ?? []);
        $mine = (array) ($has['item'] ?? []);
        $theirs = (array) ($new['item'] ?? []);
        $out['item'] = match ($has['kind'] ?? null) {
            'flow' => self::flow($mine, $theirs, $take, $out['templates']),
            'segment' => self::segment($mine, $theirs, $take),
            'widget' => self::widget($mine, $theirs, $take),
            'template' => self::message($mine, $theirs, self::fields($take, PieceParts::ALONE)),
            'campaign' => self::campaign($mine, $theirs, $take, $out['templates']),
            'agent' => self::agent($mine, $theirs, $take),
            default => $mine,
        };

        return $out;
    }

    /**
     * @param  array<string, mixed>  $mine
     * @param  array<string, mixed>  $theirs
     * @param  list<string>  $take
     * @param  array<string, mixed>  $templates  se le agregan los mensajes que resultan
     * @return array<string, mixed>
     */
    private static function flow(array $mine, array $theirs, array $take, array &$templates): array
    {
        foreach (['description' => 'what/description', 'trigger' => 'start/trigger', 'goal' => 'start/goal', 'reentry_policy' => 'start/reentry'] as $field => $part) {
            if (in_array($part, $take, true)) {
                $mine[$field] = $theirs[$field] ?? null;
            }
        }
        $trigger = PieceParts::triggerId(['item' => $mine]);
        $nodes = array_column(array_filter((array) ($mine['graph']['nodes'] ?? []), 'is_array'), null, 'id');
        $new = array_column(array_filter((array) ($theirs['graph']['nodes'] ?? []), 'is_array'), null, 'id');
        $paths = function (array $item) use ($trigger): array {
            $out = [];
            foreach (array_filter((array) ($item['graph']['edges'] ?? []), 'is_array') as $edge) {
                $out[($edge['from'] === $trigger ? NodeTypes::TRIGGER : $edge['from']).'|'.($edge['branch'] ?? '')] = $edge;
            }

            return $out;
        };
        [$edges, $newEdges] = [$paths($mine), $paths($theirs)];
        $order = $placed = [];
        foreach ($take as $part) {
            [$what, $rest] = explode('/', $part, 2) + ['', ''];
            if ($what === 'step') {
                if (! isset($new[$rest])) {
                    unset($nodes[$rest]);
                } elseif (isset($nodes[$rest])) {
                    $kept = array_intersect_key((array) ($nodes[$rest]['config'] ?? []), ['template_id' => 1, 'template_key' => 1]);
                    $nodes[$rest] = ['type' => $new[$rest]['type'], 'config' => $kept + array_diff_key((array) ($new[$rest]['config'] ?? []), ['template_id' => 1, 'template_key' => 1])] + $nodes[$rest];
                } else {
                    $order[] = $rest;
                }
            } elseif ($what === 'path') {
                if (isset($newEdges[$rest])) {
                    $edges[$rest] = $newEdges[$rest];
                } else {
                    unset($edges[$rest]);
                }
            }
        }
        // Los nuevos, en el orden de la agencia y debajo del paso del que salen.
        foreach (array_intersect(array_keys($new), $order) as $id) {
            $nodes = self::place($nodes, $edges, $new, $newEdges, (string) $id);
        }
        foreach ($nodes as $id => $node) {
            $fields = self::fields($take, (string) $id);
            if ($fields === [] || ! isset($new[$id]) || in_array((string) $id, $order, true)) {
                continue; // un paso nuevo ya trae su mensaje
            }
            $was = (array) ($templates[$node['config']['template_id']['key'] ?? ''] ?? []);
            $is = (array) ($templates[$new[$id]['config']['template_id']['key'] ?? ''] ?? []);
            if ($is === []) { // en la agencia es el de la biblioteca, y ahí todavía no lo instalaron
                $nodes[$id]['config'] = array_filter(['template_id' => null, 'template_key' => $new[$id]['config']['template_key'] ?? null], fn (mixed $v): bool => $v !== null) + array_diff_key((array) $node['config'], ['template_id' => 1, 'template_key' => 1]);

                continue;
            }
            $key = 'step:'.$id;
            $templates[$key] = $was === [] || in_array('*', $fields, true) ? $is : self::message($was, $is, $fields);
            $nodes[$id]['config']['template_id'] = ['$ref' => 'template', 'key' => $key, 'form' => 'public'];
            if (is_string($new[$id]['config']['template_key'] ?? null)) {
                $nodes[$id]['config']['template_key'] = $new[$id]['config']['template_key'];
            }
        }
        $mine['graph'] = ['nodes' => array_values($nodes), 'edges' => array_values(array_filter($edges, fn (array $e): bool => isset($nodes[$e['from']], $nodes[$e['to']])))];

        return $mine;
    }

    /**
     * Un paso nuevo en el dibujo de ese cliente: debajo del que lo lleva, corriendo hacia abajo lo que estorbe.
     *
     * @param  array<string, array<string, mixed>>  $nodes
     * @param  array<string, array<string, mixed>>  $edges
     * @param  array<string, array<string, mixed>>  $new
     * @param  array<string, array<string, mixed>>  $newEdges
     * @return array<string, array<string, mixed>>
     */
    private static function place(array $nodes, array $edges, array $new, array $newEdges, string $id): array
    {
        $from = null;
        foreach ($edges as $edge) {
            if ($edge['to'] === $id && isset($nodes[$edge['from']])) {
                $from = (string) $edge['from'];
                break;
            }
        }
        $at = $from === null ? null : ($nodes[$from]['position'] ?? null);
        if ($at === null) {
            return $nodes + [$id => $new[$id]];
        }
        $side = isset($new[$from]['position']['x'], $new[$id]['position']['x']) ? (float) $new[$id]['position']['x'] - (float) $new[$from]['position']['x'] : 0.0;
        $spot = ['x' => (float) $at['x'] + $side, 'y' => (float) $at['y'] + self::DOWN];
        $busy = array_filter($nodes, fn (array $n): bool => isset($n['position']) && abs($n['position']['x'] - $spot['x']) < 250 && abs($n['position']['y'] - $spot['y']) < self::DOWN - 20);
        if ($busy !== []) {
            foreach ($nodes as $other => $node) {
                if (isset($node['position']) && $node['position']['y'] >= $spot['y'] - (self::DOWN - 20)) {
                    $nodes[$other]['position'] = ['x' => $node['position']['x'], 'y' => $node['position']['y'] + self::DOWN];
                }
            }
        }

        return $nodes + [$id => ['position' => $spot] + $new[$id]];
    }

    private const DOWN = 140;

    /**
     * @param  array<string, mixed>  $mine
     * @param  array<string, mixed>  $theirs
     * @param  list<string>  $take
     * @return array<string, mixed>
     */
    private static function segment(array $mine, array $theirs, array $take): array
    {
        foreach (['description', 'folder'] as $field) {
            if (in_array('what/'.$field, $take, true)) {
                $mine[$field] = $theirs[$field] ?? null;
            }
        }
        $has = (array) ($mine['definition'] ?? []);
        $new = (array) ($theirs['definition'] ?? []);
        foreach (['op', 'negate'] as $field) {
            if (in_array('rule/'.$field, $take, true)) {
                $has = array_filter([$field => $new[$field] ?? null] + $has, fn (mixed $v): bool => $v !== null);
            }
        }
        $keyed = fn (array $definition): array => ($rows = array_values((array) ($definition['conditions'] ?? []))) === [] ? [] : array_combine(PieceParts::ruleKeys($rows), $rows);
        $rules = $keyed($has);
        $newRules = $keyed($new);
        foreach ($take as $part) {
            $key = substr($part, 5);
            if (! str_starts_with($part, 'rule/') || in_array($key, ['op', 'negate'], true)) {
                continue;
            }
            if (isset($newRules[$key])) {
                $rules[$key] = $newRules[$key];
            } else {
                unset($rules[$key]);
            }
        }
        $mine['definition'] = ['conditions' => array_values($rules)] + $has;

        return $mine;
    }

    /**
     * @param  array<string, mixed>  $mine
     * @param  array<string, mixed>  $theirs
     * @param  list<string>  $take
     * @return array<string, mixed>
     */
    private static function widget(array $mine, array $theirs, array $take): array
    {
        $columns = ['when' => 'targeting', 'look' => 'design', 'text' => 'content', 'consent' => 'consent_config', 'coupon' => 'coupon_config'];
        $plain = array_values(array_filter((array) ($mine['variants'] ?? []), 'is_array'));
        $mine = PieceParts::versions($mine);
        $theirs = PieceParts::versions($theirs);
        foreach ($take as $part) {
            [$what, $key] = explode('/', $part, 2) + ['', ''];
            if ($part === 'when/priority') {
                $mine['priority'] = $theirs['priority'] ?? $mine['priority'] ?? 100;
            } elseif (isset($columns[$what])) {
                $mine[$columns[$what]] = self::put((array) ($mine[$columns[$what]] ?? []), $key, (array) ($theirs[$columns[$what]] ?? []));
            } elseif ($what === 'version') {
                [$version, $field] = explode('/', $key, 2) + ['', ''];
                $mine['variants'] = self::version($mine['variants'], $theirs['variants'], $version, $field);
            } elseif ($what === 'question' || $what === 'result') {
                $column = $what === 'question' ? 'questions' : 'outcomes';
                $mine['quiz'] = [$column => self::row((array) ($mine['quiz'][$column] ?? []), (array) ($theirs['quiz'][$column] ?? []), $key)] + (array) ($mine['quiz'] ?? ['questions' => [], 'outcomes' => []]);
            }
        }
        // Otra vez como se guarda: la primera versión es la de siempre.
        $rows = array_values(array_filter($mine['variants'], fn (array $v): bool => isset($v['content']) || isset($v['design'])));
        $first = ['design' => $mine['design'] ?? [], 'content' => $mine['content'] ?? []];
        $head = array_find($mine['variants'], fn (array $v): bool => ! isset($v['content']) && ! isset($v['design'])) ?? $plain[0] ?? ['key' => 'a', 'weight' => 100];
        $mine['variants'] = $plain === [] && $rows === [] ? [] : [$first + $head, ...$rows];

        return $mine;
    }

    /**
     * Las versiones de una prueba A/B: un campo de una, o la versión entera si la otra parte no la tiene.
     *
     * @param  array<string, array<string, mixed>>  $mine
     * @param  array<string, array<string, mixed>>  $theirs
     * @return array<string, array<string, mixed>>
     */
    private static function version(array $mine, array $theirs, string $key, string $field): array
    {
        if (! isset($theirs[$key])) {
            unset($mine[$key]);

            return $mine;
        }
        if (! isset($mine[$key])) {
            return $mine + [$key => $theirs[$key]];
        }
        [$group, $name] = explode('.', $field, 2) + ['', ''];
        $column = ['look' => 'design', 'text' => 'content'][$group] ?? null;
        if ($column === null) {
            $mine[$key]['weight'] = $theirs[$key]['weight'] ?? null;
        } else {
            $mine[$key][$column] = self::put((array) ($mine[$key][$column] ?? []), $name, (array) ($theirs[$key][$column] ?? []));
        }

        return $mine;
    }

    /**
     * @param  array<string, mixed>  $mine
     * @param  array<string, mixed>  $theirs
     * @param  list<string>  $take
     * @param  array<string, mixed>  $templates
     * @return array<string, mixed>
     */
    private static function campaign(array $mine, array $theirs, array $take, array &$templates): array
    {
        foreach (['channel' => 'what/channel', 'audience' => 'start/audience', 'send_mode' => 'start/mode', 'pace' => 'start/pace', 'ab_config' => 'version/test'] as $field => $part) {
            if (in_array($part, $take, true)) {
                $mine[$field] = $theirs[$field] ?? null;
            }
        }
        $send = function (mixed $was, mixed $is, string $where) use ($take, &$templates): mixed {
            $fields = self::fields($take, $where);
            if ($fields === [] || ! is_array($is)) {
                return $fields === [] ? $was : null;
            }
            $before = (array) ($templates[is_array($was) ? ($was['key'] ?? '') : ''] ?? []);
            $templates['step:'.$where] = $before === [] || in_array('*', $fields, true) ? $templates[$is['key']] : self::message($before, (array) $templates[$is['key']], $fields);

            return ['$ref' => 'template', 'key' => 'step:'.$where, 'form' => 'raw'];
        };
        $mine['template_id'] = $send($mine['template_id'] ?? null, $theirs['template_id'] ?? null, PieceParts::ALONE);
        $versions = function (array $item): array {
            $out = [];
            foreach ((array) ($item['variants'] ?? []) as $i => $variant) {
                $out[is_array($variant) && is_string($variant['key'] ?? null) ? $variant['key'] : (string) $i] = (array) $variant;
            }

            return $out;
        };
        [$has, $new] = [$versions($mine), $versions($theirs)];
        foreach (array_unique([...array_keys($has), ...array_keys($new)]) as $k) {
            $all = in_array("version/{$k}/all", $take, true);
            if ($all && ! isset($new[$k])) {
                unset($has[$k]);

                continue;
            }
            if ($all) {
                $has[$k] = array_intersect_key($has[$k] ?? $new[$k], ['template_id' => 1]) + $new[$k];
            }
            if (isset($has[$k])) {
                $has[$k]['template_id'] = $send($has[$k]['template_id'] ?? null, $new[$k]['template_id'] ?? null, 'version-'.$k);
            }
        }
        $mine['variants'] = array_values($has);

        return $mine;
    }

    /**
     * @param  array<string, mixed>  $mine
     * @param  array<string, mixed>  $theirs
     * @param  list<string>  $take
     * @return array<string, mixed>
     */
    private static function agent(array $mine, array $theirs, array $take): array
    {
        $rows = ['section' => ['settings', 'instruction_sections'], 'procedure' => ['procedures', null], 'agent' => ['agents', null]];
        foreach ($take as $part) {
            [$what, $key] = explode('/', $part, 2) + ['', ''];
            if ($part === 'set/routing') {
                $mine['routing'] = $theirs['routing'] ?? [];
            } elseif ($what === 'set') {
                [$field, $sub] = explode('.', $key, 2) + ['', null];
                if ($sub !== null && is_array(AgentTravel::SETTINGS[$field] ?? null)) {
                    $mine['settings'][$field] = self::put((array) ($mine['settings'][$field] ?? []), $sub, (array) ($theirs['settings'][$field] ?? []));
                } else {
                    $mine['settings'][$key] = $theirs['settings'][$key] ?? null;
                }
            } elseif (isset($rows[$what])) {
                [$name, $field] = explode('/', $key, 2) + ['', ''];
                [$column, $inside] = $rows[$what];
                $list = (array) ($inside === null ? ($mine[$column] ?? []) : ($mine[$column][$inside] ?? []));
                $other = (array) ($inside === null ? ($theirs[$column] ?? []) : ($theirs[$column][$inside] ?? []));
                $list = self::field($list, $other, $name, $field);
                if ($inside === null) {
                    $mine[$column] = $list;
                } else {
                    $mine[$column][$inside] = $list;
                }
            } elseif ($what === 'faq' || $what === 'note') {
                $at = fn (array $list): int|string|null => array_find_key($list, fn (mixed $k): bool => is_array($k) && PieceParts::knowledgeKey($k) === $part);
                $known = (array) ($mine['knowledge'] ?? []);
                $i = $at($known);
                $j = $at((array) ($theirs['knowledge'] ?? []));
                if ($j === null) {
                    unset($known[$i ?? '']);
                } elseif ($i === null) {
                    $known[] = $theirs['knowledge'][$j];
                } else {
                    $known[$i] = $theirs['knowledge'][$j];
                }
                $mine['knowledge'] = array_values($known);
            }
        }

        return $mine;
    }

    /**
     * Un campo de una fila con clave; la fila entera si no estaba, y ninguna si la agencia la quitó.
     *
     * @param  array<array-key, mixed>  $mine
     * @param  array<array-key, mixed>  $theirs
     * @return list<mixed>
     */
    private static function field(array $mine, array $theirs, string $key, string $field): array
    {
        $at = fn (array $list): int|string|null => array_find_key($list, fn (mixed $r): bool => is_array($r) && (string) ($r['key'] ?? '') === $key);
        $i = $at($mine);
        $j = $at($theirs);
        if ($j === null) {
            unset($mine[$i ?? '']);
        } elseif ($i === null) {
            $mine[] = $theirs[$j];
        } else {
            $mine[$i] = self::put((array) $mine[$i], $field, (array) $theirs[$j]);
        }

        return array_values($mine);
    }

    /**
     * Una pregunta o un resultado del quiz, por su clave o por su número.
     *
     * @param  array<array-key, mixed>  $mine
     * @param  array<array-key, mixed>  $theirs
     * @return list<mixed>
     */
    private static function row(array $mine, array $theirs, string $key): array
    {
        $at = fn (array $list): int|string|null => array_find_key($list, fn (mixed $r, int|string $i): bool => (string) (is_array($r) ? ($r['key'] ?? $r['id'] ?? (int) $i + 1) : (int) $i + 1) === $key);
        $i = $at($mine);
        $j = $at($theirs);
        if ($j === null) {
            unset($mine[$i ?? '']);
        } elseif ($i === null) {
            $mine[] = $theirs[$j];
        } else {
            $mine[$i] = $theirs[$j];
        }

        return array_values($mine);
    }

    /**
     * Los campos de un mensaje que toma: `*` si va entero.
     *
     * @param  list<string>  $take
     * @return list<string>
     */
    private static function fields(array $take, string $where): array
    {
        $out = [];
        foreach ($take as $part) {
            if ($part === 'message/'.$where) {
                return ['*'];
            }
            if (str_starts_with($part, "message/{$where}/")) {
                $out[] = substr($part, strlen("message/{$where}/"));
            }
        }

        return $out;
    }

    /**
     * Un mensaje con esos campos del otro.
     *
     * @param  array<string, mixed>  $mine
     * @param  array<string, mixed>  $theirs
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    private static function message(array $mine, array $theirs, array $fields): array
    {
        if ($fields === []) {
            return $mine;
        }
        if ($mine === [] || array_intersect(['*', 'library', 'channel'], $fields) !== []) {
            return $theirs;
        }
        $compose = (array) ($mine['wa_compose'] ?? []);
        foreach ($fields as $field) {
            foreach (match ($field) {
                'body' => ['body_html', 'body_mjml', 'body_text', 'editor_state', 'variables'],
                'long' => ['sms_allow_multipart'],
                'footer', 'buttons', 'call' => [],
                default => [$field],
            } as $column) {
                $mine[$column] = $theirs[$column] ?? null;
            }
            $part = ['footer' => 'footer', 'buttons' => 'buttons', 'call' => 'call_permission'][$field] ?? null;
            if ($part !== null) {
                $compose[$part] = $theirs['wa_compose'][$part] ?? null;
            }
        }
        if (array_intersect(['footer', 'buttons', 'call'], $fields) !== []) {
            $mine['wa_compose'] = $compose;
        }

        return ['library' => false, 'library_key' => null] + $mine;
    }

    /**
     * @param  array<array-key, mixed>  $mine
     * @param  array<array-key, mixed>  $theirs
     * @return array<array-key, mixed>
     */
    private static function put(array $mine, string $key, array $theirs): array
    {
        if (array_key_exists($key, $theirs)) {
            $mine[$key] = $theirs[$key];
        } else {
            unset($mine[$key]);
        }

        return $mine;
    }
}
