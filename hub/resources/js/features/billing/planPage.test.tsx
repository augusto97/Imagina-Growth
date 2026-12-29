import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { ApiError, api } from '@/lib/api';
import type { BillingOverview, PlanInfo, PlatformReturn, Usage } from './api';
import { BillingPage } from './BillingPage';

/* «Plan y facturación» (0.84.0): quedarse con el plan de la prueba, el uso que se calcula solo y cada cosa una vez. */

const plan = (id: string, name: string, usd: string, modules = ['inbox']): PlanInfo => ({ id, name, metric: 'contacts', included: 500, either: true, modules, limits: { users: 3 }, price_usd: usd, price_cop: null });
const START = plan('inicio', 'Inicio', '29');
const GROW = plan('crece', 'Crecimiento', '99', ['inbox', 'reviews']);
const usage = (over: Partial<Usage> = {}): Usage => ({ period: '2027-03', computed_at: '2027-03-10T10:00:00Z', meters: [{ metric: 'contacts', value: 120, limit: 500, pct: 24, state: 'ok' }], ...over });

function overview(over: Partial<BillingOverview> = {}): BillingOverview {
    return {
        account: { name: 'Pinturas', billing_status: 'active', grace_ends_at: null, trial_ends_at: null },
        plan: START, plan_source: 'assigned', usage: usage(), plans: [START, GROW],
        modules: [{ key: 'inbox', enabled: true, in_plan: true }, { key: 'reviews', enabled: false, in_plan: false }, { key: 'api', enabled: true, in_plan: false }],
        pending_request: null, invoices: [], can_manage_billing: true, ...over,
    };
}
const trial = (over: Partial<BillingOverview['account']> = {}) => ({ name: 'Pinturas', billing_status: 'trial' as const, grace_ends_at: null, trial_ends_at: '2099-01-10T00:00:00Z', ...over });

function show(data: BillingOverview) {
    vi.spyOn(api, 'get').mockResolvedValue(data);
    const workspace = { id: 'ws_1', name: 'Pinturas', locale: 'es-CO', timezone: 'America/Bogota', currency: 'COP', abilities: ['manageWorkspace', 'manageBilling'] } as unknown as Workspace;
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace, me: { user: { email: 'duena@pinturas.co' } } as unknown as Me }}>
                <MemoryRouter initialEntries={['/w/ws_1/facturacion']}>
                    <BillingPage />
                </MemoryRouter>
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
}
/** El plan de ahora, arriba. */
const current = async () => (await screen.findByRole('heading', { name: 'Inicio', level: 2 })).closest('section') as HTMLElement;

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('quedarse con el plan de la prueba', () => {
    it('en la prueba se pide con un botón, y el diálogo dice qué pasa', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ id: 'pcr_1', to_plan: 'inicio' });
        show(overview({ account: trial() }));
        fireEvent.click(within(await current()).getByRole('button', { name: 'Quedarme con este plan' }));
        const dialog = await screen.findByRole('dialog', { name: 'Quedarte con el plan Inicio' });
        fireEvent.click(within(dialog).getByRole('button', { name: 'Enviar pedido' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/billing/plan-request', { plan_id: 'inicio', billing_cycle: 'monthly' }));
    });

    it('cuando la prueba está por terminar o ya terminó, el botón va en el aviso y no se repite en el plan', async () => {
        show(overview({ account: trial({ billing_status: 'grace', billing_reason: 'trial', grace_ends_at: '2027-03-20T12:00:00Z', trial_ends_at: '2027-03-13T12:00:00Z' }) }));
        const notice = (await screen.findByText('Terminó la prueba')).closest<HTMLElement>('[role="status"]');
        expect(within(notice as HTMLElement).getByRole('button', { name: 'Quedarme con este plan' })).toBeInTheDocument();
        expect(within(await current()).queryByRole('button', { name: 'Quedarme con este plan' })).toBeNull();
    });

    it('ya pedido, lo dice y no lo vuelve a ofrecer; sin prueba, tampoco', async () => {
        show(overview({ account: trial(), pending_request: { id: 'pcr_1', to_plan: 'inicio', billing_cycle: 'monthly', created_at: null } }));
        expect(within(await current()).getByText('Pediste quedarte con el plan Inicio. El equipo te escribe para confirmarlo.')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /^Quedarme con este plan/ })).toBeNull();
        cleanup();
        show(overview());
        await current();
        expect(screen.queryByRole('button', { name: /^Quedarme con este plan/ })).toBeNull();
    });

    it('con pagos en línea lleva a pagarlo', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ options: [] });
        show(overview({ account: trial(), gateways: [{ key: 'paypal', label: 'PayPal', test: false }] }));
        fireEvent.click(within(await current()).getByRole('button', { name: 'Quedarme con este plan' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/billing/subscription/quote', { plan_id: 'inicio', cycle: 'monthly' }));
    });
});

