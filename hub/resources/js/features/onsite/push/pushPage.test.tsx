import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { PushEntry } from './PushEntry';
import { PushPage } from './PushPage';
import type { PushOverview } from './push';

/*
 * «Avisos del navegador» (0.57.0, En tu web): el interruptor, dónde preguntar, los textos con contador y vista previa,
 * lo que hay que saber, las cifras de 30 días, el plugin anterior, el freno de Chrome y la pantalla sin tienda o sin plan.
 */

const workspace = (abilities: string[]) =>
    ({
        id: 'ws_1',
        name: 'Tenis del Eje',
        slug: 'eje',
        account_id: 'acc_1',
        country: 'CO',
        timezone: 'America/Bogota',
        currency: 'COP',
        locale: 'es-CO',
        settings: {},
        status: 'active',
        role: 'owner',
        abilities,
        requires_two_factor: false,
        brand_kit: { color: '#0F766E' },
        upgrade_plans: { onsite: 'Crecer' },
    }) as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', email: 'd@x.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false }, workspaces: [], require_two_factor: false };

const overview = (over: Partial<PushOverview> = {}): PushOverview => ({
    settings: {
        enabled: false,
        ask: { cart: true, watch: true },
        prompt: { title: '¿Te avisamos?', body: 'Te avisamos si tu carrito sigue esperando.', accept: 'Sí, avísame', dismiss: 'Ahora no' },
    },
    limits: { title: 60, body: 160, button: 24, per_day: 1, per_week: 3 },
    available: true,
    unavailable_reason: null,
    plugin: { min: '0.1.20', old_sites: [] },
    stats: {
        days: 30,
        active: 128,
        new: { cart: 20, watch: 12, prompt: 0 },
        unsubscribed: 3,
        expired: 2,
        sent: 400,
        clicked: 60,
        sales: { count: 7, amount: '1250000.00', currency: 'COP' },
        rate_limited_at: null,
    },
    ...over,
});

let calls: { url: string; method: string; body: unknown }[] = [];
let reply: (method: string, body: unknown) => Response;

const json = (data: unknown, status = 200) => new Response(JSON.stringify(data), { status, headers: { 'Content-Type': 'application/json' } });

function serve(data: PushOverview) {
    reply = (method, body) => (method === 'PUT' ? json({ ...data, settings: body }) : json(data));
}

beforeEach(() => {
    calls = [];
    document.cookie = 'XSRF-TOKEN=prueba';
    serve(overview());
    vi.stubGlobal(
        'fetch',
        vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
            const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url;
            const method = init?.method ?? 'GET';
            const body: unknown = typeof init?.body === 'string' ? JSON.parse(init.body) : null;
            calls.push({ url, method, body });
            return Promise.resolve(reply(method, body));
        }),
    );
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

function show(abilities = ['viewWorkspace', 'manageMarketing', 'manageBilling'], ui = <PushPage />) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <TooltipProvider>
                <WorkspaceContext.Provider value={{ workspace: workspace(abilities), me }}>
                    <MemoryRouter>{ui}</MemoryRouter>
                </WorkspaceContext.Provider>
            </TooltipProvider>
        </QueryClientProvider>,
    );
}

