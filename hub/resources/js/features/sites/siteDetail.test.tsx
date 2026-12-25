import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import type { SiteDetail, SiteShowResponse, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { loadTexts } from '@/lib/i18n';

/*
 * El detalle de un sitio (0.84.0): su estado se dice una vez, arriba, y qué pasa y qué hacer en una sola caja. Un sitio sin
 * tienda no habla de pedidos ni de WooCommerce.
 */

const api = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() }));
vi.mock('@/lib/api', async (importOriginal) => ({ ...(await importOriginal<typeof import('@/lib/api')>()), api }));
const { SiteDetailPage } = await import('./SiteDetailPage');

const noProducts = { feed: null, draft: null, removed: null, platform: 'wordpress', suggested_url: null, shop: false, currency: 'COP' };
const workspace = { id: 'ws_1', name: 'Clínica', locale: 'es-CO', timezone: 'America/Bogota', currency: 'COP', role: 'owner', abilities: ['manageSites'] } as unknown as Workspace;
const site = (extra: Partial<SiteDetail> = {}): SiteDetail => ({
    id: 'st_1',
    name: 'Clínica Sonrisa',
    host: 'clinica.co',
    url: 'https://clinica.co',
    platform: 'wordpress',
    install: 'plugin',
    can: ['widgets', 'visits', 'product_feed', 'own_forms', 'commands'],
    status: 'connected',
    plugin_version: '0.1.30',
    wp_version: '6.8',
    wc_version: null,
    php_version: '8.3',
    connected_at: '2026-10-01T10:00:00Z',
    last_seen_at: '2026-12-23T10:00:00Z',
    last_event_at: '2026-12-23T10:00:00Z',
    backfill: null,
    health_status: { state: 'ok', causes: [], checked_at: '2026-12-23T10:00:00Z' },
    addresses: [],
    moved: null,
    public_key: 'pk_1',
    rest_url: null,
    timezone: 'America/Bogota',
    currency: 'COP',
    capabilities: {},
    settings: {},
    health: { heartbeat_at: '2026-12-23T09:00:00Z', outbox_pending: 0, outbox_dead: 0 },
    secret_rotated_at: null,
    ...extra,
});

async function open(data: Partial<SiteShowResponse> & { site: SiteDetail }) {
    // «Tus productos» (0.95.0) pregunta por lo suyo en las webs que no mandan su catálogo.
    api.get.mockImplementation((url: string) => Promise.resolve(url.endsWith('/product-feed') ? noProducts : { reconciliation: { available: false }, rejections: [], events_24h: [], ...data }));
    const router = createMemoryRouter([{ path: '/w/:workspaceId/sitios/:siteId', element: <SiteDetailPage /> }], { initialEntries: ['/w/ws_1/sitios/st_1'] });
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <TooltipProvider>
                <WorkspaceContext.Provider value={{ workspace, me: { workspaces: [workspace] } as never }}>
                    <RouterProvider router={router} />
                </WorkspaceContext.Provider>
            </TooltipProvider>
        </QueryClientProvider>,
    );
    await screen.findByRole('heading', { level: 1, name: data.site.name ?? '' });
}

beforeEach(async () => {
    await loadTexts(['sites']);
    Object.values(api).forEach((fn) => fn.mockReset());
});
afterEach(cleanup);

it('sin datos: lo dice una vez y una sola caja explica qué hacer', async () => {
    await open({
        site: site({ last_event_at: null, plugin_version: null, health: {}, health_status: { state: 'no_data', causes: [{ key: 'never_received', severity: 'error', params: {} }], checked_at: '' } }),
    });
    expect(screen.getAllByText('Sin datos')).toHaveLength(1);
    expect(screen.queryByText('No están llegando datos de este sitio')).toBeNull();
    const box = screen.getByRole('region', { name: 'Salud del sitio' });
    expect(box).toHaveTextContent('Todavía no llega ningún dato del sitio');
    expect(box).toHaveTextContent('Revisa que el plugin esté activo');
    expect(within(box).getByRole('link', { name: 'Abrir el plugin en WordPress' })).toHaveAttribute('href', 'https://clinica.co/wp-admin/admin.php?page=imagina-growth');
    // Lo que todavía no se sabe no sale como una fila de rayas.
    expect(screen.getByRole('tabpanel')).not.toHaveTextContent('—');
});

