import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { hasUnsaved } from '@/lib/unsaved';
import { useToasts } from '@/stores/toast';
import type { AgencyOverview } from '../api';
import { ClientsTab } from '../ClientsTab';
import { agencyClient } from '../fixtures';
import type { AgencyEarningsAccount } from './api';
import { earningsAccount, earningsClient, priceOf } from './fixtures';

/* «Lo que ganas con tus clientes» (0.94.0): solo quien es dueño de la agencia lo ve, arriba del panel, en cada fila y en la ficha del cliente. */

const user = userEvent.setup({ pointerEventsCheck: 0 });
const PRICE = '/api/w/ws_agency/agency/clients/ws_Caf%C3%A9/price';
const cafe = earningsClient('Café', { state: 'priced', price: priceOf(), counts: true, left: { currency: 'COP', amount: '205000.00', fx: null } });
const spa = earningsClient('Spa');
const taller = earningsClient('Taller');
const filled = (over: Partial<AgencyEarningsAccount> = {}) =>
    earningsAccount({ income: [{ currency: 'COP', amount: '400000.00', clients: 1 }], left: [{ currency: 'COP', amount: '10000.00' }], missing: 1, clients: [cafe, spa], ...over });

function show(account: AgencyEarningsAccount | Error, { owner = true, names = ['Agencia', 'Café', 'Spa'] }: { owner?: boolean; names?: string[] } = {}) {
    const clients = names.map((name) => agencyClient({ name }));
    const overview = {
        accounts: [{ id: 'acc_1', name: 'Imagina La Web', billing_status: null, can_manage: owner, earnings: owner }],
        clients,
        totals: { clients: clients.length, money_by_currency: { COP: 0 }, critical_insights: 0, disconnected: 0, over_limit: 0, needs_attention: 0, waiting: 0, pending: 0 },
        refreshing: false,
    } satisfies AgencyOverview;
    const get = vi.spyOn(api, 'get').mockImplementation((path: string) => {
        if (path.includes('/agency/overview')) return Promise.resolve(overview as never);
        if (path.includes('/agency/earnings')) return account instanceof Error ? Promise.reject(account) : Promise.resolve({ accounts: [account] } as never);
        return Promise.resolve((path.includes('/pieces') ? { pieces: [] } : { templates: [] }) as never);
    });
    const workspace = { id: 'ws_agency', name: 'Agencia', locale: 'es-CO', currency: 'COP', timezone: 'America/Bogota', abilities: ['viewAgency'] } as unknown as Workspace;
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace, me: { user: {} } as unknown as Me }}>
                <TooltipProvider>
                    <MemoryRouter>
                        <ClientsTab />
                    </MemoryRouter>
                </TooltipProvider>
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
    return get;
}

const mine = (name = 'Lo que ganas con tus clientes') => screen.findByRole('region', { name });
const plain = (el: Element | null | undefined) => (el?.textContent ?? '').replaceAll('\u00a0', ' ');
const file = (name: string) => screen.findByRole('dialog', { name });

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
});
afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

