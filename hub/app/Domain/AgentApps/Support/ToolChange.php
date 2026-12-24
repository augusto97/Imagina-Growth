<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Support;

use Illuminate\Support\Str;

/**
 * Qué cambió de verdad entre la herramienta que una persona prendió y la que la app ofrece ahora (0.90.0, docs/diseno/conexiones-abiertas.md
 * §4.1). Si algo de aquí cambió, se pausa y se avisa con el antes y el después; si no, sigue como estaba.
 *
 * Siempre se compara con **lo que aprobó la persona**, no con la última lista: así, muchos cambios chicos no pasan de a uno.
 *
 * - La pausan: que ya no esté; que pida un dato obligatorio nuevo, o que uno opcional se vuelva obligatorio; que ya no reciba uno que usábamos; que
 *   un dato cambie de tipo o pierda una opción; que antes dijera que solo consulta y ya no, o que ahora diga que cambia algo una que la persona tiene
 *   como que solo consulta; y que diga otra cosa de sí misma o de un dato.
 * - No la pausan: comas, tildes, mayúsculas, espacios ni el orden; un dato opcional nuevo; una opción nueva; que un obligatorio pase a opcional; ni
 *   el título.
 * - «Otra cosa» depende de lo que hace: en una que cambia algo, cualquier palabra distinta; en una que solo consulta, que queden menos de la mitad
 *   de las palabras. Reescribir la ayuda de una búsqueda no la vuelve peligrosa.
 */
final class ToolChange
{
    /**
     * @param  array<string, mixed>  $approved  `ToolCatalog` de cuando se prendió
     * @param  array<string, mixed>|null  $now  null: ya no está
     * @return list<array{what: string, title: string, before: string|null, after: string|null}> vacía: nada que importe
     */
    public static function between(array $approved, ?array $now, bool $changesThings, ?string $newName = null): array
    {
        if ($now === null) {
            return [$newName !== null ? self::row('gone', __('Le cambiaron el nombre'), $approved['name'], $newName) : self::row('gone', __('Ya no está en esa app'), $approved['title'], null)];
        }
        if ($now['why'] !== null) {
            return [self::row('unusable', __('Tu agente ya no la puede usar'), null, ToolCatalog::why($now['why']))];
        }
        $out = [];
        if ($approved['reads'] === true && $now['reads'] !== true) {
            $out[] = self::row('reads', __('Lo que hace'), __('La app decía que solo consulta'), $now['reads'] === false ? __('Ahora dice que también cambia algo') : __('Ya no lo dice'));
        } elseif (! $changesThings && $approved['reads'] === null && $now['reads'] === false) {
            $out[] = self::row('reads', __('Lo que hace'), __('La app no lo decía'), __('Ahora dice que cambia algo'));
        }
        if (self::differ($approved['about'] ?? '', $now['about'] ?? '', $changesThings)) {
            $out[] = self::row('about', __('Lo que la app dice de ella'), $approved['about'], $now['about']);
        }

        return [...$out, ...self::fields($approved['fields'], $now['fields'], $changesThings, '', $now['more'] > 0)];
    }

    /**
     * La que parece ser la misma con otro nombre: la única nueva que dice y pide lo mismo.
     *
     * @param  array<string, mixed>  $approved
     * @param  list<array<string, mixed>>  $tools
     * @param  list<string>  $known  las que ya se conocían
     */
    public static function renamed(array $approved, array $tools, array $known): ?string
    {
        $same = array_values(array_filter($tools, fn (array $t): bool => ! in_array($t['name'], $known, true) && $t['why'] === null
            && self::words($t['about'] ?? '') === self::words($approved['about'] ?? '') && self::fields($approved['fields'], $t['fields'], true, '') === []));

        return count($same) === 1 && (($approved['about'] ?? '') !== '' || $approved['fields'] !== []) ? $same[0]['name'] : null;
    }

