import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { ConversionsTab } from './ConversionsTab';
import { ProgramTab } from './ProgramTab';
import { ReferralsTab } from './ReferralsTab';
import type { Conversion, Program, Referral } from './types';

/* Recompensas y comisiones de pedidos anteriores: no se pagan solas al actualizar, el dueño las aprueba (0.78.0). */

const workspace = {
    id: 'ws_1', name: 'Moda Andina', slug: 'andina', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO',
    settings: {}, status: 'active', role: 'marketing', abilities: ['viewWorkspace', 'viewDashboards', 'manageMarketing'], requires_two_factor: false,
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', email: 'd@x.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false }, workspaces: [], require_two_factor: false };

const program = {
    exists: true, id: 'rp_1', status: 'active',
    friend_reward: { kind: 'percent', amount: '10.00', expires_days: 30, minimum_amount: null },
    referrer_reward: { type: 'wallet', amount: '20000.00' },
    rules: { min_order: null, monthly_limit: 10, return_days: 15, qualify_on: 'completed', review_suspicious: true, signal_window_days: 30, invite_on_thanks: true },
    share_text: null, default_share_text: 'Te regalo {regalo}: {enlace}',
    labels: { friend_reward: '10%', referrer_reward: '$ 20.000', share_preview: '', example_link: 'https://tienda.co/?ref=ANA7K2' },
    loyalty_active: false, currency: 'COP', held: { referrals: 12, conversions: 1 },
} as unknown as Program;
const referral = {
    id: 'rf_1', status: 'ordered', review_status: 'held', rejected_reason: null, code: 'ANA7K2', referrer: { id: 'ct_1', name: 'Ana' }, friend: { id: 'ct_2', name: 'Beto' }, signals: [],
    order: { id: 'ord_1', number: '2301' }, order_amount_ws: '282000.00', friend_coupon: true, reward: null, reward_cost_ws: null, ordered_at: null, qualifies_at: '2026-11-15T15:00:00Z', rewarded_at: null, created_at: '2026-10-01T15:00:00Z',
} as Referral;
const conversion = {
    id: 'afc_1', affiliate: { id: 'aff_1', name: 'Laura' }, order: { id: 'ord_2', number: '4061' }, campaign: null, via: 'coupon', amount_ws: '270000.00', commission_ws: '27000.00', status: 'pending', held: true,
    void_reason: null, qualifies_at: '2026-11-15T15:00:00Z', approved_at: null, paid_at: null, created_at: '2026-10-01T15:00:00Z',
} as Conversion;

let calls: { url: string; method: string }[] = [];

beforeEach(() => {
    calls = [];
    vi.stubGlobal(
        'fetch',
        vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
            const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url;
            calls.push({ url, method: init?.method ?? 'GET' });
            const meta = { page: 1, last_page: 1, total: 1 };
            const data = url.includes('/referrals/program')
                ? program
                : url.includes('/affiliate-conversions')
                  ? { data: [conversion], meta, held: 1 }
                  : url.includes('/referrals')
                    ? { data: [referral], meta, counts: { ordered: 1 }, pending_review: 0, held: 12 }
                    : { data: [] };
            return Promise.resolve(new Response(JSON.stringify(data), { status: 200, headers: { 'Content-Type': 'application/json' } }));
        }),
    );
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

function show(node: ReactNode, path = '/') {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <TooltipProvider>
                <MemoryRouter initialEntries={[path]}>
                    <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
                </MemoryRouter>
            </TooltipProvider>
        </QueryClientProvider>,
    );
}
const posts = () => calls.filter((c) => c.method === 'POST').map((c) => c.url.replace(/^.*\/api\/w\/ws_1/, ''));

describe('lo de pedidos anteriores espera al dueño', () => {
    it('el programa dice cuántas son y lleva a cada lista', async () => {
        const user = userEvent.setup();
        const onShowHeld = vi.fn();
        show(<ProgramTab onShowHeld={onShowHeld} />);
        expect(await screen.findByText('Por aprobar: 12 recompensas y 1 comisión de pedidos anteriores')).toBeTruthy();
        await user.click(screen.getByRole('button', { name: 'Ver recompensas' }));
        await user.click(screen.getByRole('button', { name: 'Ver comisiones' }));
        expect(onShowHeld.mock.calls).toEqual([['referidos'], ['comisiones']]);
    });

    it('las recompensas se aprueban una por una, o todas después de confirmar', async () => {
        const user = userEvent.setup();
        show(<ReferralsTab />, '/?revision=anteriores');
        await user.click(await screen.findByRole('button', { name: 'Aprobar el referido de Beto' }));
        await waitFor(() => expect(posts()).toEqual(['/referrals/rf_1/approve']));
        expect(calls[0]?.url).toContain('review=held');
        // No promete una fecha que ya pasó.
        expect(screen.queryByText(/Califica el/)).toBeNull();
        await user.click(screen.getByRole('button', { name: 'Aprobar todas' }));
        expect(posts()).toHaveLength(1);
        const dialog = await screen.findByRole('alertdialog', { name: '¿Aprobar 12 recompensas?' });
        await user.click(within(dialog).getByRole('button', { name: 'Aprobar todas' }));
        await waitFor(() => expect(posts()[1]).toBe('/referrals/approve-held'));
    });

    it('las comisiones se aprueban o se anulan en su fila, o todas', async () => {
        const user = userEvent.setup();
        show(<ConversionsTab />, '/?revision=anteriores');
        await user.click(await screen.findByRole('button', { name: 'Aprobar la comisión del pedido 4061' }));
        await waitFor(() => expect(posts()).toEqual(['/affiliate-conversions/afc_1/approve']));
        await user.click(screen.getByRole('button', { name: 'No pagar la comisión del pedido 4061' }));
        await waitFor(() => expect(posts()[1]).toBe('/affiliate-conversions/afc_1/reject'));
        await user.click(screen.getByRole('button', { name: 'Aprobar todas' }));
        await user.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Aprobar todas' }));
        await waitFor(() => expect(posts()[2]).toBe('/affiliate-conversions/approve-held'));
        expect(calls.some((c) => c.url.includes('held=1'))).toBe(true);
    });
});
