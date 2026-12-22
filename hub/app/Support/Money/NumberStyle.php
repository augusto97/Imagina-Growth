<?php

declare(strict_types=1);

namespace App\Support\Money;

/**
 * Cómo se escriben las cifras en el país del negocio (0.78.0): en México, miles con coma y decimales con punto («$1,250.50»);
 * en Colombia y Venezuela, al revés («$1.250,50»). Sale del idioma del espacio de trabajo, que ya fijan `ResolveWorkspace` y
 * `SetWorkspaceContext`: así lo que se le pide a la IA y lo que revisa `NumberValidator` van siempre juntos.
 */
final class NumberStyle
{
    public static function mexican(): bool
    {
        return str_replace('-', '_', app()->getLocale()) === 'es_MX';
    }

    public static function format(float $value, int $decimals = 0): string
    {
        return self::mexican() ? number_format($value, $decimals, '.', ',') : number_format($value, $decimals, ',', '.');
    }

    /** La regla para lo que lee el dueño (informes, análisis, resúmenes). */
    public static function reportRule(): string
    {
        return 'Dinero con el signo $ y '.(self::mexican() ? 'comas' : 'puntos').' de miles ($'.self::format(1234567).'); porcentajes con '
            .(self::mexican() ? 'punto' : 'coma').' decimal ('.self::format(12.5, 1).' %).';
    }

    /** La regla para lo que lee un cliente en el chat. */
    public static function chatRule(): string
    {
        return self::mexican()
            ? 'Precios como los escribe la gente en México: $1,250 (o $1,250.50 si tiene centavos), con coma en los miles y punto en los decimales; nunca «$1.250», «MXN 1,250» ni «1250.00» (la moneda solo si hace falta aclararla).'
            : 'Precios como los escribe la gente: $17.000, no «COP 17.000» ni «17000.00» (la moneda solo si hace falta aclararla).';
    }
}
