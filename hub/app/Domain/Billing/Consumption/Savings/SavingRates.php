<?php

declare(strict_types=1);

namespace App\Domain\Billing\Consumption\Savings;

use App\Domain\Campaigns\Support\WaRateCard;
use Carbon\CarbonImmutable;

/**
 * Lo que Meta cobra por cada mensaje en las cuentas de «Cómo pagar menos» (0.94.0): las mismas tarifas de Consumo y de las campañas
 * (`WaRateCard`), con el país de cada persona. El ahorro es del mes que viene, así que cuenta la tabla de hoy y la que empiece en estos días:
 * se toma la que menos ahorra.
 */
final class SavingRates
{
    /** Una tabla nueva cuenta si empieza de aquí a estos días. */
    private const AHEAD_DAYS = 30;

    /** @var list<CarbonImmutable> hoy y las fechas en que cambia */
    private readonly array $dates;

    /** @var array<string, array{from: float, to: float, since: string|null}> */
    private array $known = [];

    public function __construct(CarbonImmutable $now)
    {
        $until = $now->addDays(self::AHEAD_DAYS)->toDateString();
        $this->dates = [$now, ...array_map(fn (string $d): CarbonImmutable => CarbonImmutable::parse($d), array_values(array_filter(WaRateCard::upcomingDates($now), fn (string $d): bool => $d <= $until)))];
    }

    /**
     * Cuánto cuesta un mensaje y cuánto costaría de la otra forma, en dólares. `since`: desde cuándo rige esa tarifa, si todavía no empieza.
     *
     * @param  string|null  $instead  la categoría de la otra forma; null: no se manda
     * @return array{from: float, to: float, since: string|null}
     */
    public function change(string $country, string $category, ?string $instead): array
    {
        $key = $country.'|'.$category.'|'.$instead;
        if (isset($this->known[$key])) {
            return $this->known[$key];
        }
        $best = null;
        foreach ($this->dates as $i => $date) {
            $from = WaRateCard::rate($country, $category, $date) ?? 0.0;
            $to = $instead === null ? 0.0 : (WaRateCard::rate($country, $instead, $date) ?? $from);
            if ($best === null || $from - $to < $best['from'] - $best['to'] - 1e-9) {
                $best = ['from' => $from, 'to' => $to, 'since' => $i === 0 ? null : $date->toDateString()];
            }
        }

        return $this->known[$key] = $best;
    }
}
