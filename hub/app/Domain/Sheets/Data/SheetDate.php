<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Data;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Una fecha para una celda, con hora o sin ella. Se escribe la hora de reloj del objeto que se le pasa: pásalo ya en la zona horaria del
 * negocio (`$fecha->setTimezone($workspace->timezone)`).
 */
final class SheetDate
{
    private function __construct(public readonly DateTimeInterface $at, public readonly bool $withTime) {}

    public static function day(DateTimeInterface $at): self
    {
        return new self($at, false);
    }

    public static function time(DateTimeInterface $at): self
    {
        return new self($at, true);
    }

    /**
     * Como la guarda la hoja: los días desde el 30 de diciembre de 1899 y la hora como parte del día
     * (https://developers.google.com/workspace/sheets/api/reference/rest/v4/DateTimeRenderOption).
     */
    public function serial(): float
    {
        $wall = CarbonImmutable::parse($this->at->format('Y-m-d '.($this->withTime ? 'H:i:s' : '00:00:00')), 'UTC');

        return round(($wall->getTimestamp() - CarbonImmutable::parse('1899-12-30 00:00:00', 'UTC')->getTimestamp()) / 86400, 8);
    }

    public function text(): string
    {
        return $this->at->format($this->withTime ? 'Y-m-d H:i' : 'Y-m-d');
    }
}
