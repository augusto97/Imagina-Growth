<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Support;

use App\Domain\Connections\Support\GoogleProject;

/**
 * «Elegir una de tu Google» (0.90.0): la ventana de Google para escoger un archivo (Google Picker). Hace falta una clave de API de la
 * plataforma (Plataforma → Ajustes → Google) y el número del proyecto, que casi siempre es el del ID de cliente. Mientras falte, al negocio
 * se le ofrece crear la hoja y no se le habla de esto.
 */
final class SheetsPicker
{
    /** De donde el panel carga el guion de Google, solo si la ventana se puede usar (`PanelCsp`). */
    public const SCRIPT_HOST = 'https://apis.google.com';

    public static function ready(): bool
    {
        return self::key() !== null && self::project() !== null;
    }

    /** Es pública por diseño (viaja al navegador): se protege en Google Cloud limitándola a la dirección del panel. */
    public static function key(): ?string
    {
        return self::text('picker_key');
    }

    public static function project(): ?string
    {
        return self::text('project_number') ?? GoogleProject::number();
    }

    private static function text(string $key): ?string
    {
        $value = trim((string) config('igr-connections.google.'.$key));

        return $value !== '' ? $value : null;
    }
}
