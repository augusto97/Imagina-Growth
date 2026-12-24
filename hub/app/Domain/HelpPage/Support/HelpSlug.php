<?php

declare(strict_types=1);

namespace App\Domain\HelpPage\Support;

use Illuminate\Support\Str;

/**
 * El final de la dirección de una respuesta (0.91.0): `/ayuda/cuanto-tarda-el-envio`. Sale del título la primera vez que se muestra y **no
 * cambia más**, ni si cambia el título ni si se quita y se vuelve a mostrar: un enlace que alguien guardó o compartió sigue abriendo lo mismo.
 */
final class HelpSlug
{
    public const MAX = 60;

    /** Las direcciones de las políticas de la ficha y las que usa la página. */
    public const RESERVED = ['tema', 'buscar', 'envios', 'cambios-y-devoluciones', 'medios-de-pago', 'horarios', 'donde-atienden', 'cancelaciones-y-cambios'];

    public static function from(string $title): string
    {
        $slug = Str::slug($title, '-', 'es');
        if (strlen($slug) > self::MAX) {
            $cut = substr($slug, 0, self::MAX + 1);
            $slug = substr($cut, 0, (int) strrpos($cut, '-') ?: self::MAX);
        }

        return trim($slug, '-') ?: 'respuesta';
    }

    /** @param  list<string>  $taken  las que ya usa ese negocio */
    public static function free(string $title, array $taken): string
    {
        $base = self::from($title);
        $slug = $base;
        for ($n = 2; in_array($slug, self::RESERVED, true) || in_array($slug, $taken, true); $n++) {
            $slug = $base.'-'.$n;
        }

        return $slug;
    }

    /** Lo que llegó en una dirección, como se guarda: sin mayúsculas ni el punto o el paréntesis que se pegó al copiarla. */
    public static function clean(string $slug): string
    {
        return trim((string) preg_replace('/[^a-z0-9-]+/', '', strtolower(Str::ascii(rawurldecode($slug)))), '-');
    }
}
