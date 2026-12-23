<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Insights\Support;

use App\Domain\Intelligence\Insights\DetectorCatalog;
use App\Domain\Intelligence\Models\Insight;

/** Un hallazgo para la SPA y para la IA, con su fórmula de impacto ya escrita. */
final class InsightPresenter
{
    /**
     * `outcome`: lo que vendió una atendida desde que se atendió (ActionedSales, R11), o null si no se mide en ventas;
     * `done`: el resultado de «Hacer ahora» y cuándo (sin los IDs internos de lo que creó). `action.discount`: el cupón que daría el
     * botón a cada persona, para decirlo antes de prender nada (`InsightDiscount`).
     *
     * @param  array{revenue: string, orders: int, since: string}|null  $outcome
     * @param  array<string, mixed>|null  $discount
     * @return array<string, mixed>
     */
    public static function make(Insight $i, string $currency, ?array $outcome = null, ?array $discount = null): array
    {
        [$formula, $notes] = self::assumptions($i);
        $entry = DetectorCatalog::find((string) $i->detector_key);
        $done = is_array($i->recommended_action['done'] ?? null) ? $i->recommended_action['done'] : null;

        return [
            'id' => $i->publicId(),
            'detector' => $i->detector_key,
            'number' => $entry['number'] ?? null,
            'category' => $entry['category'] ?? 'sales',
            'severity' => $i->severity,
            'title' => $i->title,
            'facts' => InsightFacts::of($i),
            'impact' => $i->estimated_impact_ws,
            'formula' => $formula === null ? null : $formula->toArray() + ['text' => $formula->text($currency)],
            'assumptions' => $notes,
            'action' => ($action = self::action($i)) === null || $discount === null ? $action : $action + ['discount' => $discount],
            'done' => $done === null ? null : ['result' => (string) ($done['result'] ?? ''), 'at' => is_string($done['at'] ?? null) ? $done['at'] : null],
            'outcome' => $i->status === 'actioned' ? $outcome : null,
            'status' => $i->status,
            'period_start' => $i->getAttribute('period_start')?->toDateString(),
            'period_end' => $i->getAttribute('period_end')?->toDateString(),
            'valid_until' => $i->getAttribute('valid_until')?->toIso8601String(),
            'snoozed_until' => $i->snoozed_until?->toIso8601String(),
            'created_at' => $i->created_at?->toIso8601String(),
            'updated_at' => $i->updated_at?->toIso8601String(),
        ];
    }

    /**
     * La acción sugerida sin lo que el hub anota para sí (`done` con los IDs internos de lo que creó y `started`).
     *
     * @return array<string, mixed>|null
     */
    public static function action(Insight $i): ?array
    {
        return $i->recommended_action === null ? null : array_diff_key($i->recommended_action, ['done' => true, 'started' => true]);
    }

    /**
     * La fórmula del impacto y las notas. Los hallazgos de la Fase 1 guardaban solo
     * una lista de textos.
     *
     * @return array{0: Impact|null, 1: list<string>}
     */
    public static function assumptions(Insight $i): array
    {
        $raw = $i->impact_assumptions;
        if (! is_array($raw)) {
            return [null, []];
        }
        $notes = [];
        foreach ((array_is_list($raw) ? $raw : (array) ($raw['notes'] ?? [])) as $note) {
            if (is_scalar($note)) {
                $notes[] = (string) $note;
            }
        }
        if (array_is_list($raw)) {
            return [null, $notes];
        }
        $formula = is_array($raw['formula'] ?? null) && ($raw['formula']['terms'] ?? []) !== [] ? Impact::fromArray($raw['formula']) : null;

        return [$formula, $notes];
    }
}
