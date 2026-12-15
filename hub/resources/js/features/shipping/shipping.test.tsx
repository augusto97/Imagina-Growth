import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import type { ShippingData } from './api';
import { ShippingSheet } from './ShippingSheet';
import { shippingFigures, shippingStatus } from './shipping';

/*
 * Envíos (0.49.0): la tarjeta de Conexiones, las cifras y la hoja (la automatización, los plugins de la tienda y qué quiere
 * decir «Completado»).
 */

const workspace = (abilities: string[]) =>
    ({
        id: 'ws_1',
        name: 'Pinturas del Eje',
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
    }) as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', email: 'd@x.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false }, workspaces: [], require_two_factor: false };

const byStatus = { created: 0, shipped: 0, in_transit: 0, out_for_delivery: 0, delivered: 0, exception: 0, returned: 0, canceled: 0 };

const data = (over: Partial<ShippingData> = {}): ShippingData => ({
    settings: { completed_means: 'none' },
    options: { completed_means: ['none', 'shipped', 'delivered'] },
    stats: { days: 30, total: 0, by_status: { ...byStatus }, notified: 0, unmatched: 0, by_source: { store: 0, status: 0 } },
    flow: null,
    plugin: { version: '0.1.17', old_sites: [] },
    ...over,
});

let calls: { url: string; method: string; body: unknown }[] = [];
let reply: (method: string, body: unknown) => [number, unknown] = () => [200, { data: data() }];

beforeEach(() => {
    calls = [];
    reply = () => [200, { data: data() }];
    vi.stubGlobal(
        'fetch',
        vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
            const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url;
            const body: unknown = typeof init?.body === 'string' ? JSON.parse(init.body) : null;
            const method = init?.method ?? 'GET';
            calls.push({ url, method, body });
            const [status, json] = reply(method, body);
            return Promise.resolve(new Response(JSON.stringify(json), { status, headers: { 'Content-Type': 'application/json' } }));
        }),
    );
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

function show(abilities = ['viewWorkspace', 'manageWorkspace']) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <TooltipProvider>
                    <WorkspaceContext.Provider value={{ workspace: workspace(abilities), me }}>
                        <ShippingSheet />
                    </WorkspaceContext.Provider>
                </TooltipProvider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

describe('lógica de envíos', () => {
    it('la tarjeta: avisando con la automatización activa, apagada sin ella o en pausa', () => {
        expect(shippingStatus(undefined)).toBeUndefined();
        expect(shippingStatus(data())).toEqual({ tone: 'off', label: 'shippingOff' });
        expect(shippingStatus(data({ flow: { id: 'flw_1', status: 'paused' } }))).toEqual({ tone: 'off', label: 'shippingOff' });
        expect(shippingStatus(data({ flow: { id: 'flw_1', status: 'active' } }))).toEqual({ tone: 'on', label: 'shippingOn' });
    });

    it('las cifras: nada sin envíos; las novedades y devoluciones juntas', () => {
        expect(shippingFigures(undefined)).toBeNull();
        expect(shippingFigures(data().stats)).toBeNull();
        const stats = { ...data().stats, total: 9, notified: 6, unmatched: 1, by_status: { ...byStatus, delivered: 5, exception: 2, returned: 1, shipped: 1 } };
        expect(shippingFigures(stats)).toEqual({ total: 9, delivered: 5, notified: 6, unmatched: 1, issues: 3 });
    });
});

describe('la hoja de envíos', () => {
    it('sin la automatización: invita a instalarla y no pide conectar nada', async () => {
        show();
        expect(await screen.findByText('Instala la automatización «Avisos del envío» para que cada cambio le llegue al cliente.')).toBeTruthy();
        expect(screen.getByRole('link', { name: /Buscarla en la biblioteca/ }).getAttribute('href')).toBe('/w/ws_1/flujos?tab=biblioteca');
        expect(screen.getByText(/la guía que pones en el pedido llega sola/)).toBeTruthy();
        expect(screen.queryByRole('textbox')).toBeNull();
        expect(screen.queryByTestId('shipping-figures')).toBeNull();
    });

    it('con la automatización activa: las cifras y el enlace a la automatización', async () => {
        reply = () => [
            200,
            {
                data: data({
                    flow: { id: 'flw_1', status: 'active' },
                    stats: { days: 30, total: 4, by_status: { ...byStatus, delivered: 3, exception: 1 }, notified: 4, unmatched: 0, by_source: { store: 3, status: 1 } },
                }),
            },
        ];
        show();
        expect(await screen.findByTestId('shipping-flow-on')).toBeTruthy();
        expect(screen.getByTestId('shipping-figures').textContent).toBe('Últimos 30 días: 4 envíos, 3 entregados, 4 con aviso. 1 con novedad o devuelto.');
        expect(screen.getByRole('link', { name: /Ver la automatización/ }).getAttribute('href')).toBe('/w/ws_1/flujos/flw_1');
    });

    it('«Completado» se guarda al elegirlo; quien no administra solo lo ve', async () => {
        const user = userEvent.setup();
        reply = (method, body) => [200, { data: data(method === 'PUT' ? { settings: body as ShippingData['settings'] } : {}) }];
        show();
        await user.click(await screen.findByRole('radio', { name: 'Entregado' }));
        await waitFor(() => expect(calls.find((c) => c.method === 'PUT')?.body).toEqual({ completed_means: 'delivered' }));
        expect(await screen.findByText('Al completarlo, avisamos que el pedido llegó.')).toBeTruthy();
        cleanup();

        calls = [];
        reply = () => [200, { data: data({ plugin: { version: '0.1.17', old_sites: [{ id: 'st_1', name: 'tienda.co', plugin_version: '0.1.16' }] } }) }];
        show(['viewWorkspace']);
        expect(await screen.findByText('Actualiza el plugin a la 0.1.17 para que lleguen las guías de tu tienda:')).toBeTruthy();
        await user.click(screen.getByRole('radio', { name: 'Despachado' }));
        expect(calls.filter((c) => c.method === 'PUT')).toHaveLength(0);
    });
});
