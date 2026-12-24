<?php

declare(strict_types=1);

namespace App\Domain\Platform\Branding;

use App\Domain\Agency\Reports\MonthlyReportPdf;
use App\Domain\Workspaces\Data\BrandingData;

/**
 * La marca de los correos que manda la plataforma (0.87.0): el logo o el nombre de arriba, el color del botón y el pie. Es la de la
 * agencia si el negocio es suyo y, si no, la de Plataforma → Marca. Antes todos llevaban arriba y abajo el nombre con el que se instaló
 * la app, también los de una agencia con marca blanca. La usan las vistas de `resources/views/vendor/mail`.
 */
final class MailBrand
{
    private function __construct(
        public readonly string $name,
        public readonly ?string $logoUrl,   // solo PNG, JPG o WebP: los correos no muestran SVG
        public readonly string $url,
        public readonly string $color,
        public readonly string $footer,
    ) {}

    public static function for(?BrandingData $brand = null): self
    {
        $platform = app(PlatformBrandStore::class)->current();
        $own = $brand !== null && $brand->fromAgency;
        $name = trim((string) $brand?->name) !== '' ? (string) $brand?->name : $platform->name();
        $app = rtrim((string) config('app.url'), '/');
        $logo = $own ? $brand->logoUrl : $platform->absoluteLogoUrl();
        $logo = $logo !== null && str_starts_with($logo, '/') ? $app.$logo : $logo;   // un correo necesita la dirección completa

        return new self(
            name: $name,
            logoUrl: $logo !== null && preg_match('~^https?://.+\.(png|jpe?g|webp)$~i', $logo) === 1 ? $logo : null,
            url: ($brand->panelUrl ?? null) ?: $app,
            color: MonthlyReportPdf::barColor($own ? $brand->primaryColor : $platform->markColor()),
            footer: implode(' · ', array_filter([
                $name,
                $own && ! $brand->whiteLabel ? (string) __('con :platform', ['platform' => $platform->name()]) : null,
                $brand?->supportEmail,
            ])),
        );
    }
}
