<?php

declare(strict_types=1);

namespace App\Domain\Platform\Branding;

/**
 * La marca de la plataforma (Plataforma → Marca): el nombre, las imágenes y los estilos del panel. Sin nada guardado es
 * la de fábrica (Imagina Growth, iris, esquinas suaves, tema del sistema) y no se inyecta ningún estilo: manda app.css.
 *
 * Las imágenes se sirven por `/marca/{archivo}` con el hash de su contenido en el nombre (caché de un año); el favicon
 * que no se subió sale del ícono o se genera (`/marca/auto.svg`, la marca de fábrica o la inicial en el color).
 */
final class PlatformBrand
{
    public const FACTORY_NAME = 'Imagina Growth';

    public const RADII = ['sharp', 'soft', 'round'];

    public const THEMES = ['light', 'dark', 'system'];

    /** Las imágenes que se suben, cada una con su columna. */
    public const ASSETS = ['logo_light', 'logo_dark', 'icon', 'favicon'];

    /** @var array<string, mixed>|null */
    private ?array $paletteMemo = null;

    public function __construct(
        public readonly ?string $customName = null,
        public readonly ?string $logoLight = null,
        public readonly ?string $logoDark = null,
        public readonly ?string $icon = null,
        public readonly ?string $icon192 = null,
        public readonly ?string $icon512 = null,
        public readonly ?string $favicon = null,
        public readonly ?string $primaryColor = null,
        public readonly ?string $accentColor = null,
        public readonly string $radius = 'soft',
        public readonly string $defaultTheme = 'system',
    ) {}

    /** @param array<string, mixed> $row la fila de `platform_branding` */
    public static function fromRow(array $row): self
    {
        $str = static fn (string $key): ?string => is_string($row[$key] ?? null) && $row[$key] !== '' ? (string) $row[$key] : null;
        $color = static fn (string $key): ?string => ($v = $str($key)) !== null && preg_match('/^#[0-9A-F]{6}$/i', $v) === 1 ? strtoupper($v) : null;

        return new self(
            customName: ($n = $str('name')) !== null ? trim($n) : null,
            logoLight: $str('logo_light'),
            logoDark: $str('logo_dark'),
            icon: $str('icon'),
            icon192: $str('icon_192'),
            icon512: $str('icon_512'),
            favicon: $str('favicon'),
            primaryColor: $color('primary_color'),
            accentColor: $color('accent_color'),
            radius: in_array($row['radius'] ?? null, self::RADII, true) ? (string) $row['radius'] : 'soft',
            defaultTheme: in_array($row['default_theme'] ?? null, self::THEMES, true) ? (string) $row['default_theme'] : 'system',
        );
    }

    public function name(): string
    {
        return $this->customName ?? self::FACTORY_NAME;
    }

    /** Si todo sigue de fábrica (nada que inyectar ni que cambiar). */
    public function isFactory(): bool
    {
        return $this->customName === null && $this->logoLight === null && $this->logoDark === null && $this->icon === null
            && $this->favicon === null && $this->primaryColor === null && $this->accentColor === null
            && $this->radius === 'soft' && $this->defaultTheme === 'system';
    }

    /** Si cambió el color (o el acento): solo entonces se inyectan los tokens. */
    public function hasColors(): bool
    {
        return $this->primaryColor !== null || $this->accentColor !== null;
    }

    /**
     * Los tokens derivados del color, o null si el color es el de fábrica (manda app.css).
     *
     * @return array{light: array<string, array{0: float, 1: float, 2: float}>, dark: array<string, array{0: float, 1: float, 2: float}>, adjusted: array{primary: bool, accent: bool}, swatches: array{primary: string, accent: string|null}}|null
     */
    public function palette(): ?array
    {
        if (! $this->hasColors()) {
            return null;
        }

        /** @var array{light: array<string, array{0: float, 1: float, 2: float}>, dark: array<string, array{0: float, 1: float, 2: float}>, adjusted: array{primary: bool, accent: bool}, swatches: array{primary: string, accent: string|null}} */
        return $this->paletteMemo ??= BrandPalette::derive($this->primaryColor ?? BrandPalette::FACTORY_PRIMARY, $this->accentColor);
    }

    /** El CSS que va en el HTML del panel (vacío si todo es de fábrica). */
    public function css(): string
    {
        return BrandPalette::css($this->palette(), $this->radius);
    }

    /** El color con que se generan el favicon y la inicial: el ajustado (el que se ve en el panel). */
    public function markColor(): string
    {
        return $this->palette()['swatches']['primary'] ?? BrandPalette::FACTORY_PRIMARY;
    }

