import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { type Charge, chargesExportUrl, type ChargesPageData, parsePeriod, parseState, payable, totalText, visibleStates } from './charges';
import { ChargesPage } from './ChargesPage';

/*
 * «Cobros» (0.81.0): la lista con sus totales por moneda, lo que hay que revisar, «Recordar» con su motivo cuando no se
 * puede, ir al chat o a la cita, y lo que ve quien no tiene permiso o todavía no cobra.
 */

const workspace = (abilities: string[], payments = true) =>
    ({ id: 'ws_1', name: 'Clínica', slug: 'clinica', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', abilities, connections: { site: 'none', channels: ['whatsapp'], payments, charges: true } }) as unknown as Workspace;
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
    totals: { pending: none, review: none, paid: none, expired: none, refunded: none, cancelled: none, all: { count: data.length, amounts: [] }, ...totals },
});

let calls: { url: string; method: string }[] = [];
let reply: (method: string, url: string) => [number, unknown] = () => [200, page([])];

beforeEach(() => {
    calls = [];
    reply = () => [200, page([])];
    vi.stubGlobal(
        'fetch',
        vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
            const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url;
            const method = init?.method ?? 'GET';
            calls.push({ url, method });
            const [status, json] = reply(method, url);
            return Promise.resolve(new Response(JSON.stringify(json), { status, headers: { 'Content-Type': 'application/json' } }));
        }),
    );
});
afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

function show(abilities = ['useInbox', 'exportContacts', 'viewWorkspace'], url = '/w/ws_1/cobros', payments = true) {
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter initialEntries={[url]}>
                <TooltipProvider>
                    <WorkspaceContext.Provider value={{ workspace: workspace(abilities, payments), me }}>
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

    it('busca por persona o valor y un asesor no ve «Descargar»', async () => {
        const user = userEvent.setup();
        reply = () => [200, page([charge()])];
        show(['useInbox']);
        await screen.findByTestId('charge-pyl_1');
        expect(screen.queryByRole('link', { name: 'Descargar' })).toBeNull();
        await user.type(screen.getByRole('searchbox'), '150.000');
        await waitFor(() => expect(calls.some((c) => c.url.includes('q=150.000'))).toBe(true));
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
