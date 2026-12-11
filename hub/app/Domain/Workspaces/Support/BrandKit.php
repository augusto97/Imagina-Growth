<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Support;

use App\Domain\Onsite\Support\ReadableColor;
use App\Domain\Templates\Support\BusinessProfile;
use App\Domain\Workspaces\Models\Workspace;

/**
 * El kit de marca del negocio (modulos.md M01, 0.30.0, revisión de módulos A10): **la** lectura del color y del logo que
 * usan por defecto el chat de la web, los widgets nuevos y los correos de la biblioteca. Vive en `workspaces.brand_kit`:
 *
 * - `color`: `#RRGGBB` que eligió la persona (o que se tomó de su web y aún no revisó).
 * - `logo`: el archivo subido (`BrandLogo`, PNG sin metadatos en el disco privado) o el que se bajó de su web.
 * - `detected`: lo que se leyó de la portada (`DetectBrandKit`): `url`, `at`, `status` (`ok`, `empty`, `failed`),
 *   `color`, `colors` (la paleta), `logo_url`, `logo_source`, `applied` (lo que llenó porque estaba vacío) y `reviewed`
 *   (la persona ya lo confirmó o lo cambió: no se le vuelve a preguntar).
 *
 * Lo que la persona guardó nunca se pisa: la lectura de la web solo llena lo vacío. El logo efectivo es el subido, si no
 * la dirección escrita en «Tu marca y contacto» (`business_profile.logo_url`).
 */
final class BrandKit
{
    /** El color de los widgets y del chat cuando el negocio no tiene color (el de siempre). */
    public const FALLBACK = '#4F46E5';

    /** El verde de WhatsApp del botón (W9): oscuro, para que el texto blanco se lea (4,3:1 el de antes, 5:1 este). */
    public const WHATSAPP_GREEN = '#13803A';

    public const DETECT_STATUSES = ['ok', 'empty', 'failed'];

    /** @return array<string, mixed> */
    public static function raw(Workspace $workspace): array
    {
        $kit = $workspace->brand_kit;

        return is_array($kit) ? $kit : [];
    }

    /** El color de la marca (`#RRGGBB` en mayúsculas) o null si el negocio no tiene. */
    public static function color(Workspace $workspace): ?string
    {
        return self::hex(self::raw($workspace)['color'] ?? null);
    }

    /** El color de la marca o el de siempre. */
    public static function colorOrFallback(Workspace $workspace): string
    {
        return self::color($workspace) ?? self::FALLBACK;
    }

    /** El texto que se lee sobre el color de la marca (blanco o casi negro, `ReadableColor`). */
    public static function textOn(string $color): string
    {
        return ReadableColor::on($color, '#FFFFFF');
    }

    /** El archivo del logo subido (o bajado de la web), si existe. */
    public static function logoFile(Workspace $workspace): ?string
    {
        $file = self::raw($workspace)['logo'] ?? null;

        return is_string($file) && BrandLogo::exists($file) ? $file : null;
    }

    /** La dirección pública del logo efectivo: el subido, si no el escrito en «Tu marca y contacto», si no vacío. */
    public static function logoUrl(Workspace $workspace): string
    {
        $file = self::logoFile($workspace);
        if ($file !== null) {
            return BrandLogo::url($file);
        }

        return trim(BusinessProfile::for($workspace)['logo_url']);
    }

    /**
     * El kit para la SPA (Configuración → Tu negocio).
     *
     * @return array{color: string|null, text: string|null, logo_url: string, logo_uploaded: bool, logo_typed: string, detected: array<string, mixed>|null}
     */
    public static function present(Workspace $workspace): array
    {
        $raw = self::raw($workspace);
        $detected = is_array($raw['detected'] ?? null) ? $raw['detected'] : null;
        if ($detected !== null) {
            $detected = [
                'url' => is_string($detected['url'] ?? null) ? $detected['url'] : null,
                'at' => is_string($detected['at'] ?? null) ? $detected['at'] : null,
                'status' => in_array($detected['status'] ?? null, self::DETECT_STATUSES, true) ? $detected['status'] : 'empty',
                'color' => self::hex($detected['color'] ?? null),
                'colors' => self::palette($detected['colors'] ?? []),
                'logo_url' => is_string($detected['logo_url'] ?? null) ? $detected['logo_url'] : null,
                'logo_source' => is_string($detected['logo_source'] ?? null) ? $detected['logo_source'] : null,
                'applied' => array_values(array_intersect((array) ($detected['applied'] ?? []), ['color', 'logo'])),
                'reviewed' => (bool) ($detected['reviewed'] ?? false),
                'running' => (bool) ($detected['running'] ?? false),
            ];
        }

        $color = self::color($workspace);

        return [
            'color' => $color,
            'text' => $color !== null ? self::textOn($color) : null,
            'logo_url' => self::logoUrl($workspace),
            'logo_uploaded' => self::logoFile($workspace) !== null,
            'logo_typed' => trim(BusinessProfile::for($workspace)['logo_url']),
            'detected' => $detected,
        ];
    }

    /**
     * El diseño de fábrica de un widget nuevo con el color de la marca (`CreateWidget`): el botón de los formularios,
     * el fondo de la barra y el color del chat. El botón de WhatsApp sigue verde (W9: se elige en el editor). Lo que
     * pidió quien lo crea (`$overrides`) gana.
     *
     * @param  array<string, mixed>  $design
     * @return array<string, mixed>
     */
    public static function widgetDesign(string $kind, array $design, ?string $color): array
    {
        if ($color === null || $kind === 'wa_widget') {
            return $design;
        }
        $on = self::textOn($color);
        if ($kind === 'web_chat') {
            return ['color' => $color] + $design;
        }
        if (! is_array($design['theme'] ?? null)) {
            return $design;
        }
        $theme = $design['theme'];
        if ($kind === 'bar') {
            // La barra entera del color de la marca, con el botón del color del texto (contraste a la inversa).
            $theme = ['background' => $color, 'text' => $on, 'accent' => $on, 'accent_text' => $color] + $theme;
        } else {
            $theme = ['accent' => $color, 'accent_text' => $on] + $theme;
        }
        $design['theme'] = $theme;

        return $design;
    }

    /** `#RRGGBB` en mayúsculas o null. */
    public static function hex(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^#[0-9A-Fa-f]{6}$/', $value) === 1 ? strtoupper($value) : null;
    }

    /** @return list<string> hasta 6 colores válidos, sin repetir */
    public static function palette(mixed $colors): array
    {
        $out = [];
        foreach (is_array($colors) ? $colors : [] as $color) {
            $hex = self::hex($color);
            if ($hex !== null && ! in_array($hex, $out, true)) {
                $out[] = $hex;
            }
        }

        return array_slice($out, 0, 6);
    }
}
