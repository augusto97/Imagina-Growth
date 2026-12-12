<?php

declare(strict_types=1);

namespace App\Domain\Platform\Branding;

/**
 * La marca que pinta una página del panel: la de la plataforma y, encima, la de la agencia si aplica. `source` dice de
 * dónde salió la agencia: `domain` (su dominio propio: la SPA no la cambia al navegar) o `workspace` (el espacio de
 * trabajo de la URL: la SPA la cambia al pasar a otro).
 */
final class ResolvedBrand
{
    /**
     * @param  array{name: string, logo_url: string|null, color: string|null, css: string, favicon: string, mark_color: string}|null  $agency
     * @param  'platform'|'domain'|'workspace'  $source
     */
    public function __construct(
        public readonly PlatformBrand $platform,
        public readonly ?array $agency,
        public readonly string $source,
    ) {}

    public function name(): string
    {
        return $this->agency['name'] ?? $this->platform->name();
    }

    public function css(): string
    {
        return $this->agency['css'] ?? $this->platform->css();
    }

    public function faviconUrl(): string
    {
        return $this->agency['favicon'] ?? $this->platform->faviconUrl();
    }

    /** El ícono de la pantalla de inicio de iOS (PNG que llena el cuadro: iOS le redondea las esquinas). */
    public function touchIconUrl(): ?string
    {
        return $this->agency === null
            ? $this->platform->touchIconUrl()
            : AppIcons::markUrl($this->agency['mark_color'], $this->agency['name'], 192, true);
    }

    /** Una clave del estilo que pintó el servidor: la SPA no lo vuelve a escribir si es el mismo. */
    public function cssKey(): string
    {
        return $this->agency !== null ? 'agency:'.($this->agency['color'] ?? 'platform').':'.$this->platform->radius : 'platform';
    }

    /**
     * `window.igrRuntime.brand`.
     *
     * @return array<string, mixed>
     */
    public function runtime(): array
    {
        return [
            'name' => $this->name(),
            'layer' => $this->agency !== null ? 'agency' : 'platform',
            'source' => $this->source,
            'css_key' => $this->cssKey(),
            'default_theme' => $this->platform->defaultTheme,
            'platform' => $this->platform->runtime(),
            'agency' => $this->agency,
        ];
    }
}
