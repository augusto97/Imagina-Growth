/*
 * La marca que pinta el panel, en capas: fábrica → Plataforma → Marca → marca blanca de la agencia (hub/CLAUDE.md §14,
 * docs/diseno/rediseno-v4.md §10). El HTML ya llega con la del servidor (`app.blade.php`: título, favicon y
 * `<style id="igr-brand">`); aquí solo se cambia al pasar a un espacio de trabajo de otra agencia, con la misma
 * derivación con AA que el hub (`brandPalette.ts`, `BrandPalette.php`). En el dominio propio de una agencia no se
 * cambia nunca: ese dominio es suyo.
 */

import { useEffect, useSyncExternalStore } from 'react';
import type { WorkspaceBranding } from '@/api/types';
import { brandCss, contrast, derivePalette, HEX_COLOR, hexToOklch } from '@/lib/brandPalette';
import { setTitleBrand } from '@/lib/pageTitle';
import { runtimeBrand, setPlatformBrand, subscribeBrand, type BrandRuntime, type PlatformBrandRuntime } from '@/lib/runtime';
import { useUi } from '@/stores/ui';

export interface PanelBrand {
    /** La clave del estilo: si es la misma que ya está, no se vuelve a escribir. */
    key: string;
    css: string;
    name: string;
    favicon: string;
}

/** La inicial de un nombre (la misma regla que `BrandMark::initial` del hub). */
export function brandInitial(name: string): string | null {
    const m = /[\p{L}\p{N}]/u.exec(name);
    return m ? m[0].toUpperCase() : null;
}

/** Blanco o casi negro sobre un color, el de más contraste (lo mismo que `BrandMark::foreground` del hub). */
export function readableOn(hex: string): string {
    const color = hexToOklch(hex);
    return contrast(color, [1, 0, 0]) >= contrast(color, [0.17, 0, 0]) ? '#FFFFFF' : '#16161D';
}

/** El favicon generado: la marca de fábrica en el color o, con nombre, su inicial (`/marca/auto.svg`). */
export function autoFavicon(color: string, name?: string | null): string {
    const params = [`c=${color.replace('#', '').toUpperCase()}`];
    const initial = name ? brandInitial(name) : null;
    if (initial) params.push(`l=${encodeURIComponent(initial)}`);
    return `/marca/auto.svg?${params.join('&')}`;
}

/** Qué marca pinta el panel en este espacio de trabajo. */
export function panelBrand(runtime: BrandRuntime, branding: WorkspaceBranding | null | undefined): PanelBrand {
    const platform = runtime.platform;
    if (runtime.source === 'domain' && runtime.agency) {
        return { key: runtime.css_key, css: runtime.agency.css, name: runtime.agency.name, favicon: runtime.agency.favicon };
    }
    if (branding?.agency && branding.white_label) {
        const color = branding.panel_color && HEX_COLOR.test(branding.panel_color) ? branding.panel_color.toUpperCase() : null;
        const palette = color ? derivePalette(color, null) : null;
        return {
            key: `agency:${color ?? 'platform'}:${platform.radius}`,
            css: palette ? brandCss(palette, platform.radius) : platform.css,
            name: branding.name,
            favicon: autoFavicon(palette?.swatches.primary ?? platform.color, branding.name),
        };
    }
    return { key: 'platform', css: platform.css, name: platform.name, favicon: platform.favicon };
}

/**
 * Escribe la marca en el documento: el estilo (si cambió la clave, o siempre con `force`), el favicon y el título (sin
 * tocar el «(3)» de los chats ni el nombre de la pantalla: `lib/pageTitle.ts`).
 */
export function applyPanelBrand(brand: PanelBrand, force = false): void {
    if (typeof document === 'undefined') return;
    let style = document.getElementById('igr-brand');
    if (!style) {
        style = document.createElement('style');
        style.id = 'igr-brand';
        document.head.appendChild(style);
    }
    if (force || style.getAttribute('data-key') !== brand.key) {
        style.textContent = brand.css;
        style.setAttribute('data-key', brand.key);
    }
    let icon = document.querySelector<HTMLLinkElement>('link[rel="icon"]');
    if (!icon) {
        icon = document.createElement('link');
        icon.rel = 'icon';
        document.head.appendChild(icon);
    }
    if (icon.getAttribute('href') !== brand.favicon) icon.setAttribute('href', brand.favicon);
    setTitleBrand(brand.name);
}

/**
 * Mantiene la marca del panel al día con el espacio de trabajo abierto (WorkspaceLayout y la bienvenida). `undefined`
 * mientras /api/me no llega: se deja la que pintó el servidor (no parpadea).
 */
export function useBrandSync(branding: WorkspaceBranding | null | undefined): void {
    const loaded = branding !== undefined;
    const name = branding?.name;
    const agency = branding?.agency;
    const whiteLabel = branding?.white_label;
    const color = branding?.panel_color;
    useEffect(() => {
        if (!loaded) return;
        shownBranding = { name: name ?? '', logo_url: null, primary_color: null, white_label: whiteLabel ?? false, agency, panel_color: color };
        applyPanelBrand(panelBrand(runtimeBrand(), shownBranding));
    }, [loaded, name, agency, whiteLabel, color]);
}

/** La marca del espacio de trabajo que se está viendo (para volver a pintar el panel al guardar la de la plataforma). */
let shownBranding: WorkspaceBranding | null = null;

/** La marca del runtime, que se vuelve a pintar si Plataforma → Marca la cambia (el logo del menú, el cuadrito). */
export function useRuntimeBrand(): BrandRuntime {
    return useSyncExternalStore(subscribeBrand, runtimeBrand, runtimeBrand);
}

/**
 * Lo que guardó Plataforma → Marca, en el panel al instante: el runtime, el estilo, el favicon, el título, el logo del
 * menú y el tema por defecto de quien no eligió uno. En el dominio de una agencia, o en un espacio de trabajo con su
 * marca blanca, se queda la de la agencia.
 */
export function refreshPlatformBrand(platform: PlatformBrandRuntime, defaultTheme: BrandRuntime['default_theme']): void {
    const next = setPlatformBrand(platform, defaultTheme);
    applyPanelBrand(panelBrand(next, shownBranding), true);
    // El tema efectivo lee `default_theme` del runtime: que los selectores lo vuelvan a calcular.
    useUi.setState({});
}
