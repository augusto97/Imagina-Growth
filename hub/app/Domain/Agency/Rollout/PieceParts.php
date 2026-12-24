<?php

declare(strict_types=1);

namespace App\Domain\Agency\Rollout;

use App\Domain\Agency\Portable\AgentTravel;
use App\Domain\Agency\Portable\PortableExporter;
use App\Domain\Flows\Graph\NodeTypes;
use App\Domain\Knowledge\Support\KnowledgeText;

/**
 * Una pieza partida en lo que una persona reconoce (0.94.0, docs/diseno/para-la-agencia.md §2): el saludo, un paso, el asunto de un mensaje, una
 * pregunta frecuente… Así se sabe qué cambió la agencia y qué cambió el cliente, y se suma lo uno a lo otro sin pisarse.
 *
 * Sale del paquete portable ({@see PortableExporter}), que ya no lleva lo propio de cada negocio. No cuenta lo que
 * cambia solo o no importa: el nombre de la pieza (cada cliente le pone el suyo), el grupo de control (lo decide cada negocio y vale al
 * momento), los IDs, dónde está dibujado un paso, el orden de los pasos en la lista y si algo quedó vacío o sin guardar.
 *
 * Las claves: `what/…` lo general · `start/…` cuándo empieza · `step/<paso>` · `path/<paso>|<rama>` a dónde sigue · `message/<dónde>/<campo>` ·
 * `rule/…` una condición · `when/…`, `look/…`, `text/…`, `coupon/…`, `question/…` de un popup · `set/…`, `section/…`, `procedure/…`, `agent/…`,
 * `faq/…` y `note/…` del agente.
 */
final class PieceParts
{
    /** Un mensaje suelto (una plantilla o el de una campaña). */
    public const ALONE = '-';

    /**
     * @param  array<string, mixed>  $bundle
     * @return array<string, mixed> parte => su valor
     */
    public static function of(array $bundle): array
    {
        $item = (array) ($bundle['item'] ?? []);
        $parts = match ($bundle['kind'] ?? null) {
            'flow' => self::flow($item, $bundle),
            'segment' => self::segment($item, $bundle),
            'widget' => self::widget($item, $bundle),
            'template' => self::message(self::ALONE, $item),
            'campaign' => self::campaign($item, $bundle),
            'agent' => self::agent($item),
            default => [],
        };
        $out = [];
        foreach ($parts as $key => $value) {
            $value = self::canon($value);
            if ($value !== null) {
                $out[(string) $key] = $value;
            }
        }
        ksort($out, SORT_STRING);

        return $out;
    }

