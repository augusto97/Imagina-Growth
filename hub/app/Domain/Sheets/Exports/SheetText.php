<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Exports;

use App\Domain\Sheets\Data\SheetDate;
use App\Domain\Workspaces\Models\Workspace;

/** Cómo se ve un valor en la hoja: para la vista previa, y para saber si una columna a la que le cambiaron el título es la nuestra. */
final class SheetText
{
    /** Como lo va a mostrar Google con el formato de la columna y el país del negocio. */
    public static function show(string|int|float|bool|SheetDate|null $value, string $kind, int $decimals, Workspace $workspace): string
    {
        [$point, $thousands] = in_array(strtoupper((string) $workspace->country), ['CO', 'VE', 'AR', 'CL', 'EC', 'BR', 'UY', 'PY'], true) ? [',', '.'] : ['.', ','];

        return match (true) {
            $value === null => '',
            $value instanceof SheetDate => $value->at->format($value->withTime ? 'd/m/Y H:i' : 'd/m/Y'),
            is_bool($value) => (string) __($value ? 'Sí' : 'No'),
            is_string($value) => $value,
            default => $kind === 'money' ? number_format((float) $value, $decimals, $point, $thousands) : (string) $value,
        };
    }

    /** Lo mismo para un valor y para lo que se ve en su celda, con el formato que le haya puesto la persona: las cifras de un número, el día de una fecha. */
    public static function core(string|int|float|bool|SheetDate|null $value, string $kind): string
    {
        $text = match (true) {
            $value instanceof SheetDate => $value->at->format('dmY'),
            is_int($value), is_float($value) => number_format((float) $value, 2, '', ''),
            default => (string) $value,
        };
        $digits = (string) preg_replace('/\D+/', '', $text);

        return match ($kind) {
            'number', 'money' => $digits === '' ? '' : (rtrim($digits, '0') ?: '0'),
            'date', 'datetime' => substr($digits, 0, 8),
            default => SheetLayout::plain($text),
        };
    }

    /** ¿Ese texto de la hoja es este valor? Los números y las fechas se comparan por sus cifras: la persona les pudo cambiar el formato. */
    public static function same(string|int|float|bool|SheetDate|null $value, string $shown): bool
    {
        $digits = (string) preg_replace('/\D+/', '', $shown);

        return match (true) {
            $value === null => trim($shown) === '',
            $value instanceof SheetDate => $digits !== '' && in_array($digits, [$value->at->format('dmYHi'), $value->at->format('dmYHis'), $value->at->format('dmY')], true),
            is_bool($value) => false,
            is_string($value) => SheetLayout::plain($value) === SheetLayout::plain($shown),
            default => $digits !== '' && in_array($digits, array_map(fn (int $d): string => (string) preg_replace('/\D+/', '', number_format((float) $value, $d, '', '')), [0, 1, 2]), true),
        };
    }
}
