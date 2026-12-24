<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Data\ActionCall;

/**
 * Lo que el cliente lee antes de confirmar, cuando nadie escribió un texto propio (0.90.0): qué se va a hacer y los datos que dio, uno por
 * renglón y como los lee una persona.
 */
final class AskedSummary
{
    /** Lo que cabe en un mensaje con botones. */
    private const MAX = 800;

    /** @param  string  $intro  «Voy a anotar esto:» */
    public static function text(string $intro, ActionCall $call): string
    {
        $said = [];
        foreach ($call->action->fieldList() as $f) {
            if (($value = self::seen($call->values[$f['key']] ?? null, $f['type'])) !== '') {
                $said[$f['label']] = $value;
            }
        }
        if ($said === []) {
            return __('Voy a dejar anotados tus datos para que el equipo te contacte. ¿Está bien?');
        }
        $each = intdiv(self::MAX, count($said));
        $lines = array_map(fn (string $label, string $value): string => '• '.mb_strimwidth($label.': '.$value, 0, $each, '…'), array_map(strval(...), array_keys($said)), $said);

        return $intro."\n".implode("\n", $lines)."\n\n".__('¿Está bien?');
    }

    /** Un dato como lo lee una persona. */
    public static function seen(mixed $value, string $type): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? __('Sí') : __('No'),
            is_float($value) => rtrim(rtrim(number_format($value, 2, ',', '.'), '0'), ','),
            $type === 'date' && is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) === 1 => $m[3].'/'.$m[2].'/'.$m[1],
            default => trim(ActionTemplate::scalar($value)),
        };
    }
}
