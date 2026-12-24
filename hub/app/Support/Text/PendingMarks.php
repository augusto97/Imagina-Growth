<?php

declare(strict_types=1);

namespace App\Support\Text;

/**
 * Lo que falta por completar en una pieza que llegó de otro negocio (0.94.0, docs/diseno/para-la-agencia.md §2): donde había algo del
 * origen quedó una marca que se entiende («Escríbenos al [teléfono]»). Mientras quede una, ese texto no sale a ningún cliente: lo revisan
 * los mensajes (`TemplateChecks`), las automatizaciones (`GraphValidator`) y los popups (`WidgetValidator`).
 */
final class PendingMarks
{
    /** marca => su nombre, para contarlas en palabras */
    public const MARKS = ['[sitio]' => 'site', '[enlace]' => 'link', '[correo]' => 'email', '[teléfono]' => 'phone', '[precio]' => 'price', '[descuento]' => 'discount',
        '[cupón]' => 'coupon', '[horario]' => 'hours', '[dirección]' => 'address', '[persona]' => 'person', '[imagen]' => 'image'];

    /** @return array<string, int> marca => cuántas veces está en lo que alguien va a leer */
    public static function in(mixed $value): array
    {
        $out = [];
        $walk = function (mixed $v) use (&$walk, &$out): void {
            if (is_array($v)) {
                array_walk($v, fn (mixed $x) => $walk($x));
            } elseif (is_string($v) && str_contains($v, '[') && preg_match_all('/\[(?:sitio|enlace|correo|teléfono|precio|descuento|cupón|horario|dirección|persona|imagen)\]/u', $v, $m) > 0) {
                foreach ($m[0] as $mark) {
                    $out[$mark] = ($out[$mark] ?? 0) + 1;
                }
            }
        };
        $walk($value);

        return $out;
    }

    /**
     * «1 enlace y 2 teléfonos».
     *
     * @param  array<string, int>  $marks
     */
    public static function words(array $marks): string
    {
        $parts = [];
        foreach (self::MARKS as $mark => $name) {
            if (($marks[$mark] ?? 0) > 0) {
                $parts[] = trans_choice('pending.'.$name, $marks[$mark], ['count' => $marks[$mark]]);
            }
        }
        $last = array_pop($parts);

        return $parts === [] ? (string) $last : __('pending.and', ['list' => implode(', ', $parts), 'last' => $last]);
    }

    /** «Falta completar: 1 enlace y 1 teléfono…», o null si no falta nada. */
    public static function message(mixed $value): ?string
    {
        $marks = self::in($value);

        return $marks === [] ? null : (string) __('pending.message', ['what' => self::words($marks), 'mark' => array_key_first($marks)]);
    }
}
