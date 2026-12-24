<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Support;

use App\Domain\AgentApps\Exceptions\UnusableTool;
use App\Domain\Intelligence\Ai\Support\UntrustedText;
use Illuminate\Support\Str;
use Laravel\Mcp\Exceptions\MirroredParameterException;
use Laravel\Mcp\Support\MirroredParameters;

/**
 * Lleva el esquema de una herramienta ajena a nuestros campos (0.90.0, docs/diseno/conexiones-abiertas.md §4). El esquema puede traer cualquier
 * cosa: objetos adentro de objetos, `$ref` que dan la vuelta, `oneOf`, cientos de campos o nada. A la IA nunca le llega ese esquema: le llega el
 * que arma `ToolFields::schema` con lo que sale de aquí, que siempre es del mismo tipo, corto y válido.
 *
 * - Un opcional que no entendemos, o que ya no cabe, se deja por fuera (`more` dice cuántos). Un obligatorio que no entendemos hace que la
 *   herramienta no se pueda usar, con su motivo.
 * - Entre varias formas (`oneOf`, `anyOf`): opciones fijas se juntan en una lista; objetos, en uno solo que pide lo que piden todos; y si se
 *   mezclan, un texto.
 */
final class ToolSchemaReader
{
    private const DEPTH_MAX = 4;

    /** Pasos de lectura: un esquema chico puede desdoblarse en millones con `$ref` que apuntan a otros dos veces. */
    private const STEPS_MAX = 2000;

    private const OPTIONS_MAX = 100;

    private const OPTION_LENGTH = 80;

    private const TEXT_MAX = 140;

    private int $left = ToolFields::MAX;

    private int $more = 0;

    private int $steps = 0;

    /** @param  array<array-key, mixed>  $root */
    private function __construct(private readonly array $root) {}

    /** @return array{fields: list<array<string, mixed>>, more: int, why: string|null} */
    public static function read(mixed $schema): array
    {
        if ($schema === null || $schema === [] || $schema === true) {
            return ['fields' => [], 'more' => 0, 'why' => null];
        }
        try {
            if (! is_array($schema) || array_is_list($schema)) {
                throw new UnusableTool('shape');
            }
            // La especificación pide descartarla si esta parte viene mal hecha.
            MirroredParameters::fromSchema($schema);
            $reader = new self($schema);
            [$root] = $reader->flat($schema, []);
            if (! in_array($root['type'] ?? 'object', ['object', 'null'], true)) {
                throw new UnusableTool('shape');
            }

            return ['fields' => $reader->fields($root, 1, []), 'more' => $reader->more, 'why' => null];
        } catch (UnusableTool $e) {
            return ['fields' => [], 'more' => 0, 'why' => $e->why];
        } catch (MirroredParameterException) {
            return ['fields' => [], 'more' => 0, 'why' => 'shape'];
        }
    }

    /**
     * Los datos de un objeto: primero los obligatorios, después los sencillos y al final los que traen otros adentro, para que lo que no quepa
     * sea lo que menos falta hace.
     *
     * @param  array<array-key, mixed>  $object
     * @param  list<string>  $refs
     * @return list<array<string, mixed>>
     */
    private function fields(array $object, int $depth, array $refs): array
    {
        $properties = is_array($object['properties'] ?? null) ? $object['properties'] : [];
        $required = [];
        foreach (is_array($object['required'] ?? null) ? $object['required'] : [] as $key) {
            if (is_string($key) || is_int($key)) {
                $required[(string) $key] = true;
                $properties[$key] ??= [];
            }
        }
        $turns = [[], [], []];
        foreach ($properties as $key => $schema) {
            $schema = is_array($schema) ? $schema : [];
            $simple = ! isset($schema['properties']) && ! isset($schema['items']) && ! isset($schema['$ref']) && ! in_array($schema['type'] ?? 'string', ['object', 'array'], true);
            $turns[isset($required[(string) $key]) ? 0 : ($simple ? 1 : 2)][(string) $key] = $schema;
        }
        $out = [];
        $names = [];
        foreach ($turns as $turn) {
            foreach ($turn as $key => $schema) {
                $field = $this->field((string) $key, $schema, isset($required[(string) $key]), $depth, $refs);
                if ($field !== null) {
                    $name = self::nameFor((string) $key, $names);
                    $names[$name] = true;
                    $out[] = $field + ($name !== (string) $key ? ['name' => $name] : []);
                }
            }
        }

        return $out;
    }

