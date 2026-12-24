<?php

declare(strict_types=1);

namespace App\Domain\Agency\Rollout;

use App\Domain\Flows\Graph\NodeTypes;

/**
 * Qué entra de una mejora en la pieza de un cliente (0.94.0, docs/diseno/para-la-agencia.md §2), parte por parte ({@see PieceParts}):
 *
 * - `brings` lo que cambió la agencia desde la versión que él recibió.
 * - `mine` lo que cambió él desde que le llegó.
 * - `take` lo que entra: lo de la agencia que él no tocó.
 * - `kept` lo que cambiaron los dos: se queda lo suyo y se dice.
 *
 * «Poner la nueva» toma todo lo distinto. En una automatización, además, el recorrido tiene que seguir entero: un paso que la agencia quita y el
 * cliente cambió se queda con sus caminos, y los pasos nuevos a los que ya no se llega no entran. Si aun así un paso suyo quedara suelto, el
 * recorrido se queda como lo tenía y solo entran los textos y los ajustes de los pasos.
 *
 * @phpstan-type Plan array{take: list<string>, kept: list<string>, mine: list<string>, brings: list<string>}
 */
final class PieceMerge
{
    /**
     * @param  array<string, string>  $received  las huellas de la versión que recibió
     * @param  array<string, string>  $base  las de como quedó al llegar ({@see base})
     * @param  array<string, mixed>  $has  el paquete de lo que tiene hoy
     * @param  array<string, mixed>  $new  el paquete de la versión nueva
     * @return Plan
     */
    public static function plan(array $received, array $base, array $has, array $new, bool $replace = false): array
    {
        [$t0, $b, $c, $t1] = PieceParts::align($received, $base, PieceParts::hashes($has), PieceParts::hashes($new));
        $mine = self::changed($b, $c);
        $brings = self::changed($t0, $t1);
        $open = self::changed($c, $t1);
        if ($replace) {
            return ['take' => $open, 'kept' => [], 'mine' => $mine, 'brings' => $brings];
        }
        $wanted = array_values(array_intersect($brings, $open));
        $plan = ['take' => array_values(array_diff($wanted, $mine)), 'kept' => array_values(array_intersect($wanted, $mine)), 'mine' => $mine, 'brings' => $brings];

        return ($has['kind'] ?? null) === 'flow' ? self::whole($plan, $has, $new) : $plan;
    }

    /**
     * Como quedó al llegar: la versión que recibió con lo que ese día quedó distinto.
     *
     * @param  array<string, string>  $version
     * @param  array<string, string|null>|null  $delta
     * @return array<string, string>
     */
    public static function base(array $version, ?array $delta): array
    {
        return array_filter(($delta ?? []) + $version, fn (?string $hash): bool => $hash !== null);
    }

    /**
     * Lo que quedó distinto de esa versión, para guardarlo.
     *
     * @param  array<string, string>  $version
     * @param  array<string, string>  $base
     * @return array<string, string|null>
     */
    public static function delta(array $version, array $base): array
    {
        $out = [];
        foreach ($base as $key => $hash) {
            if (($version[$key] ?? null) !== $hash) {
                $out[$key] = $hash;
            }
        }

        return $out + array_fill_keys(array_keys(array_diff_key($version, $base)), null);
    }

    /**
     * Contra qué comparar la próxima vez. Lo que tomó, como quedó; lo que cambió él sigue siendo un cambio suyo: contra lo que había, o contra
     * lo nuevo si la agencia también lo cambió.
     *
     * @param  array<string, string>  $received
     * @param  array<string, string>  $base
     * @param  array<string, string>  $version  las huellas de la versión nueva
     * @param  array<string, string>  $now  las de como quedó
     * @param  list<string>  $mine  lo suyo que se quedó
     * @return array<string, string>
     */
    public static function rebase(array $received, array $base, array $version, array $now, array $mine): array
    {
        [$t0, , , $t1] = PieceParts::align($received, $base, $now, $version);
        $out = [];
        $covers = fn (string $part, string $key): bool => $part === $key || (str_starts_with($part, 'message/') && substr_count($part, '/') === 1 && str_starts_with($key, $part.'/'));
        $from = [];
        foreach ($mine as $part) {
            $from[$part] = ($t0[$part] ?? null) === ($t1[$part] ?? null) ? $base : $version;
        }
        foreach (array_unique([...array_keys($now), ...array_keys($base), ...array_keys($version)]) as $key) {
            $key = (string) $key;
            $source = $now;
            foreach ($from as $part => $map) {
                if ($covers((string) $part, $key)) {
                    $source = $map;
                    break;
                }
            }
            if (isset($source[$key])) {
                $out[$key] = $source[$key];
            }
        }

        return $out;
    }

    /**
     * @param  array<string, string>  $from
     * @param  array<string, string>  $to
     * @return list<string>
     */
    public static function changed(array $from, array $to): array
    {
        $keys = array_map(strval(...), array_keys($from + $to));

        return array_values(array_filter($keys, fn (string $key): bool => ($from[$key] ?? null) !== ($to[$key] ?? null)));
    }

