import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import type { BillingOverview, Invoice, PlanInfo, Subscription } from './api';
import { BillingPage } from './BillingPage';

/* La factura por pagar se ve al entrar y, en el celular, cada una trae su botón a la vista (0.84.0, modulos.md M21). */

const START: PlanInfo = { id: 'inicio', name: 'Inicio', metric: 'contacts', included: 100, either: true, modules: ['analytics'], limits: {}, price_usd: '29', price_cop: null };
const invoice = (over: Partial<Invoice> = {}): Invoice => ({
    id: 'inv_1', number: 'IGR-2027-0004', period: '2027-03', lines: [], total: '29', currency: 'USD', status: 'overdue', payment_url: 'https://pagos.test/x',
    due_at: '2027-03-10T15:00:00Z', paid_at: null, sent_at: '2027-03-01T00:00:00Z', has_pdf: true, notes: null, ...over,
});
const live = { id: 'sub_1', status: 'active', provider: 'mercadopago', amount: '29', currency: 'USD', cycle: 'monthly', plan_id: 'inicio', last_charge_at: '2027-02-01T00:00:00Z', start_at: null, apply_at: null, ends_at: null, next_charge_at: '2027-04-01T00:00:00Z', failed_at: null, cancelled_at: null, retrying: false } as unknown as Subscription;

async function show(over: Partial<BillingOverview> = {}) {
    vi.spyOn(api, 'get').mockResolvedValue({
        account: { name: 'Pinturas', billing_status: 'active', grace_ends_at: null, trial_ends_at: null },
        plan: START, plan_source: 'assigned', usage: { period: '2027-03', computed_at: '2027-03-10T10:00:00Z', meters: [] },
        modules: [{ key: 'analytics', enabled: true, in_plan: true }], plans: [],
        pending_request: null, invoices: [invoice()], can_manage_billing: true, ...over,
    });
    const workspace = { id: 'ws_1', name: 'Pinturas', locale: 'es-CO', timezone: 'America/Bogota', currency: 'COP', abilities: ['manageWorkspace'] } as unknown as Workspace;
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace, me: { user: {} } as unknown as Me }}>
                <MemoryRouter initialEntries={['/w/ws_1/facturacion']}>
                    <BillingPage />
                </MemoryRouter>
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
    await screen.findByRole('heading', { name: 'Inicio' });
}

const phone = () => vi.stubGlobal('matchMedia', (query: string) => ({ matches: query.includes('max-width: 767px'), media: query, addEventListener: () => undefined, removeEventListener: () => undefined }));
/** ¿Sale antes del plan en la página? */
const beforePlan = (node: HTMLElement) => (node.compareDocumentPosition(screen.getByRole('heading', { name: 'Inicio' })) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0;

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

describe('la factura por pagar, arriba de todo', () => {
    it('una vencida se paga sin bajar hasta la lista', async () => {
        await show();
        const pay = screen.getByRole('link', { name: 'Pagar la factura IGR-2027-0004' });
        expect(pay.getAttribute('href')).toBe('https://pagos.test/x');
        expect(beforePlan(pay)).toBe(true);
        expect(screen.getByText('Tienes una factura vencida')).toBeInTheDocument();
        expect(screen.getByText(/^Venció el /)).toBeInTheDocument();
    });

    it('con la cuenta en gracia o en pausa, el botón va en ese mismo aviso', async () => {
        await show({ account: { name: 'Pinturas', billing_status: 'grace', billing_reason: 'overdue', grace_ends_at: '2027-03-20T12:00:00Z', trial_ends_at: null } });
        const notice = screen.getByText('Hay una factura vencida').closest<HTMLElement>('[role="status"], [role="alert"]');
        expect(notice).not.toBeNull();
        expect(within(notice as HTMLElement).getByRole('link', { name: 'Pagar la factura IGR-2027-0004' })).toBeInTheDocument();
        expect(screen.queryByText('Tienes una factura vencida')).toBeNull();
    });

    it('la que falta pagar también, y la que se cobra sola no se pide', async () => {
        await show({ invoices: [invoice({ status: 'sent' })] });
        expect(screen.getByText('Tienes una factura por pagar')).toBeInTheDocument();
        cleanup();
        await show({ invoices: [invoice({ status: 'sent' })], subscription: live });
        expect(screen.queryByText('Tienes una factura por pagar')).toBeNull();
    });

    it('sin nada por pagar no aparece', async () => {
        await show({ invoices: [invoice({ status: 'paid', payment_url: null })] });
        expect(screen.queryByRole('link', { name: /^Pagar/ })).toBeNull();
        expect(screen.queryByText(/por pagar$/)).toBeNull();
    });
});

describe('las facturas en el celular', () => {
    it('van una debajo de otra con su fecha y sus botones, sin tabla que se deslice', async () => {
        phone();
        await show({ invoices: [invoice(), invoice({ id: 'inv_0', number: 'IGR-2027-0003', period: '2027-02', status: 'paid', payment_url: null, due_at: '2027-02-10T15:00:00Z' })] });
        const list = screen.getByRole('list', { name: 'Facturas' });
        const rows = within(list).getAllByRole('listitem');
        expect(rows).toHaveLength(2);
        const [first] = rows;
        expect(within(first as HTMLElement).getByText('Vencida')).toBeInTheDocument();
        expect(within(first as HTMLElement).getByText(/^Venció el /)).toBeInTheDocument();
        expect(within(first as HTMLElement).getByRole('link', { name: 'Pagar IGR-2027-0004' })).toBeInTheDocument();
        expect(within(first as HTMLElement).getByRole('link', { name: 'PDF de IGR-2027-0004' })).toBeInTheDocument();
        expect(screen.queryByRole('columnheader', { name: 'Vence' })).toBeNull();
    });
});
