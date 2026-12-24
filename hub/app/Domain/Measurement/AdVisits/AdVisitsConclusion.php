<?php

declare(strict_types=1);

namespace App\Domain\Measurement\AdVisits;

use App\Domain\Intelligence\Insights\Money;

/**
 * La conclusión de «Del anuncio a la venta» (0.94.0, docs/diseno/para-la-agencia.md §4): cuál anuncio trae a cada persona por mucho menos que
 * otro. La escribe el código con las mismas cifras de la tabla, y solo cuando la diferencia es de verdad:
 *
 * - los dos con `MIN_VISITS` citas o más, y al menos `TIMES` veces lo que cuesta el otro;
 * - se mantiene en el peor de los casos: aunque lleguen todas las que el más caro tiene por venir o sin marcar, y aunque fueran suyas todas las
 *   de esa red que no se sabe de qué campaña son;
 * - y contando una sola vez a cada persona en el más barato: ocho sesiones de un cliente no son ocho clientes.
 *
 * Primero compara campañas; si solo una tiene con qué, los anuncios de esa campaña.
 *
 * @phpstan-type Side array{platform: string, id: string|null, name: string|null, cost: string|null, visits: int, arrived: int, spend: string}
 * @phpstan-type Conclusion array{level: 'campaign'|'ad', best: Side, worst: Side, text: string}
 */
final class AdVisitsConclusion
{
    public const MIN_VISITS = 10;

    public const TIMES = 2;

    /**
     * @param  list<array<string, mixed>>  $campaigns  como los da `AdVisitsReport`
     * @param  array<string, int>  $loose  red → citas que pudieron ser de cualquiera de sus campañas
     * @return Conclusion|null
     */
    public static function from(array $campaigns, array $loose, string $currency): ?array
    {
        $found = self::compare($campaigns, fn (array $row): int => $loose[$row['platform']] ?? 0);
        $level = 'campaign';
        if ($found === null) {
            $level = 'ad';
            foreach ($campaigns as $c) {
                $found = self::compare($c['ads'], fn (array $row): int => $loose[$c['platform']] ?? 0);
                if ($found !== null) {
                    break;
                }
            }
        }
        if ($found === null) {
            return null;
        }
        [$best, $worst] = array_map(fn (array $r): array => ['platform' => (string) $r['platform'], 'id' => $r['id'], 'name' => $r['name'], 'cost' => $r['cost_per_arrival'],
            'visits' => (int) $r['visits'], 'arrived' => (int) $r['arrived'], 'spend' => (string) $r['spend']], $found);

        return ['level' => $level, 'best' => $best, 'worst' => $worst, 'text' => self::text($best, $worst, $currency)];
    }

    /** @param  array{id: string|null, name: string|null, ...}  $side */
    public static function name(array $side): string
    {
        return $side['name'] ?? ($side['id'] !== null ? __('la campaña :id', ['id' => $side['id']]) : __('otro anuncio'));
    }

    /**
     * El más barato y el más caro, si la diferencia es de verdad.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  callable(array<string, mixed>): int  $loose  las que podrían ser también de esa fila
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}|null
     */
    private static function compare(array $rows, callable $loose): ?array
    {
        $rows = array_values(array_filter($rows, fn (array $r): bool => $r['why'] === null && $r['visits'] >= self::MIN_VISITS && (float) $r['spend'] > 0));
        $best = null;
        foreach ($rows as $r) {
            if ($r['cost_per_arrival'] !== null && ($best === null || (float) $r['cost_per_arrival'] < (float) $best['cost_per_arrival'])) {
                $best = $r;
            }
        }
        if ($best === null) {
            return null;
        }
        $careful = (float) $best['spend'] / max(1, (int) $best['people']);
        $worst = null;
        $highest = 0.0;
        foreach ($rows as $r) {
            $arrivals = self::possible($r) + $loose($r);
            $least = $arrivals > 0 ? (float) $r['spend'] / $arrivals : INF;
            // Con citas sin marcar no se puede decir que a ese anuncio no le llegó nadie: primero hay que marcarlas.
            $known = $r['cost_per_arrival'] !== null || $r['unmarked'] === 0;
            if ($r !== $best && $known && $least >= self::TIMES * $careful && $least > $highest) {
                [$worst, $highest] = [$r, $least];
            }
        }

        return $worst === null ? null : [$best, $worst];
    }

    /**
     * Las que llegaron y las que todavía podrían contar como que llegaron.
     *
     * @param  array<string, mixed>  $row
     */
    private static function possible(array $row): int
    {
        return $row['arrived'] + $row['upcoming'] + $row['unmarked'];
    }

    /**
     * @param  Side  $best
     * @param  Side  $worst
     */
    private static function text(array $best, array $worst, string $currency): string
    {
        $words = ['best' => self::name($best), 'cost' => Money::format((float) $best['cost'], $currency), 'worst' => self::name($worst), 'visits' => $worst['visits'], 'arrived' => $worst['arrived']];

        return match (true) {
            $worst['cost'] !== null => __('«:best» trae cada persona que llega por :cost; «:worst», por :other.', $words + ['other' => Money::format((float) $worst['cost'], $currency)]),
            $worst['arrived'] === 0 => __('«:best» trae cada persona que llega por :cost. «:worst» llevó :visits citas y todavía no ha llegado nadie.', $words),
            default => __('«:best» trae cada persona que llega por :cost. De las :visits citas de «:worst» han llegado :arrived.', $words),
        };
    }
}
