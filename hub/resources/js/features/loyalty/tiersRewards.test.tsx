import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { RewardsTab } from './RewardsTab';
import { TiersTab } from './TiersTab';
import type { LoyaltyOverview, Reward, Tier } from './types';

/* Los beneficios del nivel que sí se dan y el producto de la recompensa elegido por su nombre (0.78.0). */

const workspace = {
    id: 'ws_1', name: 'Pinturas del Eje', slug: 'eje', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO',
    settings: {}, status: 'active', role: 'owner', abilities: ['viewWorkspace', 'manageMarketing'], requires_two_factor: false,
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', email: 'd@x.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false }, workspaces: [], require_two_factor: false };

const tier = (over: Partial<Tier['benefits']>, name: string, rank: number): Tier => ({
    id: `tr_${rank}`, name, rank, threshold_type: 'spend_12m', threshold: String(rank * 100000),
    benefits: { multiplier: 1, free_shipping: false, early_access: false, gifts: '', ...over }, wc_role: null, members: 1,
});
const overview = (over: Partial<LoyaltyOverview>): LoyaltyOverview =>
    ({
        program: {
            id: 'lp_1', status: 'active', currency_name: 'puntos',
            earn_rules: { per_amount: { points: 1, amount: '1000' } },
            redeem_rules: { min_points: 0, coupon_expiry_days: 30 },
            expiry_policy: { months: 12, warning_days: 15 }, pending_days: 15, wallet_rules: { cashback_pct: 0 },
        },
        tiers: [], rewards: [], categories: [], currency: 'COP', explainer: null,
        storefront: { launcher: false, position: 'left' },
        plugin: { version: '0.1.10', old_sites: [] },
        vip_shipping: { version: '0.1.27', old_sites: [] },
        ...over,
    });

const product = (id: string, name: string) => ({ id, name, image: null, price: '1000.00', in_stock: true, sold_90d: 3, category_ids: [] });
let calls: { url: string; method: string; body: { config?: { product_id?: string } } | null }[] = [];

