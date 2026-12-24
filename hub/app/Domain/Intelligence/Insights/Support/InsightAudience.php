<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Insights\Support;

use App\Domain\Segments\Models\Segment;

/**
 * A quién le escribe la campaña de una recomendación (0.89.0): **la** regla, la usan «Hacer ahora» (`RunInsightAction`) y la hoja de «Para
 * hoy». «49 clientes valiosos» son dos grupos, «En riesgo» y «No podemos perderlos»: con el primero solo, la campaña dejaba por fuera a los
 * que más han comprado.
 */
final class InsightAudience
{
    private const WIDER = ['rfm_at_risk' => ['rfm_at_risk', 'rfm_cant_lose']];

    /** @return list<Segment> los grupos del espacio de trabajo actual, el principal primero; vacío si el principal no existe */
    public static function segments(string $systemKey): array
    {
        $keys = self::WIDER[$systemKey] ?? [$systemKey];
        $found = $systemKey === '' ? collect() : Segment::query()->whereIn('system_key', $keys)->get()->keyBy('system_key');

        return $found->has($systemKey) ? array_values(array_filter(array_map(fn (string $key): ?Segment => $found->get($key), $keys))) : [];
    }
}