    /**
     * @param  array<array-key, mixed>  $schema
     * @param  list<string>  $refs
     * @return array<string, mixed>|null null: se deja por fuera
     */
    private function field(string $key, array $schema, bool $required, int $depth, array $refs): ?array
    {
        $before = $this->left;
        try {
            [$schema, $refs] = $this->flat($schema, $refs);
            $nullable = ($schema['~null'] ?? false) === true;
            if (($schema['readOnly'] ?? false) === true) {
                return null;
            }
            if (array_key_exists('const', $schema)) {
                // Un valor fijo no se pregunta: si hace falta, se manda.
                return $required && is_scalar($schema['const']) ? ['key' => $key, 'label' => $key, 'type' => 'const', 'required' => true, 'value' => $schema['const']] : null;
            }
            if ($this->left <= 0) {
                throw new UnusableTool('too_many');
            }
            $this->left--;
            $title = is_string($schema['title'] ?? null) ? $schema['title'] : null;
            $about = is_string($schema['description'] ?? null) ? UntrustedText::line($schema['description'], self::TEXT_MAX) : '';
            $header = $schema[MirroredParameters::ANNOTATION] ?? null;

            return ['key' => $key, 'label' => ToolWords::label($key, $title)] + $this->shape($schema, $depth, $refs) + ['required' => $required]
                + ($nullable ? ['nullable' => true] : []) + ($about !== '' ? ['description' => $about] : []) + (is_string($header) ? ['header' => $header] : []);
        } catch (UnusableTool $e) {
            if ($required && ! ($nullable ?? false)) {
                throw $e;
            }
            $this->left = $before;
            $this->more++;

            return null;
        }
    }

    /**
     * @param  array<array-key, mixed>  $schema  ya aplanado
     * @param  list<string>  $refs
     * @return array<string, mixed>
     */
    private function shape(array $schema, int $depth, array $refs): array
    {
        if (is_array($schema['enum'] ?? null)) {
            $options = array_values(array_unique(array_filter($schema['enum'], fn (mixed $o): bool => is_scalar($o) && self::clean($o)), SORT_REGULAR));
            if ($options !== [] && count($options) <= self::OPTIONS_MAX) {
                return ['type' => 'enum', 'options' => $options];
            }
        }
        $type = $schema['type'] ?? match (true) {
            is_array($schema['properties'] ?? null), isset($schema['additionalProperties']) => 'object',
            isset($schema['items']), isset($schema['prefixItems']) => 'array',
            default => 'string',
        };

        return match ($type) {
            'boolean', 'integer', 'number' => ['type' => $type],
            'array' => $this->many($schema, $depth, $refs),
            'object' => $this->object($schema, $depth, $refs),
            default => ['type' => self::textType($schema)],
        };
    }

    /** Una opción que no cabe o que trae algo escondido no se ofrece. */
    private static function clean(mixed $option): bool
    {
        return ! is_string($option) || (trim($option) !== '' && mb_strlen($option) <= self::OPTION_LENGTH && UntrustedText::safe($option) === $option);
    }

    /** @param  array<array-key, mixed>  $schema */
    private static function textType(array $schema): string
    {
        $format = is_string($schema['format'] ?? null) ? strtolower($schema['format']) : '';
        if (isset($schema['contentEncoding']) || in_array($format, ['binary', 'byte', 'base64', 'data-url'], true)) {
            throw new UnusableTool('files');
        }

        return match ($format) {
            'date' => 'date', 'date-time' => 'datetime', default => 'string',
        };
    }

    /**
     * @param  array<array-key, mixed>  $schema
     * @param  list<string>  $refs
     * @return array<string, mixed>
     */
    private function many(array $schema, int $depth, array $refs): array
    {
        if ($depth >= self::DEPTH_MAX) {
            throw new UnusableTool('shape');
        }
        $items = is_array($schema['items'] ?? null) ? $schema['items'] : (is_array($schema['prefixItems'] ?? null) ? $schema['prefixItems'] : []);
        [$item, $refs] = $this->flat(array_is_list($items) ? (is_array($items[0] ?? null) ? $items[0] : []) : $items, $refs);
        $about = is_string($item['description'] ?? null) ? UntrustedText::line($item['description'], self::TEXT_MAX) : '';

        return ['type' => 'list', 'item' => $this->shape($item, $depth + 1, $refs) + ($about !== '' ? ['description' => $about] : [])];
    }

