<?php

declare(strict_types=1);

namespace App\Domain\Agency\Rollout;

use App\Domain\Flows\Graph\NodeTypes;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRouting;
use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Templates\Rendering\HtmlToText;

/**
 * Lo que cambia de una versión de una pieza a otra, en palabras (0.94.0, docs/diseno/para-la-agencia.md §2): «Se agrega 1 pregunta frecuente ·
 * Cambia el saludo · Se quita el cupón del mensaje 2». Lo escribe el código comparando las dos ({@see PieceParts}), no la IA.
 *
 * Cada fila dice qué fue (`text`) y lleva el antes y el después. `show` es cómo se muestran: `text` (texto), `setting` (un ajuste del agente, con
 * las palabras de su estudio), `step`, `trigger`, `goal`, `rule` y `targeting` (los describe el panel, como en sus editores) o `none`. Lo que no
 * tiene frase propia va como «Cambia un ajuste» con el antes y el después: una clave técnica no sale nunca.
 *
 * @phpstan-type Row array{key: string, group: string, change: 'added'|'changed'|'removed', text: string, show: string, kind?: string, fields?: list<string>, before: mixed, after: mixed}
 */
final class PieceWords
{
    /** Hasta dónde se muestra un texto largo (un correo entero). */
    private const LONG = 4000;

    /** Los que se cuentan en el resumen: «3 preguntas frecuentes». Los demás se nombran. */
    private const COUNTED = ['faq', 'note', 'rule', 'question', 'result'];

    /**
     * @param  array<string, mixed>  $from
     * @param  array<string, mixed>  $to
     * @param  list<string>|null  $only  solo esas partes ({@see PieceMerge})
     * @return list<Row>
     */
    public static function rows(array $from, array $to, ?array $only = null): array
    {
        $a = PieceParts::of($from);
        $b = PieceParts::of($to);
        $keys = array_values(array_filter(array_map(strval(...), array_keys($a + $b)), fn (string $k): bool => ($a[$k] ?? null) !== ($b[$k] ?? null)));
        if ($only !== null) {
            $wanted = array_flip($only);
            $keys = array_values(array_filter($keys, fn (string $k): bool => isset($wanted[$k]) || (str_starts_with($k, 'message/') && isset($wanted[substr($k, 0, (int) strrpos($k, '/'))]))));
        }
        $rows = match ($to['kind'] ?? $from['kind'] ?? null) {
            'flow' => self::flow($keys, $a, $b, $from, $to),
            'agent' => self::agent($keys, $from, $to),
            'widget' => self::widget($keys, $a, $b, $from, $to),
            'segment' => self::segment($keys, $a, $b),
            default => self::messages($keys, $a, $b),
        };
        foreach ($rows as $i => $row) {
            $rows[$i]['text'] = (string) __('agency_rollout.say.'.$row['change'].(preg_match('/^l[oa]s /u', $row['text']) === 1 ? '_many' : ''), ['what' => $row['text']]);
        }

        return $rows;
    }

    /**
     * Todo en una línea: las primeras frases y cuántas cosas más.
     *
     * @param  list<Row>  $rows
     * @return list<string>
     */
    public static function summary(array $rows, int $max = 5): array
    {
        $out = $count = [];
        foreach ($rows as $row) {
            $counted = in_array($row['group'], self::COUNTED, true);
            $key = $counted ? $row['group'].'|'.$row['change'] : $row['text'];
            $count[$key] = ($count[$key] ?? 0) + 1;
            $out[$key] = $counted
                ? (string) __('agency_rollout.say.'.$row['change'].($count[$key] > 1 ? '_many' : ''), ['what' => trans_choice('agency_rollout.count.'.$row['group'], $count[$key], ['count' => $count[$key]])])
                : $row['text'];
        }
        $out = array_values($out);
        if (count($out) <= $max) {
            return $out;
        }
        $rest = count($out) - $max + 1;

        return [...array_slice($out, 0, $max - 1), trans_choice('agency_rollout.say.more', $rest, ['count' => $rest])];
    }

    /**
     * El resumen en una frase, para el registro de actividad.
     *
     * @param  list<Row>  $rows
     */
    public static function line(array $rows): string
    {
        $summary = self::summary($rows, 4);

        return $summary === [] ? (string) __('agency_rollout.say.nothing') : implode(' · ', $summary);
    }

