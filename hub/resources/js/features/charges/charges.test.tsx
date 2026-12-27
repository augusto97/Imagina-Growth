import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { useToasts } from '@/stores/toast';
import { type Charge, chargesExportUrl, type ChargesPageData, parsePeriod, parseState, payable, totalText, visibleStates } from './charges';
import { ChargesPage } from './ChargesPage';

/*
 * «Cobros» (0.81.0): la lista con sus totales por moneda, lo que hay que revisar, «Recordar» con su motivo cuando no se
 * puede, ir al chat o a la cita, y lo que ve quien no tiene permiso o todavía no cobra.
 */

const workspace = (abilities: string[], payments = true, timezone = 'America/Bogota') =>
    ({ id: 'ws_1', name: 'Clínica', slug: 'clinica', country: 'CO', timezone, currency: 'COP', locale: 'es-CO', abilities, connections: { site: 'none', channels: ['whatsapp'], payments, charges: true } }) as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña' }, workspaces: [] } as never;

const charge = (over: Partial<Charge> = {}): Charge => ({
    id: 'pyl_1',
    kind: 'payment',
    concept: 'Consulta de valoración',
    amount: '150000.00',
    currency: 'COP',
    provider: 'mercadopago',
    provider_label: 'Mercado Pago',
    status: 'pending',
    url: 'https://pagos.test/1',
    expires_at: '2999-12-18T15:00:00-05:00',
    paid_at: null,
    paid_amount: null,
    payment_method: null,
    created_at: '2026-12-15T15:00:00-05:00',
    review: null,
    received_amount: null,
    missing_amount: null,
    processing: false,
    payment_id: null,
    contact: { id: 'ct_1', name: 'Laura Ríos', phone: null, can_open: true },
    sent_by: { kind: 'user', name: 'Andrea' },
    origin: 'inbox',
    booking: null,
    lead_id: null,
    conversation_id: 'cnv_1',
    reminded_at: null,
    remind_blocked: null,
    can_cancel: true,
    ...over,
});
const none = { count: 0, amounts: [] };
const page = (data: Charge[], totals: Partial<ChargesPageData['totals']> = {}): ChargesPageData => ({
    data,
    next_page: null,
    totals: { pending: none, review: none, refund_due: none, paid: none, expired: none, refunded: none, cancelled: none, all: { count: data.length, amounts: [] }, ...totals },
});

let calls: { url: string; method: string; body?: unknown }[] = [];
let reply: (method: string, url: string) => [number, unknown] = () => [200, page([])];

beforeEach(() => {
    calls = [];
    reply = () => [200, page([])];
    vi.stubGlobal(
        'fetch',
        vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
            const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url;
            const method = init?.method ?? 'GET';
            // «Avisos del banco» sin conectar (0.96.0): no cambia nada de esta pantalla.
            if (url.endsWith('/bank-notices')) return Promise.resolve(Response.json({ can: { manage: true, see_all: true }, currency: 'COP', ready: true, boxes: [], senders: [], waiting: [] }));
            calls.push({ url, method, body: typeof init?.body === 'string' ? (JSON.parse(init.body) as unknown) : null });
            const [status, json] = reply(method, url);
            return Promise.resolve(new Response(JSON.stringify(json), { status, headers: { 'Content-Type': 'application/json' } }));
        }),
    );
});
afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