    /**
     * @param  array<array-key, mixed>  $schema
     * @param  list<string>  $refs
     * @return array<string, mixed>
     */
    private function object(array $schema, int $depth, array $refs): array
    {
        if (! is_array($schema['properties'] ?? null) || $schema['properties'] === []) {
            // Con los nombres que uno quiera, como las columnas de una tabla de esa app.
            $of = is_array($schema['additionalProperties'] ?? null) ? $schema['additionalProperties']['type'] ?? null : null;

            return ['type' => 'map'] + (in_array($of, ['string', 'number', 'integer', 'boolean'], true) ? ['of' => $of] : []);
        }
        if ($depth >= self::DEPTH_MAX) {
            throw new UnusableTool('shape');
        }
        $fields = $this->fields($schema, $depth + 1, $refs);

        return $fields !== [] ? ['type' => 'object', 'fields' => $fields] : throw new UnusableTool('shape');
    }

    /**
     * El mismo esquema sin `$ref`, `allOf`, `anyOf`, `oneOf` ni listas de tipos. `~null`: también acepta vacío.
     *
     * @param  array<array-key, mixed>  $schema
     * @param  list<string>  $refs  las que ya se abrieron para llegar hasta aquí: una que se repite no termina nunca
     * @return array{0: array<array-key, mixed>, 1: list<string>}
     */
    private function flat(array $schema, array $refs): array
    {
        while (is_string($schema['$ref'] ?? null)) {
            $this->step();
            $ref = $schema['$ref'];
            if (in_array($ref, $refs, true)) {
                throw new UnusableTool('shape');
            }
            $refs[] = $ref;
            unset($schema['$ref']);
            $schema += $this->at($ref);
        }
        $this->step();
        foreach (is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [] as $part) {
            if (is_array($part)) {
                [$part, $used] = $this->flat($part, $refs);
                $refs = array_values(array_unique([...$refs, ...$used]));
                $schema = self::both($part, $schema);
            }
        }
        unset($schema['allOf']);
        foreach (['anyOf', 'oneOf'] as $rule) {
            if (is_array($schema[$rule] ?? null)) {
                [$schema, $refs] = $this->either($schema, $schema[$rule], $refs);
            }
            unset($schema[$rule]);
        }
        if (is_array($schema['type'] ?? null)) {
            $types = array_values(array_filter($schema['type'], 'is_string'));
            $schema['~null'] = in_array('null', $types, true) || ($schema['~null'] ?? false);
            $types = array_values(array_diff($types, ['null']));
            $schema['type'] = in_array('string', $types, true) ? 'string' : ($types[0] ?? 'string');
        }
        if (($schema['nullable'] ?? false) === true) {
            $schema['~null'] = true;
        }

        return [$schema, $refs];
    }

    /**
     * @param  array<array-key, mixed>  $base
     * @param  array<array-key, mixed>  $variants
     * @param  list<string>  $refs
     * @return array{0: array<array-key, mixed>, 1: list<string>}
     */
    private function either(array $base, array $variants, array $refs): array
    {
        $kept = $options = [];
        $refsUsed = $refs;
        foreach ($variants as $variant) {
            if (! is_array($variant)) {
                continue;
            }
            try {
                [$variant, $used] = $this->flat($variant, $refs);
            } catch (UnusableTool) {
                continue; // esa no la entendemos: quedan las demás
            }
            if (($variant['type'] ?? null) === 'null' || (array_key_exists('const', $variant) && $variant['const'] === null) || ($variant['enum'] ?? null) === [null]) {
                $base['~null'] = true;

                continue;
            }
            // Una que solo pone reglas («con esto o con aquello») no dice cómo es el dato.
            if (array_intersect_key($variant, ['type' => 1, 'properties' => 1, 'items' => 1, 'enum' => 1, 'const' => 1]) === []) {
                continue;
            }
            $base['~null'] = ($variant['~null'] ?? false) || ($base['~null'] ?? false);
            $kept[] = $variant;
            $refsUsed = array_values(array_unique([...$refsUsed, ...$used]));
            array_push($options, ...(array_key_exists('const', $variant) ? [$variant['const']] : (is_array($variant['enum'] ?? null) ? array_values($variant['enum']) : [])));
        }
        if ($kept === []) {
            return [$base, $refs];
        }
        $isObject = fn (array $v): bool => ($v['type'] ?? null) === 'object' || is_array($v['properties'] ?? null);
        $fixed = array_filter($kept, fn (array $v): bool => array_key_exists('const', $v) || is_array($v['enum'] ?? null));
        if (count($fixed) === count($kept)) {
            return [$base + ['enum' => $options], $refsUsed];
        }
        if (array_filter($kept, $isObject) === $kept) {
            return [$this->merged($base, $kept), $refsUsed];
        }
        $text = array_values(array_filter($kept, fn (array $v): bool => ($v['type'] ?? null) === 'string' && ! isset($v['enum']) && ! array_key_exists('const', $v)));

        return [$base + ($text[0] ?? $kept[0]), $refsUsed];
    }