    /**
     * @param  list<string>  $keys
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     * @param  array<string, mixed>  $from
     * @param  array<string, mixed>  $to
     * @return list<Row>
     */
    private static function flow(array $keys, array $a, array $b, array $from, array $to): array
    {
        [$was, $is] = [self::route($a), self::route($b)];
        $changed = array_flip($keys);
        $loose = fn (?string $id): bool => $id !== null && $id !== NodeTypes::TRIGGER && isset($changed['step/'.$id]) && (! isset($a['step/'.$id]) || ! isset($b['step/'.$id]));
        $out = [];
        foreach ($keys as $key) {
            [$what, $rest] = explode('/', $key, 2) + ['', ''];
            if ($what === 'what') {
                $out[] = [900, self::row($key, 'what', $a[$key] ?? null, $b[$key] ?? null, __('agency_rollout.what.description'))];
            } elseif ($what === 'start') {
                $side = fn (array $bundle): mixed => $rest === 'reentry' ? null : self::named($bundle['item'][$rest] ?? null, $bundle);
                $out[] = [0, self::row($key, $rest, $side($from), $side($to), __('agency_rollout.what.'.$rest), in_array($rest, ['trigger', 'goal'], true) ? $rest : 'none', change: 'changed')];
            } elseif ($what === 'step') {
                $before = $a[$key] ?? null;
                $after = $b[$key] ?? null;
                $route = isset($is['order'][$rest]) || $after !== null ? $is : $was;
                $type = (string) (($after ?? $before)['type'] ?? '');
                $row = self::row($key, in_array($type, NodeTypes::TEMPLATE_SENDS, true) ? 'message' : 'step', $before, $after, self::stepName($rest, $type, $route), 'step');
                [$row['before'], $row['after']] = [self::plainRefs($before), self::plainRefs($after)];
                if (in_array($type, NodeTypes::TEMPLATE_SENDS, true) && ($before === null || $after === null)) {
                    // Un mensaje que llega o se va: lo que dice, no sus ajustes.
                    $row['show'] = 'text';
                    $row['before'] = $before === null ? null : self::said($rest, $a);
                    $row['after'] = $after === null ? null : self::said($rest, $b);
                }
                $out[] = [100 + ($route['order'][$rest] ?? 90), $row];
            } elseif ($what === 'message') {
                $id = explode('/', $rest)[0];
                if ($loose($id)) {
                    continue; // ya lo dice el paso
                }
                $n = $is['messages'][$id] ?? $was['messages'][$id] ?? null;
                foreach (self::field($key, $a, $b, $n === null ? '' : (string) __('agency_rollout.field.of_message', ['n' => $n, 'channel' => self::channel($id, $b) ?? self::channel($id, $a) ?? ''])) as $row) {
                    $out[] = [100 + ($is['order'][$id] ?? 90), $row];
                }
            } elseif ($what === 'path') {
                $source = (string) strstr($rest, '|', true);
                if ($loose($source) || $loose(is_string($a[$key] ?? null) ? $a[$key] : null) || $loose(is_string($b[$key] ?? null) ? $b[$key] : null)) {
                    continue; // lo explica el paso que se agregó o se quitó
                }
                $out['path'] = [500, self::row('path', 'path', null, null, __('agency_rollout.what.path'), 'none', change: 'changed')];
            }
        }

        return self::sorted($out);
    }

    /**
     * El recorrido en el orden en que pasa: qué número de mensaje es cada uno y cuál viene después de cada paso.
     *
     * @param  array<string, mixed>  $parts
     * @return array{order: array<string, int>, messages: array<string, int>, next: array<string, int>}
     */
    private static function route(array $parts): array
    {
        $paths = [];
        foreach ($parts as $key => $to) {
            if (str_starts_with((string) $key, 'path/') && is_string($to)) {
                $paths[(string) strstr(substr((string) $key, 5), '|', true)][] = $to;
            }
        }
        $sends = fn (string $id): bool => in_array($parts['step/'.$id]['type'] ?? null, NodeTypes::TEMPLATE_SENDS, true);
        $walk = function (string $start) use ($paths): array {
            $seen = [];
            $queue = [$start];
            while (($id = array_shift($queue)) !== null) {
                foreach ($paths[$id] ?? [] as $to) {
                    if (! isset($seen[$to])) {
                        $seen[$to] = count($seen) + 1;
                        $queue[] = $to;
                    }
                }
            }

            return $seen;
        };
        $order = $walk(NodeTypes::TRIGGER);
        $messages = $next = [];
        foreach (array_keys($order) as $id) {
            if ($sends((string) $id)) {
                $messages[(string) $id] = count($messages) + 1;
            }
        }
        foreach (array_keys($order) as $id) {
            foreach (array_keys($walk((string) $id)) as $to) {
                if (isset($messages[$to])) {
                    $next[(string) $id] = $messages[$to];
                    break;
                }
            }
        }

        return ['order' => $order, 'messages' => $messages, 'next' => $next];
    }

