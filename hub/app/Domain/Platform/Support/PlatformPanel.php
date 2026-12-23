<?php

declare(strict_types=1);

namespace App\Domain\Platform\Support;

/**
 * La dirección del panel de la plataforma para un correo o al volver de otra página (0.84.0). `/plataforma` abre dentro del
 * negocio propio de quien entra o, si no tiene, sola: sirve para cualquiera que administre la plataforma.
 */
final class PlatformPanel
{
    /** Con la pestaña (`tabs.ts`) y, en Ajustes, la sección. */
    public static function path(string $tab = '', string $section = ''): string
    {
        $query = array_filter(['pestana' => $tab, 'seccion' => $section], fn (string $v) => $v !== '');

        return '/plataforma'.($query === [] ? '' : '?'.http_build_query($query));
    }

    public static function url(string $tab = '', string $section = ''): string
    {
        return rtrim((string) config('app.url'), '/').self::path($tab, $section);
    }
}
