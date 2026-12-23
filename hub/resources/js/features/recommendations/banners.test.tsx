import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { fitScale } from '@/features/onsite/ScaleToFit';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import texts from '@/locales/es-CO/onsite-commerce.json';
import type { Banner, BannersResponse, BannerStats } from './api';
import { usesPrivateVariables } from './api';
import { BannerScene } from './BannerScene';
import {
    BANNER_STARTERS,
    bannerFigures,
    bannerInput,
    bannerProblems,
    ctaWithoutLink,
    formFrom,
    formFromStarter,
    insertVariable,
    sceneCta,
    sceneText,
    siteLink,
    sortBanners,
} from './banners';
import { BannersPage } from './BannersPage';

/*
 * Banners personalizados, rediseño de la 0.61.0: la galería de ideas, la lista con el banner como se ve y sus cifras, y
 * el editor con la tienda de ejemplo (con sesión o sin sesión).
 */

const banner = (over: Partial<Banner> = {}): Banner => ({
    id: 'bn_1',
    name: 'Puntos VIP',
    placement: 'top',
    audience: 'points',
    segment: null,
    min_points: 100,
    text: 'Hola {{nombre}}, tienes {{puntos}} puntos',
    text_public: null,
    cta: 'Ver',
    url: 'https://tienda.co/mi-cuenta/',
    style: 'brand',
    priority: 100,
    status: 'active',
    site_id: null,
    starts_at: null,
    ends_at: null,
    live: true,
    ...over,
});

const SAMPLE = { nombre: 'Ana', puntos: '1.250', carrito_items: '2' };
const starterTexts = { name: 'Idea', text: 'Hola {{nombre}}', textPublic: 'Hola', cta: 'Ir' };

