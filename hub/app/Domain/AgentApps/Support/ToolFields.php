<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Support;

use App\Domain\AgentApps\Exceptions\FieldProblem;
use Illuminate\Support\Str;
use stdClass;

/**
 * Lo que pide una herramienta de otra app, ya en nuestra forma (0.90.0, docs/diseno/conexiones-abiertas.md §4). `ToolSchemaReader` lo saca de su
 * esquema, que es ajeno; de aquí sale todo lo demás: lo que ve la IA (`schema`), los datos revisados (`values`), lo que se le manda a la app
 * (`wire`), qué va también en un encabezado (`mirror`) y cómo se le cuenta a una persona (`lines`).
 *
 * Un dato: `key`, su nombre en la app · `name`, cómo se llama para la IA si el de la app no sirve · `label` · `type` (`TYPES`) · `required` ·
 * `nullable`, si obligatorio admite vacío · `description` · `options` · `fields`, los de adentro de un `object` · `item`, cada uno de una `list` ·
 * `value`, el valor fijo de un `const` (no se pregunta: se manda) · `header`.
 *
 * @phpstan-type Field array{key: string, label: string, type: string, required: bool, name?: string, nullable?: bool, description?: string,
 *     options?: list<bool|float|int|string>, fields?: list<array<string, mixed>>, item?: array<string, mixed>, value?: bool|float|int|string, header?: string}
 */
final class ToolFields
{
    /** Cuántos datos se ofrecen de una herramienta, contando los de adentro: cada uno le cuesta a cada respuesta del agente. */
    public const MAX = 25;

    /** `map`: pares de nombre y valor, cuando la app acepta los nombres que uno quiera (las columnas de una tabla suya). */
    public const TYPES = ['string', 'number', 'integer', 'boolean', 'date', 'datetime', 'enum', 'object', 'map', 'list', 'const'];

    private const STRING_MAX = 4000;

    private const ITEMS_MAX = 50;

    private const LINES_MAX = 10;

    /**
     * Lo que se le ofrece a la IA. Va sin modo estricto (`Runners\LooseSchema`): los opcionales no se piden en `required`, y si los deja vacíos no
     * se mandan. Lo que la app dice de cada dato va marcado como suyo.
     *
     * @param  list<array<string, mixed>>  $fields
     * @return array<string, mixed>
     */
    public static function schema(array $fields): array
    {
        $properties = $required = [];
        foreach ($fields as $f) {
            if ($f['type'] === 'const') {
                continue;
            }
            $name = $f['name'] ?? $f['key'];
            $properties[$name] = self::property($f);
            if ($f['required'] && ! ($f['nullable'] ?? false)) {
                $required[] = $name;
            }
        }

        return ['type' => 'object', 'properties' => (object) $properties, 'required' => $required, 'additionalProperties' => false];
    }

