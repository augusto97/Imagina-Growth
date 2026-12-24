<?php

declare(strict_types=1);

namespace App\Domain\Flows\Graph;

use App\Support\Money\NumberStyle;
use Carbon\CarbonImmutable;

/** Duraciones de las esperas: `{value: 3, unit: "hours"}`. */
final class Durations
{
    public const UNITS = ['minutes' => 60, 'hours' => 3600, 'days' => 86400];

    /** Segundos entre 1 minuto y 365 días, o null si no es válida. */
    public static function seconds(mixed $duration): ?int
    {
        if (! is_array($duration)) {
            return null;
        }
        $value = $duration['value'] ?? null;
        $unit = $duration['unit'] ?? null;
        if (! is_numeric($value) || ! is_string($unit) || ! isset(self::UNITS[$unit])) {
            return null;
        }
        $seconds = (int) round((float) $value * self::UNITS[$unit]);

        return $seconds >= 60 && $seconds <= 365 * 86400 ? $seconds : null;
    }

    /** «30 minutos», «1 hora», «2 días», como la escribió la persona. */
    public static function words(mixed $duration): string
    {
        $value = is_array($duration) && is_numeric($duration['value'] ?? null) ? (float) $duration['value'] : 0.0;
        $n = ['n' => NumberStyle::format($value, floor($value) === $value ? 0 : 1)];

        return match (is_array($duration) ? $duration['unit'] ?? null : null) {
            'minutes' => $value === 1.0 ? __('1 minuto') : __(':n minutos', $n),
            'hours' => $value === 1.0 ? __('1 hora') : __(':n horas', $n),
            'days' => $value === 1.0 ? __('1 día') : __(':n días', $n),
            default => '',
        };
    }

    /**
     * Los mismos segundos en la unidad más grande en la que dan justo: 86.400 son «1 día», 5.400 son «90 minutos».
     *
     * @return array{value: int, unit: 'minutes'|'hours'|'days'}
     */
    public static function of(int $seconds): array
    {
        foreach (['days', 'hours'] as $unit) {
            if ($seconds >= self::UNITS[$unit] && $seconds % self::UNITS[$unit] === 0) {
                return ['value' => intdiv($seconds, self::UNITS[$unit]), 'unit' => $unit];
            }
        }

        return ['value' => intdiv($seconds, 60), 'unit' => 'minutes'];
    }

    public static function after(CarbonImmutable $from, mixed $duration): ?CarbonImmutable
    {
        $seconds = self::seconds($duration);

        return $seconds === null ? null : $from->addSeconds($seconds);
    }
}