    public static function assetPath(string $file): string
    {
        return '/marca/'.$file;
    }

    public function logoLightUrl(): ?string
    {
        return $this->logoLight !== null ? self::assetPath($this->logoLight) : null;
    }

    public function logoDarkUrl(): ?string
    {
        return $this->logoDark !== null ? self::assetPath($this->logoDark) : null;
    }

    public function iconUrl(): ?string
    {
        return $this->icon !== null ? self::assetPath($this->icon) : null;
    }

    /** El favicon: el subido, si no el ícono (su PNG chico si lo hay), si no uno generado. */
    public function faviconUrl(): string
    {
        if ($this->favicon !== null) {
            return self::assetPath($this->favicon);
        }
        if ($this->icon192 !== null) {
            return self::assetPath($this->icon192);
        }
        if ($this->icon !== null) {
            return self::assetPath($this->icon);
        }

        return BrandMark::autoUrl($this->markColor(), $this->customName !== null ? $this->name() : null);
    }

    /**
     * El ícono de la pantalla de inicio de iOS (PNG): el del ícono subido, el generado con el color y la inicial
     * (`AppIcons`, lleno: iOS le redondea las esquinas) o el de fábrica, si nada cambió. Un ícono subido solo en SVG
     * no tiene (iOS no lo lee).
     */
    public function touchIconUrl(): ?string
    {
        if ($this->icon192 !== null) {
            return self::assetPath($this->icon192);
        }
        if ($this->icon !== null) {
            return null;
        }

        return $this->customName === null && ! $this->hasColors()
            ? '/inbox-icon-192.png'
            : AppIcons::markUrl($this->markColor(), $this->customName !== null ? $this->name() : null, 192, true);
    }

    /** Un logo para los correos y los PDF del sistema (URL absoluta; el de fondo claro). */
    public function absoluteLogoUrl(): ?string
    {
        $path = $this->logoLightUrl() ?? $this->iconUrl();

        return $path !== null ? rtrim((string) config('app.url'), '/').$path : null;
    }

    /**
     * Lo que guarda la caché (sin la paleta, que se calcula en el proceso).
     *
     * @return array<string, string|null>
     */
    public function toRow(): array
    {
        return [
            'name' => $this->customName, 'logo_light' => $this->logoLight, 'logo_dark' => $this->logoDark, 'icon' => $this->icon,
            'icon_192' => $this->icon192, 'icon_512' => $this->icon512, 'favicon' => $this->favicon,
            'primary_color' => $this->primaryColor, 'accent_color' => $this->accentColor,
            'radius' => $this->radius, 'default_theme' => $this->defaultTheme,
        ];
    }

    /**
     * Lo que ve Plataforma → Marca.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $palette = $this->palette();

        return [
            'name' => $this->customName,
            'display_name' => $this->name(),
            'factory_name' => self::FACTORY_NAME,
            'primary_color' => $this->primaryColor,
            'accent_color' => $this->accentColor,
            'radius' => $this->radius,
            'default_theme' => $this->defaultTheme,
            'assets' => [
                'logo_light' => $this->logoLightUrl(),
                'logo_dark' => $this->logoDarkUrl(),
                'icon' => $this->iconUrl(),
                'favicon' => $this->favicon !== null ? self::assetPath($this->favicon) : null,
            ],
            'favicon_url' => $this->faviconUrl(),
            'icon_sizes' => ['192' => $this->icon192 !== null, '512' => $this->icon512 !== null],
            'adjusted' => $palette['adjusted'] ?? ['primary' => false, 'accent' => false],
            'swatches' => $palette['swatches'] ?? ['primary' => null, 'accent' => null],
            'factory' => $this->isFactory(),
            'factory_primary' => BrandPalette::FACTORY_PRIMARY,
        ];
    }

    /**
     * Lo que lleva `window.igrRuntime.brand.platform`: la SPA vuelve a la marca de la plataforma al salir de una
     * agencia sin pedir nada.
     *
     * @return array<string, mixed>
     */
    public function runtime(): array
    {
        return [
            'name' => $this->name(),
            'custom' => $this->customName !== null,
            'logo_light' => $this->logoLightUrl(),
            'logo_dark' => $this->logoDarkUrl(),
            'icon' => $this->iconUrl(),
            'favicon' => $this->faviconUrl(),
            'color' => $this->markColor(),
            'radius' => $this->radius,
            'css' => $this->css(),
        ];
    }
}
