import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, Route, Routes, useLocation } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import lostTexts from '@/locales/es-CO/lost-sales.json';
import segmentTexts from '@/locales/es-CO/segments.json';
import type { OneByOneItem, OneByOneResponse } from '@/features/segments/oneByOne';
import type { LostSalesSummary } from './api';
import { LostSalesPage } from './LostSalesPage';
import { DEFAULT_DAYS, LOST_CAUSES, causeBreakdown, estimateShare, hasRecoveries, lostSource, parseCause, parseDays } from './logic';

/*
 * «Ventas que se quedaron en los chats» (0.50.0, modulos.md M11): la lógica de la URL y de la fuente de la lista, los
 * textos de cada causa y la pantalla con el informe, el filtro por causa y la línea de cada persona.
 */

describe('lógica', () => {
    it('lee el periodo y la causa de la URL sin aceptar valores raros', () => {
        expect(parseDays(null)).toBe(DEFAULT_DAYS);
        expect(parseDays('7')).toBe(7);
        expect(parseDays('90')).toBe(90);
        expect(parseDays('15')).toBe(30);
        expect(parseDays('abc')).toBe(30);
        expect(parseCause(null)).toBeNull();
        expect(parseCause('unpaid_order')).toBe('unpaid_order');
        expect(parseCause('otra')).toBeNull();
    });

    it('arma la fuente de «Escribirles uno por uno» como la espera el hub', () => {
        expect(lostSource(30, null)).toBe('lost_sales:30');
        expect(lostSource(7, 'no_reply')).toBe('lost_sales:7:no_reply');
    });

    it('reparte el valor entre las causas (o los chats si nada tiene valor), la que más pesa primero y sin las vacías', () => {
        const items = causeBreakdown([
            { cause: 'no_reply', chats: 2, value: '50000.00' },
            { cause: 'cart_sent', chats: 1, value: '150000.00' },
            { cause: 'complaint', chats: 0, value: '0.00' },
        ]);
        expect(items.map((c) => [c.cause, c.share])).toEqual([
            ['cart_sent', 0.75],
            ['no_reply', 0.25],
        ]);
        const noValue = causeBreakdown([
            { cause: 'went_quiet', chats: 3, value: '0.00' },
            { cause: 'slow_reply', chats: 1, value: '0.00' },
        ]);
        expect(noValue.map((c) => c.share)).toEqual([0.75, 0.25]);
        expect(causeBreakdown([])).toEqual([]);
    });

    it('dice si el valor es estimado y si ya hay recuperaciones', () => {
        expect(estimateShare(4, 0)).toBe('none');
        expect(estimateShare(4, 1)).toBe('some');
        expect(estimateShare(2, 2)).toBe('all');
        expect(estimateShare(0, 0)).toBe('none');
        expect(hasRecoveries({ sent: 0 })).toBe(false);
        expect(hasRecoveries({ sent: 2 })).toBe(true);
    });

    it('cada causa tiene su texto en es-CO', () => {
        const causes = segmentTexts.segments.oneByOne.lost.causes as Record<string, string>;
        for (const cause of LOST_CAUSES) {
            expect(causes[cause], cause).toBeTruthy();
        }
        expect(lostTexts.lostSales.title).toBe('Ventas sin cerrar');
    });
});

function ws(abilities: string[] = ['viewAllContacts', 'useInbox', 'useAi']): Workspace {
    return {
        id: 'ws_1',
        name: 'Tienda',
        slug: 'tienda',
        account_id: 'acc_1',
        country: 'CO',
        timezone: 'America/Bogota',
        currency: 'COP',
        locale: 'es-CO',
        role: 'owner',
        abilities,
        status: 'active',
        settings: {},
    } as unknown as Workspace;
}

const me = { user: { id: 'usr_1', name: 'Ana Dueña' }, workspaces: [], require_two_factor: false } as unknown as Me;

