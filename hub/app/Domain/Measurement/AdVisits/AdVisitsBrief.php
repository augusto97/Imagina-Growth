<?php

declare(strict_types=1);

namespace App\Domain\Measurement\AdVisits;

use App\Domain\Intelligence\Insights\Money;
use App\Domain\Measurement\Queries\AdVisitsReport;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;

/**
 * «Del anuncio a la persona que llegó» en pocas cifras y una frase (0.94.0): lo que llevan el reporte mensual, el panel de la agencia, el
 * asistente y el servidor MCP. Son las mismas del informe (`AdVisitsReport`), sin volver a contar nada.
 *
 * @phpstan-type BriefAd array{name: string, platform: string, spend: string|null, visits: int, arrived: int, cost_per_arrival: string|null}
 * @phpstan-type Brief array{currency: string, from: string, to: string, visits: int, arrived: int, missed: int, upcoming: int, unmarked: int, from_ads: int, arrived_from_ads: int, spend: string|null, cost_per_visit: string|null, cost_per_arrival: string|null, why: string|null, sentence: string, ads: list<BriefAd>}
 */
final class AdVisitsBrief
{
    /** Cuántas campañas se nombran: las que más personas trajeron. */
    public const ADS = 5;

    public function __construct(private readonly AdVisitsReport $report, private readonly CurrentWorkspace $current) {}

    /** @return Brief|null null: el negocio no tiene agenda o no se agendó nada en esos días */
    public function of(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to): ?array
    {
        return $this->current->run($workspace, fn (): ?array => $this->build($workspace, $from, $to));
    }

    /** @return Brief|null */
    private function build(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to): ?array
    {
        if (! AdVisitsReport::applies($workspace)) {
            return null;
        }
        $r = $this->report->handle($workspace, $from, $to);
        if ($r['all']['visits'] === 0) {
            return null;
        }
        $t = $r['totals'];
        $brief = [
            'currency' => $r['currency'], 'from' => $r['from'], 'to' => $r['to'],
            'visits' => $r['all']['visits'], 'arrived' => $r['all']['arrived'], 'missed' => $r['all']['missed'], 'upcoming' => $r['all']['upcoming'], 'unmarked' => $r['all']['unmarked'],
            'from_ads' => $t['visits'], 'arrived_from_ads' => $t['arrived'], 'spend' => $t['why'] === null ? $t['spend'] : null,
            'cost_per_visit' => $t['cost_per_visit'], 'cost_per_arrival' => $t['cost_per_arrival'], 'why' => $t['why'],
        ];

        return $brief + ['sentence' => $r['conclusion']['text'] ?? self::sentence($brief), 'ads' => array_map(fn (array $c): array => [
            'name' => AdVisitsConclusion::name($c), 'platform' => $c['platform'], 'spend' => (float) $c['spend'] > 0 ? $c['spend'] : null, 'visits' => $c['visits'], 'arrived' => $c['arrived'], 'cost_per_arrival' => $c['cost_per_arrival'],
        ], array_slice(array_values(array_filter($r['campaigns'], fn (array $c): bool => $c['visits'] > 0 && ($c['id'] !== null || $c['name'] !== null))), 0, self::ADS))];
    }

    /** @param  array{currency: string, visits: int, arrived: int, from_ads: int, arrived_from_ads: int, cost_per_arrival: string|null, ...}  $b */
    private static function sentence(array $b): string
    {
        if ($b['cost_per_arrival'] !== null) {
            return __('Tus anuncios trajeron :visits citas: llegaron :arrived personas y cada una costó :cost.', [
                'visits' => Money::number($b['from_ads']), 'arrived' => Money::number($b['arrived_from_ads']), 'cost' => Money::format($b['cost_per_arrival'], $b['currency'])]);
        }
        $words = ['visits' => Money::number($b['visits']), 'arrived' => Money::number($b['arrived'])];

        return match (true) {
            $b['visits'] === 1 => $b['arrived'] === 1 ? __('Se agendó una cita y la persona llegó.') : __('Se agendó una cita.'),
            $b['arrived'] === 1 => __('Se agendaron :visits citas y llegó 1 persona.', $words),
            default => __('Se agendaron :visits citas y llegaron :arrived personas.', $words),
        };
    }
}