describe('banners: lógica', () => {
    it('cada idea de la galería tiene sus textos y ninguna muestra datos privados sin sesión', () => {
        const starters = texts.onsiteCommerce.banners.starters as Record<string, Record<string, string>>;
        for (const s of BANNER_STARTERS) {
            const k = starters[s.key] ?? {};
            expect(k.name, s.key).toBeTruthy();
            expect(k.why, s.key).toBeTruthy();
            expect(k.text, s.key).toBeTruthy();
            expect(k.cta, s.key).toBeTruthy();
            if (s.public) {
                expect(k.textPublic, s.key).toBeTruthy();
                expect(usesPrivateVariables(k.textPublic), s.key).toBe(false);
            }
            const form = formFromStarter(s, { name: k.name ?? '', text: k.text ?? '', textPublic: k.textPublic ?? '', cta: k.cta ?? '' }, 'https://tienda.co/');
            expect(bannerProblems(form), s.key).toEqual([]);
            // El botón se ve: con enlace al sitio o, en el carrito, con el que lo restaura.
            expect(sceneCta(form, 'Ver más'), s.key).toBe(k.cta);
        }
    });

    it('arma el enlace del botón con la dirección del sitio, y sin sitio lo deja vacío', () => {
        expect(siteLink('https://tienda.co/', '/mi-cuenta/recompensas/')).toBe('https://tienda.co/mi-cuenta/recompensas/');
        expect(siteLink('https://tienda.co', '/')).toBe('https://tienda.co/');
        expect(siteLink(null, '/')).toBe('');
        expect(siteLink('tienda.co', '/')).toBe('');
        const starter = (key: string) => {
            const found = BANNER_STARTERS.find((s) => s.key === key);
            if (!found) throw new Error(key);
            return found;
        };
        expect(formFromStarter(starter('points_top'), starterTexts, 'https://tienda.co').url).toBe('https://tienda.co/mi-cuenta/recompensas/');
        expect(formFromStarter(starter('pending_cart'), starterTexts, 'https://tienda.co').url).toBe('');
        expect(formFromStarter(starter('win_back'), starterTexts, null)).toMatchObject({ url: '', text_public: '', audience: 'at_risk', status: 'active' });
    });

    it('el botón solo se ve con enlace (o en el carrito pendiente), como en la tienda', () => {
        const form = formFrom(banner());
        expect(sceneCta(form, 'Ver más')).toBe('Ver');
        expect(sceneCta({ ...form, cta: '' }, 'Ver más')).toBe('Ver más');
        expect(sceneCta({ ...form, url: '' }, 'Ver más')).toBeNull();
        expect(ctaWithoutLink({ ...form, url: '' })).toBe(true);
        expect(sceneCta({ ...form, url: '', audience: 'pending_cart' }, 'Ver más')).toBe('Ver');
        expect(ctaWithoutLink({ ...form, url: '', audience: 'pending_cart' })).toBe(false);
        expect(ctaWithoutLink({ ...form, url: '', cta: '' })).toBe(false);
    });

    it('con sesión llena el nombre y los puntos; sin sesión solo el texto público y sin datos privados', () => {
        const form = formFrom(banner({ text_public: 'Tienes {{carrito_items}} productos {{nombre}}' }));
        expect(sceneText(form, 'session', SAMPLE)).toBe('Hola Ana, tienes 1.250 puntos');
        expect(sceneText(form, 'public', SAMPLE)).toBe('Tienes 2 productos');
        expect(sceneText(formFrom(banner()), 'public', SAMPLE)).toBeNull();
        expect(sceneText({ text: '  ', text_public: '' }, 'session', SAMPLE)).toBeNull();
    });

    it('dice qué falta para guardar y manda los campos que aplican', () => {
        expect(bannerProblems(formFrom(null))).toEqual(['name', 'text']);
        expect(bannerProblems({ ...formFrom(banner()), audience: 'segment' })).toEqual(['segment']);
        expect(bannerProblems({ ...formFrom(banner()), text_public: 'Hola {{ nombre }}' })).toEqual(['public_leak']);
        const input = bannerInput({ ...formFrom(banner()), name: '  VIP ', audience: 'at_risk', cta: ' ', url: '', text_public: '' });
        expect(input).toMatchObject({ name: 'VIP', min_points: null, segment_id: null, cta: null, url: null, text_public: null });
        expect(bannerInput({ ...formFrom(banner()), audience: 'segment', segment_id: 'sg_1' })).toMatchObject({ segment_id: 'sg_1', min_points: null });
    });

    it('ordena activos primero, por prioridad y nombre; lee las cifras del banner', () => {
        const list = sortBanners([banner({ id: 'a', name: 'B', status: 'paused', priority: 1 }), banner({ id: 'b', name: 'Z', priority: 50 }), banner({ id: 'c', name: 'A', priority: 50 })]);
        expect(list.map((b) => b.id)).toEqual(['c', 'b', 'a']);
        const stats = { banners: [{ id: 'bn_1', name: 'x', placement: 'top', status: 'active', views: 10, clicks: 2, added: 0, orders: 0, revenue: '0.00', ctr: 20 }] } as unknown as BannerStats;
        expect(bannerFigures(stats, 'bn_1')).toEqual({ views: 10, clicks: 2, ctr: 20, revenue: 0 });
        expect(bannerFigures(stats, 'bn_2')).toBeNull();
        expect(bannerFigures(undefined, 'bn_1')).toBeNull();
    });

    it('inserta una variable donde está el cursor', () => {
        expect(insertVariable('Hola', 'nombre', null, null)).toEqual({ text: 'Hola {{nombre}}', caret: 15 });
        expect(insertVariable('Hola , ya', 'nombre', 5, 5)).toEqual({ text: 'Hola {{nombre}}, ya', caret: 15 });
        expect(insertVariable('', 'puntos', 0, 0)).toEqual({ text: '{{puntos}}', caret: 10 });
    });

    it('escala la miniatura al ancho disponible sin agrandarla', () => {
        expect(fitScale(480, 960)).toBe(0.5);
        expect(fitScale(1200, 960)).toBe(1);
        expect(fitScale(0, 960)).toBe(1);
    });
});

describe('BannerScene', () => {
    afterEach(cleanup);

    it('pinta el banner arriba con la «×», o en Mi cuenta, y el hueco cuando no se muestra', () => {
        const colors = { background: '#111111', color: '#FFFFFF' };
        const { rerender } = render(<BannerScene placement="top" text="Hola Ana" cta="Ver" colors={colors} device="desktop" business="Moda Andina" />);
        const strip = screen.getByTestId('banner-strip');
        expect(strip).toHaveTextContent('Hola Ana');
        expect(strip).toHaveTextContent('Ver');
        expect(strip).toHaveTextContent('×');
        expect(strip).toHaveStyle({ background: '#111111' });
        expect(screen.getByText('Moda Andina')).toBeInTheDocument();
        rerender(<BannerScene placement="account" text="Tienes puntos" cta={null} colors={colors} device="mobile" business="Moda Andina" />);
        expect(screen.getByTestId('banner-strip')).not.toHaveTextContent('×');
        expect(screen.getByText('Mi cuenta')).toBeInTheDocument();
        rerender(<BannerScene placement="top" text={null} cta={null} colors={colors} device="desktop" business="Moda Andina" hiddenLabel="No se muestra" />);
        expect(screen.queryByTestId('banner-strip')).toBeNull();
        expect(screen.getByText('No se muestra')).toBeInTheDocument();
    });
});

const workspace = {
    id: 'ws_1',
    name: 'Moda Andina',
    slug: 'andina',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'viewDashboards', 'manageMarketing'],
    requires_two_factor: false,
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', email: 'd@x.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false }, workspaces: [], require_two_factor: false };