    /** @param array{order: array<string, int>, messages: array<string, int>, next: array<string, int>} $route */
    private static function stepName(string $id, string $type, array $route): string
    {
        if (in_array($type, NodeTypes::TEMPLATE_SENDS, true)) {
            return (string) __('agency_rollout.step.message', ['n' => $route['messages'][$id] ?? 1, 'channel' => __('agency_rollout.channels.'.NodeTypes::channelOf($type))]);
        }
        $n = $route['next'][$id] ?? null;
        $kind = match (true) {
            $type === NodeTypes::COUPON => $n === null ? 'coupon' : 'coupon_of',
            in_array($type, NodeTypes::WAITS, true) => $n === null ? 'wait' : 'wait_before',
            $type === NodeTypes::CONDITION => $n === null ? 'question' : 'question_before',
            default => 'other',
        };

        return (string) __('agency_rollout.step.'.$kind, ['n' => $n ?? '', 'name' => self::or('agency_rollout.steps.', $type)]);
    }

    /**
     * Lo que dice un mensaje entero: su asunto y su texto.
     *
     * @param  array<string, mixed>  $parts
     */
    private static function said(string $where, array $parts): ?string
    {
        $library = $parts["message/{$where}/library"] ?? null;
        if (is_string($library)) {
            return (string) __('agency_rollout.from_library', ['name' => (string) (TemplateLibrary::entry($library)['name'] ?? '')]);
        }
        $text = implode("\n", array_filter([$parts["message/{$where}/subject"] ?? null, self::plain($parts["message/{$where}/body"] ?? null)], fn (mixed $v): bool => is_string($v) && $v !== ''));

        return $text === '' ? null : $text;
    }

    /** @param array<string, mixed> $parts */
    private static function channel(string $where, array $parts): ?string
    {
        $channel = $parts["message/{$where}/channel"] ?? NodeTypes::channelOf((string) ($parts['step/'.$where]['type'] ?? ''));

        return is_string($channel) ? self::or('agency_rollout.channels.', $channel) : null;
    }

    /**
     * Un campo de un mensaje. Si uno de los dos es el de la biblioteca sin tocar, el mensaje entero en una sola fila.
     *
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     * @return list<Row>
     */
    private static function field(string $key, array $a, array $b, string $of): array
    {
        [, $where, $field] = explode('/', $key, 3) + ['', '', ''];
        $library = isset($a["message/{$where}/library"]) || isset($b["message/{$where}/library"]);
        if ($library) {
            // Se dice una vez, con la primera de sus partes que cambia.
            $first = array_find(array_map(strval(...), array_keys($a + $b)), fn (string $k): bool => str_starts_with($k, "message/{$where}/") && ($a[$k] ?? null) !== ($b[$k] ?? null));

            return $first === $key ? [self::row("message/{$where}", 'message', self::said($where, $a), self::said($where, $b), __('agency_rollout.field.library', ['of' => $of]), change: 'changed')] : [];
        }
        if ($field === 'channel' && ! isset($a[$key], $b[$key])) {
            return [];
        }
        $value = fn (array $parts): ?string => match ($field) {
            'body' => self::plain($parts[$key] ?? null),
            'buttons' => implode("\n", array_filter(array_map(fn (mixed $x): string => trim(((string) ($x['text'] ?? '')).(is_string($x['value'] ?? $x['url'] ?? null) ? ' → '.($x['value'] ?? $x['url']) : '')), (array) ($parts[$key] ?? [])))) ?: null,
            'category' => isset($parts[$key]) ? self::or('agency_rollout.values.', (string) $parts[$key]) : null,
            'channel' => isset($parts[$key]) ? self::or('agency_rollout.channels.', (string) $parts[$key]) : null,
            default => self::plain($parts[$key] ?? null),
        };

        return [self::row($key, 'message', $value($a), $value($b), __('agency_rollout.field.'.$field, ['of' => $of]))];
    }

