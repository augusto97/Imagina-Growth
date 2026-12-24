<?php

declare(strict_types=1);

namespace App\Domain\Flows\Queries;

use App\Domain\Flows\Models\FlowRunStep;

/**
 * Lo que un recorrido no hizo y por qué (0.93.0, docs/diseno/reglas-y-ritmo.md §2.3): el paso que alguien se le adelantó, el mensaje que no
 * salió, el equipo que ya no existe. En una consulta para toda la página. La pantalla lo dice con las palabras de «Probar» (`testReasons`).
 */
final class UndoneSteps
{
    private const OUTCOMES = ['skipped', 'denied', 'failed'];

    /**
     * @param  list<string>  $runs  IDs internos
     * @return array<string, list<array{node_id: string, reason: string, by: string|null}>> por recorrido, en el orden en que pasó
     */
    public static function of(array $runs): array
    {
        if ($runs === []) {
            return [];
        }
        $out = [];
        // Lo último de cada paso: uno que falló y salió bien al repetirse ya no tiene nada que explicar.
        foreach (FlowRunStep::query()->whereIn('run_id', $runs)->orderBy('id')->get(['run_id', 'node_id', 'outcome', 'details']) as $step) {
            $reason = $step->details['reason'] ?? null;
            unset($out[$step->run_id][$step->node_id]);
            if (in_array($step->outcome, self::OUTCOMES, true) && is_string($reason) && $reason !== '') {
                $by = $step->details['by'] ?? null;
                $out[$step->run_id][$step->node_id] = ['node_id' => $step->node_id, 'reason' => $reason, 'by' => is_string($by) ? $by : null];
            }
        }

        return array_map(array_values(...), $out);
    }
}
