<?php

declare(strict_types=1);

namespace App\Domain\Recommendations\Support;

use App\Domain\Onsite\Support\ReadableColor;
use App\Domain\Workspaces\Models\Workspace;

/**
 * El color de la tienda para los espacios del sitio (0.30.0, revisión de módulos W2): «avísame», las recomendaciones,
 * el banner de estilo «marca» y «Mis recompensas» se pintan con el color de la marca del negocio
 * (`workspaces.brand_kit.color`, el que eligió la persona o se tomó de su web) y el texto que se lee encima (4,5:1,
 * `ReadableColor`). Va en `theme` de primer nivel de `widgets.json` solo si el negocio tiene color; si no, el navegador
 * usa el del tema del sitio (`siteColor()` en `tracker/widgets/lib/color.ts`) y, sin él, el de siempre.
 */
final class StoreTheme
{
    /** @return array{accent: string, accent_text: string}|null */
    public static function for(Workspace $workspace): ?array
    {
        $kit = $workspace->brand_kit;
        $color = is_array($kit) ? ($kit['color'] ?? null) : null;
        if (! is_string($color) || preg_match('/^#[0-9A-Fa-f]{6}$/', $color) !== 1) {
            return null;
        }
        $color = strtoupper($color);

        return ['accent' => $color, 'accent_text' => ReadableColor::on($color, '#FFFFFF')];
    }
}