    /**
     * Un mensaje suelto o una campaña.
     *
     * @param  list<string>  $keys
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     * @return list<Row>
     */
    private static function messages(array $keys, array $a, array $b): array
    {
        $out = [];
        foreach ($keys as $key) {
            [$what, $rest] = explode('/', $key, 2) + ['', ''];
            if ($what === 'message') {
                $where = explode('/', $rest)[0];
                $of = str_starts_with($where, 'version-') ? (string) __('agency_rollout.field.of_version', ['key' => mb_strtoupper(substr($where, 8))]) : '';
                foreach (self::field($key, $a, $b, $of) as $row) {
                    $out[] = [100, $row];
                }
            } elseif ($what === 'version') {
                $version = explode('/', $rest)[0];
                $out['v'.$version] = [200, $version === 'test' ? self::row($key, 'test', null, null, __('agency_rollout.what.test'), 'none', change: 'changed')
                    : self::row($key, 'version', $a[$key] ?? null, $b[$key] ?? null, __('agency_rollout.version', ['key' => mb_strtoupper($version)]), 'none')];
            } else {
                $text = $rest === 'mode' ? fn (mixed $v): ?string => is_string($v) ? self::or('agency_rollout.values.', $v === 'contact_timezone' ? 'timezone' : $v) : null
                    : ($rest === 'channel' ? fn (mixed $v): ?string => is_string($v) ? self::or('agency_rollout.channels.', $v) : null : null);
                $out[] = [0, self::row($key, 'what', $text === null ? $a[$key] ?? null : $text($a[$key] ?? null), $text === null ? $b[$key] ?? null : $text($b[$key] ?? null),
                    self::or('agency_rollout.what.', $rest), in_array($rest, ['audience', 'pace'], true) ? 'none' : 'text', change: 'changed')];
            }
        }

        return self::sorted($out);
    }

    /**
     * @param  list<string>  $keys
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     * @return list<Row>
     */
    private static function segment(array $keys, array $a, array $b): array
    {
        $out = [];
        foreach ($keys as $key) {
            $rest = explode('/', $key, 2)[1];
            [$before, $after] = [$a[$key] ?? null, $b[$key] ?? null];
            $out[] = match (true) {
                $key === 'rule/op' => [0, self::row($key, 'what', __('agency_rollout.values.'.($before ?? 'and')), __('agency_rollout.values.'.($after ?? 'and')), __('agency_rollout.what.match'), change: 'changed')],
                $key === 'rule/negate' => [1, self::row($key, 'what', __('agency_rollout.values.'.($before ? 'others' : 'those')), __('agency_rollout.values.'.($after ? 'others' : 'those')), __('agency_rollout.what.negate'), change: 'changed')],
                str_starts_with($key, 'rule/') => [10, self::row($key, 'rule', self::plainRefs($before), self::plainRefs($after), __('agency_rollout.what.rule'), 'rule')],
                default => [90, self::row($key, 'what', $before, $after, self::or('agency_rollout.what.', $rest))],
            };
        }

        return self::sorted($out);
    }