    /**
     * @param  array<string, mixed>  $bundle
     * @return array<string, string> parte => su huella
     */
    public static function hashes(array $bundle): array
    {
        return array_map(fn (mixed $v): string => substr(sha1((string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), 0, 16), self::of($bundle));
    }

    /**
     * La huella de la pieza: la misma en dos clientes que la tienen igual.
     *
     * @param  array<string, string>  $hashes
     */
    public static function print(array $hashes): string
    {
        ksort($hashes, SORT_STRING);

        return sha1((string) json_encode($hashes));
    }

    /**
     * Un mensaje de la biblioteca viaja por su clave y uno cambiado, por sus textos: entre lo uno y lo otro no hay partes que comparar. Donde
     * alguna versión lo lleva por su clave, el mensaje cuenta entero.
     *
     * @param  array<string, string>  ...$maps  las huellas de varias versiones de la misma pieza
     * @return list<array<string, string>>
     */
    public static function align(array ...$maps): array
    {
        $whole = [];
        foreach ($maps as $map) {
            foreach (array_keys($map) as $key) {
                if (str_starts_with((string) $key, 'message/') && str_ends_with((string) $key, '/library')) {
                    $whole[substr((string) $key, 0, -8)] = true;
                }
            }
        }

        return array_values(array_map(function (array $map) use ($whole): array {
            $out = $messages = [];
            foreach ($map as $key => $hash) {
                $owner = str_starts_with((string) $key, 'message/') ? substr((string) $key, 0, (int) strrpos((string) $key, '/')) : null;
                if ($owner !== null && isset($whole[$owner])) {
                    $messages[$owner][] = $key.'='.$hash;
                } else {
                    $out[$key] = $hash;
                }
            }
            foreach ($messages as $owner => $fields) {
                sort($fields);
                $out[$owner] = substr(sha1(implode("\n", $fields)), 0, 16);
            }

            return $out;
        }, $maps));
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $bundle
     * @return array<string, mixed>
     */
    private static function flow(array $item, array $bundle): array
    {
        $out = [
            'what/description' => $item['description'] ?? null,
            'start/trigger' => self::refs($item['trigger'] ?? null, $bundle),
            'start/goal' => self::refs($item['goal'] ?? null, $bundle),
            'start/reentry' => $item['reentry_policy'] ?? null,
        ];
        $trigger = self::triggerId($bundle);
        foreach ((array) ($item['graph']['nodes'] ?? []) as $node) {
            if (! is_array($node) || ! is_string($node['id'] ?? null)) {
                continue;
            }
            $type = (string) ($node['type'] ?? '');
            $config = (array) ($node['config'] ?? []);
            if (in_array($type, NodeTypes::TEMPLATE_SENDS, true)) {
                $out += self::sent($node['id'], $config['template_id'] ?? null, $config['template_key'] ?? null, $bundle);
                unset($config['template_id'], $config['template_key']);
            }
            if ($type !== NodeTypes::TRIGGER) {
                $out['step/'.$node['id']] = ['type' => $type, 'config' => self::refs($config, $bundle)];
            }
        }
        foreach ((array) ($item['graph']['edges'] ?? []) as $edge) {
            if (is_array($edge) && is_string($edge['from'] ?? null)) {
                $out['path/'.($edge['from'] === $trigger ? NodeTypes::TRIGGER : $edge['from']).'|'.($edge['branch'] ?? '')] = $edge['to'] ?? null;
            }
        }

        return $out;
    }

    /**
     * Cómo se llama en ese paquete el paso donde empieza.
     *
     * @param  array<string, mixed>  $bundle
     */
    public static function triggerId(array $bundle): string
    {
        foreach ((array) ($bundle['item']['graph']['nodes'] ?? []) as $node) {
            if (is_array($node) && ($node['type'] ?? null) === NodeTypes::TRIGGER && is_string($node['id'] ?? null)) {
                return $node['id'];
            }
        }

        return NodeTypes::TRIGGER;
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $bundle
     * @return array<string, mixed>
     */
    private static function segment(array $item, array $bundle): array
    {
        $definition = (array) self::refs($item['definition'] ?? [], $bundle);
        $out = ['what/description' => $item['description'] ?? null, 'what/folder' => $item['folder'] ?? null, 'rule/op' => $definition['op'] ?? null, 'rule/negate' => ($definition['negate'] ?? false) ?: null];
        foreach (self::ruleKeys((array) ($definition['conditions'] ?? [])) as $i => $key) {
            $out['rule/'.$key] = $definition['conditions'][$i];
        }

        return $out;
    }

    /**
     * Cada condición por lo que mira («las compras», «la ciudad»), para que cambiarle el número sea un cambio y no una que se quita y otra que se
     * pone. Dos que miran lo mismo se numeran.
     *
     * @param  array<array-key, mixed>  $conditions
     * @return array<array-key, string>
     */
    public static function ruleKeys(array $conditions): array
    {
        $seen = $out = [];
        foreach ($conditions as $i => $c) {
            $c = is_array($c) ? $c : [];
            $name = isset($c['conditions']) ? 'group' : implode(':', array_filter(array_map(fn (string $k): string => is_scalar($c[$k] ?? null) ? (string) $c[$k] : '', ['type', 'field', 'event', 'action', 'channel', 'purpose', 'scope']), fn (string $v): bool => $v !== ''));
            $seen[$name] = ($seen[$name] ?? 0) + 1;
            $out[$i] = $name.'#'.$seen[$name];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $bundle
     * @return array<string, mixed>
     */
    private static function widget(array $item, array $bundle): array
    {
        $item = self::versions((array) self::refs($item, $bundle));
        $out = ['when/priority' => $item['priority'] ?? null];
        foreach (['when' => 'targeting', 'look' => 'design', 'text' => 'content', 'consent' => 'consent_config', 'coupon' => 'coupon_config'] as $prefix => $column) {
            foreach ((array) ($item[$column] ?? []) as $key => $value) {
                $out[$prefix.'/'.$key] = $value;
            }
        }
        foreach ($item['variants'] as $key => $variant) {
            $out["version/{$key}/weight"] = $variant['weight'] ?? null;
            foreach (['look' => 'design', 'text' => 'content'] as $prefix => $column) {
                foreach ((array) ($variant[$column] ?? []) as $field => $value) {
                    $out["version/{$key}/{$prefix}.{$field}"] = $value;
                }
            }
        }
        foreach (['question' => 'questions', 'result' => 'outcomes'] as $prefix => $column) {
            foreach ((array) ($item['quiz'][$column] ?? []) as $i => $row) {
                $out[$prefix.'/'.(is_array($row) && is_scalar($row['key'] ?? $row['id'] ?? null) ? ($row['key'] ?? $row['id']) : $i + 1)] = $row;
            }
        }

        return $out;
    }

    /**
     * Un popup con sus versiones aparte: la primera es la de siempre (`design` y `content`) y en `variants`, por su clave, solo las que se
     * prueban contra ella. Guardarlo sin prueba deja una lista con la misma pieza repetida: no es un cambio.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    public static function versions(array $item): array
    {
        $rows = array_values(array_filter((array) ($item['variants'] ?? []), fn (mixed $v): bool => is_array($v) && is_string($v['key'] ?? null)));
        $first = array_shift($rows);
        if ($first !== null) {
            $item['design'] = $first['design'] ?? $item['design'] ?? [];
            $item['content'] = $first['content'] ?? $item['content'] ?? [];
        }
        $item['variants'] = array_column($rows, null, 'key');
        if ($first !== null && $rows !== []) {
            $item['variants'] = [$first['key'] => ['key' => $first['key'], 'weight' => $first['weight'] ?? null]] + $item['variants'];
        }

        return $item;
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $bundle
     * @return array<string, mixed>
     */
    private static function campaign(array $item, array $bundle): array
    {
        $out = [
            'what/channel' => $item['channel'] ?? null,
            'start/audience' => self::refs($item['audience'] ?? null, $bundle),
            'start/mode' => $item['send_mode'] ?? null,
            'start/pace' => $item['pace'] ?? null,
            'version/test' => self::refs($item['ab_config'] ?? null, $bundle),
        ] + self::sent(self::ALONE, $item['template_id'] ?? null, null, $bundle);
        foreach ((array) ($item['variants'] ?? []) as $i => $variant) {
            if (! is_array($variant)) {
                continue;
            }
            $key = is_string($variant['key'] ?? null) ? $variant['key'] : (string) $i;
            $out += self::sent('version-'.$key, $variant['template_id'] ?? null, null, $bundle);
            unset($variant['template_id']);
            $out["version/{$key}/all"] = self::refs($variant, $bundle);
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private static function agent(array $item): array
    {
        $out = ['set/routing' => $item['routing'] ?? null];
        foreach ((array) ($item['settings'] ?? []) as $field => $value) {
            if (in_array($field, ['instructions', 'routing'], true)) {
                continue; // salen de las secciones y de la lista de arriba
            }
            if ($field === 'instruction_sections') {
                $out += self::rows('section', (array) $value);
            } elseif (is_array(AgentTravel::SETTINGS[$field] ?? null)) {
                foreach ((array) $value as $part => $v) {
                    $out["set/{$field}.{$part}"] = $v;
                }
            } else {
                $out['set/'.$field] = $value;
            }
        }
        $out += self::rows('procedure', (array) ($item['procedures'] ?? []), ['origin', 'template_key']);
        $out += self::rows('agent', (array) ($item['agents'] ?? []));
        foreach ((array) ($item['knowledge'] ?? []) as $k) {
            if (is_array($k)) {
                $out[self::knowledgeKey($k)] = trim((string) ($k['body'] ?? ''));
            }
        }

        return $out;
    }

    /**
     * Una pregunta por lo que pregunta; un texto, por su título.
     *
     * @param  array<array-key, mixed>  $source
     */
    public static function knowledgeKey(array $source): string
    {
        $faq = ($source['kind'] ?? null) === 'faq';

        return ($faq ? 'faq/' : 'note/').substr(sha1(KnowledgeText::normalize((string) ($faq ? ($source['question'] ?? '') : ($source['title'] ?? '')))), 0, 16);
    }

    /**
     * Una lista con claves (secciones, procedimientos, agentes), campo por campo: apagar un procedimiento no pelea con mejorarle los pasos.
     *
     * @param  array<array-key, mixed>  $rows
     * @param  list<string>  $skip
     * @return array<string, mixed>
     */
    private static function rows(string $kind, array $rows, array $skip = []): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! is_scalar($row['key'] ?? null)) {
                continue;
            }
            foreach ($row as $field => $value) {
                if ($field !== 'key' && ! in_array($field, $skip, true)) {
                    $out["{$kind}/{$row['key']}/{$field}"] = $value;
                }
            }
        }

        return $out;
    }

    /**
     * El mensaje que manda un paso: el que trae el paquete o, si el negocio aún no lo instaló, el de la biblioteca por su clave.
     *
     * @param  array<string, mixed>  $bundle
     * @return array<string, mixed>
     */
    private static function sent(string $where, mixed $ref, mixed $key, array $bundle): array
    {
        $template = is_array($ref) && is_string($ref['key'] ?? null) ? ($bundle['templates'][$ref['key']] ?? null) : null;

        return is_array($template) ? self::message($where, $template) : (is_string($key) && $key !== '' ? ["message/{$where}/library" => $key] : []);
    }

    /**
     * @param  array<string, mixed>  $t
     * @return array<string, mixed>
     */
    public static function message(string $where, array $t): array
    {
        if (($t['library'] ?? false) === true) {
            return ["message/{$where}/library" => $t['library_key'] ?? null];
        }
        $html = ($t['body_html'] ?? '') ?: ($t['body_mjml'] ?? '');
        $compose = (array) ($t['wa_compose'] ?? []);

        return array_combine(array_map(fn (string $f): string => "message/{$where}/{$f}", ['channel', 'category', 'subject', 'preheader', 'body', 'footer', 'buttons', 'call', 'long']), [
            $t['channel'] ?? null, $t['category'] ?? null, $t['subject'] ?? null, $t['preheader'] ?? null,
            ($t['channel'] ?? null) === 'email' && is_string($html) && $html !== '' ? preg_replace('/\s+/u', ' ', trim($html)) : ($t['body_text'] ?? null),
            $compose['footer'] ?? null, $compose['buttons'] ?? null, ($compose['call_permission'] ?? false) ?: null, ($t['sms_allow_multipart'] ?? false) ?: null,
        ]);
    }

    /**
     * Las referencias del paquete («s1») por a qué apuntan: en cada paquete llevan otro número.
     *
     * @param  array<string, mixed>  $bundle
     */
    private static function refs(mixed $value, array $bundle, int $depth = 0): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (isset($value['$ref'], $value['key'])) {
            $what = (array) ($bundle[$value['$ref'] === 'segment' ? 'segments' : 'templates'][$value['key']] ?? []);
            if ($value['$ref'] !== 'segment') {
                return ['$message' => self::canon(self::message(self::ALONE, $what))];
            }

            return ['$segment' => match (true) {
                is_string($what['system_key'] ?? null) => 'system:'.$what['system_key'],
                is_array($what['definition'] ?? null) && $depth < 5 => self::canon(self::refs($what['definition'], $bundle, $depth + 1)),
                default => 'list:'.mb_strtolower(trim((string) ($what['name'] ?? ''))),
            }];
        }

        return array_map(fn (mixed $v): mixed => self::refs($v, $bundle, $depth), $value);
    }

    /** El mismo valor escrito siempre igual: sin lo vacío, con las claves en orden y «2.0» como 2. */
    public static function canon(mixed $value): mixed
    {
        if (is_array($value)) {
            $list = array_is_list($value);
            $out = [];
            foreach ($value as $k => $v) {
                $v = self::canon($v);
                if ($v !== null) {
                    $out[$k] = $v;
                }
            }
            if ($out === []) {
                return null;
            }
            if ($list) {
                return array_values($out);
            }
            ksort($out, SORT_STRING);

            return $out;
        }
        if (is_string($value)) {
            $value = trim(str_replace("\r\n", "\n", $value));

            return $value === '' ? null : $value;
        }

        return is_float($value) && floor($value) === $value && abs($value) < 1e15 ? (int) $value : $value;
    }
}