    /**
     * @param  list<array<string, mixed>>  $before
     * @param  list<array<string, mixed>>  $after
     * @param  bool  $cut  la app pide más datos de los que leemos: un opcional que no está puede ser uno que ya no cupo
     * @return list<array{what: string, title: string, before: string|null, after: string|null}>
     */
    private static function fields(array $before, array $after, bool $strict, string $within, bool $cut = false): array
    {
        $out = [];
        $now = array_column($after, null, 'key');
        foreach ($before as $f) {
            $label = $within.$f['label'];
            $n = $now[$f['key']] ?? null;
            unset($now[$f['key']]);
            if ($n === null) {
                if ($cut && ! $f['required']) {
                    continue;
                }
                $out[] = self::row('field_gone', $label, __('Lo pedía'), __('Ya no lo recibe'));
            } else {
                array_push($out, ...self::field($f, $n, $strict, $label, $cut));
            }
        }
        foreach ($now as $n) {
            // Uno que no se pregunta (su valor es fijo) lo mandamos nosotros.
            if (self::must($n) && $n['type'] !== 'const') {
                $out[] = self::row('field_new', $within.$n['label'], __('No lo pedía'), __('Ahora es obligatorio'));
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $f
     * @param  array<string, mixed>  $n
     * @return list<array{what: string, title: string, before: string|null, after: string|null}>
     */
    private static function field(array $f, array $n, bool $strict, string $label, bool $cut = false): array
    {
        if ($f['type'] !== $n['type'] || ($f['type'] === 'const' && $f['value'] !== $n['value'])) {
            return [self::row('field_type', $label, self::type($f), self::type($n))];
        }
        $lost = $f['type'] === 'enum' ? array_values(array_udiff($f['options'], $n['options'], fn (mixed $a, mixed $b): int => strcmp((string) json_encode($a), (string) json_encode($b)))) : [];
        $out = $lost !== [] ? [self::row('options', $label, __('Se podía elegir: :options', ['options' => self::list($lost)]), __('Esa opción ya no está'))] : [];
        if (self::must($n) && ! self::must($f)) {
            $out[] = self::row('field_must', $label, __('Era opcional'), __('Ahora es obligatorio'));
        }
        if (self::differ($f['description'] ?? '', $n['description'] ?? '', $strict)) {
            $out[] = self::row('field_about', $label, $f['description'] ?? null, $n['description'] ?? null);
        }

        return match ($f['type']) {
            'object' => [...$out, ...self::fields($f['fields'], $n['fields'], $strict, $label.' → ', $cut)],
            'list' => [...$out, ...self::field($f['item'] + ['key' => '', 'required' => true], $n['item'] + ['key' => '', 'required' => true], $strict, $label, $cut)],
            default => $out,
        };
    }

    /** @return array{what: string, title: string, before: string|null, after: string|null} */
    private static function row(string $what, string $title, ?string $before, ?string $after): array
    {
        return ['what' => $what, 'title' => $title, 'before' => $before, 'after' => $after];
    }

    /** @param  array<string, mixed>  $f */
    private static function must(array $f): bool
    {
        return $f['required'] && ! ($f['nullable'] ?? false);
    }

    /** ¿Dice otra cosa? Las comas, las tildes y las mayúsculas no cuentan. */
    private static function differ(string $before, string $after, bool $strict): bool
    {
        [$a, $b] = [self::words($before), self::words($after)];
        if ($a === $b) {
            return false;
        }
        if ($strict) {
            return true;
        }
        [$a, $b] = [array_unique($a), array_unique($b)];

        // Sin nada que comparar (no decía nada, o ya no dice nada), una que solo consulta sigue igual.
        return $a !== [] && $b !== [] && count(array_intersect($a, $b)) * 2 < max(count($a), count($b));
    }

    /** @return list<string> */
    private static function words(string $text): array
    {
        return array_values(array_filter(preg_split('/[^a-z0-9]+/', mb_strtolower(Str::ascii($text))) ?: [], fn (string $w): bool => $w !== ''));
    }

    /** @param  array<string, mixed>  $f */
    public static function type(array $f): string
    {
        return match ($f['type']) {
            'number', 'integer' => __('Un número'),
            'boolean' => __('Sí o no'),
            'date' => __('Una fecha'),
            'datetime' => __('Una fecha con su hora'),
            'enum' => __('Una opción de la lista'),
            'object', 'map' => __('Varios datos'),
            'list' => __('Una lista'),
            'const' => __('Siempre lo mismo'),
            default => __('Un texto'),
        };
    }

    /** @param  list<mixed>  $options */
    private static function list(array $options): string
    {
        return Str::limit(implode(', ', array_map(fn (mixed $o): string => is_scalar($o) ? (string) $o : '', $options)), 160, '…');
    }
}
