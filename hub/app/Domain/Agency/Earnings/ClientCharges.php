<?php

declare(strict_types=1);

namespace App\Domain\Agency\Earnings;

use App\Domain\Agency\Models\AgencyClientPrice;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;

/**
 * Los cobros de un cliente según los precios que ha tenido (0.94.0, inteligencia.md §1.9). Todo con fechas del calendario de la agencia
 * (AAAA-MM-DD), sin horas.
 *
 * Un cliente cuenta **una vez al mes, con el precio que valía el día de su cobro**. Si ese día ya se había ido o estaba en pausa, no cuenta: por eso
 * el precio nuevo no toca un cobro que ya pasó, y el mes pasado no cambia. Si en el mes no hubo ese día con precio (llegó después, o el cobro se
 * movió a un día que ya había pasado), cuenta con el precio con el que terminó el mes.
 */
final class ClientCharges
{
    /** Cuántos días sigue a la vista un cobro que nadie marcó. */
    public const LOOK_BACK = 31;

    /**
     * @param  list<AgencyClientPrice>  $prices  por fecha
     * @param  string|null  $leftOn  el día en que cerró su negocio
     */
    public function __construct(private readonly array $prices, private readonly ?string $leftOn = null) {}

    /** El precio que vale ese día. */
    public function on(string $date): ?AgencyClientPrice
    {
        foreach ($this->prices as $price) {
            if ($this->covers($price, $date)) {
                return $price;
            }
        }

        return null;
    }

    /** El último que tuvo, valga o no. */
    public function last(): ?AgencyClientPrice
    {
        return $this->prices === [] ? null : $this->prices[count($this->prices) - 1];
    }

    /** Con qué precio cuenta en ese mes (AAAA-MM), o null si no cuenta. */
    public function inMonth(string $month): ?AgencyClientPrice
    {
        foreach ($this->prices as $price) {
            if ($this->covers($price, $price->dayIn($month))) {
                return $price;
            }
        }

        return $this->on(CarbonImmutable::parse($month.'-01', 'UTC')->endOfMonth()->toDateString());
    }

    /** El cobro de ese mes: qué día y con qué precio. Null si no le toca. */
    public function chargeIn(string $month): ?Charge
    {
        foreach ($this->prices as $price) {
            $day = $price->dayIn($month);
            if ($price->chargesIn($month) && $this->covers($price, $day) && ! Decimal::equals((string) $price->amount, '0')) {
                return new Charge($day, $price);
            }
        }

        return null;
    }

    /** El próximo cobro desde ese día (él incluido). */
    public function next(string $today): ?Charge
    {
        $month = CarbonImmutable::parse(substr($today, 0, 7).'-01', 'UTC');
        for ($i = 0; $i <= 12; $i++) {
            $charge = $this->chargeIn($month->addMonths($i)->format('Y-m'));
            if ($charge !== null && $charge->on >= $today) {
                return $charge;
            }
        }

        return null;
    }

    /** El último cobro que ya llegó, si nadie ha marcado «Ya le cobré». */
    public function pending(string $today): ?Charge
    {
        $charge = $this->latest($today);

        return $charge === null || $charge->done() ? null : $charge;
    }

    /** El último cobro que ya llegó, marcado o no (hasta `LOOK_BACK` días). */
    public function latest(string $today): ?Charge
    {
        $month = CarbonImmutable::parse(substr($today, 0, 7).'-01', 'UTC');
        foreach ([0, 1] as $ago) {
            $charge = $this->chargeIn($month->subMonths($ago)->format('Y-m'));
            if ($charge !== null && $charge->on <= $today) {
                return $charge->on > CarbonImmutable::parse($today, 'UTC')->subDays(self::LOOK_BACK)->toDateString() ? $charge : null;
            }
        }

        return null;
    }

    private function covers(AgencyClientPrice $price, string $date): bool
    {
        return $price->covers($date) && ($this->leftOn === null || $date < $this->leftOn);
    }
}