const summary: LostSalesSummary = {
    days: 30,
    currency: 'COP',
    chats: 2,
    value: '500000.00',
    estimated: 1,
    by_cause: [
        { cause: 'unpaid_order', chats: 1, value: '300000.00' },
        { cause: 'slow_reply', chats: 1, value: '200000.00' },
    ],
    recovered: { sent: 0, chats: 0, revenue: '0.00' },
    average_order_value: '200000.00',
    quiet_hours: 24,
    recovery_days: 7,
    list_max: 500,
    capped: false,
    ranges: [7, 30, 90],
    causes: [...LOST_CAUSES],
};

function person(id: string, name: string, lost: OneByOneItem['lost']): OneByOneItem {
    return {
        contact: { id, name },
        last_message: null,
        reach: { mode: 'text', channel: 'whatsapp', reason: null },
        policy: { status: 'allow', reason: null, until: null },
        facts: { orders_count: 0, last_order_at: null, expected_next_order_at: null, churn_band: null, rfm_segment: null },
        sent: null,
        lost,
    };
}

const list: OneByOneResponse = {
    items: [
        person('ct_beto', 'Beto', { cause: 'unpaid_order', value: '300000.00', value_source: 'order', signal_at: '2026-12-07T10:00:00-05:00', conversation_id: 'cnv_1', order_number: '1042', pay_url: true }),
        person('ct_carla', 'Carla', { cause: 'slow_reply', value: '200000.00', value_source: 'average', signal_at: '2026-12-05T10:00:00-05:00', conversation_id: 'cnv_2', order_number: null, pay_url: false }),
    ],
    total: 2,
    page: 1,
    per_page: 25,
    pages: 1,
    source: { key: 'lost_sales:30', label: 'Ventas sin cerrar' },
};

function Where() {
    const location = useLocation();
    return <output data-testid="where">{location.search}</output>;
}

