import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, fireEvent, render, renderHook, screen, waitFor, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { applyPanelBrand, autoFavicon, brandInitial, panelBrand, readableOn, refreshPlatformBrand, useRuntimeBrand } from '@/lib/brand';
import { brandCss, contrast, derivePalette, formatOklch, hexToOklch, TEXT_MIN } from '@/lib/brandPalette';
import i18n from '@/lib/i18n';
import type { BrandRuntime, PlatformBrandRuntime } from '@/lib/runtime';
import { effectiveTheme, useUi } from '@/stores/ui';
import type { BrandingResponse, PlatformBranding } from './brand-api';
import { adjustments, cleanDraft, displayName, draftFrom, fileProblem, invalidHex, normalizeHex, previewPalette, sameDraft } from './brand-model';
import { BrandPreview } from './BrandPreview';
import { PlatformBrandTab } from './PlatformBrandTab';

const FACTORY: PlatformBrandRuntime = {
    name: 'Imagina Growth',
    custom: false,
    logo_light: null,
    logo_dark: null,
    icon: null,
    favicon: '/marca/auto.svg?c=6051D9',
    color: '#6051D9',
    radius: 'soft',
    css: '',
};

function runtime(patch: Partial<BrandRuntime> = {}): BrandRuntime {
    return { name: 'Imagina Growth', layer: 'platform', source: 'platform', css_key: 'platform', default_theme: 'system', platform: FACTORY, agency: null, ...patch };
}

function branding(patch: Partial<PlatformBranding> = {}): PlatformBranding {
    return {
        name: null,
        display_name: 'Imagina Growth',
        factory_name: 'Imagina Growth',
        primary_color: null,
        accent_color: null,
        radius: 'soft',
        default_theme: 'system',
        assets: { logo_light: null, logo_dark: null, icon: null, favicon: null },
        favicon_url: '/marca/auto.svg?c=6051D9',
        icon_sizes: { '192': false, '512': false },
        adjusted: { primary: false, accent: false },
        swatches: { primary: null, accent: null },
        factory: true,
        factory_primary: '#6051D9',
        ...patch,
    };
}

beforeEach(() => {
    void i18n.changeLanguage('es-CO');
    window.igrRuntime = { brand: runtime() };
    document.head.querySelectorAll('#igr-brand, link[rel="icon"]').forEach((n) => n.remove());
    document.title = 'Imagina Growth';
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
    delete window.igrRuntime;
});

describe('Plataforma → Marca: la lógica', () => {
    it('normaliza los colores y el nombre como el hub', () => {
        expect(normalizeHex('ffd400')).toBe('#FFD400');
        expect(normalizeHex('#abc')).toBe('#AABBCC');
        expect(normalizeHex('  ')).toBeNull();
        expect(normalizeHex('#12345')).toBeNull();
        expect(invalidHex('#12')).toBe(true);
        expect(invalidHex('')).toBe(false);

        const draft = { name: '  Imagina   Growth ', primary_color: '2563eb', accent_color: null, radius: 'soft', default_theme: 'system' } as const;
        // El nombre de fábrica (o vacío) se guarda como «sin nombre propio».
        expect(cleanDraft(draft, 'Imagina Growth')).toEqual({ ...draft, name: null, primary_color: '#2563EB' });
        expect(cleanDraft({ ...draft, name: ' Crece  Pro ' }, 'Imagina Growth').name).toBe('Crece Pro');
        expect(displayName({ ...draft, name: '' }, 'Imagina Growth')).toBe('Imagina Growth');
        expect(sameDraft(draftFrom(branding()), { name: null, primary_color: null, accent_color: null, radius: 'soft', default_theme: 'system' })).toBe(true);
    });

    it('sin colores la vista previa usa los de fábrica; un amarillo se oscurece con AA y avisa con el que queda', () => {
        const base = draftFrom(branding());
        expect(previewPalette(base)).toBeNull();

        const yellow = { ...base, primary_color: '#FFD400' };
        const palette = previewPalette(yellow);
        expect(palette).not.toBeNull();
        const adjusted = adjustments(yellow, palette);
        expect(adjusted.primary?.chosen).toBe('#FFD400');
        expect(adjusted.primary?.shown).toBe(palette?.swatches.primary);
        expect(adjusted.primary?.shown).not.toBe('#FFD400');
        // Lo que queda se lee: el principal contra la tarjeta y el texto del botón contra el principal, en claro y en oscuro.
        if (palette === null) throw new Error('sin paleta');
        for (const mode of ['light', 'dark'] as const) {
            const tokens = palette[mode];
            const card = mode === 'light' ? ([1, 0, 0] as const) : ([0.2, 0.009, 285] as const);
            expect(contrast(tokens.primary, [...card])).toBeGreaterThanOrEqual(TEXT_MIN);
            expect(contrast(tokens['primary-foreground'], tokens.primary)).toBeGreaterThanOrEqual(TEXT_MIN);
        }
        // Un color que ya se lee no se toca.
        const blue = { ...base, primary_color: '#1D4ED8' };
        expect(adjustments(blue, previewPalette(blue)).primary).toBeNull();
    });

    it('revisa el archivo antes de subirlo (tipo y tamaño de cada uno)', () => {
        expect(fileProblem('logo_light', { name: 'logo.png', size: 2048 })).toBeNull();
        expect(fileProblem('logo_light', { name: 'logo.ico', size: 2048 })).toBe('type');
        expect(fileProblem('favicon', { name: 'favicon.ico', size: 2048 })).toBeNull();
        expect(fileProblem('favicon', { name: 'favicon.png', size: 300 * 1024 })).toBe('size');
        expect(fileProblem('icon', { name: 'icono.svg', size: 0 })).toBe('empty');
        expect(fileProblem('icon', { name: 'icono.jpg', size: 10 })).toBe('type');
    });
});

