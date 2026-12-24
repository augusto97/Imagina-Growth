import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { ApiError, api } from '@/lib/api';
import { formatMoney } from '@/lib/format';
import type { ClientDetail, PlatformAccount, PlatformOverview, PlatformWorkspace } from './api';
import { EditClientForm } from './ClientForms';
import { clientFilterCounts, filterClients, worstUsage } from './clients';
import { ClientsTab } from './ClientsTab';

/*
 * Plataforma → Clientes (0.84.0): la lista se lee de un vistazo, cambiar el plan pide confirmar (antes era un desplegable en cada fila
 * que se movía con la rueda del mouse) y la ficha reúne plan, cobro, negocios, personas y facturas.
 */

const business = (over: Partial<PlatformWorkspace> = {}): PlatformWorkspace => ({
    id: 'ws_1', name: 'Café Centro', usage: { metric: 'contacts', value: 1200, limit: 5000, pct: 24, state: 'ok' }, ai: { metric: 'ai_cost_usd', value: 3.2, limit: 20, pct: 16, state: 'ok' }, overrides: {}, ...over,
});

const account = (over: Partial<PlatformAccount> = {}): PlatformAccount => ({
    id: 'acc_1', name: 'Café Sierra', type: 'direct', plan_id: 'pro', billing_cycle: 'monthly', paid_until: null, billing_status: 'active', grace_ends_at: null, trial_ends_at: null, by_hand: null,
    open_invoices: 0, overdue_invoices: 0, subscription: null, workspaces: [business()], ...over,
});

const accounts = [
    account(),
    account({ id: 'acc_2', name: 'Dental Sonrisa', billing_status: 'grace', grace_ends_at: '2027-01-20T12:00:00Z', open_invoices: 2, overdue_invoices: 1 }),
    account({ id: 'acc_3', name: 'Moda Andina', plan_id: null, billing_status: 'trial', trial_ends_at: '2027-02-10T12:00:00Z', workspaces: [business({ id: 'ws_3', name: 'Moda', usage: { metric: 'contacts', value: 990, limit: 1000, pct: 99, state: 'warning' } })] }),
];

const plans = [
    { id: 'pro', name: 'Pro', public: true, archived: false },
    { id: 'inicio', name: 'Inicio', public: true, archived: false },
    { id: 'viejo', name: 'Viejo', public: true, archived: true },
] as unknown as PlatformOverview['plans'];

const overview = (over: Partial<PlatformOverview> = {}): PlatformOverview => ({ alerts: [], accounts, plans, modules: ['onsite', 'quotes'], plan_requests: [], ...over });

const detail = (over: Partial<ClientDetail> = {}): ClientDetail => ({
    id: 'acc_1', name: 'Café Sierra', type: 'direct', legal_name: null, country: 'CO', billing_email: 'cobros@cafe.co', plan_id: 'pro', billing_status: 'active', created_at: '2026-10-01T12:00:00Z', account_users: [],
    workspaces: [
        {
            id: 'ws_1', name: 'Café Centro', country: 'CO', currency: 'COP', sites: 1, created_at: null,
            members: [{ id: 'usr_m', name: 'Mayerli Gómez', email: 'mayerli@cafe.co', role: 'owner', review_until: null, can_review: true, can_impersonate: true, can_reset_two_factor: true }],
            invitations: [{ id: 'inv_9', email: 'pedro@cafe.co', role: 'agent', expires_at: null }],
        },
    ],
    ...over,
});

const workspace = { id: 'ws_p', locale: 'es-CO', timezone: 'America/Bogota', currency: 'COP', abilities: [] } as unknown as Workspace;

function show(data: PlatformOverview = overview(), path = '/w/ws_p/plataforma') {
    vi.spyOn(api, 'get').mockImplementation((url: string) => {
        if (url === '/api/platform/overview') return Promise.resolve(data);
        if (url.startsWith('/api/platform/accounts/')) return Promise.resolve({ account: detail() });
        if (url.startsWith('/api/platform/invoices')) return Promise.resolve({ data: [], total: 0, has_more: false });
        return new Promise(() => undefined);
    });
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <TooltipProvider>
                <WorkspaceContext.Provider value={{ workspace, me: { user: {} } as unknown as Me }}>
                    <MemoryRouter initialEntries={[path]}>
                        <ClientsTab data={data} />
                    </MemoryRouter>
                </WorkspaceContext.Provider>
            </TooltipProvider>
        </QueryClientProvider>,
    );
}

