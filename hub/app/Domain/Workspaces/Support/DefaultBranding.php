<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Support;

use App\Domain\Platform\Branding\PlatformBrandStore;
use App\Domain\Workspaces\Contracts\Branding;
use App\Domain\Workspaces\Data\BrandingData;
use App\Domain\Workspaces\Models\Workspace;

/**
 * La marca de la plataforma (Plataforma → Marca: nombre y logo; Imagina Growth de fábrica), sin marca blanca. El color
 * sigue siendo el de lo que ve el cliente final (páginas de captura, reservas, cotizador, PDF): el del panel no cambia
 * esas páginas.
 */
final class DefaultBranding implements Branding
{
    public function for(Workspace $workspace): BrandingData
    {
        $platform = app(PlatformBrandStore::class)->current();

        return new BrandingData(
            name: $platform->name(),
            logoUrl: $platform->absoluteLogoUrl(),
            primaryColor: '#2563EB',
            senderName: (string) config('mail.from.name', $platform->name()),
            senderEmail: (string) config('mail.from.address'),
            supportEmail: null,
            panelUrl: rtrim((string) config('app.url'), '/'),
            whiteLabel: false,
        );
    }
}