    /**
     * @param  array<string, mixed>  $f
     * @return array<string, mixed>
     */
    private static function property(array $f): array
    {
        $text = array_filter([
            ($f['label'] ?? '') !== '' && $f['label'] !== ($f['key'] ?? '') ? $f['label'] : null,
            match ($f['type']) {
                'date' => 'AAAA-MM-DD', 'datetime' => 'fecha y hora, AAAA-MM-DDTHH:MM:SS', 'map' => 'un nombre y su valor por cada dato', default => null,
            },
            ($f['description'] ?? '') !== '' ? 'La app dice: '.$f['description'] : null,
        ]);
        $shape = match ($f['type']) {
            'number', 'integer', 'boolean' => ['type' => $f['type']],
            'enum' => self::options($f['options']),
            'object' => self::schema($f['fields']),
            'list' => ['type' => 'array', 'items' => self::property($f['item'] + ['label' => ''])],
            // Un objeto sin campos declarados no lo aceptan todos los proveedores de IA: los pares, sí.
            'map' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'value' => ['type' => ['string', 'number', 'boolean']]],
                'required' => ['name', 'value'], 'additionalProperties' => false]],
            default => ['type' => 'string'],
        };

        return $shape + ($text !== [] ? ['description' => implode('. ', $text)] : []);
    }

    /**
     * @param  list<bool|float|int|string>  $options
     * @return array<string, mixed>
     */
    private static function options(array $options): array
    {
        $types = array_unique(array_map(fn ($o): string => match (true) {
            is_string($o) => 'string', is_int($o) => 'integer', is_float($o) => 'number', default => 'boolean',
        }, $options));

        return count($types) === 1 ? ['type' => reset($types), 'enum' => $options] : ['type' => 'string', 'enum' => array_map(self::text(...), $options)];
    }

    /**
     * Los datos que dio la IA, revisados y con el nombre que tienen en la app. Lo vacío no queda.
     *
     * @param  list<array<string, mixed>>  $fields
     * @param  array<array-key, mixed>  $input
     * @return array{0: array<string, mixed>, 1: array{field: string, message: string, missing: bool}|null}
     */
    public static function values(array $fields, array $input): array
    {
        try {
            return [self::read($fields, $input, ''), null];
        } catch (FieldProblem $e) {
            return [[], ['field' => $e->field, 'missing' => $e->missing,
                'message' => $e->missing ? __('Falta «:label».', ['label' => $e->label]) : __('«:label» no tiene un valor válido.', ['label' => $e->label])]];
        }
    }

    /**
     * @param  list<array<string, mixed>>  $fields
     * @param  array<array-key, mixed>  $input
     * @return array<string, mixed>
     */
    private static function read(array $fields, array $input, string $within): array
    {
        $out = [];
        foreach ($fields as $f) {
            if ($f['type'] === 'const') {
                continue;
            }
            $label = ($within !== '' ? $within.' → ' : '').$f['label'];
            $value = self::one($f, $input[$f['name'] ?? $f['key']] ?? $input[$f['key']] ?? null, $label);
            if ($value !== null) {
                $out[$f['key']] = $value;
            } elseif ($f['required'] && ! ($f['nullable'] ?? false)) {
                throw new FieldProblem($f['key'], $label, true);
            }
        }

        return $out;
    }

    /** @param  array<string, mixed>  $f */
    private static function one(array $f, mixed $raw, string $label): mixed
    {
        if ($raw instanceof stdClass) {
            $raw = (array) $raw;
        }
        if ($raw === null || $raw === [] || (is_string($raw) && trim($raw) === '')) {
            return null;
        }
        if (is_string($raw) && in_array($f['type'], ['object', 'map', 'list'], true)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : $raw;
        }
        $value = match ($f['type']) {
            'object' => is_array($raw) ? self::read($f['fields'], $raw, $label) : false,
            'map' => is_array($raw) ? self::pairs($raw) : false,
            'list' => self::items($f['item'], $raw, $label),
            'integer' => is_numeric($raw) && floor((float) $raw) === (float) $raw && abs((float) $raw) < 1e15 ? (int) $raw : false,
            'number' => is_int($raw) || is_float($raw) ? $raw : (is_string($raw) && is_numeric(trim($raw)) ? trim($raw) + 0 : false),
            'boolean' => self::yesNo($raw),
            'date' => is_string($raw) && self::isDate(trim($raw)) ? trim($raw) : false,
            'datetime' => is_string($raw) && preg_match('/^(\d{4}-\d{2}-\d{2})(?:[T ](\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?)(Z|[+-]\d{2}:?\d{2})?)?$/', trim($raw), $m) === 1 && self::isDate($m[1])
                ? str_replace(' ', 'T', trim($raw)) : false,
            'enum' => self::option($f['options'], $raw),
            default => is_scalar($raw) ? mb_substr(trim(self::text($raw)), 0, self::STRING_MAX) : false,
        };
        // Un sí o no se devuelve como 1 o 0 hasta aquí: `false` es «no vale».
        if ($value === false) {
            throw new FieldProblem($f['key'] ?? '', $label, false);
        }

        return $f['type'] === 'boolean' ? $value === 1 : ($value === [] ? null : $value);
    }

    private static function yesNo(mixed $raw): int|false
    {
        $said = is_scalar($raw) ? mb_strtolower(trim(self::text($raw))) : '';

        return in_array($said, ['true', '1', 'si', 'sí', 'yes'], true) ? 1 : (in_array($said, ['false', '0', 'no'], true) ? 0 : false);
    }

    private static function isDate(string $text): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $text, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /** @param  list<bool|float|int|string>  $options */
    private static function option(array $options, mixed $raw): mixed
    {
        if (! is_scalar($raw)) {
            return false;
        }
        $said = trim(self::text($raw));
        foreach ([fn (string $t): string => $t, fn (string $t): string => mb_strtolower(Str::ascii($t))] as $form) {
            foreach ($options as $option) {
                if ($form(self::text($option)) === $form($said)) {
                    // «No» como opción no se puede confundir con «no vale».
                    return is_bool($option) ? self::text($option) : $option;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return list<mixed>|false
     */
    private static function items(array $item, mixed $raw, string $label): array|false
    {
        $list = is_array($raw) && array_is_list($raw) ? $raw : [$raw];
        if (count($list) > self::ITEMS_MAX) {
            return false;
        }

        return array_values(array_filter(array_map(fn (mixed $one): mixed => self::one($item, $one, $label), $list), fn (mixed $v): bool => $v !== null));
    }

    /**
     * @param  array<array-key, mixed>  $raw
     * @return array<string, mixed>|false
     */
    private static function pairs(array $raw): array|false
    {
        $out = [];
        foreach ($raw as $name => $value) {
            if (is_array($value) && isset($value['name']) && is_scalar($value['name']) && array_key_exists('value', $value)) {
                [$name, $value] = [self::text($value['name']), $value['value']];
            }
            if (is_int($name) || ! (is_scalar($value) || is_array($value) || $value === null)) {
                return false;
            }
            if ($value !== null && $value !== '') {
                $out[mb_substr($name, 0, 200)] = is_string($value) ? mb_substr($value, 0, self::STRING_MAX) : $value;
            }
        }

        return count($out) > self::ITEMS_MAX ? false : $out;
    }

    /**
     * Lo que se le manda a la app: con sus valores fijos, sin los opcionales vacíos y con `{}` donde un arreglo vacío de PHP diría `[]`.
     *
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public static function wire(array $fields, array $values): array
    {
        $out = [];
        foreach ($fields as $f) {
            if ($f['type'] === 'const') {
                $out[$f['key']] = $f['value'];
            } elseif (array_key_exists($f['key'], $values)) {
                $out[$f['key']] = self::wired($f, $values[$f['key']]);
            } elseif ($f['required']) {
                $out[$f['key']] = null; // la app lo pide, pero admite vacío
            }
        }

        return $out;
    }

    /** @param  array<string, mixed>  $f */
    private static function wired(array $f, mixed $value): mixed
    {
        return match (true) {
            $f['type'] === 'object' && is_array($value) => ($inside = self::wire($f['fields'], $value)) === [] ? new stdClass : $inside,
            $f['type'] === 'map' && is_array($value) => (object) $value,
            $f['type'] === 'list' && is_array($value) => array_map(fn (mixed $one): mixed => self::wired($f['item'], $one), array_values($value)),
            $f['type'] === 'enum' && in_array($value, ['true', 'false'], true) && in_array($value === 'true', $f['options'], true) => $value === 'true',
            default => $value,
        };
    }

    /**
     * Los datos que la app pide que vayan también en un encabezado (`x-mcp-header`), con la forma de su esquema.
     *
     * @param  list<array<string, mixed>>  $fields
     * @return array<string, mixed>
     */
    public static function mirror(array $fields): array
    {
        $out = [];
        foreach ($fields as $f) {
            $inside = $f['type'] === 'object' ? self::mirror($f['fields']) : [];
            if (isset($f['header']) || $inside !== []) {
                $out[$f['key']] = (isset($f['header']) ? ['type' => in_array($f['type'], ['number', 'integer', 'boolean'], true) ? $f['type'] : 'string', 'x-mcp-header' => $f['header']] : []) + $inside;
            }
        }

        return $out === [] ? [] : ['properties' => $out];
    }

    /**
     * Los datos en palabras, para que una persona los confirme.
     *
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, mixed>  $values
     * @param  array<string, string>  $labels  cómo los llamó el negocio
     * @return list<string> «Correo: ana@ejemplo.com»
     */
    public static function lines(array $fields, array $values, array $labels = []): array
    {
        $out = [];
        foreach ($fields as $f) {
            if (array_key_exists($f['key'], $values)) {
                $out[] = ($labels[$f['key']] ?? $f['label']).': '.Str::limit(self::told($f, $values[$f['key']]), 160, '…');
            }
        }
        $more = count($out) - self::LINES_MAX;

        return $more > 0 ? [...array_slice($out, 0, self::LINES_MAX), trans_choice('{1}y :count dato más|[2,*]y :count datos más', $more, ['count' => $more])] : $out;
    }

    /** @param  array<string, mixed>  $f */
    private static function told(array $f, mixed $value): string
    {
        if (! is_array($value)) {
            return is_bool($value) ? ($value ? __('sí') : __('no')) : preg_replace('/\s+/u', ' ', self::text($value)) ?? '';
        }

        return implode(', ', match ($f['type']) {
            'object' => self::lines($f['fields'], $value),
            'list' => array_map(fn (mixed $one): string => self::told($f['item'], $one), array_values($value)),
            default => array_map(fn (string|int $k, mixed $v): string => $k.': '.(is_array($v) ? (string) json_encode($v, JSON_UNESCAPED_UNICODE) : self::told(['type' => 'string'], $v)), array_keys($value), $value),
        });
    }

    private static function text(mixed $value): string
    {
        return is_bool($value) ? ($value ? 'true' : 'false') : (is_scalar($value) ? (string) $value : '');
    }
}
