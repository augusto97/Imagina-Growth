<?php

declare(strict_types=1);

namespace App\Domain\Recommendations\Support;

use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BrandKit;

/**
 * El color de la tienda para los espacios del sitio (0.30.0, revisión de módulos W2): «avísame», las recomendaciones,
 * el banner de estilo «marca» y «Mis recompensas» se pintan con el color de la marca del negocio
 * (`BrandKit::color`, el que eligió la persona o se tomó de su web) y el texto que se lee encima (4,5:1,
 * `ReadableColor`). Va en `theme` de primer nivel de `widgets.json` solo si el negocio tiene color; si no, el navegador
 * usa el del tema del sitio (`siteColor()` en `tracker/widgets/lib/color.ts`) y, sin él, el de siempre.
 */
final class StoreTheme
{
    /** @return array{accent: string, accent_text: string}|null */
    public static function for(Workspace $workspace): ?array
    {
        $color = BrandKit::color($workspace);
        if ($color === null) {
            return null;
        }

        return ['accent' => $color, 'accent_text' => BrandKit::textOn($color)];
    }
}