    /**
     * @param  list<string>  $keys
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     * @param  array<string, mixed>  $from
     * @param  array<string, mixed>  $to
     * @return list<Row>
     */
    private static function widget(array $keys, array $a, array $b, array $from, array $to): array
    {
        $out = [];
        $kind = (string) ($to['item']['kind'] ?? $from['item']['kind'] ?? '');
        foreach ($keys as $key) {
            [$what, $rest] = explode('/', $key, 2) + ['', ''];
            [$before, $after] = [$a[$key] ?? null, $b[$key] ?? null];
            if ($key === 'when/priority') {
                $out[] = [600, self::row($key, 'what', null, null, __('agency_rollout.priority'), 'none', change: 'changed')];
            } elseif ($what === 'when') {
                $out['when'] = [0, ['kind' => $kind] + self::row('when', 'when', self::named($from['item']['targeting'] ?? null, $from), self::named($to['item']['targeting'] ?? null, $to), __('agency_rollout.what.when'), 'targeting', change: 'changed')];
            } elseif ($what === 'text') {
                $out[] = [100, self::row($key, 'text', self::plain($before), self::plain($after), self::or('agency_rollout.text.', $rest), change: 'changed')];
            } elseif ($what === 'question' || $what === 'result') {
                $row = (array) ($after ?? $before);
                $name = (string) ($row['title'] ?? $row['text'] ?? $row['label'] ?? $row['question'] ?? $rest);
                $out[] = [$what === 'question' ? 200 : 210, self::row($key, $what, self::plain($before), self::plain($after), __('agency_rollout.'.$what, ['name' => mb_strimwidth($name, 0, 60, '…')]))];
            } elseif ($what === 'version') {
                $version = explode('/', $rest)[0];
                $gone = ! isset($b["version/{$version}/weight"]) && array_filter(array_keys($b), fn (int|string $k): bool => str_starts_with((string) $k, "version/{$version}/")) === [];
                $new = array_filter(array_keys($a), fn (int|string $k): bool => str_starts_with((string) $k, "version/{$version}/")) === [];
                $out['v'.$version] = [300, self::row("version/{$version}", 'version', null, null, __('agency_rollout.version', ['key' => mb_strtoupper($version)]), 'none', change: $gone ? 'removed' : ($new ? 'added' : 'changed'))];
            } else {
                // El diseño, el permiso y el cupón van cada uno en una línea.
                $out[$what] = [400, self::row($what, $what, null, null, self::or('agency_rollout.what.', $what), 'none', change: 'changed')];
            }
        }

        return self::sorted($out);
    }

    /**
     * @param  list<string>  $keys
     * @param  array<string, mixed>  $from
     * @param  array<string, mixed>  $to
     * @return list<Row>
     */
    private static function agent(array $keys, array $from, array $to): array
    {
        $out = [];
        $by = fn (array $bundle, string $kind): array => array_column(array_filter((array) match ($kind) {
            'section' => $bundle['item']['settings']['instruction_sections'] ?? [],
            'procedure' => $bundle['item']['procedures'] ?? [],
            default => $bundle['item']['agents'] ?? [],
        }, 'is_array'), null, 'key');
        $names = [AgentProfile::MAIN => (string) __('agents.main')] + array_map(fn (array $x): string => (string) ($x['name'] ?? ''), $by($to, 'agent') + $by($from, 'agent'));
        $text = fn (string $kind, ?array $x): ?string => $x === null ? null : match ($kind) {
            'section' => (string) ($x['body'] ?? ''),
            'procedure' => AgentConfig::procedureText($x),
            default => AgentConfig::agentText($x, $names),
        };
        foreach ($keys as $key) {
            [$what, $rest] = explode('/', $key, 2) + ['', ''];
            if ($key === 'set/routing') {
                $rules = fn (array $bundle): ?string => implode("\n", array_map(fn (array $r): string => AgentRouting::describe($r, $names), AgentRouting::normalize($bundle['item']['routing'] ?? []))) ?: null;
                $out[] = [500, self::row($key, 'what', $rules($from), $rules($to), __('agency_rollout.what.routing'), change: 'changed')];
            } elseif ($what === 'set') {
                [$field, $part] = explode('.', $rest, 2) + ['', null];
                $side = fn (array $bundle): mixed => $part === null ? ($bundle['item']['settings'][$field] ?? null) : [$part => $bundle['item']['settings'][$field][$part] ?? null];
                $name = $part !== null && trans()->has($exact = "agency_rollout.setting.{$field}_{$part}") ? (string) __($exact) : self::or('agency_rollout.setting.', $field, 'agency_rollout.what.other');
                $id = $name.'|set';
                if (isset($out[$id]) && $part !== null) { // «lo que puede hacer» cambia en tres cosas: una fila
                    $out[$id][1]['before'] += (array) $side($from);
                    $out[$id][1]['after'] += (array) $side($to);
                    $out[$id][1]['fields'][] = $part;

                    continue;
                }
                $out[$id] = [$field === 'personality' || $field === 'persona_name' ? 0 : 50, ['kind' => $field, 'fields' => $part === null ? [] : [$part]] + self::row($key, 'setting', $side($from), $side($to), $name, $part === null && ! is_array($side($to)) ? 'text' : 'setting', change: 'changed')];
            } elseif (in_array($what, ['section', 'procedure', 'agent'], true)) {
                $id = explode('/', $rest)[0];
                [$before, $after] = [$by($from, $what)[$id] ?? null, $by($to, $what)[$id] ?? null];
                $name = (string) (($after ?? $before)[$what === 'section' ? 'title' : 'name'] ?? '');
                $out[$what.$id] = [['section' => 100, 'procedure' => 200, 'agent' => 400][$what], self::row("{$what}/{$id}", $what, $text($what, $before), $text($what, $after), __('agency_rollout.'.$what, ['name' => $name]))];
            } elseif ($what === 'faq' || $what === 'note') {
                $source = fn (array $bundle): ?array => array_find((array) ($bundle['item']['knowledge'] ?? []), fn (mixed $k): bool => is_array($k) && PieceParts::knowledgeKey($k) === $key);
                [$before, $after] = [$source($from), $source($to)];
                $name = (string) (($after ?? $before)[$what === 'faq' ? 'question' : 'title'] ?? '');
                $out[] = [300, self::row($key, $what, $before['body'] ?? null, $after['body'] ?? null, __('agency_rollout.'.$what, ['name' => mb_strimwidth($name, 0, 90, '…')]))];
            }
        }

        return self::sorted($out);
    }

