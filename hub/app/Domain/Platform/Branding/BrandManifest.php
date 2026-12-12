<?php

declare(strict_types=1);

namespace App\Domain\Platform\Branding;

/**
 * Los manifiestos de la app instalada (la bandeja en el celular), con el nombre y el ícono de la marca: los de «Claro»
 * y «Oscuro» con el fondo de app.css (la barra de gestos de Android, systemBars.ts; la página enlaza el del modo que se
 * ve, 0.36.2) y el de antes, `/inbox.webmanifest`, sin color. Los tres con `id: "/"`: cambiar de tema o de marca no
 * instala otra app. La base es `resources/brand/manifest.json`.
 */
final class BrandManifest
{
    public const VARIANTS = ['system', 'light', 'dark'];

    /** @return array<string, mixed> */
    public static function build(ResolvedBrand $brand, string $variant): array
    {
        $base = self::base();
        $manifest = $base['manifest'];
        $name = $brand->name();
        if ($name !== PlatformBrand::FACTORY_NAME) {
            $manifest['name'] = $name.' · '.$manifest['short_name'];
        }
        $icons = self::icons($brand);
        if ($icons !== null) {
            $manifest['icons'] = $icons;
        }
        if ($variant === 'light' || $variant === 'dark') {
            $color = $base['themes'][$variant];
            // Mismo orden que los archivos de antes: los colores antes de los íconos.
            $icons = $manifest['icons'];
            unset($manifest['icons']);
            $manifest += ['background_color' => $color, 'theme_color' => $color, 'icons' => $icons];
        }

        return $manifest;
    }

    /** @return array{themes: array{light: string, dark: string}, manifest: array<string, mixed>} */
    public static function base(): array
    {
        /** @var array{themes: array{light: string, dark: string}, manifest: array<string, mixed>} */
        return json_decode((string) file_get_contents(resource_path('brand/manifest.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Los íconos de la marca, o null para dejar los de fábrica. Siempre en PNG con uno `maskable` (`AppIcons`): con
     * solo `any`, Android achica el ícono y le pone fondo blanco. Un ícono subido solo en SVG va tal cual (no hay cómo
     * pasarlo a PNG aquí).
     *
     * @return list<array<string, string>>|null
     */
    private static function icons(ResolvedBrand $brand): ?array
    {
        $p = $brand->platform;
        if ($brand->agency !== null) {
            return AppIcons::markIcons($brand->agency['mark_color'], $brand->agency['name']);
        }
        if ($p->icon192 !== null) {
            $icons = [];
            foreach (['any', 'maskable'] as $purpose) {
                foreach ([[$p->icon192, 192], [$p->icon512, 512]] as [$file, $px]) {
                    if ($file !== null) {
                        $src = $purpose === 'any' ? PlatformBrand::assetPath($file) : AppIcons::maskableUrl($file);
                        $icons[] = ['src' => $src, 'sizes' => "{$px}x{$px}", 'type' => 'image/png', 'purpose' => $purpose];
                    }
                }
            }

            return $icons;
        }
        if ($p->icon !== null) {
            return [['src' => PlatformBrand::assetPath($p->icon), 'sizes' => 'any', 'type' => BrandAssets::mimeOf($p->icon), 'purpose' => 'any']];
        }
        if ($p->customName !== null || $p->hasColors()) {
            return AppIcons::markIcons($p->markColor(), $p->customName !== null ? $p->name() : null);
        }

        return null;
    }
}
