<?php

declare(strict_types=1);

namespace App\Domain\Reviews\Support;

use App\Domain\Recommendations\Support\StoreTheme;
use App\Domain\Templates\Support\BusinessProfile;
use App\Domain\Workspaces\Models\Workspace;

/**
 * La marca de las páginas públicas de reseñas y encuestas (`reviews/layout.blade.php`: el formulario `/r/{token}`,
 * «Escribir reseña», las gracias y el NPS): el nombre y el logo de «Tu negocio» y, desde la 0.34.0 (revisión de módulos
 * W10), el color de la marca (`StoreTheme`: `BrandKit::color` ya validado como #RRGGBB y el texto que se lee encima).
 * Sin color, el azul de siempre.
 */
final class ReviewPageBrand
{
    /** @return array{brand: string, logo: string|null, accent: string|null, accentText: string|null} */
    public static function for(?Workspace $workspace): array
    {
        if ($workspace === null) {
            return ['brand' => 'Imagina Growth', 'logo' => null, 'accent' => null, 'accentText' => null];
        }
        $profile = BusinessProfile::for($workspace);
        $theme = StoreTheme::for($workspace);
        $logo = BusinessProfile::logo($workspace);

        return [
            'brand' => $profile['name'] !== '' ? $profile['name'] : (string) $workspace->name,
            'logo' => $logo !== '' ? $logo : null,
            'accent' => $theme !== null && preg_match('/^#[0-9A-Fa-f]{6}$/', $theme['accent']) === 1 ? $theme['accent'] : null,
            'accentText' => $theme !== null && preg_match('/^#[0-9A-Fa-f]{6}$/', $theme['accent_text']) === 1 ? $theme['accent_text'] : null,
        ];
    }
}
