<?php

declare(strict_types=1);

namespace App\Domain\Agency\Reports;

use App\Domain\Intelligence\Insights\Money;
use App\Domain\Measurement\AdVisits\AdVisitsBrief;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * Las citas del mes en el reporte de la agencia (0.94.0, docs/diseno/para-la-agencia.md §4): cuántas se agendaron, cuántas personas llegaron,
 * cuánto costó cada una y la frase que dice cuál anuncio las trae por menos. Solo para un negocio con agenda. Las cifras son las de «Del
 * anuncio a la venta» (`AdVisitsBrief`). `llegaron_antes` es null si el mes anterior no se agendó nada.
 *
 * @phpstan-import-type Brief from AdVisitsBrief
 */
final class MonthlyReportVisits
{
    public function __construct(private readonly AdVisitsBrief $visits) {}

    /** @return array<string, mixed>|null */
    public function facts(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $prevFrom, CarbonImmutable $prevTo): ?array
    {
        $now = $this->visits->of($workspace, $from, $to);
        if ($now === null) {
            return null;
        }
        $before = $this->visits->of($workspace, $prevFrom, $prevTo);

        return [
            'agendadas' => $now['visits'], 'llegaron' => $now['arrived'], 'por_venir' => $now['upcoming'], 'sin_marcar' => $now['unmarked'],
            'de_anuncios' => $now['from_ads'], 'gasto_en_anuncios' => self::amount($now['spend']),
            'costo_por_cita' => self::amount($now['cost_per_visit']), 'costo_por_persona' => self::amount($now['cost_per_arrival']),
            'mes_anterior' => $before === null ? null : ['agendadas' => $before['visits'], 'llegaron' => $before['arrived'], 'costo_por_persona' => self::amount($before['cost_per_arrival'])],
            'frase' => $now['sentence'],
            'anuncios' => array_map(fn (array $a): array => ['nombre' => $a['name'], 'red' => __('insight.platform.'.$a['platform']), 'gasto' => self::amount($a['spend']),
                'citas' => $a['visits'], 'llegaron' => $a['arrived'], 'costo_por_persona' => self::amount($a['cost_per_arrival'])], $now['ads']),
        ];
    }

    /**
     * La línea del resumen sin IA: la misma frase.
     *
     * @param  array<string, mixed>  $facts  los del reporte
     */
    public static function line(array $facts): ?string
    {
        $sentence = $facts['citas']['frase'] ?? null;

        return is_string($sentence) && $sentence !== '' ? '• '.$sentence : null;
    }

    /**
     * Lo que se lee debajo de «Llegaron» en el PDF: las que faltan y las del mes anterior.
     *
     * @param  array<string, mixed>  $visits
     */
    public static function note(array $visits): string
    {
        [$upcoming, $unmarked] = [(int) ($visits['por_venir'] ?? 0), (int) ($visits['sin_marcar'] ?? 0)];
        $words = [];
        if ($upcoming > 0) {
            $words[] = (string) ($upcoming === 1 ? __('1 todavía no llega a su fecha') : __(':n todavía no llegan a su fecha', ['n' => Money::number($upcoming)]));
        }
        if ($unmarked > 0) {
            $words[] = (string) ($unmarked === 1 ? __('1 sin marcar') : __(':n sin marcar', ['n' => Money::number($unmarked)]));
        }

        return implode(' · ', $words);
    }

    private static function amount(?string $value): ?float
    {
        return $value === null ? null : round((float) $value, 0);
    }
}