describe('La marca del panel en capas (lib/brand)', () => {
    it('inicial, texto legible y favicon generado como el hub', () => {
        expect(brandInitial('  ¡Éxito Pro!')).toBe('É');
        expect(brandInitial('---')).toBeNull();
        expect(readableOn('#FFD400')).toBe('#16161D');
        expect(readableOn('#1D4ED8')).toBe('#FFFFFF');
        expect(autoFavicon('#2563eb', 'crece')).toBe('/marca/auto.svg?c=2563EB&l=C');
        expect(autoFavicon('#2563EB')).toBe('/marca/auto.svg?c=2563EB');
    });

    it('plataforma, espacio de trabajo con marca blanca y dominio propio de la agencia', () => {
        const platform = { ...FACTORY, name: 'Crece', custom: true, css: 'html:root{--radius:1rem}', radius: 'round' as const };
        const rt = runtime({ platform, name: 'Crece' });
        // Sin agencia: la de la plataforma.
        expect(panelBrand(rt, null)).toEqual({ key: 'platform', css: platform.css, name: 'Crece', favicon: FACTORY.favicon });
        // Agencia sin marca blanca: el panel sigue con la de la plataforma.
        expect(panelBrand(rt, { name: 'Agencia Sol', logo_url: null, primary_color: '#0E7C86', white_label: false, agency: true, panel_color: null }).key).toBe('platform');
        // Con marca blanca y color: sus tokens con AA y la forma de la plataforma.
        const agency = panelBrand(rt, { name: 'Agencia Sol', logo_url: null, primary_color: '#0E7C86', white_label: true, agency: true, panel_color: '#0e7c86' });
        expect(agency.key).toBe('agency:#0E7C86:round');
        expect(agency.css).toBe(brandCss(derivePalette('#0E7C86'), 'round'));
        expect(agency.name).toBe('Agencia Sol');
        expect(agency.favicon).toBe(autoFavicon(derivePalette('#0E7C86').swatches.primary, 'Agencia Sol'));
        // Marca blanca sin color: el nombre de la agencia con los colores de la plataforma.
        expect(panelBrand(rt, { name: 'Agencia Sol', logo_url: null, primary_color: null, white_label: true, agency: true, panel_color: null }).css).toBe(platform.css);
        // En el dominio propio de la agencia manda lo que pintó el servidor, sea cual sea el espacio de trabajo.
        const domain = runtime({ source: 'domain', layer: 'agency', css_key: 'agency:#0E7C86:soft', agency: { name: 'Agencia Sol', logo_url: null, color: '#0E7C86', css: 'x', favicon: '/f.svg' } });
        expect(panelBrand(domain, null)).toEqual({ key: 'agency:#0E7C86:soft', css: 'x', name: 'Agencia Sol', favicon: '/f.svg' });
    });

    it('escribe estilo, favicon y título sin perder el conteo de chats; con la misma clave no reescribe salvo que se fuerce', () => {
        document.title = '(3) Imagina Growth';
        applyPanelBrand({ key: 'platform', css: 'html:root{--radius:1rem}', name: 'Crece', favicon: '/marca/auto.svg?c=2563EB&l=C' });
        const style = document.getElementById('igr-brand');
        expect(style?.textContent).toBe('html:root{--radius:1rem}');
        expect(document.querySelector('link[rel="icon"]')?.getAttribute('href')).toBe('/marca/auto.svg?c=2563EB&l=C');
        expect(document.title).toBe('(3) Crece');

        applyPanelBrand({ key: 'platform', css: 'otro', name: 'Crece', favicon: '/x.svg' });
        expect(style?.textContent).toBe('html:root{--radius:1rem}');
        applyPanelBrand({ key: 'platform', css: 'otro', name: 'Crece', favicon: '/x.svg' }, true);
        expect(style?.textContent).toBe('otro');
    });

    it('al guardar la marca, el runtime cambia y el logo y el tema por defecto se actualizan', () => {
        useUi.setState({ theme: 'system', themeChosen: false });
        const hook = renderHook(() => useRuntimeBrand());
        expect(hook.result.current.platform.name).toBe('Imagina Growth');
        const palette = derivePalette('#2563EB');
        const css = brandCss(palette, 'soft');
        act(() => refreshPlatformBrand({ ...FACTORY, name: 'Crece', custom: true, css, color: palette.swatches.primary }, 'dark'));
        expect(hook.result.current.platform.name).toBe('Crece');
        expect(window.igrRuntime?.brand?.name).toBe('Crece');
        expect(document.getElementById('igr-brand')?.textContent).toBe(css);
        expect(document.title).toBe('Crece');
        // Quien no eligió tema ve el de la plataforma; quien eligió, el suyo.
        expect(effectiveTheme(useUi.getState())).toBe('dark');
        expect(effectiveTheme({ theme: 'light', themeChosen: true })).toBe('light');
    });
});

