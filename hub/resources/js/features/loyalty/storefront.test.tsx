import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { STOREFRONT_SHORTCODES, StorefrontTab, launcherState } from './StorefrontTab';
import type { LoyaltyOverview } from './types';

/*
 * «En tu tienda» (0.30.0, W6): el botón flotante de recompensas, dónde aparece el programa con «Copiar» y el aviso de
 * los sitios con un plugin anterior al 0.1.10.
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

const overview = (over: Partial<LoyaltyOverview> = {}): LoyaltyOverview =>
    ({
        program: {
            id: 'lp_1',
            status: 'active',
            currency_name: 'Puntos Pintor',
            earn_rules: { per_amount: { points: 1, amount: '1000' }, signup: 100 },
            redeem_rules: { min_points: 0, coupon_expiry_days: 30 },
            expiry_policy: { months: 12, warning_days: 15 },
            pending_days: 15,
            wallet_rules: { cashback_pct: 0 },
        },
        tiers: [],
        rewards: [],
        categories: [],
        currency: 'COP',
        explainer: null,
        storefront: { launcher: false, position: 'left' },
        plugin: { version: '0.1.10', old_sites: [] },
        vip_shipping: { version: '0.1.27', old_sites: [] },
        ...over,
    });

let calls: { url: string; method: string; body: unknown }[] = [];

beforeEach(() => {
    calls = [];
    vi.stubGlobal(
        'fetch',
        vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
            const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url;
            const body: unknown = typeof init?.body === 'string' ? JSON.parse(init.body) : null;
            calls.push({ url, method: init?.method ?? 'GET', body });
            const saved = body as LoyaltyOverview['storefront'] | null;
            return Promise.resolve(new Response(JSON.stringify(overview(saved ? { storefront: saved } : {})), { status: 200, headers: { 'Content-Type': 'application/json' } }));
        }),
    );
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

function show(data: LoyaltyOverview, abilities = ['viewWorkspace', 'manageMarketing']) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <TooltipProvider>
                <WorkspaceContext.Provider value={{ workspace: workspace(abilities), me }}>
                    <StorefrontTab data={data} />
                </WorkspaceContext.Provider>
            </TooltipProvider>
        </QueryClientProvider>,
    );
}

describe('En tu tienda', () => {
    it('enciende el botón, elige el lado y lo guarda', async () => {
        const user = userEvent.setup();
        show(overview());
        expect(screen.getByText('Apagado: tus clientes ven sus recompensas solo en Mi cuenta.')).toBeTruthy();
        expect(screen.queryByRole('radio', { name: 'Derecha' })).toBeNull();
        // Sin cambios no hay nada que guardar (0.84.0); «Descartar» lo deja como estaba.
        expect(screen.queryByRole('button', { name: 'Guardar cambios' })).toBeNull();
        await user.click(screen.getByRole('switch', { name: 'Mostrar el botón en mi tienda' }));
        await user.click(screen.getByRole('button', { name: 'Descartar' }));
        expect(screen.getByRole('switch', { name: 'Mostrar el botón en mi tienda' }).getAttribute('aria-checked')).toBe('false');
        expect(screen.queryByRole('button', { name: 'Guardar cambios' })).toBeNull();

        await user.click(screen.getByRole('switch', { name: 'Mostrar el botón en mi tienda' }));
        await user.click(screen.getByRole('radio', { name: 'Derecha' }));
        await user.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        await waitFor(() => expect(calls.filter((c) => c.method === 'PUT')).toHaveLength(1));
        const put = calls.find((c) => c.method === 'PUT');
        expect(put?.url).toMatch(/\/api\/w\/ws_1\/loyalty\/storefront$/);
        expect(put?.body).toEqual({ launcher: true, position: 'right' });
    });

    it('muestra en vivo lo que ve el cliente: sin el botón, la ficha con «Gana N puntos» (0.61.0)', async () => {
        const user = userEvent.setup();
        show(overview());
        expect(screen.getByTestId('loyalty-widget-preview')).toBeTruthy();
        expect(screen.getByTestId('preview-earn').textContent).toContain('Gana 120 Puntos Pintor');
        expect(screen.queryByText('Mis Puntos Pintor')).toBeNull();
        await user.click(screen.getByRole('switch', { name: 'Mostrar el botón en mi tienda' }));
        await user.click(screen.getByRole('radio', { name: 'Mis recompensas' }));
        expect(screen.getByText('Mis Puntos Pintor')).toBeTruthy();
        expect(screen.getByText('Cómo ganar más Puntos Pintor')).toBeTruthy();
    });

    it('dónde aparece, con los códigos para copiar', () => {
        show(overview({ storefront: { launcher: true, position: 'left' } }));
        expect(screen.getByText('Dónde aparece en tu tienda')).toBeTruthy();
        for (const s of STOREFRONT_SHORTCODES) {
            expect(screen.getByDisplayValue(s.code)).toBeTruthy();
        }
        expect(screen.getByText(/bloque «Programa de recompensas»/)).toBeTruthy();
        expect(screen.getByText(/Se ve en toda la tienda/)).toBeTruthy();
        expect(screen.queryByText(/actualiza el plugin/)).toBeNull();
    });

    it('avisa de los sitios con un plugin anterior y quien no administra el marketing solo lo ve', () => {
        show(overview({ plugin: { version: '0.1.10', old_sites: [{ id: 'st_1', name: 'tienda.co', plugin_version: '0.1.9' }] } }), ['viewWorkspace']);
        expect(screen.getByText('Para mostrar el programa fuera de Mi cuenta, actualiza el plugin a la 0.1.10')).toBeTruthy();
        expect(screen.getByText('tienda.co (plugin 0.1.9)')).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'Guardar cambios' })).toBeNull();
        expect(screen.getByRole('switch', { name: 'Mostrar el botón en mi tienda' }).hasAttribute('disabled')).toBe(true);
    });

    it('launcherState', () => {
        expect(launcherState({ launcher: false, position: 'left' }, 'active')).toBe('off');
        expect(launcherState({ launcher: true, position: 'left' }, 'active')).toBe('on');
        expect(launcherState({ launcher: true, position: 'right' }, 'draft')).toBe('waiting');
        expect(launcherState({ launcher: true, position: 'right' }, 'paused')).toBe('waiting');
    });
});
