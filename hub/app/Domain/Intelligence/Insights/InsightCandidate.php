<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Insights;

use App\Domain\Intelligence\Insights\Support\Impact;

/** Hallazgo propuesto por un detector, antes de guardarse. */
final class InsightCandidate
{
    /**
     * @param  array<string, mixed>  $facts  todas las cifras (las usa la IA: no inventa números)
     * @param  list<string>  $assumptions  notas del impacto, visibles y en español
     * @param  array{label: string, to?: string, url?: string, kind?: string, payload?: array<string, mixed>, also?: array{label: string, to: string}}|null  $action
     *                                                                                                                                                                `kind`: link (por defecto), url, activate_flow ({library_key}), create_campaign ({system_key, name, channel}), calendar_campaign ({moment, year}), activate_strategy ({strategy_key}), create_segment ({name, definition}) o limit_frequency ({marketing_per_week}) (Support\InsightActions); `to` es siempre el enlace de respaldo y `also` un enlace para ver el detalle
     * @param  Impact|null  $formula  el impacto como producto de factores (con los supuestos editables)
     * @param  int|null  $validDays  vigencia; por defecto 7 días los nocturnos y 14 los semanales
     * @param  float|null  $magnitude  para los hallazgos sin impacto en dinero: con qué se mide si empeoró
     */
    public function __construct(
        public readonly string $fingerprint,
        public readonly string $severity,
        public readonly string $title,
        public readonly array $facts,
        public readonly ?string $impact = null,
        public readonly array $assumptions = [],
        public readonly ?array $action = null,
        public readonly ?string $periodStart = null,
        public readonly ?string $periodEnd = null,
        public readonly ?Impact $formula = null,
        public readonly ?int $validDays = null,
        public readonly ?float $magnitude = null,
    ) {}

    /** El dinero en juego, o null si no hay con qué calcularlo: «$0 en juego» no le dice nada a nadie (0.84.0). */
    public function impactValue(): ?float
    {
        $value = $this->formula !== null ? $this->formula->total() : ($this->impact !== null ? (float) $this->impact : null);

        return $value !== null && $value > 0 ? $value : null;
    }
}