describe('La vista previa', () => {
    it('pinta claro y oscuro a la vez con los tokens de cada modo', () => {
        const palette = derivePalette('#C2410C');
        render(<BrandPreview palette={palette} radius="round" name="Crece" customName logoLight={null} logoDark={null} icon={null} />);
        const light = must(document.querySelector<HTMLElement>('[data-mode="light"]'));
        const dark = must(document.querySelector<HTMLElement>('[data-mode="dark"]'));
        expect(light.className).toContain('igr-theme-light');
        expect(dark.className).toContain('dark');
        expect(light.style.getPropertyValue('--primary')).toBe(formatOklch(palette.light.primary));
        expect(dark.style.getPropertyValue('--primary')).toBe(formatOklch(palette.dark.primary));
        expect(light.style.getPropertyValue('--radius')).toBe('1rem');
        // Sin logo: la inicial del nombre propio.
        expect(within(light).getByText('C')).toBeTruthy();
        expect(within(dark).getAllByText('Crece').length).toBeGreaterThan(0);
    });

    it('con los colores de fábrica no pone colores en línea (manda app.css), solo la forma', () => {
        render(<BrandPreview palette={null} radius="sharp" name="Imagina Growth" customName={false} logoLight="/marca/logo-light-a.png" logoDark={null} icon={null} />);
        const light = document.querySelector<HTMLElement>('[data-mode="light"]');
        expect(light?.style.getPropertyValue('--primary')).toBe('');
        expect(light?.style.getPropertyValue('--radius')).toBe('0.375rem');
        // Sin logo para oscuro, el oscuro usa el de fondo claro.
        expect(document.querySelector('[data-mode="dark"] img')?.getAttribute('src')).toBe('/marca/logo-light-a.png');
    });
});

/** Un elemento que tiene que estar (sin `!`). */
function must<T extends Element>(el: T | null | undefined): T {
    if (!el) throw new Error('No está en la página');
    return el;
}

function wrap(children: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    return <QueryClientProvider client={client}>{children}</QueryClientProvider>;
}