const names = () => screen.getAllByRole('row').slice(1).map((r) => within(r).getAllByRole('button')[0]?.textContent);

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('qué clientes se ven', () => {
    it('filtra por atraso, prueba, volumen y plan, y busca por el cliente o sus negocios', () => {
        const ids = (filter: Parameters<typeof filterClients>[1], q = '') => filterClients(accounts, filter, q).map((a) => a.id);
        expect(ids('all')).toEqual(['acc_1', 'acc_2', 'acc_3']);
        expect(ids('late')).toEqual(['acc_2']);
        expect(ids('trial')).toEqual(['acc_3']);
        expect(ids('usage')).toEqual(['acc_3']);
        expect(ids('no_plan')).toEqual(['acc_3']);
        expect(ids('all', 'cafe')).toEqual(['acc_1', 'acc_2']);
        expect(ids('all', 'moda')).toEqual(['acc_3']);
        expect(clientFilterCounts(accounts)).toEqual({ all: 3, late: 1, trial: 1, usage: 1, no_plan: 1 });
    });

    it('el uso de un cliente es el del negocio que peor va', () => {
        const usage = (state: 'ok' | 'warning' | 'critical') => business({ usage: { ...business().usage, state } });
        expect(worstUsage({ workspaces: [usage('ok'), usage('critical'), usage('warning')] })).toBe('critical');
        expect(worstUsage({ workspaces: [usage('ok'), usage('warning')] })).toBe('warning');
        expect(worstUsage({ workspaces: [] })).toBe('ok');
    });
});