    /**
     * El recorrido entero después de sumar.
     *
     * @param  Plan  $plan
     * @param  array<string, mixed>  $has
     * @param  array<string, mixed>  $new
     * @return Plan
     */
    private static function whole(array $plan, array $has, array $new): array
    {
        $now = PieceParts::of($has);
        $next = PieceParts::of($new);
        $before = self::reached(self::paths($now), self::steps($now));
        $touched = fn (string $step): bool => array_filter($plan['mine'], fn (string $p): bool => $p === 'step/'.$step || $p === 'message/'.$step || str_starts_with($p, "message/{$step}/") || str_starts_with($p, "path/{$step}|")) !== [];
        $leave = [];
        foreach ($plan['take'] as $part) {
            $step = substr($part, 5);
            if (str_starts_with($part, 'step/') && ! isset($next[$part]) && $touched($step)) {
                $leave[] = $step; // la agencia lo quita y él lo cambió
            }
        }
        foreach ($plan['kept'] as $part) {
            if (str_starts_with($part, 'step/') && ! isset($next[$part])) {
                $leave[] = substr($part, 5);
            }
        }
        $stays = function (string $part) use ($leave, $now): bool {
            [$what, $rest] = explode('/', $part, 2) + ['', ''];

            return match ($what) {
                'step' => in_array($rest, $leave, true),
                'message' => in_array(explode('/', $rest)[0], $leave, true),
                'path' => in_array(strstr($rest, '|', true), $leave, true) || in_array($now[$part] ?? null, $leave, true),
                default => false,
            };
        };
        $plan = self::keep($plan, array_values(array_filter($plan['take'], $stays)));

        // Los pasos nuevos a los que no se llega (él cambió el camino por donde entraban) no quedan sueltos.
        $result = self::apply($now, $next, $plan['take']);
        $reached = self::reached(self::paths($result), self::steps($result));
        $loose = array_values(array_filter(self::steps($result), fn (string $s): bool => ! isset($now['step/'.$s]) && ! isset($reached[$s])));
        if ($loose !== []) {
            $plan = self::keep($plan, array_values(array_filter($plan['take'], fn (string $p): bool => in_array(explode('/', explode('|', explode('/', $p, 2)[1] ?? '')[0])[0], $loose, true))));
            $result = self::apply($now, $next, $plan['take']);
            $reached = self::reached(self::paths($result), self::steps($result));
        }

        // Ninguno de los suyos se pierde, y no da vueltas.
        $lost = array_filter(self::steps($now), fn (string $s): bool => isset($before[$s]) && ! isset($reached[$s]) && (isset($result['step/'.$s]) || $touched($s)));
        if ($lost !== [] || self::loops($result)) {
            $route = fn (string $p): bool => str_starts_with($p, 'path/') || (str_starts_with($p, 'step/') && (! isset($next[$p]) || ! isset($now[$p])))
                || (str_starts_with($p, 'message/') && ! isset($now['step/'.explode('/', $p)[1]]));
            $plan = self::keep($plan, array_values(array_filter($plan['take'], $route)));
        }

        return $plan;
    }

    /**
     * @param  Plan  $plan
     * @param  list<string>  $parts
     * @return Plan
     */
    private static function keep(array $plan, array $parts): array
    {
        $plan['take'] = array_values(array_diff($plan['take'], $parts));
        $plan['kept'] = array_values(array_unique([...$plan['kept'], ...$parts]));

        return $plan;
    }

    /**
     * @param  array<string, mixed>  $now
     * @param  array<string, mixed>  $next
     * @param  list<string>  $take
     * @return array<string, mixed>
     */
    private static function apply(array $now, array $next, array $take): array
    {
        foreach ($take as $part) {
            if (! str_starts_with($part, 'step/') && ! str_starts_with($part, 'path/')) {
                continue;
            }
            if (isset($next[$part])) {
                $now[$part] = $next[$part];
            } else {
                unset($now[$part]);
            }
        }

        return $now;
    }

    /**
     * @param  array<string, mixed>  $parts
     * @return list<string>
     */
    private static function steps(array $parts): array
    {
        return array_values(array_map(fn (string $p): string => substr($p, 5), array_filter(array_map(strval(...), array_keys($parts)), fn (string $p): bool => str_starts_with($p, 'step/'))));
    }

    /**
     * @param  array<string, mixed>  $parts
     * @return array<string, list<string>> paso => a dónde sigue
     */
    private static function paths(array $parts): array
    {
        $out = [];
        foreach ($parts as $key => $to) {
            if (str_starts_with((string) $key, 'path/') && is_string($to)) {
                $out[(string) strstr(substr((string) $key, 5), '|', true)][] = $to;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, list<string>>  $paths
     * @param  list<string>  $steps
     * @return array<string, true>
     */
    private static function reached(array $paths, array $steps): array
    {
        $exists = array_flip($steps);
        $seen = [];
        $queue = [NodeTypes::TRIGGER];
        while (($from = array_shift($queue)) !== null) {
            foreach ($paths[$from] ?? [] as $to) {
                if (isset($exists[$to]) && ! isset($seen[$to])) {
                    $seen[$to] = true;
                    $queue[] = $to;
                }
            }
        }

        return $seen;
    }

    /**
     * ¿Da vueltas sin parar? Una que pasa por una espera es de las que se pueden publicar.
     *
     * @param  array<string, mixed>  $parts
     */
    private static function loops(array $parts): bool
    {
        $paths = array_filter(self::paths($parts), fn (int|string $from): bool => ! in_array($parts['step/'.$from]['type'] ?? null, NodeTypes::WAITS, true), ARRAY_FILTER_USE_KEY);
        $state = [];
        $visit = function (string $step) use (&$visit, &$state, $paths): bool {
            $state[$step] = 1;
            foreach ($paths[$step] ?? [] as $to) {
                if (($state[$to] ?? 0) === 1 || (($state[$to] ?? 0) === 0 && $visit($to))) {
                    return true;
                }
            }
            $state[$step] = 2;

            return false;
        };
        foreach (array_keys($paths) as $step) {
            if (($state[$step] ?? 0) === 0 && $visit((string) $step)) {
                return true;
            }
        }

        return false;
    }
}
