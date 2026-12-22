import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import esCO from '@/locales/es-CO/billing.json';
import type { BillingOverview, BillingReason, Invoice, PlanInfo } from './api';
import { BillingBanner } from './BillingBanner';
import { BillingPage } from './BillingPage';
import { bannerText } from './model';

/* Quién ve qué en «Plan y facturación» y qué dice el aviso según el motivo (0.81.0, modulos.md M21). */

const plan = (id: string, name: string, usd: string): PlanInfo => ({ id, name, metric: 'contacts', included: 100, either: true, modules: id === 'crece' ? ['analytics', 'inbox'] : ['analytics'], limits: {}, price_usd: usd, price_cop: null });
const START = plan('inicio', 'Inicio', '29');
const GROW = plan('crece', 'Crecimiento', '99');
const invoice: Invoice = { id: 'inv_1', number: 'IGR-2027-0004', period: '2027-03', lines: [], total: '29', currency: 'USD', status: 'overdue', payment_url: 'https://pagos.test/x', due_at: '2027-03-10T00:00:00Z', paid_at: null, sent_at: '2027-03-01T00:00:00Z', has_pdf: true, notes: null };

function overview(over: Partial<BillingOverview> = {}): BillingOverview {
    return {
        account: { name: 'Pinturas', billing_status: 'active', grace_ends_at: null, trial_ends_at: null },
        plan: START, plan_source: 'assigned', usage: { period: '2027-03', computed_at: '2027-03-10T10:00:00Z', meters: [] },
        modules: [{ key: 'analytics', enabled: true, in_plan: true }, { key: 'inbox', enabled: false, in_plan: false }], plans: [START, GROW],
        pending_request: null, invoices: [invoice], can_manage_billing: true, ...over,
    };
}

function workspace(over: Partial<Workspace> = {}): Workspace {
    return { id: 'ws_1', name: 'Pinturas', locale: 'es-CO', timezone: 'America/Bogota', currency: 'COP', abilities: ['manageWorkspace'], ...over } as unknown as Workspace;
}

function show(node: React.ReactNode, ws: Workspace = workspace(), url = '/w/ws_1/facturacion') {
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace: ws, me: { user: {} } as unknown as Me }}>
                <MemoryRouter initialEntries={[url]}>{node}</MemoryRouter>
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
}

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('Plan y facturación', () => {
    it('un administrador ve el plan y el uso, sin facturas ni cambio de plan, y se le dice por qué', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(overview({ can_manage_billing: false, invoices: null }));
        show(<BillingPage />);
        expect(await screen.findByText(esCO.billing.readOnly)).toBeTruthy();
        expect(screen.getByRole('heading', { name: 'Inicio' })).toBeTruthy();
        expect(screen.getByText(esCO.billing.usage.title)).toBeTruthy();
        expect(screen.queryByText(esCO.billing.compare.title)).toBeNull();
        expect(screen.queryByText(esCO.billing.page.upgrade)).toBeNull();
        expect(screen.queryByText(esCO.billing.invoices.title)).toBeNull();
    });

    it('quien paga lo ve todo, y cada botón repetido dice de qué plan o factura es', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(overview());
        show(<BillingPage />);
        expect(await screen.findByText(esCO.billing.compare.title)).toBeTruthy();
        expect(screen.queryByText(esCO.billing.readOnly)).toBeNull();
        // En las tarjetas y en la tabla de comparar.
        expect(screen.getAllByRole('button', { name: 'Pedir este plan: Crecimiento', hidden: true })).toHaveLength(2);
        expect(screen.getByRole('link', { name: 'Pagar IGR-2027-0004' }).getAttribute('href')).toBe('https://pagos.test/x');
        expect(screen.getByRole('link', { name: 'PDF de IGR-2027-0004' })).toBeTruthy();
    });

    it('el aviso habla de lo que pasó: factura, prueba, volumen o a mano', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(overview({ account: { name: 'Pinturas', billing_status: 'grace', billing_reason: 'overage', grace_ends_at: '2027-03-20T12:00:00Z', trial_ends_at: null } }));
        show(<BillingPage />);
        expect(await screen.findByText(esCO.billing.banner.grace.overage.title)).toBeTruthy();
    });
});

describe('el aviso en todo el panel', () => {
    const paused = (reason: BillingReason | undefined) => workspace({ billing: { status: 'suspended', reason, grace_ends_at: null, trial_ends_at: null } });

    it.each(['overdue', 'trial', 'overage', 'manual'] as const)('suspendido por %s', (reason) => {
        show(<BillingBanner />, paused(reason), '/w/ws_1/inicio');
        expect(screen.getByText(esCO.billing.banner.suspended[reason].body)).toBeTruthy();
        expect(screen.queryByRole('link')).toBeNull(); // no maneja el cobro: no se le manda a pagar
    });

    it('con un hub anterior, el texto de siempre', () => {
        show(<BillingBanner />, paused(undefined), '/w/ws_1/inicio');
        expect(screen.getByText(esCO.billing.banner.suspended.title)).toBeTruthy();
        expect(bannerText('trial', 'trial')).toBe('billing.banner.trial');
    });
});