beforeEach(() => {
    calls = [];
    vi.stubGlobal(
        'fetch',
        vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
            const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url;
            calls.push({ url, method: init?.method ?? 'GET', body: typeof init?.body === 'string' ? (JSON.parse(init.body) as { config?: { product_id?: string } }) : null });
            const data = url.includes('/products') ? { data: [product('88', 'Vinilo blanco'), product('95', 'Rodillo antigoteo')] } : {};
            return Promise.resolve(new Response(JSON.stringify(data), { status: 200, headers: { 'Content-Type': 'application/json' } }));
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
                <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
            </TooltipProvider>
        </QueryClientProvider>,
    );
}

describe('beneficios de los niveles', () => {
    it('«Acceso anticipado» solo se ve donde ya estaba y dice que lo aplica el dueño; con envío gratis avisa del plugin viejo', () => {
        show(
            <TiersTab
                data={overview({
                    tiers: [tier({}, 'Plata', 1), tier({ early_access: true, free_shipping: true }, 'Oro', 2)],
                    vip_shipping: { version: '0.1.27', old_sites: [{ id: 'st_1', name: 'tienda.co', plugin_version: '0.1.25' }] },
                })}
            />,
        );
        expect(screen.getAllByRole('checkbox', { name: 'Envío gratis' })).toHaveLength(2);
        expect(screen.getAllByRole('checkbox', { name: 'Acceso anticipado (lo aplicas tú en tu tienda)' })).toHaveLength(1);
        expect(screen.getByText(/actualiza el plugin a la 0\.1\.27 en: tienda\.co/)).toBeTruthy();
    });

    it('los niveles sugeridos no lo ofrecen', async () => {
        show(<TiersTab data={overview({})} />);
        await userEvent.setup().click(screen.getByRole('button', { name: 'Usar Bronce, Plata y Oro' }));
        expect(screen.getAllByRole('checkbox', { name: 'Envío gratis' })).toHaveLength(3);
        expect(screen.queryByRole('checkbox', { name: /Acceso anticipado/ })).toBeNull();
        // Cuesta dinero: ninguno lo trae encendido.
        expect(screen.queryByRole('checkbox', { name: 'Envío gratis', checked: true })).toBeNull();
    });

    it('el envío gratis de antes de actualizar espera al dueño: lo confirma o lo quita, y lo que está editando sigue ahí', async () => {
        const user = userEvent.setup();
        const old = { ...tier({ free_shipping: true }, 'Oro', 2), free_shipping_pending: true };
        show(<TiersTab data={overview({ tiers: [tier({}, 'Plata', 1), old], vip_shipping: { version: '0.1.27', old_sites: [{ id: 'st_1', name: 'tienda.co', plugin_version: '0.1.25' }] } })} />);
        expect(screen.getByText(/El nivel Oro lo promete.*ese costo lo asumes tú/)).toBeTruthy();
        // Todavía no lo da: ni explica cómo se aplica ni pide actualizar el plugin.
        expect(screen.queryByText(/actualiza el plugin/)).toBeNull();
        await user.click(screen.getByRole('button', { name: 'Darlo en el pago' }));
        await waitFor(() => expect(calls.find((c) => c.method === 'POST')).toMatchObject({ url: expect.stringContaining('/loyalty/tiers/free-shipping') as string, body: { give: true } }));

        const name = screen.getAllByRole('textbox', { name: 'Nombre' })[0] as HTMLElement;
        await user.type(name, ' especial');
        await user.click(screen.getByRole('button', { name: 'Quitarlo de los niveles' }));
        await waitFor(() => expect(calls.filter((c) => c.method === 'POST')[1]?.body).toEqual({ give: false }));
        await waitFor(() => expect(screen.queryByRole('checkbox', { name: 'Envío gratis', checked: true })).toBeNull());
        expect((name as HTMLInputElement).value).toBe('Plata especial');
    });
});

describe('producto de la recompensa', () => {
    it('muestra el nombre del que ya estaba guardado y se cambia buscándolo por nombre', async () => {
        const user = userEvent.setup();
        const reward = { id: 'rw_1', name: 'Vinilo gratis', kind: 'free_product', points_cost: 500, value: '30000.00', config: { min_order: null, expires_in_days: null, product_id: '88' }, status: 'active', redeemed: 0 } as unknown as Reward;
        show(<RewardsTab data={overview({ rewards: [reward] })} />);
        await user.click(screen.getAllByRole('button', { name: 'Editar' })[0] as HTMLElement);
        expect(await screen.findByText('Vinilo blanco')).toBeTruthy();
        await user.click(screen.getByRole('button', { name: 'Quitar producto' }));
        await user.type(screen.getByRole('combobox', { name: 'Producto que regalas' }), 'rod');
        await user.click(await screen.findByText('Rodillo antigoteo'));
        await user.click(screen.getByRole('button', { name: /Guardar/ }));
        await waitFor(() => expect(calls.some((c) => c.method === 'PATCH')).toBe(true));
        expect(calls.find((c) => c.method === 'PATCH')?.body?.config?.product_id).toBe('95');
    });
});

describe('las recompensas archivadas (0.81.0)', () => {
    it('se ven al abrirlas y se restauran con un clic', async () => {
        const user = userEvent.setup();
        const reward = (id: string, name: string, status: Reward['status']): Reward => ({ id, name, kind: 'coupon_fixed', points_cost: 500, value: '10000.00', config: { min_order: null, expires_in_days: null, product_id: null }, status, redeemed: 0 });
        show(<RewardsTab data={overview({ rewards: [reward('rw_1', 'Cupón de 10.000', 'active'), reward('rw_2', 'Cupón de Navidad', 'archived')] })} />);
        expect(screen.queryByText('Cupón de Navidad')).toBeNull();
        await user.click(screen.getByRole('button', { name: '1 recompensa archivada' }));
        await user.click(screen.getByRole('button', { name: 'Restaurar «Cupón de Navidad»' }));
        await waitFor(() => expect(calls.some((c) => c.method === 'PATCH' && c.url.endsWith('/loyalty/rewards/rw_2'))).toBe(true));
        expect(calls.find((c) => c.method === 'PATCH')?.body).toEqual({ status: 'active' });
    });
});
