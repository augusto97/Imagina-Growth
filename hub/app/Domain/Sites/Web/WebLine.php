<?php

declare(strict_types=1);

namespace App\Domain\Sites\Web;

use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;

/**
 * La línea de código que se pega una vez en una web que no es de WordPress (0.95.0, docs/diseno/en-cualquier-web.md §2). Es igual para todos los
 * visitantes y no cambia nunca: lo que se ajusta en la app viaja en el archivo que carga. Con la marca de la agencia sale de su dominio.
 */
final class WebLine
{
    /** El archivo que carga la línea. */
    public static function url(Site $site): string
    {
        return BookingSettings::origin(Workspace::query()->findOrFail($site->workspace_id)).self::path($site);
    }

    /** Lo que se copia y se pega. */
    public static function code(Site $site): string
    {
        return '<script async src="'.e(self::url($site)).'"></script>';
    }

    /**
     * ¿Ese HTML trae la línea de esta web? Vale también si la carga desde otra dirección nuestra (la de antes de que la agencia tuviera dominio) o si
     * la plataforma le cambió los atributos.
     */
    public static function in(string $html, Site $site): bool
    {
        return str_contains(html_entity_decode($html, ENT_QUOTES | ENT_HTML5), self::path($site));
    }

    private static function path(Site $site): string
    {
        return '/p/'.$site->public_key.'/web.js';
    }
}