describe('el uso del mes', () => {
    it('si todavía no se calculó, se calcula solo al abrir', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ usage: usage() });
        show(overview({ usage: usage({ computed_at: null }) }));
        expect(await screen.findByText('Estamos calculando tu uso de este mes…')).toBeInTheDocument();
        expect(await screen.findByRole('meter', { name: 'Contactos activos' })).toBeInTheDocument();
        expect(post).toHaveBeenCalledTimes(1);
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/billing/usage/refresh');
    });

    it('si falla lo dice y se puede reintentar', async () => {
        const post = vi.spyOn(api, 'post').mockRejectedValueOnce(new ApiError(500, 'http', 'x', {}, {})).mockResolvedValue({ usage: usage() });
        show(overview({ usage: usage({ computed_at: null }) }));
        expect(await screen.findByText('No pudimos calcular tu uso de este mes.')).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Reintentar' }));
        expect(await screen.findByRole('meter', { name: 'Contactos activos' })).toBeInTheDocument();
        expect(post).toHaveBeenCalledTimes(2);
    });

    it('hay un solo botón para actualizarlo y no repite «Dentro del plan»', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ usage: usage() });
        show(overview());
        await current();
        expect(screen.getAllByRole('button', { name: /Actualizar/ })).toHaveLength(1);
        expect(post).not.toHaveBeenCalled();
        expect(screen.queryByText('Dentro del plan')).toBeNull();
        cleanup();
        show(overview({ usage: usage({ meters: [{ metric: 'contacts', value: 450, limit: 500, pct: 90, state: 'warning' }] }) }));
        expect(await screen.findByText('Cerca del límite (80 %)')).toBeInTheDocument();
    });
});

describe('cada cosa una vez', () => {
    it('lo que incluye el plan se abre con un botón y separa lo que trae de lo que no', async () => {
        show(overview());
        fireEvent.click(within(await current()).getByRole('button', { name: 'Ver qué incluye' }));
        const dialog = await screen.findByRole('dialog', { name: 'Qué incluye tu plan' });
        expect(within(within(dialog).getByRole('list', { name: 'Incluido' })).getByText('Bandeja de WhatsApp')).toBeInTheDocument();
        expect(within(within(dialog).getByRole('list', { name: 'Incluido' })).getByText('Activado por el equipo')).toBeInTheDocument();
        expect(within(within(dialog).getByRole('list', { name: 'No incluido' })).getByText('Reseñas y NPS')).toBeInTheDocument();
        expect(screen.queryByRole('heading', { name: 'Módulos' })).toBeNull();
    });

    it('sin ventas de la plataforma este mes ni el anterior no deja una tarjeta vacía', async () => {
        const nothing: PlatformReturn = { currency: 'COP', plan: null, price: null, price_source: null, reason: null, current: { from: '', to: '', generated: 0, orders: 0, ratio: null, sources: [] }, previous: { from: '', to: '', generated: 0, orders: 0, ratio: null }, change_pct: null, in_progress: true };
        show(overview({ return: nothing }));
        await current();
        expect(screen.queryByText('Lo que te devolvió la plataforma')).toBeNull();
        cleanup();
        show(overview({ return: { ...nothing, previous: { ...nothing.previous, generated: 90000 } } }));
        expect(await screen.findByText('Lo que te devolvió la plataforma')).toBeInTheDocument();
    });
});

/* 0.98.0: los planes dicen «+ IVA» si el dueño de la plataforma lo marcó, y quien no tiene plan no lee «$0». */
describe('los precios de los planes', () => {
    it('con IVA lo dicen, con el mismo valor', async () => {
        show(overview({ plan: { ...START, plus_tax: true }, plans: [{ ...START, plus_tax: true }, { ...GROW, plus_tax: false }] }));
        expect(within(await current()).getByText('al mes + IVA')).toBeInTheDocument();
        expect(screen.getAllByText('al mes').length).toBeGreaterThan(0);
        expect(screen.getAllByText(/^US\$\s?29/).length).toBeGreaterThan(0);
    });

    it('sin plan lo dice, sin un precio en cero', async () => {
        show(overview({ plan: plan('diagnostico', 'Sin plan', '0'), plan_source: 'default', no_plan: true }));
        expect(await screen.findByRole('heading', { name: 'Sin plan', level: 2 })).toBeInTheDocument();
        expect(document.body.textContent).not.toMatch(/US\$\s?0(?!\d)|[Gg]ratis/);
    });
});