    /**
     * @param  'added'|'changed'|'removed'|null  $change
     * @return Row
     */
    private static function row(string $key, string $group, mixed $before, mixed $after, mixed $what, string $show = 'text', ?string $change = null): array
    {
        if ($show === 'text') {
            [$before, $after] = [self::plain($before), self::plain($after)];
        }

        return ['key' => $key, 'group' => $group, 'change' => $change ?? ($before === null ? 'added' : ($after === null ? 'removed' : 'changed')), 'text' => (string) $what, 'show' => $show, 'before' => $before, 'after' => $after];
    }

    /** Un valor cualquiera como texto: sin claves, sin etiquetas. */
    private static function plain(mixed $value): ?string
    {
        if (is_bool($value)) {
            return (string) __('agency_rollout.values.'.($value ? 'yes' : 'no'));
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $v) {
                if (is_string($key) && (in_array($key, ['key', 'id', 'type', 'url', 'image_url', 'template_id', 'form'], true) || is_bool($v) || is_numeric($v))) {
                    continue; // lo que no es un texto para una persona
                }
                $out[] = self::plain($v);
            }

            return implode("\n", array_filter($out, fn (?string $v): bool => $v !== null && $v !== '')) ?: null;
        }
        if (! is_scalar($value)) {
            return null;
        }
        $text = trim((string) $value);
        if (preg_match('/<(?:html|mjml|body|table|div|p|mj-)\b/i', $text) === 1) {
            $text = HtmlToText::convert($text);
        }

        return $text === '' ? null : (mb_strlen($text) > self::LONG ? mb_substr($text, 0, self::LONG).'…' : $text);
    }

    /**
     * Las referencias del paquete por el nombre de lo que son.
     *
     * @param  array<string, mixed>  $bundle
     */
    private static function named(mixed $value, array $bundle): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (isset($value['$ref'], $value['key'])) {
            return (string) ($bundle[$value['$ref'] === 'segment' ? 'segments' : 'templates'][$value['key']]['name'] ?? '');
        }

        return array_map(fn (mixed $v): mixed => self::named($v, $bundle), $value);
    }

    /** Una condición ya comparada: el grupo al que apunta, por su nombre. */
    private static function plainRefs(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (isset($value['$segment'])) {
            return is_string($value['$segment']) ? (string) preg_replace('/^(?:system|list):/', '', $value['$segment']) : (string) __('agency_rollout.what.other');
        }

        return array_map(self::plainRefs(...), $value);
    }

    /** Un texto por su clave o el de lo que no se conoce. */
    private static function or(string $group, string $key, ?string $other = null): string
    {
        return (string) __(trans()->has($group.$key) ? $group.$key : ($other ?? $group.'other'));
    }

    /**
     * @param  array<array-key, array{0: int, 1: Row}>  $rows
     * @return list<Row>
     */
    private static function sorted(array $rows): array
    {
        $rows = array_values($rows);
        usort($rows, fn (array $x, array $y): int => $x[0] <=> $y[0]);

        return array_column($rows, 1);
    }
}
