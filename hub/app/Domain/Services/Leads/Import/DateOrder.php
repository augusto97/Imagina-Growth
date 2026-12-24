<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import;

/**
 * ¿«03/04/2026» es 3 de abril o 4 de marzo? Lo decide todo el archivo (0.92.0): basta una fecha que solo se pueda leer de una forma
 * («24/12/2026»). Si ninguna lo dice, se mira cuál de las dos daría fechas que todavía no han pasado en columnas que ya pasaron, como la
 * de creación. Y si tampoco, se pregunta: no se adivina.
 */
final class DateOrder
{
    private int $day = 0;

    private int $month = 0;

    /** Fechas del pasado que quedarían en el futuro si primero va el día, o el mes. */
    private int $dayAhead = 0;

    private int $monthAhead = 0;

    /** Una fecha con duda, para preguntar con ella. */
    public ?string $example = null;

    public function __construct(private readonly string $today) {}

    /** @param  bool  $past  esa columna solo puede traer fechas que ya pasaron */
    public function see(string $raw, bool $past): void
    {
        if (preg_match(Moments::NUMERIC, trim($raw), $m) !== 1) {
            return;
        }
        [$one, $two] = [(int) $m[1], (int) $m[2]];
        if ($one > 12 || $two > 12) {
            $one > 12 ? $this->day++ : $this->month++;

            return;
        }
        if ($one === $two || $one === 0 || $two === 0) {
            return;
        }
        $this->example ??= trim(explode(' ', trim($raw))[0], ',');
        if ($past) {
            $year = strlen($m[3]) === 2 ? 2000 + (int) $m[3] : (int) $m[3];
            $this->dayAhead += sprintf('%04d-%02d-%02d', $year, $two, $one) > $this->today ? 1 : 0;
            $this->monthAhead += sprintf('%04d-%02d-%02d', $year, $one, $two) > $this->today ? 1 : 0;
        }
    }

    /** `dmy`, `mdy`, o null si hay que preguntar. */
    public function answer(): ?string
    {
        return match (true) {
            $this->day + $this->month > 0 => $this->month > $this->day ? Moments::MONTH_FIRST : Moments::DAY_FIRST,
            $this->example === null => Moments::DAY_FIRST,
            $this->dayAhead > 0 && $this->monthAhead === 0 => Moments::MONTH_FIRST,
            $this->monthAhead > 0 && $this->dayAhead === 0 => Moments::DAY_FIRST,
            default => null,
        };
    }
}