let list: Banner[] = [];
let calls: { method: string; url: string; body: unknown }[] = [];
const stats: BannerStats = {
    currency: 'COP',
    days: 30,
    window_days: 7,
    totals: { views: 40, clicks: 6, added: 1, orders: 1, revenue: '90000.00', ctr: 15 },
    daily: [],
    banners: [{ id: 'bn_1', name: 'Puntos VIP', placement: 'top', status: 'active', views: 40, clicks: 6, added: 1, orders: 1, revenue: '90000.00', ctr: 15 }],
    plugin: { version: '0.1.10', old_sites: [] },
};

beforeEach(() => {
    calls = [];
    vi.stubGlobal(
        'fetch',
        vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
            const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url;
            const method = init?.method ?? 'GET';
            calls.push({ method, url, body: typeof init?.body === 'string' ? JSON.parse(init.body) : null });
            const json = (body: unknown) => Promise.resolve(new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } }));
            if (url.includes('/banners/stats')) return json(stats);
            if (method !== 'GET') return json(banner());
            const body: BannersResponse = { data: list, segments: [], sites: [{ id: 'st_1', name: 'Moda Andina', url: 'https://andina.co' }], variables: { private: ['nombre', 'puntos'], public: ['carrito_items'] }, store_color: null };
            return json(body);
        }),
    );
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

function show(node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <TooltipProvider>
                <MemoryRouter>
                    <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
                </MemoryRouter>
            </TooltipProvider>
        </QueryClientProvider>,
    );
}

describe('BannersPage', () => {
    it('sin banners muestra la galería de ideas y una idea abre el editor lleno, con el enlace al sitio', async () => {
        list = [];
        show(<BannersPage />);
        expect(await screen.findByText('Empieza con una idea')).toBeInTheDocument();
        expect(screen.getAllByRole('img', { name: /Vista de la tienda con el banner/ })).toHaveLength(BANNER_STARTERS.length);
        await userEvent.click(screen.getByRole('button', { name: 'Usar esta idea: Tus puntos te esperan' }));
        const dialog = await screen.findByRole('dialog');
        expect(within(dialog).getByLabelText('Nombre interno')).toHaveValue('Tus puntos te esperan');
        expect(within(dialog).getByLabelText('Enlace del botón')).toHaveValue('https://andina.co/mi-cuenta/recompensas/');
        expect(within(dialog).getByTestId('banner-strip')).toHaveTextContent('Ana, tienes 1.250 puntos para usar en tu próxima compra.');
        // Sin sesión: el texto público, sin el nombre.
        await userEvent.click(within(dialog).getByRole('radio', { name: 'Sin sesión' }));
        expect(within(dialog).getByTestId('banner-strip')).toHaveTextContent('Inicia sesión y usa tus puntos en esta compra.');
        await userEvent.click(within(dialog).getByRole('button', { name: 'Crear banner' }));
        const post = calls.find((c) => c.method === 'POST');
        expect(post?.url).toContain('/onsite-commerce/banners');
        expect(post?.body).toMatchObject({ name: 'Tus puntos te esperan', audience: 'points', min_points: 100, placement: 'top', url: 'https://andina.co/mi-cuenta/recompensas/' });
    });

    it('con banners muestra la lista con su texto de ejemplo y sus cifras; pausa desde «Más acciones»', async () => {
        list = [banner()];
        show(<BannersPage />);
        const preview = await screen.findByTestId('banner-preview');
        expect(preview).toHaveTextContent('Hola Ana, tienes 1.250 puntos');
        const row = within(preview.closest('li') ?? document.body);
        expect(await row.findByText('40')).toBeInTheDocument();
        expect(row.getByText('6')).toBeInTheDocument();
        expect(row.getByText(/^15\s?%$/)).toBeInTheDocument();
        await userEvent.click(screen.getByRole('button', { name: 'Más acciones de «Puntos VIP»' }));
        await userEvent.click(await screen.findByRole('menuitem', { name: 'Pausar' }));
        const patch = calls.find((c) => c.method === 'PATCH');
        expect(patch?.url).toContain('/banners/bn_1');
        expect(patch?.body).toEqual({ status: 'paused' });
    });

    it('el editor avisa si el texto sin sesión lleva datos privados y no deja guardar', async () => {
        list = [banner()];
        show(<BannersPage />);
        await userEvent.click(await screen.findByRole('button', { name: 'Editar «Puntos VIP»' }));
        const dialog = await screen.findByRole('dialog');
        await userEvent.type(within(dialog).getByLabelText('Texto sin sesión'), 'Hola {{{{nombre}}');
        expect(within(dialog).getByText('Quita el nombre y los puntos del texto sin sesión.')).toBeInTheDocument();
        expect(within(dialog).getByRole('button', { name: 'Guardar cambios' })).toBeDisabled();
    });
});