describe('quién lo ve', () => {
    it('los demás de la agencia no lo ven y ni siquiera se pide', async () => {
        const get = show(filled(), { owner: false });
        await user.click(await screen.findByRole('button', { name: 'Café' }));
        expect(await file('Café')).toBeInTheDocument();
        expect(screen.queryByText('Lo que le cobras')).toBeNull();
        expect(screen.queryByRole('columnheader', { name: 'Te queda' })).toBeNull();
        expect(screen.queryByRole('region', { name: 'Lo que ganas con tus clientes' })).toBeNull();
        expect(get.mock.calls.some(([path]) => path.includes('earnings'))).toBe(false);
    });

    it('si dejó de ser dueño con la pantalla abierta, desaparece todo', async () => {
        show(new ApiError(403, 'forbidden', 'Lo que gana la agencia solo lo ve quien es su dueño.'));
        await screen.findByRole('button', { name: 'Café' });
        await waitFor(() => expect(screen.queryByRole('columnheader', { name: 'Te queda' })).toBeNull());
        expect(screen.queryByText('No pudimos cargar lo que ganas con tus clientes.')).toBeNull();
    });

    it('si falla la conexión lo dice, y los clientes se siguen viendo', async () => {
        show(new Error('sin conexión'));
        expect(await screen.findByText('No pudimos cargar lo que ganas con tus clientes.')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Café' })).toBeInTheDocument();
    });
});

describe('arriba del panel', () => {
    it('lo que queda, lo que entra y lo que cuesta, en una frase', async () => {
        show(filled({ last_month: [{ currency: 'COP', amount: '300000.00' }] }));
        const box = await mine();
        expect(plain(within(box).getByRole('heading'))).toBe('Te quedan $10.000 este mes');
        expect(plain(box)).toContain('Entran $400.000. Te cuesta $390.000: tu plan de este mes, dividido entre tus 2 clientes. En noviembre entraron $300.000.');
        expect(plain(box)).toContain('Solo lo ven los dueños de la agencia.');
        expect(within(box).getByText('1 cliente sin precio puesto')).toBeInTheDocument();
    });

    it('con varias monedas dice lo de cada una y el total con su tasa; sin tasa, no suma', async () => {
        const fx = { currency: 'COP', fx: { rate: 4000, date: '2026-12-10', source: 'x', manual: false, stale: false }, attribution_url: null };
        const income = [{ currency: 'COP', amount: '400000.00', clients: 1 }, { currency: 'USD', amount: '100.00', clients: 1 }];
        show(filled({ income, total: { currency: 'COP', income: '800000.00', cost: '390000.00', left: '410000.00', fx } }));
        let box = await mine();
        expect(plain(within(box).getByRole('heading'))).toBe('Te quedan $410.000 este mes');
        expect(plain(box)).toMatch(/Entran \$400\.000 y US\$\s?100,00: \$800\.000 en total\./);
        expect(plain(box)).toContain('1 USD = 4.000 COP');
        cleanup();
        show(filled({ income, left: [{ currency: 'COP', amount: '10000.00' }, { currency: 'USD', amount: '100.00' }] }));
        box = await mine();
        expect(plain(within(box).getByRole('heading'))).toMatch(/^Te quedan \$10\.000 y US\$\s?100,00 este mes$/);
        expect(plain(box)).toContain('todavía no se sabe la tasa de cambio');
    });

    it('si no alcanza para el plan lo dice, y también quién se fue y todavía cuenta', async () => {
        show(filled({ left: [{ currency: 'COP', amount: '-90000.00' }], gone: [{ name: 'Pinturas', on: '2026-12-08', why: 'left', amount: '200000.00', currency: 'COP', charge_on: '2026-12-05' }] }));
        const box = await mine();
        expect(plain(within(box).getByRole('heading'))).toBe('Este mes te faltan $90.000 para cubrir tu plan');
        expect(plain(box)).toContain('Este mes todavía cuentan $200.000 de Pinturas, que se fue el 8 de diciembre.');
    });

    it('la primera vez invita a poner los precios, sin cifras en cero', async () => {
        show(earningsAccount({ missing: 2, clients: [cafe, spa].map((c) => ({ ...c, state: 'none' as const, price: null, left: null })) }));
        const box = await mine();
        expect(within(box).getByRole('heading', { name: '¿Cuánto te deja cada cliente?' })).toBeInTheDocument();
        expect(plain(box)).not.toContain('$');
    });
});

describe('en cada cliente', () => {
    it('la columna dice lo que queda y con qué precio; el negocio de la agencia no lleva', async () => {
        show(filled());
        await mine();
        const cell = (name: string) => plain(within(screen.getByRole('button', { name }).closest('tr') as HTMLElement).getAllByRole('cell').at(-2));
        expect(cell('Café')).toBe('$205.000cobras $400.000 al mes');
        expect(cell('Spa')).toBe('Poner precio');
        expect(cell('Agencia')).toBe('—');
    });

    it('en el celular va en el bloque del cliente', async () => {
        vi.stubGlobal('matchMedia', (query: string) => ({ matches: query.includes('max-width: 767px'), media: query, addEventListener: () => undefined, removeEventListener: () => undefined }));
        show(filled());
        await mine();
        expect(plain(screen.getAllByText('Te queda')[0]?.closest('li'))).toContain('Te queda$205.000cobras $400.000 al mes');
        expect(screen.getByRole('button', { name: 'Poner lo que le cobras a Spa' })).toBeInTheDocument();
    });

    it('la ficha dice lo que le cobras, lo que te cuesta y lo que te queda', async () => {
        show(filled());
        await mine();
        await user.click(screen.getByRole('button', { name: 'Café' }));
        const section = await within(await file('Café')).findByRole('region', { name: 'Lo que le cobras' });
        expect(plain(section)).toContain('Le cobras$400.000 al mes');
        expect(plain(section)).toContain('Te cuesta al mesTu plan de este mes, dividido entre tus 2 clientes$195.000');
        expect(plain(section)).toContain('Te queda al mes$205.000');
        expect(plain(section)).toContain('Próximo cobro: 5 de enero de 2027.');
        // En el negocio propio de la agencia no sale.
        await user.keyboard('{Escape}');
        await user.click(await screen.findByRole('button', { name: 'Agencia' }));
        expect(within(await file('Agencia')).queryByRole('region', { name: 'Lo que le cobras' })).toBeNull();
    });
});

describe('poner y cambiar el precio', () => {
    it('muestra lo que queda mientras se escribe y pregunta por el cobro de este mes que ya pasó', async () => {
        show(filled());
        const put = vi.spyOn(api, 'put').mockResolvedValue({ accounts: [filled()] } as never);
        await mine();
        await user.click(screen.getByRole('button', { name: 'Café' }));
        const sheet = await file('Café');
        await user.click(await within(sheet).findByRole('button', { name: 'Cambiar' }));
        const amount = within(sheet).getByLabelText('Valor');
        expect(within(sheet).queryByRole('switch')).toBeNull();
        await user.clear(amount);
        await user.type(amount, '500.000');
        expect(plain(sheet)).toContain('Te queda al mes$305.000');
        expect(plain(sheet)).toContain('Su cobro fue el 5 de diciembre. Si lo dejas apagado, diciembre sigue contando con $400.000.');
        await user.click(within(sheet).getByRole('switch', { name: 'Cambiar también el de este mes' }));
        await user.click(within(sheet).getByRole('button', { name: 'Guardar' }));
        await waitFor(() => expect(put).toHaveBeenCalledWith(PRICE, { amount: '500000', currency: 'COP', every: 'month', day: 5, month: null, this_month: true }));
        // Guardado: la ficha sigue abierta y vuelve a decir cómo quedó.
        expect(await within(sheet).findByRole('button', { name: 'Cambiar' })).toBeInTheDocument();
        expect(hasUnsaved()).toBe(false);
    });

    it('por trimestre pide en qué meses', async () => {
        show(filled());
        const put = vi.spyOn(api, 'put').mockResolvedValue({ accounts: [filled()] } as never);
        await mine();
        await user.click(screen.getByRole('button', { name: 'Poner lo que le cobras a Spa' }));
        const sheet = await file('Spa');
        await user.type(within(sheet).getByLabelText('Valor'), '900000');
        await user.click(within(sheet).getByRole('radio', { name: 'Cada 3 meses' }));
        const months = within(sheet).getByLabelText('En qué meses');
        expect(within(months).getAllByRole('option').map((o) => o.textContent)).toEqual(['enero, abril, julio y octubre', 'febrero, mayo, agosto y noviembre', 'marzo, junio, septiembre y diciembre']);
        await user.selectOptions(months, '2');
        await user.click(within(sheet).getByRole('button', { name: 'Guardar' }));
        await waitFor(() => expect(put).toHaveBeenCalledWith(expect.stringContaining('ws_Spa'), { amount: '900000', currency: 'COP', every: 'quarter', day: 5, month: 2, this_month: false }));
    });

    it('con un precio escrito, cerrar la ficha pregunta; «Cancelar» no', async () => {
        show(filled());
        await mine();
        await user.click(screen.getByRole('button', { name: 'Café' }));
        const sheet = await file('Café');
        await user.click(await within(sheet).findByRole('button', { name: 'Cambiar' }));
        await user.type(within(sheet).getByLabelText('Valor'), '0');
        expect(hasUnsaved()).toBe(true);
        await user.keyboard('{Escape}');
        expect(await screen.findByRole('alertdialog')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Seguir editando' }));
        await user.click(within(sheet).getByRole('button', { name: 'Cancelar' }));
        expect(within(sheet).getByRole('button', { name: 'Cambiar' })).toBeInTheDocument();
        expect(hasUnsaved()).toBe(false);
    });

    it('«Ponerlos» va de uno en uno y se puede saltar', async () => {
        show(filled({ clients: [cafe, spa, taller] }), { names: ['Café', 'Spa', 'Taller'] });
        const put = vi.spyOn(api, 'put').mockResolvedValue({ accounts: [filled({ clients: [cafe, spa, taller] })] } as never);
        const box = await mine();
        await user.click(within(box).getByRole('button', { name: 'Ponerlos' }));
        expect(within(await file('Spa')).getByText('1 de 2')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Saltar' }));
        const second = await file('Taller');
        await user.type(within(second).getByLabelText('Valor'), '100000');
        await user.click(within(second).getByRole('button', { name: 'Guardar' }));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(put).toHaveBeenCalledTimes(1);
        expect(put.mock.calls[0]?.[0]).toContain('ws_Taller');
    });

    it('dejar de cobrarle pregunta antes', async () => {
        show(filled());
        const stop = vi.spyOn(api, 'delete').mockResolvedValue({ accounts: [filled({ clients: [{ ...cafe, state: 'paused', price: priceOf({ until: '2026-12-10' }) }, spa] })] } as never);
        await mine();
        await user.click(screen.getByRole('button', { name: 'Café' }));
        const sheet = await file('Café');
        await user.click(await within(sheet).findByRole('button', { name: 'Cambiar' }));
        await user.click(within(sheet).getByRole('button', { name: 'Dejar de cobrarle' }));
        const ask = await screen.findByRole('alertdialog', { name: '¿Dejar de cobrarle a Café?' });
        await user.click(within(ask).getByRole('button', { name: 'Dejar de cobrarle' }));
        await waitFor(() => expect(stop).toHaveBeenCalledWith(PRICE));
        expect(await within(sheet).findByText('En pausa: no le cobras desde el 10 de diciembre.')).toBeInTheDocument();
    });
});

describe('a quién le toca cobrarle', () => {
    const charge = (name: string, on = '2026-12-10') => ({ id: `ws_${name}`, name, on, amount: '400000.00', currency: 'COP' });

    it('«Ya le cobré» lo quita, con «Deshacer», y el foco sigue en la lista', async () => {
        show(filled({ due: [charge('Café'), charge('Spa', '2026-12-05')] }));
        const post = vi.spyOn(api, 'post').mockResolvedValue({ accounts: [filled({ due: [charge('Spa', '2026-12-05')] })] } as never);
        const list = await screen.findByRole('region', { name: 'Hoy te toca cobrarle a…' });
        expect(within(list).getAllByRole('listitem').map((li) => plain(li))).toEqual(['Café$400.000Ya le cobré', 'Spa$400.000 · desde el 5 de diciembreYa le cobré']);
        await user.click(within(list).getByRole('button', { name: 'Ya le cobré a Café' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_agency/agency/earnings/charged', { clients: [{ id: 'ws_Café', on: '2026-12-10' }], charged: true }));
        expect(await screen.findByRole('heading', { name: 'Sin marcar como cobrados' })).toHaveFocus();
        const [toast] = useToasts.getState().toasts;
        expect(toast?.title).toBe('Anotado: ya le cobraste a Café');
        toast?.action?.onClick();
        await waitFor(() => expect(post).toHaveBeenLastCalledWith(expect.anything(), { clients: [{ id: 'ws_Café', on: '2026-12-10' }], charged: false }));
    });

    it('muestra tres y el resto con un toque; «Ya les cobré a todos» los marca juntos', async () => {
        const due = ['A', 'B', 'C', 'D', 'E'].map((n) => charge(n));
        show(filled({ due }));
        const post = vi.spyOn(api, 'post').mockResolvedValue({ accounts: [filled()] } as never);
        const list = await screen.findByRole('region', { name: 'Hoy te toca cobrarle a…' });
        expect(within(list).getAllByRole('listitem')).toHaveLength(3);
        await user.click(within(list).getByRole('button', { name: 'Ver 2 más' }));
        expect(within(list).getAllByRole('listitem')).toHaveLength(5);
        await user.click(within(list).getByRole('button', { name: 'Ya les cobré a todos' }));
        await waitFor(() => expect((post.mock.calls[0]?.[1] as { clients: unknown[] }).clients).toHaveLength(5));
        await waitFor(() => expect(within(screen.getByRole('region', { name: 'Lo que ganas con tus clientes' })).getByRole('heading')).toHaveFocus());
    });
});