describe('la lista de clientes', () => {
    it('en cada fila, el plan y el cobro se leen: nada se cambia con un desplegable suelto', () => {
        show();
        expect(names()).toEqual(['Café Sierra', 'Dental Sonrisa', 'Moda Andina']);
        const rows = screen.getAllByRole('row');
        expect(within(rows[1] as HTMLElement).queryByRole('combobox')).toBeNull();
        expect(within(rows[1] as HTMLElement).getByText('Pro')).toBeTruthy();
        expect(within(rows[1] as HTMLElement).getByText('Mes a mes')).toBeTruthy();
        expect(within(rows[2] as HTMLElement).getByText('1 vencida')).toBeTruthy();
        expect(within(rows[3] as HTMLElement).getByText('Sin plan')).toBeTruthy();
    });

    it('el filtro llega en la dirección, dice cuántos hay y se quita', () => {
        show(overview(), '/w/ws_p/plataforma?ver=late');
        expect(names()).toEqual(['Dental Sonrisa']);
        expect(screen.getByRole<HTMLOptionElement>('option', { name: 'Con pagos atrasados (1)' }).selected).toBe(true);
        fireEvent.change(screen.getByRole('searchbox', { name: 'Buscar cliente o negocio' }), { target: { value: 'zzz' } });
        fireEvent.click(screen.getByRole('button', { name: 'Quitar filtros' }));
        expect(names()).toHaveLength(3);
    });

    it('en el celular cada cliente es una fila con lo que pide atención', () => {
        vi.stubGlobal('matchMedia', (query: string) => ({ matches: query.includes('767'), media: query, addEventListener: vi.fn(), removeEventListener: vi.fn() }));
        show();
        const items = within(screen.getByRole('list', { name: 'Clientes' })).getAllByRole('listitem');
        expect(items).toHaveLength(3);
        expect(within(items[1] as HTMLElement).getByText('1 vencida')).toBeTruthy();
        expect(within(items[0] as HTMLElement).getByText('Pro · Mes a mes')).toBeTruthy();
    });

    it('cambiar el plan se hace en un diálogo con el plan y la forma de pago, y solo se guarda si cambió algo', async () => {
        const user = userEvent.setup();
        const put = vi.spyOn(api, 'put').mockResolvedValue({});
        show();
        await user.click(screen.getByRole('button', { name: 'Más acciones de Café Sierra' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Cambiar el plan' }));
        const dialog = await screen.findByRole('dialog', { name: 'Plan de Café Sierra' });
        const save = within(dialog).getByRole<HTMLButtonElement>('button', { name: 'Cambiar el plan' });
        expect(save.disabled).toBe(true);
        // Uno archivado no se ofrece a quien no lo tiene.
        expect(within(dialog).getAllByRole('option').map((o) => o.textContent)).not.toContain('Viejo');
        await user.selectOptions(within(dialog).getByLabelText('Plan'), 'inicio');
        await user.selectOptions(within(dialog).getByLabelText('Forma de pago'), 'annual');
        await user.click(save);
        await waitFor(() => expect(put).toHaveBeenCalledWith('/api/platform/accounts/acc_1/plan', { plan_id: 'inicio', billing_cycle: 'annual' }));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    });

    it('con cobro automático avisa que la pasarela sigue cobrando lo de antes', async () => {
        const user = userEvent.setup();
        show(overview({ accounts: [account({ subscription: { provider: 'mercadopago', status: 'active', amount: '990000', currency: 'COP', next_charge_at: '2027-01-15T12:00:00Z' } as PlatformAccount['subscription'] })] }));
        await user.click(screen.getByRole('button', { name: 'Más acciones de Café Sierra' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Cambiar el plan' }));
        const dialog = await screen.findByRole('dialog', { name: 'Plan de Café Sierra' });
        expect(within(dialog).getByText(new RegExp(`Mercado Pago le sigue cobrando ${formatMoney('990000', 'COP').replace(/[$.\s]/g, '.')}`))).toBeTruthy();
    });
});

describe('la ficha del cliente', () => {
    async function open() {
        const user = userEvent.setup();
        show();
        await user.click(screen.getByRole('button', { name: 'Café Sierra' }));
        const sheet = await screen.findByRole('dialog', { name: 'Café Sierra' });
        await within(sheet).findByText('Mayerli Gómez');
        return { user, sheet };
    }

    it('reúne plan, cobro, negocios con su uso, personas e invitaciones', async () => {
        const { sheet } = await open();
        for (const title of ['Plan y cobro', 'Negocios', 'Facturas']) expect(within(sheet).getByRole('heading', { name: title })).toBeTruthy();
        expect(within(sheet).getByText('Pro · Mes a mes')).toBeTruthy();
        expect(within(sheet).getByText('1.200 de 5.000')).toBeTruthy();
        expect(within(sheet).getByText('pedro@cafe.co')).toBeTruthy();
        expect(within(sheet).getByRole('button', { name: 'Entrar como soporte: Café Centro' })).toBeTruthy();
    });

    it('lo que se hace con una persona va en su menú', async () => {
        const { user, sheet } = await open();
        await user.click(within(sheet).getByRole('button', { name: 'Más acciones de Mayerli Gómez' }));
        expect((await screen.findAllByRole('menuitem')).map((i) => i.textContent)).toEqual(['Entrar como Mayerli', 'Restablecer verificación', 'Cuenta para revisor', 'Sacar del negocio']);
        await user.click(screen.getByRole('menuitem', { name: 'Entrar como Mayerli' }));
        expect(await within(sheet).findByText('Entrar como Mayerli Gómez')).toBeTruthy();
        await user.click(within(sheet).getByRole('button', { name: 'Cancelar' }));
        expect(await within(sheet).findByRole('heading', { name: 'Negocios' })).toBeTruthy();
    });

    it('los módulos cambiados a mano se dicen y uno se vuelve a dejar según el plan', async () => {
        const user = userEvent.setup();
        const put = vi.spyOn(api, 'put').mockResolvedValue({});
        show(overview({ accounts: [account({ workspaces: [business({ overrides: { quotes: false } })] })] }));
        await user.click(screen.getByRole('button', { name: 'Café Sierra' }));
        const sheet = await screen.findByRole('dialog', { name: 'Café Sierra' });
        await user.click(await within(sheet).findByRole('button', { name: '1 cambiado a mano' }));
        await user.selectOptions(await within(sheet).findByRole('combobox', { name: 'Cotizador' }), 'plan');
        await waitFor(() => expect(put).toHaveBeenCalledWith('/api/platform/workspaces/ws_1/features/quotes', { enabled: null }));
    });
});

describe('editar los datos de un cliente', () => {
    const agency = detail({
        type: 'agency',
        account_users: [
            { id: 'usr_a', name: 'Ana Ruiz', email: 'ana@agencia.co', role: 'agency_owner', can_reset_two_factor: false },
            { id: 'usr_b', name: 'Beto Mora', email: 'beto@agencia.co', role: 'agency_member', can_reset_two_factor: false },
        ] as unknown as ClientDetail['account_users'],
    });
    const edit = (client: ClientDetail) =>
        render(
            <QueryClientProvider client={new QueryClient()}>
                <EditClientForm client={client} onDone={() => undefined} />
            </QueryClientProvider>,
        );

    it('al pasar de agencia a negocio dice quiénes dejan de entrar, y si no se puede dice por qué', async () => {
        vi.spyOn(api, 'patch').mockRejectedValue(new ApiError(422, 'validation', 'Revisa los datos', { type: 'Hoy a Café Centro solo se entra por la agencia.' }));
        edit(agency);
        expect(screen.queryByText('Ya nadie entra por la agencia')).toBeNull();
        await userEvent.selectOptions(screen.getByLabelText('Tipo'), 'direct');
        expect(screen.getByRole('status').textContent).toBe('Ya nadie entra por la agenciaAna Ruiz y Beto Mora dejan de entrar a los negocios donde no son del equipo.');
        await userEvent.click(screen.getByRole('button', { name: 'Guardar' }));
        expect(await screen.findByText('Hoy a Café Centro solo se entra por la agencia.')).toBeTruthy();
    });

    it('un negocio que nunca fue agencia, o una agencia sin nadie, no dice nada', async () => {
        edit({ ...agency, account_users: [] });
        await userEvent.selectOptions(screen.getByLabelText('Tipo'), 'direct');
        expect(screen.queryByRole('status')).toBeNull();
    });
});