    /**
     * Varios objetos posibles en uno: con todos sus datos, y obligatorio solo lo que piden todos.
     *
     * @param  array<array-key, mixed>  $base
     * @param  non-empty-list<array<array-key, mixed>>  $variants
     * @return array<array-key, mixed>
     */
    private function merged(array $base, array $variants): array
    {
        $properties = [];
        $required = null;
        foreach ($variants as $variant) {
            foreach (is_array($variant['properties'] ?? null) ? $variant['properties'] : [] as $key => $schema) {
                $schema = is_array($schema) ? $schema : [];
                $before = $properties[$key] ?? null;
                // Lo que distingue una forma de otra («tipo: página» o «tipo: base»): se elige entre las dos.
                $choices = fn (?array $s): array => $s === null ? [] : (array_key_exists('const', $s) ? [$s['const']] : (is_array($s['enum'] ?? null) ? $s['enum'] : []));
                $properties[$key] = $before !== null && $choices($before) !== [] && $choices($schema) !== []
                    ? ['enum' => array_values(array_unique([...$choices($before), ...$choices($schema)], SORT_REGULAR))] + array_diff_key($before, ['const' => 1])
                    : $before ?? $schema;
            }
            $asks = array_filter(is_array($variant['required'] ?? null) ? $variant['required'] : [], 'is_string');
            $required = $required === null ? $asks : array_intersect($required, $asks);
        }

        return self::both(array_diff_key($variants[0], ['properties' => 1, 'required' => 1]) + ['type' => 'object'], $base, ['properties' => $properties, 'required' => array_values($required)]);
    }

    /**
     * Todo a la vez: los datos de todos y obligatorio lo de cualquiera.
     *
     * @param  array<array-key, mixed>  ...$parts
     * @return array<array-key, mixed>
     */
    private static function both(array ...$parts): array
    {
        $out = [];
        foreach ($parts as $part) {
            $properties = (is_array($out['properties'] ?? null) ? $out['properties'] : []) + (is_array($part['properties'] ?? null) ? $part['properties'] : []);
            $required = [...(is_array($out['required'] ?? null) ? $out['required'] : []), ...(is_array($part['required'] ?? null) ? $part['required'] : [])];
            $out = ($properties !== [] ? ['properties' => $properties] : []) + ($required !== [] ? ['required' => array_values(array_unique($required, SORT_REGULAR))] : []) + $part + $out;
        }

        return $out;
    }

    /** @return array<array-key, mixed> */
    private function at(string $ref): array
    {
        if ($ref !== '#' && ! str_starts_with($ref, '#/')) {
            throw new UnusableTool('shape'); // apunta a otro documento: no se descarga
        }
        $node = $this->root;
        foreach ($ref === '#' ? [] : explode('/', substr($ref, 2)) as $step) {
            $node = $node[str_replace(['~1', '~0'], ['/', '~'], rawurldecode($step))] ?? null;
            if (! is_array($node)) {
                throw new UnusableTool('shape');
            }
        }

        return $node;
    }

    private function step(): void
    {
        if (++$this->steps > self::STEPS_MAX) {
            throw new UnusableTool('shape');
        }
    }

    /**
     * Un nombre que acepta cualquier proveedor de IA, sin repetir entre los hermanos.
     *
     * @param  array<string, true>  $taken
     */
    private static function nameFor(string $key, array $taken): string
    {
        $base = preg_match('/^[A-Za-z0-9_-]{1,64}$/', $key) === 1 ? $key : trim(substr((string) preg_replace('/[^A-Za-z0-9_-]+/', '_', Str::ascii($key)), 0, 56), '_');
        $base = preg_match('/^[A-Za-z_]/', $base) === 1 ? $base : rtrim('dato_'.$base, '_');
        for ($n = 1, $name = $base; isset($taken[$name]); $name = $base.'_'.(++$n)) {
        }

        return $name;
    }
}
