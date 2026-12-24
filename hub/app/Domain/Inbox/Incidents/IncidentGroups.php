<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Incidents;

/**
 * Quiénes escriben por lo mismo (0.93.0, docs/diseno/reglas-y-ritmo.md §4). **La cuenta la hace el código** y es de personas, no de mensajes.
 *
 * Primero lo que falla, que es lo urgente: quienes dicen que algo no funciona y de qué hablan. Después, lo que preguntan muchos. Cada persona cuenta
 * en un solo grupo, así dos problemas a la vez son dos. Prefiere dejar a alguien por fuera antes que sumar a quien habla de otra cosa.
 */
final class IncidentGroups
{
    /** Con menos personas que estas no es un problema de muchos, sea lo que sea lo normal. */
    public const MIN_FAILING = 6;

    public const MIN_ASKING = 10;

    /** Problemas distintos en una hora: más que esto es que se están juntando mal. */
    private const MAX_GROUPS = 5;

    /** La palabra está en al menos esta parte del grupo… */
    private const COMMON = 0.5;

    /** …y afuera la dice, como mucho, esta parte de los que la dicen adentro. */
    private const ELSEWHERE = 0.25;

    private const MAX_WORDS = 6;

    /** Lo que preguntan muchos se busca entre las palabras que dicen al menos estas personas. */
    private const OFTEN = 3;

    /**
     * @param  array<string, Writer>  $writers  por contacto
     * @return list<IncidentGroup> el más grande primero, lo que falla antes que lo que preguntan
     */
    public static function find(array $writers): array
    {
        $groups = [];
        $failing = array_filter($writers, fn (Writer $w): bool => $w->fails());
        while (count($groups) < self::MAX_GROUPS && ($group = self::failing($failing, $writers)) !== null) {
            $groups[] = $group;
            $out = array_flip($group->people);
            [$failing, $writers] = [array_diff_key($failing, $out), array_diff_key($writers, $out)];
        }
        $asking = array_filter($writers, fn (Writer $w): bool => ! $w->fails() && ! $w->invited);
        while (count($groups) < self::MAX_GROUPS && ($group = self::asking($asking)) !== null) {
            $groups[] = $group;
            $asking = array_diff_key($asking, array_flip($group->people));
        }

        return $groups;
    }

    /**
     * ¿Alguien con estas palabras (`Writer::about`) escribe por lo mismo? Si algo falla, tiene que decir que falla y de qué habla; si no, dos cosas en común.
     *
     * @param  list<string>  $words
     * @param  list<string>  $core
     */
    public static function belongs(array $words, array $core): bool
    {
        $fails = in_array(IncidentWords::FAILS, $core, true);

        return (! $fails || in_array(IncidentWords::FAILS, $words, true)) && count(array_intersect($core, $words)) >= 2;
    }

    /** @param  list<string>  $words */
    public static function key(array $words): string
    {
        sort($words);

        return substr(sha1(implode('|', $words)), 0, 16);
    }

    /**
     * @param  array<string, Writer>  $failing
     * @param  array<string, Writer>  $all
     */
    private static function failing(array $failing, array $all): ?IncidentGroup
    {
        $words = array_map(fn (Writer $w): array => array_values(array_diff($w->about(), [IncidentWords::FAILS])), $failing);
        $top = self::top(array_merge(...array_values($words)));
        if ($top === null || $top[1] < self::MIN_FAILING) {
            return null;
        }
        $seed = array_filter($words, fn (array $w): bool => in_array($top[0], $w, true));
        $core = [IncidentWords::FAILS, $top[0], ...self::shared($seed, array_map(fn (Writer $w): array => $w->words, array_diff_key($all, $seed)), [$top[0]])];
        $people = array_filter($words, fn (array $w): bool => self::belongs([IncidentWords::FAILS, ...$w], $core));

        return new IncidentGroup($core, array_map(strval(...), array_keys($people)), true);
    }

    /** @param  array<string, Writer>  $asking */
    private static function asking(array $asking): ?IncidentGroup
    {
        // Una palabra que casi nadie más dice no junta a nadie: sin ellas las parejas son pocas aunque escriban miles de personas.
        $often = array_filter(array_count_values(array_merge([], ...array_values(array_map(fn (Writer $w): array => array_values(array_unique($w->words)), $asking)))), fn (int $n): bool => $n >= self::OFTEN);
        $pairs = [];
        foreach ($asking as $writer) {
            $words = array_values(array_filter(array_unique($writer->words), fn (string $w): bool => isset($often[$w])));
            sort($words);
            foreach ($words as $i => $a) {
                foreach (array_slice($words, $i + 1) as $b) {
                    $pairs[] = $a.' '.$b;
                }
            }
        }
        $top = self::top($pairs);
        if ($top === null || $top[1] < self::OFTEN) {
            return null;
        }
        $pair = explode(' ', $top[0]);
        $seed = array_filter($asking, fn (Writer $w): bool => array_diff($pair, $w->words) === []);
        // Quien dice una de las dos palabras puede ser del mismo grupo: no cuenta como «los demás».
        $rest = array_filter($asking, fn (Writer $w): bool => array_intersect($pair, $w->words) === []);
        $core = [...$pair, ...self::shared(array_map(fn (Writer $w): array => $w->words, $seed), array_map(fn (Writer $w): array => $w->words, $rest), $pair)];
        $people = array_filter($asking, fn (Writer $w): bool => self::belongs($w->words, $core));

        return count($people) >= self::MIN_ASKING ? new IncidentGroup($core, array_map(strval(...), array_keys($people)), false) : null;
    }

    /**
     * Las demás palabras que dice casi todo el grupo y casi nadie más.
     *
     * @param  array<string, list<string>>  $inside
     * @param  array<string, list<string>>  $outside
     * @param  list<string>  $except
     * @return list<string>
     */
    private static function shared(array $inside, array $outside, array $except): array
    {
        $in = array_count_values(array_merge(...array_values($inside)));
        $out = array_count_values(array_merge([], ...array_values($outside)));
        arsort($in);
        $words = [];
        foreach ($in as $word => $count) {
            $word = (string) $word;
            if ($count >= count($inside) * self::COMMON && ! in_array($word, [...$except, IncidentWords::FAILS], true) && ($out[$word] ?? 0) <= $count * self::ELSEWHERE) {
                $words[] = $word;
            }
        }

        return array_slice($words, 0, self::MAX_WORDS - count($except));
    }

    /**
     * La que más se repite; con empate, siempre la misma.
     *
     * @param  list<string>  $words  sin repetir dentro de cada persona
     * @return array{0: string, 1: int}|null
     */
    private static function top(array $words): ?array
    {
        if ($words === []) {
            return null;
        }
        $counts = array_count_values($words);
        $most = max($counts);
        $ties = array_map(strval(...), array_keys($counts, $most, true));
        // Con empate, primero lo que el código entiende («$cupon»), que dice más que una palabra suelta; una campaña, de última.
        usort($ties, fn (string $a, string $b): int => [str_starts_with($a, IncidentWords::CAMPAIGN), ! str_starts_with($a, '$'), $a] <=> [str_starts_with($b, IncidentWords::CAMPAIGN), ! str_starts_with($b, '$'), $b]);

        return [$ties[0], $most];
    }
}
