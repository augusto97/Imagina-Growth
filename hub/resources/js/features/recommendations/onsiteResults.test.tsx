import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { type BannerStats, type RecoStats, hasActivity } from './api';
import { OnsiteResults } from './OnsiteResults';

/*
 * «Lo que vendieron» (0.30.0, W5): vistas, clics, agregados y ventas de las recomendaciones por bloque y de los banners
 * por banner, por periodo, con el aviso del plugin que todavía no mide.
 */

const workspace = (abilities: string[]) =>
    ({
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
        abilities,
        requires_two_factor: false,
    }) as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', email: 'd@x.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false }, workspaces: [], require_two_factor: false };

const row = (views: number, clicks: number, added: number, orders: number, revenue: string) => ({ views, clicks, added, orders, revenue, ctr: views > 0 ? Math.round((clicks / views) * 1000) / 10 : null });
const base = {
    currency: 'COP',
    window_days: 5,
    daily: [
        { date: '2026-12-14', views: 4, clicks: 2, orders: 1, revenue: '30000.00' },
        { date: '2026-12-15', views: 0, clicks: 0, orders: 0, revenue: '0.00' },
    ],
};
const reco: RecoStats = {
    ...base,
    days: 30,
    totals: row(5, 2, 1, 1, '30000.00'),
    kinds: [
        { kind: 'trending', ...row(4, 2, 1, 1, '30000.00') },
        { kind: 'bought_together', ...row(1, 0, 0, 0, '0.00') },
    ],
    plugin: { version: '0.1.10', old_sites: [{ id: 'st_1', name: 'tienda.co', plugin_version: '0.1.9' }] },
};
const banners: BannerStats = {
    ...base,
    days: 30,
    totals: row(0, 0, 0, 0, '0.00'),
    banners: [{ id: 'bn_1', name: 'Envío gratis', placement: 'top', status: 'active', ...row(0, 0, 0, 0, '0.00') }],
    plugin: { version: '0.1.10', old_sites: [] },
};

let urls: string[] = [];

beforeEach(() => {
    urls = [];
    vi.stubGlobal(
        'fetch',
        vi.fn((input: RequestInfo | URL) => {
            const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url;
            urls.push(url);
            const body = url.includes('/banners/stats') ? banners : { ...reco, days: Number(new URL(url, 'http://x').searchParams.get('days')) };
            return Promise.resolve(new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } }));
        }),
    );
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

function show(node: ReactNode, abilities = ['viewWorkspace', 'viewDashboards']) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <TooltipProvider>
                <WorkspaceContext.Provider value={{ workspace: workspace(abilities), me }}>{node}</WorkspaceContext.Provider>
            </TooltipProvider>
        </QueryClientProvider>,
    );
}

describe('OnsiteResults', () => {
    it('muestra las cifras, la tabla por bloque y el aviso del plugin anterior; cambia de periodo', async () => {
        const user = userEvent.setup();
        show(<OnsiteResults scope="recommendations" />);

        expect(await screen.findByText('Tendencia esta semana')).toBeTruthy();
        expect(screen.getByText('Lo que vendieron')).toBeTruthy();
        expect(screen.getByText(/^40\s?%\sde las vistas$/)).toBeTruthy();
        expect(screen.getByText('1 pedido')).toBeTruthy();
        expect(screen.getAllByText(/30\.000/).length).toBeGreaterThan(0);
        expect(screen.getByText('Para medir vistas y clics, actualiza el plugin a la 0.1.10')).toBeTruthy();
        expect(screen.getByText('tienda.co (plugin 0.1.9)')).toBeTruthy();
        expect(urls.some((u) => u.endsWith('/api/w/ws_1/onsite-commerce/recommendations/stats?days=30'))).toBe(true);

        await user.click(screen.getByRole('radio', { name: '7 días' }));
        await waitFor(() => expect(urls.some((u) => u.endsWith('/recommendations/stats?days=7'))).toBe(true));
    });

    it('sin actividad lo dice una vez en lugar de las cifras en cero y la gráfica (0.61.0)', async () => {
        show(<OnsiteResults scope="banners" />);
        expect(await screen.findByText(/Todavía no hay vistas ni clics en este periodo/)).toBeTruthy();
        expect(screen.queryByText('Envío gratis')).toBeNull();
        expect(screen.queryByText('Vistas')).toBeNull();
        expect(screen.queryByText('Ventas')).toBeNull();
        expect(screen.queryByText(/actualiza el plugin/)).toBeNull();
    });

    it('quien no ve los tableros no lo ve ni lo pide', () => {
        show(<OnsiteResults scope="recommendations" />, ['viewWorkspace', 'manageMarketing']);
        expect(screen.queryByText('Lo que vendieron')).toBeNull();
        expect(urls).toEqual([]);
    });

    it('hasActivity', () => {
        expect(hasActivity(row(0, 0, 0, 0, '0.00'))).toBe(false);
        expect(hasActivity(row(0, 0, 0, 1, '100.00'))).toBe(true);
    });
});