function renderPage(workspace: Workspace = ws(), url = '/w/ws_1/ventas-sin-cerrar') {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <WorkspaceContext.Provider value={{ workspace, me }}>
                <MemoryRouter initialEntries={[url]}>
                    <Routes>
                        <Route
                            path="/w/:ws/ventas-sin-cerrar"
                            element={
                                <TooltipProvider>
                                    <LostSalesPage />
                                    <Where />
                                </TooltipProvider>
                            }
                        />
                    </Routes>
                </MemoryRouter>
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
}

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('pantalla', () => {
    it('muestra cuánto se quedó, por qué y a quién escribirle con la causa y el pedido', async () => {
        const get = vi.spyOn(api, 'get').mockImplementation((path: string) =>
            Promise.resolve(path.includes('/inbox/lost-sales') ? { data: summary } : list),
        );
        renderPage();

        expect(screen.getByText('Lo que se quedó en los chats')).toBeTruthy();
        expect(await screen.findByText(/1 sin pedido ni carrito cuentan como un pedido promedio/)).toBeTruthy();
        expect(screen.getByText('Cuando les escribas desde aquí, verás cuántos volvieron a comprar.')).toBeTruthy();
        expect(get).toHaveBeenCalledWith('/api/w/ws_1/inbox/lost-sales?days=30', expect.anything());
        expect(get).toHaveBeenCalledWith(expect.stringContaining('/one-by-one?source=lost_sales%3A30&page=1'), expect.anything());

        // «Por qué se quedaron» con la parte de cada causa (0.61.0).
        expect(screen.getByRole('heading', { name: 'Por qué se quedaron' })).toBeTruthy();
        // Qué cuenta como tarde, a la mano (0.76.0).
        expect(screen.getByRole('button', { name: 'Le respondimos tarde' })).toBeTruthy();

        const lines = await screen.findAllByTestId('lost-line');
        expect(lines[0]?.textContent).toContain('No pagó el pedido');
        expect(lines[0]?.textContent).toContain('pedido 1042 con enlace de pago');
        expect(lines[1]?.textContent).toContain('Le respondimos tarde');
        expect(lines[1]?.textContent).toContain('(pedido promedio)');
    });

    it('dice cuando hay más chats de los que caben en la lista o de los que se alcanzan a revisar', async () => {
        vi.spyOn(api, 'get').mockImplementation((path: string) =>
            Promise.resolve(path.includes('/inbox/lost-sales') ? { data: { ...summary, chats: 812, capped: true } } : list),
        );
        renderPage();
        expect(await screen.findByText(/son un mínimo\. La lista de abajo trae los 500 de más valor\./)).toBeTruthy();
    });

    it('sin ventas que se quedaron enseña cómo se verá una persona, marcada «Ejemplo»', async () => {
        vi.spyOn(api, 'get').mockImplementation((path: string) =>
            Promise.resolve(path.includes('/inbox/lost-sales') ? { data: { ...summary, chats: 0, value: '0.00', estimated: 0, by_cause: [] } } : { ...list, items: [], total: 0 }),
        );
        renderPage();

        expect(await screen.findByText('No se quedó ninguna venta en los chats')).toBeTruthy();
        expect(screen.getByText('Marcela Ríos')).toBeTruthy();
        expect(screen.getByText('Ejemplo')).toBeTruthy();
        expect(screen.queryByRole('heading', { name: 'Por qué se quedaron' })).toBeNull();
        // Sin cifras en cero (0.84.0): queda la buena noticia y qué chats entran aquí.
        await waitFor(() => expect(screen.queryByText('Lo que se quedó en los chats')).toBeNull());
        expect(screen.queryByText('Recuperado')).toBeNull();
        expect(screen.getByText(/Entra un chat cuando el cliente escribió con intención de compra/)).toBeTruthy();
    });

    it('si no se quedó nada pero ya recuperaste ventas, la cifra de lo recuperado sigue ahí', async () => {
        vi.spyOn(api, 'get').mockImplementation((path: string) =>
            Promise.resolve(
                path.includes('/inbox/lost-sales')
                    ? { data: { ...summary, chats: 0, value: '0.00', estimated: 0, by_cause: [], recovered: { sent: 3, chats: 1, revenue: '180000.00' } } }
                    : { ...list, items: [], total: 0 },
            ),
        );
        renderPage();

        expect(await screen.findByText('3 mensajes enviados · 1 persona compró en los 7 días siguientes.')).toBeTruthy();
        expect(screen.getByText(/180[.\s]?000/)).toBeTruthy();
        expect(screen.queryByRole('heading', { name: 'Por qué se quedaron' })).toBeNull();
    });

    it('filtra por causa y cambia el periodo en la URL', async () => {
        const get = vi.spyOn(api, 'get').mockImplementation((path: string) =>
            Promise.resolve(path.includes('/inbox/lost-sales') ? { data: summary } : list),
        );
        renderPage();
        const user = userEvent.setup();

        // Las causas salen una sola vez y son el filtro de la lista (0.84.0).
        const unpaid = await screen.findByRole('button', { name: /No pagó el pedido/ });
        expect(unpaid.getAttribute('aria-pressed')).toBe('false');
        await user.click(unpaid);
        expect(screen.getByTestId('where').textContent).toContain('causa=unpaid_order');
        expect(screen.getByRole('button', { name: /No pagó el pedido/ }).getAttribute('aria-pressed')).toBe('true');
        expect(get).toHaveBeenCalledWith(expect.stringContaining('source=lost_sales%3A30%3Aunpaid_order'), expect.anything());

        await user.click(screen.getByRole('button', { name: 'Ver todas' }));
        expect(screen.getByTestId('where').textContent).not.toContain('causa=');
        expect(screen.queryByRole('button', { name: 'Ver todas' })).toBeNull();

        await user.click(screen.getByRole('radio', { name: '7 días' }));
        expect(screen.getByTestId('where').textContent).toContain('dias=7');
        expect(get).toHaveBeenCalledWith('/api/w/ws_1/inbox/lost-sales?days=7', expect.anything());
    });

    it('quien no ve a todos los clientes no ve las ventas de los demás', () => {
        const get = vi.spyOn(api, 'get');
        renderPage(ws(['useInbox']));
        expect(screen.getByText('Ventas sin cerrar')).toBeTruthy();
        expect(get).not.toHaveBeenCalled();
    });
});