function show(abilities = ['useInbox', 'exportContacts', 'viewWorkspace'], url = '/w/ws_1/cobros', payments = true, timezone?: string) {
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter initialEntries={[url]}>
                <TooltipProvider>
                    <WorkspaceContext.Provider value={{ workspace: workspace(abilities, payments, timezone), me }}>
                        <ChargesPage />
                    </WorkspaceContext.Provider>
                </TooltipProvider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

describe('lógica de «Cobros»', () => {
    it('la dirección dice el estado y el periodo; lo que no existe es lo de siempre', () => {
        expect(parseState('review')).toBe('review');
        expect(parseState('x')).toBe('pending');
        expect(parsePeriod('0')).toBe(0);
        expect(parsePeriod(null)).toBe(90);
        expect(parsePeriod('7')).toBe(90);
    });

    it('suma cada moneda aparte y no esconde los anulados que hay', () => {
        const total = { count: 2, amounts: [{ currency: 'COP', amount: '250000.00' }, { currency: 'USD', amount: '40.00' }] };
        expect(totalText(total, 'COP', 'es-CO')).toMatch(/250\.000.* · .*40/);
        expect(visibleStates(page([]).totals, 'pending')).not.toContain('cancelled');
        expect(visibleStates(page([], { cancelled: { count: 1, amounts: [] } }).totals, 'pending')).toContain('cancelled');
        expect(visibleStates(undefined, 'cancelled')).toContain('cancelled');
        // Lo que hay que devolver, igual (0.84.0): sale cuando hay.
        expect(visibleStates(page([]).totals, 'pending')).not.toContain('refund_due');
        expect(visibleStates(page([], { refund_due: { count: 1, amounts: [] } }).totals, 'pending')).toContain('refund_due');
        expect(parseState('refund_due')).toBe('refund_due');
    });

    it('un enlace vencido ya no se paga aunque siga pendiente', () => {
        expect(payable(charge(), Date.now())).toBe(true);
        expect(payable(charge({ expires_at: '2020-01-01T00:00:00Z' }), Date.now())).toBe(false);
        expect(payable(charge({ status: 'paid', url: null }), Date.now())).toBe(false);
    });

    it('el archivo lleva los filtros de la pantalla', () => {
        expect(chargesExportUrl('ws_1', { state: 'paid', days: 30, q: ' Laura ' })).toMatch(/payments\/links\/export\?state=paid&days=30&q=Laura$/);
    });
});

describe('pantalla «Cobros»', () => {
    it('muestra lo que falta por cobrar, quién lo mandó, el chat y «Recordar»', async () => {
        const user = userEvent.setup();
        reply = (method) => (method === 'POST' ? [200, { status: 'queued' }] : [200, page([charge()], { pending: { count: 1, amounts: [{ currency: 'COP', amount: '150000.00' }] } })]);
        show();
        const row = await screen.findByTestId('charge-pyl_1');
        expect(within(row).getByText('Laura Ríos').closest('a')?.getAttribute('href')).toBe('/w/ws_1/contactos/ct_1');
        expect(within(row).getByText(/Lo mandó Andrea el/)).toBeTruthy();
        expect(within(row).getByRole('link', { name: 'Ir al chat' }).getAttribute('href')).toBe('/w/ws_1/bandeja/cnv_1');
        expect(screen.getByTestId('charges-total').textContent).toMatch(/Falta por cobrar:.*150\.000/);
        await user.click(within(row).getByRole('button', { name: 'Recordar' }));
        await waitFor(() => expect(calls.some((c) => c.method === 'POST' && c.url.endsWith('/payments/links/pyl_1/remind'))).toBe(true));
    });

    it('un pago por menos dice cuánto llegó y cuánto falta, no ofrece recordar y se marca como revisado', async () => {
        const user = userEvent.setup();
        reply = (method) =>
            method === 'POST' ? [200, {}] : [200, page([charge({ review: 'short', received_amount: '100000.00', missing_amount: '50000.00', remind_blocked: 'paid_part' })], { review: { count: 1, amounts: [{ currency: 'COP', amount: '50000.00' }] } })];
        show(undefined, '/w/ws_1/cobros?estado=review');
        const row = await screen.findByTestId('charge-pyl_1');
        expect(within(row).getByText(/Llegó un pago por menos: .*100\.000 de .*150\.000\. Faltan .*50\.000/)).toBeTruthy();
        expect(within(row).queryByRole('button', { name: 'Recordar' })).toBeNull();
        expect(within(row).getByText(/Ya pagó una parte/)).toBeTruthy();
        expect(calls[0]?.url).toContain('state=review');
        await user.click(within(row).getByRole('button', { name: 'Ya lo revisé' }));
        await waitFor(() => expect(calls.some((c) => c.url.endsWith('/payments/links/pyl_1/reviewed'))).toBe(true));
    });

    it('el de una cita lleva a la cita; uno pagado no se recuerda ni se anula', async () => {
        reply = () => [
            200,
            page([
                charge({
                    status: 'paid',
                    url: null,
                    paid_at: '2026-12-16T09:00:00-05:00',
                    paid_amount: '150000.00',
                    payment_method: 'PSE',
                    remind_blocked: 'not_pending',
                    can_cancel: false,
                    sent_by: { kind: 'booking', name: null },
                    booking: { appointment_id: 'ap_1', starts_at: '2026-12-20T09:00:00-05:00', date: '2026-12-20' },
                }),
            ]),
        ];
        show(undefined, '/w/ws_1/cobros?estado=paid&dias=30');
        const row = await screen.findByTestId('charge-pyl_1');
        expect(within(row).getByRole('link', { name: 'Ver la cita' }).getAttribute('href')).toBe('/w/ws_1/agenda?fecha=2026-12-20&cita=ap_1');
        expect(within(row).getByText(/Reservó en tu página el .*Pagó el .* con PSE/)).toBeTruthy();
        expect(within(row).queryByRole('button', { name: /Recordar|Anular/ })).toBeNull();
        expect(calls[0]?.url).toContain('state=paid&days=30');
        expect(screen.getByRole('link', { name: 'Descargar' }).getAttribute('href')).toContain('state=paid&days=30');
    });

    it('si lo pagan mientras se anula, dice que lo pagaron y no que se anuló (0.84.0)', async () => {
        const user = userEvent.setup();
        useToasts.setState({ toasts: [] });
        reply = (method) => (method === 'POST' ? [200, { link: { ...charge(), status: 'paid' }, links: [] }] : [200, page([charge()])]);
        show();
        const row = await screen.findByTestId('charge-pyl_1');
        await user.click(within(row).getByRole('button', { name: 'Más acciones' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Anular' }));
        await user.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Anular' }));
        await waitFor(() => expect(useToasts.getState().toasts.map((a) => a.title)).toEqual(['Lo acaban de pagar: no se anuló']));
        // Y si de verdad se anuló, lo dice.
        reply = (method) => (method === 'POST' ? [200, { link: { ...charge(), status: 'cancelled' }, links: [] }] : [200, page([charge()])]);
        useToasts.setState({ toasts: [] });
        await user.click(within(await screen.findByTestId('charge-pyl_1')).getByRole('button', { name: 'Más acciones' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Anular' }));
        await user.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Anular' }));
        await waitFor(() => expect(useToasts.getState().toasts.map((a) => a.title)).toEqual(['Enlace anulado']));
    });

    it('si le devolvieron una parte dice cuánto, y el valor es lo que queda (0.84.0)', async () => {
        reply = () => [200, page([charge({ status: 'paid', url: null, paid_at: '2026-12-16T09:00:00-05:00', paid_amount: '100000.00', refunded_amount: '50000.00', remind_blocked: 'not_pending', can_cancel: false })])];
        show(undefined, '/w/ws_1/cobros?estado=paid');
        const row = within(await screen.findByTestId('charge-pyl_1'));
        expect(row.getByText('$100.000')).toBeTruthy();
        expect(row.getByText('Se devolvieron $50.000 de $150.000.')).toBeTruthy();
    });

    it('el anticipo y el saldo de una cita se dicen una sola vez, y lo pagado en el negocio no ofrece nada de la pasarela', async () => {
        const paid = { status: 'paid' as const, url: null, paid_at: '2026-12-16T09:00:00-05:00', remind_blocked: 'not_pending' as const, can_cancel: false, booking: { appointment_id: 'ap_1', starts_at: '2026-12-20T09:00:00-05:00', date: '2026-12-20' } };
        reply = () => [
            200,
            page([
                charge({ ...paid, id: 'pyl_d', kind: 'deposit', concept: 'Anticipo · Clase por horas', amount: '24000.00', payment_method: 'PSE' }),
                charge({ ...paid, id: 'pyl_m', kind: 'balance', concept: 'Saldo · Clase por horas', amount: '20000.00', paid_amount: '20000.00', provider: 'manual', provider_label: 'En el negocio', payment_method: 'efectivo', manual: true }),
                charge({ ...paid, id: 'pyl_b', kind: 'balance', concept: 'Saldo · Clase por horas', review: 'duplicate', received_amount: '56000.00', paid_amount: '36000.00', extra_amount: '20000.00' }),
                charge({ ...paid, id: 'pyl_r', kind: 'balance', concept: 'Saldo · Clase por horas', status: 'refunded' }),
                charge({ ...paid, id: 'pyl_x', review: 'duplicate' }),
            ]),
        ];
        show(undefined, '/w/ws_1/cobros?estado=all');
        const row = async (id: string) => within(await screen.findByTestId(`charge-${id}`));
        expect((await row('pyl_d')).getByText('Anticipo · Clase por horas')).toBeTruthy();
        const manual = await row('pyl_m');
        expect(manual.getByText('Saldo · Clase por horas')).toBeTruthy();
        expect(manual.getByText(/^Lo registró Andrea el .* · Cita del .* · Pagado en el negocio \(efectivo\)$/)).toBeTruthy();
        expect(manual.queryByText(/Lo mandó|Mercado Pago|Pagó el/)).toBeNull();
        expect(manual.queryByRole('button')).toBeNull();
        expect(manual.getByRole('link', { name: 'Ver la cita' })).toBeTruthy();
        expect((await row('pyl_b')).getByText('Pagó $20.000 de más por su cita. Devuélveselos en Mercado Pago.')).toBeTruthy();
        expect((await row('pyl_r')).getByText('Se devolvió el saldo. Si la cita sigue, ese valor vuelve a quedar por cobrar.')).toBeTruthy();
        // Los demás cobros, como siempre.
        expect((await row('pyl_x')).getByText('Lo pagaron dos veces. Devuelve uno de los dos pagos en Mercado Pago.')).toBeTruthy();
    });

    it('un pago que se anotó en un lead muestra su nota y se deshace con una pregunta antes (0.85.0)', async () => {
        const noted = charge({
            status: 'paid', url: null, provider: 'manual', provider_label: 'En el negocio', payment_method: 'transferencia', manual: true, paid_at: '2026-12-16T09:00:00-05:00', paid_amount: '150000.00',
            remind_blocked: 'not_pending', can_cancel: false, lead_id: 'ld_1', note: 'Comprobante 8842', can_undo: true,
        });
        reply = (method, url) => (method === 'POST' && url.endsWith('/undo') ? [200, { link: { ...noted, status: 'cancelled', can_undo: false }, links: [] }] : [200, page([noted])]);
        show(undefined, '/w/ws_1/cobros?estado=paid');
        const user = userEvent.setup();
        const row = within(await screen.findByTestId('charge-pyl_1'));
        expect(row.getByText('Nota: Comprobante 8842')).toBeInTheDocument();
        await user.click(row.getByRole('button', { name: 'Más acciones' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Deshacer' }));
        const ask = within(await screen.findByRole('alertdialog'));
        expect(ask.getByText('¿Deshacer el pago de $150.000?')).toBeInTheDocument();
        expect(calls.some((c) => c.method === 'POST')).toBe(false);
        await user.click(ask.getByRole('button', { name: 'Deshacer el pago' }));
        await waitFor(() => expect(calls.filter((c) => c.method === 'POST').map((c) => c.url)).toEqual(['/api/w/ws_1/payments/links/pyl_1/undo']));
        await waitFor(() => expect(useToasts.getState().toasts.at(-1)?.title).toBe('El pago quedó deshecho'));
    });

    it('lo que hay que devolver sale aparte: cuánto, con qué pago y dónde se marca (0.84.0)', async () => {
        const back = { kind: 'deposit' as const, concept: 'Anticipo · Limpieza', status: 'paid' as const, refund_due: true, url: null, paid_at: '2026-12-16T09:00:00-05:00', paid_amount: '60000.00', remind_blocked: 'not_pending' as const, can_cancel: false, booking: { appointment_id: 'ap_1', starts_at: '2026-12-20T09:00:00-05:00', date: '2026-12-20' } };
        reply = () => [200, page([charge({ ...back, payment_id: '987654321' }), charge({ ...back, id: 'pyl_m', manual: true, provider: 'manual', provider_label: 'En el negocio' })], { refund_due: { count: 2, amounts: [{ currency: 'COP', amount: '120000.00' }] } })];
        show(undefined, '/w/ws_1/cobros?estado=refund_due');
        const row = within(await screen.findByTestId('charge-pyl_1'));
        expect(row.getByText('Se canceló su cita: devuélvele $60.000 en Mercado Pago (pago 987654321) y márcalo en la cita.')).toBeTruthy();
        // El filtro ya lo dice: no se repite en cada fila. Entre los pagados sí, porque es el distinto.
        expect(row.queryByText('Por devolver')).toBeNull();
        expect(row.queryByText('Pagado')).toBeNull();
        expect(row.getByRole('link', { name: 'Ver la cita' }).getAttribute('href')).toBe('/w/ws_1/agenda?fecha=2026-12-20&cita=ap_1');
        expect(within(screen.getByTestId('charge-pyl_m')).getByText('Se canceló su cita: devuélvele $60.000 y márcalo en la cita.')).toBeTruthy();
        expect(screen.getByRole('button', { name: /^Por devolver/ }).getAttribute('aria-pressed')).toBe('true');
        expect(screen.getByTestId('charges-total').textContent).toMatch(/Falta por devolver:.*120\.000/);
        // Como lo pendiente: sale completo, sin escoger un periodo.
        expect(screen.queryByLabelText('Periodo')).toBeNull();
        cleanup();
        show(undefined, '/w/ws_1/cobros?estado=paid');
        expect(within(await screen.findByTestId('charge-pyl_1')).getByText('Por devolver')).toBeTruthy();
        cleanup();
        // Ya salió una parte (0.85.0): lo demás se le devuelve o se lo queda el negocio, y eso se decide en la cita.
        reply = () => [200, page([charge({ ...back, payment_id: '987654321', paid_amount: '20000.00', refunded_amount: '40000.00' })])];
        show(undefined, '/w/ws_1/cobros?estado=refund_due');
        const part = within(await screen.findByTestId('charge-pyl_1'));
        expect(part.getByText('Se canceló su cita y faltan $20.000 por devolver. Devuélveselos o, si te los quedas, cierra la devolución en la cita.')).toBeTruthy();
        expect(part.getByText('Se devolvieron $40.000 de $60.000.')).toBeTruthy();
    });

    it('si al cancelar se acordó devolver una parte, dice cuánto de cuánto y el valor de la fila es ese (0.85.0)', async () => {
        const back = { kind: 'deposit' as const, status: 'paid' as const, refund_due: true, url: null, paid_at: '2026-12-16T09:00:00-05:00', paid_amount: '80000.00', payment_id: '9001', refund_amount: '60000.00', remind_blocked: 'not_pending' as const, can_cancel: false, booking: { appointment_id: 'ap_1', starts_at: '2026-12-20T09:00:00-05:00', date: '2026-12-20' } };
        reply = () => [200, page([charge(back), charge({ ...back, id: 'pyl_m', manual: true, payment_id: null }), charge({ ...back, id: 'pyl_h', paid_amount: '50000.00', refunded_amount: '30000.00', refund_amount: '30000.00' })], { refund_due: { count: 3, amounts: [{ currency: 'COP', amount: '150000.00' }] } })];
        show(undefined, '/w/ws_1/cobros?estado=refund_due');
        const row = within(await screen.findByTestId('charge-pyl_1'));
        expect(row.getByText('Se canceló su cita: devuélvele $60.000 de $80.000 en Mercado Pago (pago 9001) y márcalo en la cita.')).toBeTruthy();
        expect(row.getByText('$60.000')).toBeTruthy(); // lo que suma arriba
        expect(within(screen.getByTestId('charge-pyl_m')).getByText('Se canceló su cita: devuélvele $60.000 de $80.000 y márcalo en la cita.')).toBeTruthy();
        const half = within(screen.getByTestId('charge-pyl_h'));
        expect(half.getByText('Se canceló su cita: devuélvele $30.000 más en Mercado Pago (pago 9001) y márcalo en la cita.')).toBeTruthy();
        expect(half.getByText('Se devolvieron $30.000 de $80.000.')).toBeTruthy();
        cleanup();
        // Entre los pagados sigue siendo lo que pagó: todavía no ha salido nada.
        show(undefined, '/w/ws_1/cobros?estado=paid');
        const paid = within(await screen.findByTestId('charge-pyl_1'));
        expect(paid.getByText('$80.000')).toBeTruthy();
        expect(paid.getByText('Por devolver')).toBeTruthy();
    });

    it.each([
        ['America/Bogota', '9:00'],
        ['Europe/Madrid', '3:00'],
    ])('las horas son las del negocio (%s), no las del computador de quien mira (0.84.0)', async (timezone, time) => {
        reply = () => [200, page([charge({ booking: { appointment_id: 'ap_1', starts_at: '2026-12-20T14:00:00Z', date: '2026-12-20' } })])];
        show(undefined, undefined, true, timezone);
        expect((await screen.findByTestId('charge-pyl_1')).textContent).toContain(time);
    });

    it('busca por persona o valor y un asesor no ve «Descargar»', async () => {
        const user = userEvent.setup();
        reply = () => [200, page([charge()])];
        show(['useInbox']);
        await screen.findByTestId('charge-pyl_1');
        expect(screen.queryByRole('link', { name: 'Descargar' })).toBeNull();
        await user.type(screen.getByRole('searchbox'), '150.000');
        await waitFor(() => expect(calls.some((c) => c.url.includes('q=150.000'))).toBe(true));
    });

    it('sin ningún cobro solo dice cómo empezar, sin buscador ni filtros en cero (0.84.0)', async () => {
        const user = userEvent.setup();
        show();
        expect(await screen.findByText('Todavía no has cobrado por enlace')).toBeTruthy();
        expect(screen.queryByRole('searchbox')).toBeNull();
        expect(screen.queryByRole('group', { name: 'Estado del cobro' })).toBeNull();
        await user.click(screen.getByRole('button', { name: 'Nuevo cobro' }));
        expect(await screen.findByRole('dialog', { name: 'Nuevo cobro' })).toBeTruthy();
    });

    it('sin cobros explica cómo empezar; sin permiso lo dice', async () => {
        show(undefined, undefined, false);
        expect(await screen.findByText('Todavía no has cobrado por enlace')).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Conectar una pasarela' }).getAttribute('href')).toBe('/w/ws_1/conexiones?tarjeta=cobros');
        cleanup();
        show([]);
        expect(screen.getByText('Tu rol no ve los cobros')).toBeTruthy();
    });
});

describe('un cobro de un paquete de sesiones (0.83.0)', () => {
    it('dice qué paquete es y abre su detalle; los demás se ven igual', async () => {
        reply = () => [200, page([charge({ concept: 'Paquete: 10 clases de yoga', conversation_id: null, sent_by: { kind: 'booking', name: null }, origin: 'booking', package: { purchase_id: 'pku_1' } }), charge({ id: 'pyl_2', package: null })])];
        show();
        const row = within(await screen.findByTestId('charge-pyl_1'));
        expect(row.getByText('Paquete · 10 clases de yoga')).toBeInTheDocument();
        expect(row.getByText(/Lo pidió en tu página/)).toBeInTheDocument();
        expect(row.getByRole('link', { name: 'Ver el paquete' })).toHaveAttribute('href', '/w/ws_1/agenda?paquete=pku_1');
        const other = within(screen.getByTestId('charge-pyl_2'));
        expect(other.getByText('Consulta de valoración')).toBeInTheDocument();
        expect(other.queryByRole('link', { name: 'Ver el paquete' })).toBeNull();
    });
});

describe('los pagos que avisó el banco (0.96.0)', () => {
    it('salen arriba solo si hay alguno por confirmar, y llevan a verlos', async () => {
        const stub = globalThis.fetch;
        vi.stubGlobal(
            'fetch',
            vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
                const url = String(input instanceof Request ? input.url : input);
                if (url.endsWith('/bank-notices')) return Promise.resolve(Response.json({ can: { manage: true, see_all: true }, currency: 'COP', ready: true, boxes: [{ id: 'mbx_1', email: null, address: null, last_received_at: null }], senders: [], waiting: [] }));
                if (url.includes('/bank-payments')) return Promise.resolve(Response.json({ data: [{ id: 'bpa_1' }, { id: 'bpa_2' }], next: null }));
                return stub(input, init);
            }),
        );
        show();
        expect(await screen.findByText('Llegaron 2 pagos al banco por confirmar')).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Verlos' }).getAttribute('href')).toBe('/w/ws_1/cobros/banco');
    });
});

describe('«Nuevo cobro» (0.84.0)', () => {
    const ana = { id: 'ct_9', name: 'Ana Gómez', email: null, phone: '+573001112233' };
    const server = (hasChat: boolean, created: [number, unknown]) => (method: string, url: string): [number, unknown] => {
        if (url.includes('/contacts?')) return [200, { data: [ana] }];
        if (url.endsWith('/contacts/ct_9/payment-links')) return method === 'POST' ? created : [200, { ready: true, provider: 'Wompi', currency: 'COP', links: [], has_chat: hasChat }];
        return [200, page([charge()], { pending: { count: 1, amounts: [] } })];
    };
    const choose = async (user: ReturnType<typeof userEvent.setup>) => {
        await user.click(await screen.findByRole('button', { name: 'Nuevo cobro' }));
        const dialog = within(await screen.findByRole('dialog', { name: 'Nuevo cobro' }));
        await user.type(dialog.getByLabelText('¿A quién le cobras?'), 'ana');
        await user.click(await dialog.findByRole('option', { name: /Ana Gómez/ }));
        return dialog;
    };
    const lists = () => calls.filter((c) => c.method === 'GET' && c.url.includes('/payments/links?')).length;
    const posts = () => calls.filter((c) => c.method === 'POST');

    it('se elige a quién y, si tiene un chat, sale por ahí; la lista se vuelve a pedir', async () => {
        const user = userEvent.setup();
        reply = server(true, [201, { status: 'queued', message_id: 'msg_1', link: charge(), links: [charge()] }]);
        show();
        const dialog = await choose(user);
        expect(await dialog.findByRole('checkbox', { name: 'Mandarlo por el chat' })).toBeChecked();
        await user.type(dialog.getByLabelText('Concepto'), 'Limpieza');
        await user.type(dialog.getByLabelText('Monto (COP)'), '150.000');
        const before = lists();
        await user.click(dialog.getByRole('button', { name: 'Crear y mandar' }));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(posts()[0]?.url).toMatch(/\/contacts\/ct_9\/payment-links$/);
        expect(posts()[0]?.body).toMatchObject({ kind: 'payment', concept: 'Limpieza', amount: 150000, send: true });
        await waitFor(() => expect(lists()).toBe(before + 1));
    });

    it('si no tiene un chat se crea el enlace para copiarlo o compartirlo, y falta elegir a la persona se dice en su campo', async () => {
        const user = userEvent.setup();
        reply = server(false, [201, { link: charge(), links: [charge()] }]);
        show();
        await user.click(await screen.findByRole('button', { name: 'Nuevo cobro' }));
        await user.click(await screen.findByRole('button', { name: 'Crear enlace' }));
        expect(screen.getByText('Elige a quién le cobras.')).toBeTruthy();
        expect(posts()).toHaveLength(0);
        await user.keyboard('{Escape}');
        const dialog = await choose(user);
        expect(await dialog.findByText('No tiene un chat contigo: copia o comparte el enlace.')).toBeTruthy();
        expect(dialog.queryByRole('checkbox')).toBeNull();
        await user.type(dialog.getByLabelText('Concepto'), 'Limpieza');
        await user.type(dialog.getByLabelText('Monto (COP)'), '150.000');
        await user.click(dialog.getByRole('button', { name: 'Crear enlace' }));
        expect(await dialog.findByTestId('charge-created')).toBeTruthy();
        expect(posts()[0]?.body).toMatchObject({ send: false });
        expect(dialog.getByRole('link', { name: 'Compartir' })).toBeTruthy();
    });

    it('sin una pasarela no ofrece cobrar: lleva a conectarla a quien puede verla', async () => {
        reply = () => [200, page([charge()], { pending: { count: 1, amounts: [] } })];
        show(undefined, undefined, false);
        await screen.findByTestId('charge-pyl_1');
        expect(screen.queryByRole('button', { name: 'Nuevo cobro' })).toBeNull();
        expect(screen.getByRole('link', { name: 'Conectar una pasarela' }).getAttribute('href')).toBe('/w/ws_1/conexiones?tarjeta=cobros');
    });

    it('dice de qué cotización es un pago y la abre (0.92.0)', async () => {
        const quote = { id: 'sqt_1', number: 1042, path: 'leads?tab=cotizaciones&cotizacion=sqt_1' };
        reply = () => [
            200,
            page([
                charge({ id: 'pyl_1', kind: 'deposit', concept: 'Anticipo · Pintar la casa', sent_by: { kind: 'quote', name: null }, origin: 'quote', quote }),
                charge({ id: 'pyl_2', concept: 'Cotización 1043', quote: { ...quote, id: 'sqt_2', number: 1043 } }),
            ]),
        ];
        show();
        const row = await screen.findByTestId('charge-pyl_1');
        expect(row).toHaveTextContent('Anticipo · Pintar la casa');
        expect(row).toHaveTextContent('Abrió el pago desde su cotización');
        expect(row).toHaveTextContent('Cotización 1042');
        // Sin nombre propio, el número va una sola vez.
        expect(screen.getByTestId('charge-pyl_2').textContent.match(/Cotización 1043/g)).toHaveLength(1);
        await userEvent.click(within(row).getByRole('button', { name: 'Más acciones' }));
        expect(await screen.findByRole('menuitem', { name: 'Ver la cotización' })).toHaveAttribute('href', '/w/ws_1/leads?tab=cotizaciones&cotizacion=sqt_1');
    });
});
