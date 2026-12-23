import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { RECO_KINDS, type RecoOverview } from './api';
import { AutoCard } from './RecommendationsPage';

/* Recomendaciones solas en la tienda (0.34.0, W8): los dos interruptores, el aviso del bloque apagado y el del plugin. */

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

const kinds = Object.fromEntries(RECO_KINDS.map((k) => [k, true])) as RecoOverview['settings']['kinds'];
const overview = (over: Partial<RecoOverview> = {}): RecoOverview => ({
    sites: [{ id: 'st_1', name: 'tienda.co', url: 'https://tienda.co' }],
    site_id: 'st_1',
    settings: { enabled: true, kinds: { ...kinds, complete_cart: false }, auto: { product: false, cart: true } },
    plugin: { version: '0.1.12', old_sites: [{ id: 'st_1', name: 'tienda.co', plugin_version: '0.1.11' }] },
    kinds: [],
    stats: null,
    config: { min_pair_orders: 3, window_days: 365, best_sellers_days: 90 },
    ...over,
});

let bodies: unknown[] = [];

beforeEach(() => {
    bodies = [];
    vi.stubGlobal(
        'fetch',
        vi.fn((_input: RequestInfo | URL, init?: RequestInit) => {
            if (typeof init?.body === 'string') bodies.push(JSON.parse(init.body));
            return Promise.resolve(new Response(JSON.stringify({ settings: overview().settings }), { status: 200, headers: { 'Content-Type': 'application/json' } }));
        }),
    );
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

function show(data: RecoOverview, abilities = ['viewWorkspace', 'viewDashboards', 'manageMarketing']) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <TooltipProvider>
                <WorkspaceContext.Provider value={{ workspace: workspace(abilities), me }}>
                    <AutoCard overview={data} />
                </WorkspaceContext.Provider>
            </TooltipProvider>
        </QueryClientProvider>,
    );
}

describe('AutoCard', () => {
    it('enciende la ficha, avisa del bloque apagado y del plugin anterior', async () => {
        const user = userEvent.setup();
        show(overview());
        expect(screen.getByText('En tu tienda, sin pegar códigos')).toBeTruthy();
        expect(screen.getByText('Este bloque está apagado abajo: enciéndelo para que aparezca.')).toBeTruthy();
        expect(screen.getByText(/Actualiza el plugin a la 0\.1\.12 en tienda\.co/)).toBeTruthy();
        const product = screen.getByRole('switch', { name: '«Se compran juntos» en la ficha del producto' });
        expect(product.getAttribute('aria-checked')).toBe('false');
        await user.click(product);
        await waitFor(() => expect(bodies).toEqual([{ auto: { product: true } }]));
    });

    it('sin sitios viejos no avisa; quien no administra no puede cambiarlo', () => {
        show(overview({ plugin: { version: '0.1.12', old_sites: [] } }), ['viewWorkspace', 'viewDashboards']);
        expect(screen.queryByText(/Actualiza el plugin/)).toBeNull();
        expect(screen.getByRole<HTMLButtonElement>('switch', { name: '«Completa tu compra» en el carrito' }).disabled).toBe(true);
    });
});