describe('la pantalla «Avisos del navegador»', () => {
    it('lee los ajustes y muestra las cifras de 30 días, la vista previa y lo que hay que saber', async () => {
        show();
        expect(await screen.findByRole('switch', { name: 'Ofrecer los avisos del navegador en mi tienda' })).toHaveAttribute('aria-checked', 'false');
        expect(calls[0]).toMatchObject({ method: 'GET' });
        expect(calls[0]?.url).toContain('/api/w/ws_1/onsite/push');

        const stats = screen.getByLabelText('Últimos 30 días');
        expect(within(stats).getByText('128')).toBeInTheDocument();
        expect(within(stats).getByText('32 nuevos')).toBeInTheDocument();
        expect(within(stats).getByText('400')).toBeInTheDocument();
        expect(within(stats).getByText('15% de los enviados')).toBeInTheDocument();
        expect(within(stats).getByText('$1.250.000')).toBeInTheDocument();
        expect(within(stats).getByText('7 pedidos')).toBeInTheDocument();

        // La tarjeta como se ve en la tienda, con los textos guardados, y el aviso en Android.
        const card = document.querySelector('[data-push-card]');
        expect(card).not.toBeNull();
        expect(within(card as HTMLElement).getByText('Sí, avísame')).toBeInTheDocument();
        expect(screen.getByRole('group', { name: 'Vista previa del aviso en Android' })).toBeInTheDocument();
        expect(document.querySelector('[data-push-notification="android"]')?.textContent).toContain('Tu carrito te espera en Tenis del Eje.');

        // Las notas honestas: iPhone y el límite de Chrome.
        expect(document.querySelector('[data-push-note="iphone"]')?.textContent).toContain('En iPhone y iPad todavía no funciona');
        expect(document.querySelector('[data-push-note="frequency"]')?.textContent).toContain('como mucho 1 aviso al día y 3 a la semana por persona');
        expect(screen.getByRole('link', { name: 'Abrir: «Avísame» de stock y precio' })).toHaveAttribute('href', '/w/ws_1/en-el-sitio/avisos');
    });

    it('enciende, cambia el título con su contador y guarda con PUT lo que dice el contrato', async () => {
        const user = userEvent.setup();
        show();
        expect(await screen.findByLabelText('Título')).toBeInTheDocument();
        // Sin cambios no hay nada que guardar.
        expect(screen.queryByRole('button', { name: 'Guardar cambios' })).toBeNull();

        await user.click(screen.getByRole('switch', { name: 'Ofrecer los avisos del navegador en mi tienda' }));
        await user.click(screen.getByRole('switch', { name: 'En «Avísame» (stock y precio)' }));
        const title = screen.getByLabelText('Título');
        await user.clear(title);
        await user.type(title, '  ¿Te avisamos del carrito?');
        expect(screen.getByText('27/60')).toBeInTheDocument();
        // Solo la tarjeta del carrito: sin selector de escena.
        expect(screen.queryByRole('radiogroup', { name: 'Qué ver' })).not.toBeInTheDocument();
        expect(within(document.querySelector('[data-push-card]') as HTMLElement).getByText('¿Te avisamos del carrito?')).toBeInTheDocument();

        await user.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        await waitFor(() => expect(calls.some((c) => c.method === 'PUT')).toBe(true));
        const put = calls.find((c) => c.method === 'PUT');
        expect(put?.url).toContain('/api/w/ws_1/onsite/push');
        expect(put?.body).toEqual({
            enabled: true,
            ask: { cart: true, watch: false },
            prompt: { title: '¿Te avisamos del carrito?', body: 'Te avisamos si tu carrito sigue esperando.', accept: 'Sí, avísame', dismiss: 'Ahora no' },
        });
        await waitFor(() => expect(screen.getByRole('switch', { name: 'Ofrecer los avisos del navegador en mi tienda' })).toHaveAttribute('aria-checked', 'true'));
        await waitFor(() => expect(screen.queryByRole('button', { name: 'Guardar cambios' })).toBeNull());
    });

    it('un texto vacío no deja guardar y el 422 del hub queda en su campo', async () => {
        const user = userEvent.setup();
        show();
        const accept = await screen.findByLabelText('Botón para aceptar');
        await user.clear(accept);
        expect(screen.getByText('Escribe este texto.')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Guardar cambios' })).toBeDisabled();

        await user.type(accept, 'Claro');
        reply = (method) => (method === 'PUT' ? json({ message: 'Revisa los datos', errors: { 'prompt.accept': ['Ese texto no sirve.'] } }, 422) : json(overview()));
        await user.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        expect(await screen.findByText('Ese texto no sirve.')).toBeInTheDocument();
        expect(screen.getByLabelText('Botón para aceptar')).toHaveAttribute('aria-invalid', 'true');
    });

    it('sin `manageMarketing` se ve todo pero no se cambia nada', async () => {
        show(['viewWorkspace']);
        expect(await screen.findByRole('switch', { name: 'Ofrecer los avisos del navegador en mi tienda' })).toBeDisabled();
        expect(screen.getByLabelText('Título')).toBeDisabled();
        expect(screen.queryByRole('button', { name: 'Guardar cambios' })).not.toBeInTheDocument();
        expect(screen.getByText('Solo quien administra el marketing puede cambiar estos ajustes.')).toBeInTheDocument();
    });

    it('avisa de los sitios con un plugin anterior a la 0.1.20 con el botón de descarga', async () => {
        serve(overview({ plugin: { min: '0.1.20', old_sites: [{ id: 'sit_1', name: 'Tienda Eje', plugin_version: '0.1.19' }] } }));
        show();
        expect(await screen.findByText('Para ofrecer los avisos, actualiza el plugin a la 0.1.20')).toBeInTheDocument();
        expect(screen.getByText('Tienda Eje (plugin 0.1.19)')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Descargar plugin' })).toBeInTheDocument();
    });

    it('si un navegador frenó los envíos hace poco lo dice; si fue hace semanas, no', async () => {
        const recent = new Date(Date.now() - 2 * 86_400_000).toISOString();
        serve(overview({ stats: { ...overview().stats, rate_limited_at: recent } }));
        show();
        expect(await screen.findByText('Un navegador frenó los envíos')).toBeInTheDocument();
        cleanup();

        serve(overview({ stats: { ...overview().stats, rate_limited_at: '2026-01-01T00:00:00Z' } }));
        show();
        await screen.findByRole('switch', { name: 'Ofrecer los avisos del navegador en mi tienda' });
        expect(screen.queryByText('Un navegador frenó los envíos')).not.toBeInTheDocument();
    });

    it('sin tienda explica por qué y no muestra ajustes', async () => {
        serve(overview({ available: false, unavailable_reason: 'no_store' }));
        show();
        expect(await screen.findByText('Los avisos del navegador son para tiendas')).toBeInTheDocument();
        expect(screen.queryByRole('switch')).not.toBeInTheDocument();
    });

    it('fuera del plan lleva a Facturación a quien la administra y a los demás les dice a quién pedirlo', async () => {
        serve(overview({ available: false, unavailable_reason: 'plan' }));
        show();
        expect(await screen.findByText('Los avisos del navegador no están en tu plan')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Ver planes' })).toHaveAttribute('href', '/w/ws_1/facturacion');
        cleanup();

        show(['viewWorkspace', 'manageMarketing']);
        expect(await screen.findByText('Pídele a quien administra la cuenta que cambie el plan.')).toBeInTheDocument();
        expect(screen.queryByRole('link', { name: 'Ver planes' })).not.toBeInTheDocument();
    });

    it('la entrada en «Popups y formularios» lleva a la pantalla', () => {
        show(undefined, <PushEntry />);
        expect(screen.getByRole('link', { name: /Configurar/ })).toHaveAttribute('href', '/w/ws_1/en-el-sitio/avisos-del-navegador');
    });
});