it('lleva el logo de WordPress o de WooCommerce junto al nombre, sin sumarse al título', async () => {
    const mark = () => screen.getByRole('heading', { level: 1, name: 'Clínica Sonrisa' }).querySelector('svg[aria-hidden]')?.innerHTML;
    await open({ site: site() });
    const wordpress = mark();
    expect(wordpress).toBeTruthy();
    cleanup();
    await open({ site: site({ platform: 'woocommerce' }) });
    expect(mark()).toBeTruthy();
    expect(mark()).not.toBe(wordpress);
});

it('un sitio sin tienda no habla de pedidos, conciliación ni catálogo', async () => {
    await open({ site: site() });
    expect(screen.getAllByRole('tab').map((t) => t.textContent)).toEqual(['Resumen', 'Importación', 'Ajustes técnicos']);
    expect(screen.queryByText(/WooCommerce/)).toBeNull();
    // Al día: solo la insignia de arriba, sin otra caja que lo repita.
    expect(screen.getAllByText('Al día')).toHaveLength(1);
    expect(screen.queryByRole('region', { name: 'Salud del sitio' })).toBeNull();
});

it('el resumen dice cómo va el envío y lo que llegó, y los rechazos solo si hay', async () => {
    await open({
        site: site({ platform: 'woocommerce', wc_version: '9.4', health: { heartbeat_at: '2026-12-23T09:00:00Z', outbox_pending: 12, outbox_dead: 3 } }),
        events_24h: [{ event: 'order.paid', c: 42 }] as never,
    });
    expect(screen.getByRole('tab', { name: 'Resumen' })).toHaveAttribute('data-state', 'active');
    const panel = screen.getByRole('tabpanel');
    expect(panel).toHaveTextContent('Datos por enviar12');
    expect(panel).toHaveTextContent('3 no se pudieron enviar');
    expect(within(panel).getByText('42')).toBeInTheDocument();
    expect(panel).not.toHaveTextContent('rechazados');
    cleanup();

    await open({ site: site(), rejections: [{ event_id: 'e1', event: 'order.paid', reason: 'schema', detail: 'falta total', created_at: '2026-12-23T08:00:00Z' }] as never });
    expect(screen.getByRole('tabpanel')).toHaveTextContent('Datos rechazados');
    expect(screen.getByRole('tabpanel')).toHaveTextContent('Formato inesperado');
});

it('mientras se importa, abre en la importación', async () => {
    await open({
        site: site({
            platform: 'woocommerce',
            backfill: {
                status: 'running',
                phase: 'orders',
                from: null,
                started_at: null,
                finished_at: null,
                entities: { orders: { total: 100, sent: 40 } },
                progress: 0.4,
                error: null,
                reported_at: null,
            },
        }),
    });
    expect(screen.getByRole('tab', { name: 'Importación' })).toHaveAttribute('data-state', 'active');
    expect(screen.getByRole('tabpanel')).toHaveTextContent('40 / 100');
});

it('una importación terminada dice cuánto llegó, sin barras llenas', async () => {
    const user = userEvent.setup();
    await open({
        site: site({
            platform: 'woocommerce',
            backfill: {
                status: 'completed',
                phase: null,
                from: '2025-10-22T00:00:00Z',
                started_at: null,
                finished_at: '2026-12-22T22:00:00Z',
                entities: { orders: { total: 4200, sent: 4200 }, customers: { total: 2000, sent: 1990 } },
                progress: 1,
                error: null,
                reported_at: null,
            },
        }),
    });
    await user.click(screen.getByRole('tab', { name: 'Importación' }));
    const panel = screen.getByRole('tabpanel');
    expect(within(panel).queryByRole('progressbar')).toBeNull();
    expect(panel).toHaveTextContent('Pedidos4.200');
    expect(panel).toHaveTextContent('Clientes1.990de 2.000');
});
