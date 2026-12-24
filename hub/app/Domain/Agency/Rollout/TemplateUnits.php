<?php

declare(strict_types=1);

namespace App\Domain\Agency\Rollout;

use App\Domain\Agency\Portable\AgencyKits;
use App\Domain\Agency\Portable\OwnData;
use App\Domain\Agency\Portable\PortableCleaner;
use App\Domain\Agency\Portable\PortableExporter;

/**
 * Las piezas de una plantilla de la agencia (0.94.0): una sola (`main`) o, en un kit, cada una por lo que es, para que la automatización del
 * carrito de una versión del kit sea la misma en la siguiente aunque cambie de lugar: `agent`, `flow:abandoned_cart`, `widget:popup`.
 *
 * @phpstan-type UnitRow array{unit: string, piece: string, key: string, group: string, change: 'added'|'changed'|'removed', text: string, show: string, kind?: string, fields?: list<string>, before: mixed, after: mixed}
 */
final class TemplateUnits
{
    public const MAIN = 'main';

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, array<string, mixed>> pieza => su paquete, sin lo propio de nadie
     */
    public static function of(array $payload, ?OwnData $source = null): array
    {
        if (($payload['format'] ?? null) === PortableExporter::FORMAT) {
            return [self::MAIN => PortableCleaner::clean($payload, $source)];
        }
        if (($payload['format'] ?? null) !== AgencyKits::FORMAT) {
            return [];
        }
        $out = [];
        if (is_array($payload['agent'] ?? null)) {
            $out['agent'] = PortableCleaner::clean($payload['agent'], $source);
        }
        foreach ((array) ($payload['strategies'] ?? []) as $package) {
            foreach ((array) ((array) $package)['pieces'] as $piece) {
                $piece = PortableCleaner::clean((array) $piece, $source);
                $key = self::key($piece);
                $n = 1;
                while (isset($out[$n === 1 ? $key : $key.'#'.$n])) {
                    $n++;
                }
                $out[$n === 1 ? $key : $key.'#'.$n] = $piece;
            }
        }

        return $out;
    }

    /**
     * La plantilla con sus piezas ya limpias.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function clean(array $payload, ?OwnData $source = null): array
    {
        if (($payload['format'] ?? null) !== AgencyKits::FORMAT) {
            return PortableCleaner::clean($payload, $source);
        }
        if (is_array($payload['agent'] ?? null)) {
            $payload['agent'] = PortableCleaner::clean($payload['agent'], $source);
        }
        foreach ((array) ($payload['strategies'] ?? []) as $i => $package) {
            $payload['strategies'][$i]['pieces'] = array_map(fn (mixed $p): array => PortableCleaner::clean((array) $p, $source), array_values((array) ((array) $package)['pieces']));
        }

        return $payload;
    }

    /** @param array<string, mixed> $piece */
    private static function key(array $piece): string
    {
        $item = (array) ($piece['item'] ?? []);

        return mb_substr($piece['kind'].':'.($piece['kind'] === 'widget' ? ($item['kind'] ?? '') : ($item['template_key'] ?? $piece['name'] ?? '')), 0, 70);
    }

    /**
     * @param  array<string, array<string, mixed>>  $units
     * @return array<string, array<string, string>> pieza => parte => huella
     */
    public static function parts(array $units): array
    {
        return array_map(PieceParts::hashes(...), $units);
    }

    /** @param array<string, array<string, string>> $parts */
    public static function hash(array $parts): string
    {
        ksort($parts, SORT_STRING);

        return sha1((string) json_encode(array_map(PieceParts::print(...), $parts)));
    }

    /**
     * Lo que cambia de una versión a otra, pieza por pieza.
     *
     * @param  array<string, array<string, mixed>>  $from
     * @param  array<string, array<string, mixed>>  $to
     * @return list<UnitRow>
     */
    public static function rows(array $from, array $to): array
    {
        $out = [];
        foreach (array_unique([...array_keys($from), ...array_keys($to)]) as $unit) {
            $name = (string) (($to[$unit] ?? $from[$unit])['name'] ?? '');
            if (! isset($from[$unit], $to[$unit])) {
                $change = isset($to[$unit]) ? 'added' : 'removed';
                $out[] = ['unit' => $unit, 'piece' => $name, 'key' => 'piece', 'group' => 'piece', 'change' => $change, 'text' => (string) __('agency_rollout.say.'.$change, ['what' => '«'.$name.'»']), 'show' => 'none', 'before' => null, 'after' => null];

                continue;
            }
            foreach (PieceWords::rows($from[$unit], $to[$unit]) as $row) {
                $out[] = ['unit' => $unit, 'piece' => $name] + $row;
            }
        }

        return $out;
    }

    /**
     * El resumen de lo que cambia. En un kit, pieza por pieza: «Cambia el mensaje 2» no dice de cuál automatización.
     *
     * @param  list<UnitRow>  $rows
     * @return list<string>
     */
    public static function summary(array $rows, int $max = 5): array
    {
        $by = [];
        foreach ($rows as $row) {
            $by[$row['unit']][] = $row;
        }
        if (count($by) < 2) {
            return PieceWords::summary($rows, $max);
        }
        $out = [];
        foreach ($by as $list) {
            $lines = PieceWords::summary($list, 50);
            $out[] = $list[0]['group'] === 'piece' ? $list[0]['text'] : (string) __('agency_rollout.say.in_piece', ['piece' => $list[0]['piece'],
                'what' => count($lines) === 1 ? mb_strtolower(mb_substr($lines[0], 0, 1)).mb_substr($lines[0], 1) : trans_choice('agency_rollout.say.changes', count($lines), ['count' => count($lines)])]);
        }
        $rest = count($out) - $max + 1;

        return count($out) <= $max ? $out : [...array_slice($out, 0, $max - 1), trans_choice('agency_rollout.say.more', $rest, ['count' => $rest])];
    }
}