function json(body: unknown, status = 200): Response {
    return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

describe('La pestaña', () => {
    it('vista previa en vivo, aviso del tono ajustado y guardar con el panel al instante', async () => {
        const saved = branding({ name: 'Crece', display_name: 'Crece', primary_color: '#FFD400', factory: false });
        const palette = derivePalette('#FFD400');
        const response: BrandingResponse = {
            branding: { ...saved, adjusted: palette.adjusted, swatches: palette.swatches },
            runtime: { ...FACTORY, name: 'Crece', custom: true, color: palette.swatches.primary, css: brandCss(palette, 'soft') },
            warnings: [],
        };
        const fetchMock = vi
            .fn()
            .mockResolvedValueOnce(json({ branding: branding(), runtime: FACTORY, warnings: [] }))
            .mockResolvedValueOnce(json(response));
        vi.stubGlobal('fetch', fetchMock);
        document.cookie = 'XSRF-TOKEN=prueba';

        render(wrap(<PlatformBrandTab />));
        const nameField = await screen.findByLabelText('Nombre de la plataforma');
        expect(screen.queryByRole('region', { name: 'Cambios sin guardar' })).toBeNull();

        fireEvent.change(nameField, { target: { value: 'Crece' } });
        fireEvent.change(screen.getByLabelText('Color principal'), { target: { value: 'ffd400' } });

        // El tono se ajusta y se ve el que queda.
        expect(screen.getByText('Ajustamos el tono para que se lea bien')).toBeTruthy();
        expect(screen.getAllByText(palette.swatches.primary).length).toBeGreaterThan(0);
        // La vista previa ya usa el color nuevo.
        const light = document.querySelector<HTMLElement>('[data-mode="light"]');
        expect(light?.style.getPropertyValue('--primary')).toBe(formatOklch(palette.light.primary));
        expect(hexToOklch(palette.swatches.primary)[0]).toBeLessThan(hexToOklch('#FFD400')[0]);

        const bar = screen.getByRole('region', { name: 'Cambios sin guardar' });
        fireEvent.click(within(bar).getByRole('button', { name: 'Guardar marca' }));
        await waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(2));
        const [url, init] = fetchMock.mock.calls[1] as [string, RequestInit];
        expect(url).toBe('/api/platform/branding');
        expect(init.method).toBe('PUT');
        expect(JSON.parse(init.body as string)).toEqual({ name: 'Crece', primary_color: '#FFD400', accent_color: null, radius: 'soft', default_theme: 'system' });

        // El panel cambia sin recargar: el estilo y el título.
        await waitFor(() => expect(document.getElementById('igr-brand')?.textContent).toBe(response.runtime.css));
        expect(window.igrRuntime?.brand?.platform.name).toBe('Crece');
        await waitFor(() => expect(screen.queryByRole('region', { name: 'Cambios sin guardar' })).toBeNull());
    });

    it('un color mal escrito no se guarda y lo dice', async () => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue(json({ branding: branding(), runtime: FACTORY, warnings: [] })));
        render(wrap(<PlatformBrandTab />));
        fireEvent.change(await screen.findByLabelText('Color principal'), { target: { value: '#12' } });
        const bar = screen.getByRole('region', { name: 'Cambios sin guardar' });
        expect(within(bar).getByText('Escribe el color como #RRGGBB.')).toBeTruthy();
        expect(within(bar).getByRole('button', { name: 'Guardar marca' })).toBeDisabled();
    });

    it('un archivo que no sirve se avisa antes de subirlo; el del hub se muestra tal cual', async () => {
        const fetchMock = vi
            .fn()
            .mockResolvedValueOnce(json({ branding: branding(), runtime: FACTORY, warnings: [] }))
            .mockResolvedValueOnce(json({ message: 'El SVG trae código que se ejecuta.', errors: { file: ['El SVG trae código que se ejecuta.'] } }, 422));
        vi.stubGlobal('fetch', fetchMock);
        document.cookie = 'XSRF-TOKEN=prueba';
        render(wrap(<PlatformBrandTab />));
        const tile = await screen.findByRole('group', { name: 'Logo para fondo claro' });
        const input = must(tile.querySelector<HTMLInputElement>('input[type="file"]'));

        fireEvent.change(input, { target: { files: [new File(['x'], 'logo.gif', { type: 'image/gif' })] } });
        expect(within(tile).getByRole('alert').textContent).toContain('Ese tipo de archivo no sirve aquí');
        expect(fetchMock).toHaveBeenCalledTimes(1);

        fireEvent.change(input, { target: { files: [new File(['<svg onload="x"/>'], 'logo.svg', { type: 'image/svg+xml' })] } });
        await waitFor(() => expect(within(tile).getByRole('alert').textContent).toBe('El SVG trae código que se ejecuta.'));
        const [url, init] = fetchMock.mock.calls[1] as [string, RequestInit];
        expect(url).toBe('/api/platform/branding/assets/logo_light');
        expect(init.body).toBeInstanceOf(FormData);
    });
});
