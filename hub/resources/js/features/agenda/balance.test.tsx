import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import type { PaymentLink } from '@/features/payments/api';
import { AppointmentPanel } from './AppointmentPanel';
import { BookDialog } from './BookDialog';
import { AgendaSummary } from './CalendarSidebar';
import { CalendarTab } from './CalendarTab';
import { HoldPanel } from './HoldPanel';
import { balanceText } from './model';
import type { Appointment, AppointmentPayment, BalanceDetail, BalancePayment, BookingBalance, BookingHold, BookingMetrics, BookingOverview } from './types';

/* Lo que falta por cobrar de una cita con anticipo (0.82.0, docs/diseno/anticipos-citas.md §4). */

const OWNER = ['viewWorkspace', 'useInbox', 'useLeads', 'editContacts', 'viewAllContacts', 'manageServices'];
const AGENT = ['viewWorkspace', 'useInbox', 'useLeads'];
const tz = 'America/Bogota';
const t = i18n.t.bind(i18n);
const BASE = '/api/w/ws_1/bookings/appointments/ap_1';

function wrap(node: ReactNode, { path = '/', abilities = OWNER } = {}) {
    const workspace = { id: 'ws_1', name: 'Imagina', country: 'CO', timezone: tz, currency: 'COP', locale: 'es-CO', settings: {}, status: 'active', role: 'owner', abilities } as unknown as Workspace;
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={[path]}>
                <WorkspaceContext.Provider value={{ workspace, me: { workspaces: [workspace] } as never }}>
                    <TooltipProvider>{node}</TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

const overview = { services: [], staff: [], availability: [], timezone: tz, calendars: { google: false, microsoft: false }, settings: {} } as unknown as BookingOverview;
const deposit: AppointmentPayment = { status: 'paid', amount: '24000.00', currency: 'COP', provider: 'Mercado Pago', method: 'PSE', paid_at: '2026-12-07T12:32:00Z', payment_id: '123456789' };
const owes: BookingBalance = { total: '80000.00', reserved: '24000.00', paid: '24000.00', due: '56000.00', waived: '0.00', currency: 'COP' };
const settled: BookingBalance = { ...owes, paid: '80000.00', due: '0.00' };
const flags = { can_charge: true, can_record: true, can_waive: true };
const closed = { can_charge: false, can_record: false, can_waive: false };
const cash: BalancePayment = {
    id: 'pyl_9', status: 'paid', manual: true, amount: '56000.00', extra: '0.00', currency: 'COP', provider_label: 'En el negocio', method: 'efectivo', payment_id: null,
    paid_at: '2026-12-07T12:50:00Z', by: 'Ana Gómez', note: 'Recibo 14', can_undo: true,
};
const link = { id: 'pyl_1', url: 'https://pagos.example.com/saldo', amount: '56000.00', currency: 'COP', expires_at: '2026-12-10T13:00:00Z', processing: false } as unknown as PaymentLink & { processing: boolean };
const detail = (patch: Partial<BalanceDetail> = {}): BalanceDetail => ({ ...owes, link: null, payments: [], ...flags, ...patch });

const appointment = (patch: Partial<Appointment> = {}): Appointment => ({
    id: 'ap_1', status: 'confirmed', channel: 'page', starts_at: '2026-12-07T10:00:00Z', ends_at: '2026-12-07T11:00:00Z',
    service: { id: 'bs_1', name: 'Clase por horas', location: 'onsite', color: null }, staff_id: null,
    contact: { id: 'ct_2', name: 'Andrea Gil', email: null, phone: null }, lead_id: null, calendar_synced: false, payment_status: 'paid', balance: owes, ...patch,
});

function mockApi(balance: BalanceDetail | null, extra: Record<string, unknown> = {}, a: Appointment = appointment()) {
    vi.spyOn(api, 'get').mockImplementation((url: string) => {
        const counts = { held: 0, unplaced: 0, refund_due: 0, balance: 1 };
        if (url.includes('payment=balance')) return Promise.resolve({ data: [a], holds: [], counts });
        if (url.includes('/bookings/appointments/')) {
            return Promise.resolve({ ...a, notes: null, answers: [], location_detail: null, manage_url: null, meeting: null, meeting_issue: null, payment: deposit, balance, refund: null, ...extra });
        }
        if (url.includes('/bookings/appointments')) return Promise.resolve({ data: [a, appointment({ id: 'ap_2', contact: { id: 'ct_3', name: 'Luis Mora', email: null, phone: null }, balance: null, starts_at: '2026-12-07T14:00:00Z', ends_at: '2026-12-07T15:00:00Z' })], holds: [], counts });
        return Promise.resolve({ data: [] });
    });
    return vi.spyOn(api, 'post');
}
const panel = (a: Appointment = appointment(), abilities = OWNER) =>
    render(wrap(<AppointmentPanel appointment={a} data={overview} tz={tz} today="2026-12-07" color="#000" onClose={() => undefined} />, { abilities }));
const sheet = async () => within(await screen.findByRole('dialog', { name: 'Clase por horas' }));

beforeEach(async () => {
    vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-07T13:00:00Z') });
    window.localStorage.clear();
    await i18n.changeLanguage('es-CO');
});

afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.restoreAllMocks();
});

describe('cómo se dice', () => {
    it('cuánto pagó y cuánto falta, con las cifras del servidor', () => {
        expect(balanceText(owes, 'es-CO', t)).toBe('Pagó $24.000 de $80.000 · Faltan $56.000');
        expect(balanceText(settled, 'es-CO', t)).toBe('Pagó todo: $80.000');
        expect(balanceText({ ...owes, due: '0.00', waived: '56000.00' }, 'es-CO', t)).toBe('Pagó $24.000 de $80.000 · No se cobran $56.000');
        expect(balanceText({ ...owes, due: '0.00' }, 'es-CO', t)).toBe('Pagó $24.000 de $80.000');
    });
});

describe('una cita que debe el saldo', () => {
    it('una cita que se cobró completa no dice nada de anticipos ni saldos', async () => {
        mockApi(null, {}, appointment({ balance: null }));
        panel(appointment({ balance: null }));
        const s = await sheet();
        expect(await s.findByText(/Pagó \$24\.000 con Mercado Pago \(PSE\)/)).toBeInTheDocument();
        expect(s.queryByText(/Falta|Anticipo|Saldo/)).toBeNull();
        expect(s.queryByRole('button', { name: 'Cobrar lo que falta' })).toBeNull();
    });

    it('dice cuánto falta y por dónde entró cada pago', async () => {
        mockApi(detail());
        panel();
        const s = await sheet();
        expect(await s.findByText('Pagó $24.000 de $80.000 · Faltan $56.000')).toBeInTheDocument();
        expect(s.getByText(/^Anticipo: \$24\.000 con Mercado Pago \(PSE\)$/)).toBeInTheDocument();
        expect(s.getByText('Pago 123456789')).toBeInTheDocument();
    });

    it('manda el enlace por el chat', async () => {
        const user = userEvent.setup();
        const post = mockApi(detail()).mockResolvedValue({ appointment: appointment(), balance: detail({ link }), link, status: 'sent' });
        panel();
        await user.click(await (await sheet()).findByRole('button', { name: 'Cobrar lo que falta' }));
        const ask = within(await screen.findByRole('dialog', { name: 'Cobrar $56.000' }));
        await user.click(ask.getByRole('button', { name: 'Mandar por el chat' }));
        expect(post).toHaveBeenCalledWith(`${BASE}/balance-link`, { send: true, client_id: expect.stringMatching(/^[0-9a-f-]{36}$/) as string });
        await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Cobrar $56.000' })).toBeNull());
    });

    it('o solo lo crea para copiarlo', async () => {
        const user = userEvent.setup();
        const post = mockApi(detail()).mockResolvedValue({ appointment: appointment(), balance: detail({ link }), link });
        panel();
        await user.click(await (await sheet()).findByRole('button', { name: 'Cobrar lo que falta' }));
        await user.click(screen.getByRole('button', { name: 'Solo crear el enlace' }));
        expect(post).toHaveBeenCalledWith(`${BASE}/balance-link`, {});
        expect(await screen.findByDisplayValue('https://pagos.example.com/saldo')).toBeInTheDocument();
    });

    it.each([
        ['aplazado', new ApiError(409, 'conflict', 'A esta hora no se le puede escribir. Copia el enlace y mándaselo tú.', {}, { reason: 'deferred', link }), true],
        ['sin chat', new ApiError(422, 'validation', 'Esta persona no tiene un chat abierto.', {}, { reason: 'no_chat', link }), false],
    ])('si no salió (%s) dice por qué y deja el enlace para copiar', async (_case, error, again) => {
        const user = userEvent.setup();
        mockApi(detail()).mockRejectedValue(error);
        panel();
        await user.click(await (await sheet()).findByRole('button', { name: 'Cobrar lo que falta' }));
        await user.click(screen.getByRole('button', { name: 'Mandar por el chat' }));
        expect(await screen.findByText(error.message)).toBeInTheDocument();
        expect(screen.getByDisplayValue('https://pagos.example.com/saldo')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Mandar por el chat' }) !== null).toBe(again);
    });

    it('con el pago del enlace en proceso no manda otro', async () => {
        const user = userEvent.setup();
        mockApi(detail({ link: { ...link, processing: true }, can_charge: false, can_waive: false }));
        panel();
        const s = await sheet();
        expect(await s.findByText('Hay un pago de $56.000 en proceso. Apenas lo aprueben, se anota aquí.')).toBeInTheDocument();
        expect(s.queryByRole('button', { name: 'Cobrar lo que falta' })).toBeNull();
        await user.click(s.getByRole('button', { name: 'Ya lo pagó aquí' }));
        expect(await screen.findByText(/Tiene un pago en proceso con el enlace/)).toBeInTheDocument();
    });

    it('«Ya lo pagó aquí» trae lo que falta escrito; reintentar tras un corte no lo registra dos veces', async () => {
        const user = userEvent.setup();
        const post = mockApi(detail())
            .mockRejectedValueOnce(new ApiError(0, 'network', 'Sin conexión'))
            .mockResolvedValue({ appointment: appointment(), balance: detail({ ...settled, payments: [cash], ...closed }) });
        panel();
        await user.click(await (await sheet()).findByRole('button', { name: 'Ya lo pagó aquí' }));
        const form = within(await screen.findByRole('dialog', { name: 'Ya lo pagó aquí' }));
        const amount = form.getByLabelText('Cuánto pagó (COP)');
        expect(amount).toHaveValue('56000');
        await user.click(form.getByRole('radio', { name: 'Transferencia' }));
        await user.type(form.getByLabelText('Nota para tu equipo (opcional)'), 'Recibo 14');
        await user.click(form.getByRole('button', { name: 'Anotar el pago' }));
        await waitFor(() => expect(amount).toHaveAccessibleDescription(/conexión/i));
        expect(amount).toBeInvalid();
        await user.click(form.getByRole('button', { name: 'Anotar el pago' }));
        await waitFor(() => expect(post).toHaveBeenCalledTimes(2));
        expect(post.mock.calls[0]).toEqual([`${BASE}/balance-paid`, expect.objectContaining({ amount: '56000', method: 'transfer', note: 'Recibo 14' })]);
        expect(post.mock.calls[1]).toEqual(post.mock.calls[0]);
        await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Ya lo pagó aquí' })).toBeNull());
    });

    it('sin escribir cuánto pagó no registra nada', async () => {
        const user = userEvent.setup();
        const post = mockApi(detail());
        panel();
        await user.click(await (await sheet()).findByRole('button', { name: 'Ya lo pagó aquí' }));
        await user.clear(await screen.findByLabelText('Cuánto pagó (COP)'));
        await user.click(screen.getByRole('button', { name: 'Anotar el pago' }));
        expect(await screen.findByText('Escribe cuánto pagó.')).toBeInTheDocument();
        expect(post).not.toHaveBeenCalled();
    });

    it('lo registrado dice quién y con qué, y se deshace', async () => {
        const user = userEvent.setup();
        mockApi(detail({ ...settled, payments: [cash], ...closed }), {}, appointment({ balance: settled }));
        const remove = vi.spyOn(api, 'delete').mockResolvedValue({ appointment: appointment(), balance: detail() });
        panel(appointment({ balance: settled }));
        const s = await sheet();
        expect(await s.findByText('Pagó todo: $80.000')).toBeInTheDocument();
        expect(s.getByText('Saldo: $56.000 en el negocio (efectivo)')).toBeInTheDocument();
        expect(s.getByText(/lo registró Ana Gómez/)).toBeInTheDocument();
        expect(s.getByText('«Recibo 14»')).toBeInTheDocument();
        await user.click(s.getByRole('button', { name: 'Deshacer el pago de $56.000' }));
        await user.click(within(await screen.findByRole('alertdialog', { name: '¿Deshacer el pago de $56.000?' })).getByRole('button', { name: 'Deshacer el pago' }));
        expect(remove).toHaveBeenCalledWith(`${BASE}/balance-paid/pyl_9`);
    });

    it('un pago de más dice cuánto devolver y por dónde', async () => {
        const gateway: BalancePayment = { ...cash, id: 'pyl_1', manual: false, provider_label: 'Mercado Pago', method: 'PSE', payment_id: '987', by: null, note: null, can_undo: false, amount: '0.00', extra: '56000.00' };
        mockApi(detail({ ...settled, payments: [cash, gateway], ...closed }));
        panel();
        expect(await (await sheet()).findByText('Pagó $56.000 de más. Devuélveselos en Mercado Pago.')).toBeInTheDocument();
    });

    it('si le devolvieron una parte de un pago lo dice en ese pago (0.84.0)', async () => {
        mockApi(detail(), { payment: { ...deposit, amount: '20000.00', refunded: '4000.00' } });
        panel();
        const s = await sheet();
        expect(await s.findByText('Anticipo: $24.000 con Mercado Pago (PSE)')).toBeInTheDocument();
        expect(s.getByText('Se le devolvieron $4.000: quedan $20.000.')).toBeInTheDocument();
    });

    it('«No cobrar lo que falta» es de quien administra y pide el motivo', async () => {
        const user = userEvent.setup();
        const post = mockApi(detail()).mockResolvedValue({});
        panel();
        await user.click(await (await sheet()).findByRole('button', { name: 'Más opciones del pago' }));
        await user.click(await screen.findByRole('menuitem', { name: 'No cobrar lo que falta' }));
        const ask = within(await screen.findByRole('alertdialog', { name: '¿No cobrar los $56.000 que faltan?' }));
        expect(ask.getByRole('button', { name: 'No cobrarlo' })).toBeDisabled();
        await user.type(ask.getByLabelText('Por qué no se cobra'), 'Garantía');
        await user.click(ask.getByRole('button', { name: 'No cobrarlo' }));
        expect(post).toHaveBeenCalledWith(`${BASE}/waive-balance`, { reason: 'Garantía' });
        cleanup();

        // El servidor lo dice según quién mira.
        mockApi(detail({ can_waive: false }));
        panel(appointment(), AGENT);
        expect(await (await sheet()).findByRole('button', { name: 'Ya lo pagó aquí' })).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Más opciones del pago' })).toBeNull();
    });
});

describe('al marcarla como cumplida', () => {
    const complete = async (user: ReturnType<typeof userEvent.setup>) => user.click(await (await sheet()).findByRole('button', { name: 'Asistió' }));

    it('pregunta por lo que falta y lleva a registrarlo', async () => {
        const user = userEvent.setup();
        const post = mockApi(detail()).mockResolvedValue(appointment({ status: 'completed' }));
        panel();
        await complete(user);
        expect(post).toHaveBeenCalledWith(`${BASE}/complete`, expect.anything());
        const ask = within(await screen.findByRole('dialog', { name: 'Faltan $56.000. ¿Ya los pagó?' }));
        expect(ask.getByRole('button', { name: 'Mandarle el enlace' })).toBeInTheDocument();
        expect(ask.getByRole('button', { name: 'Después' })).toBeInTheDocument();
        await user.click(ask.getByRole('button', { name: 'Sí, los pagó aquí' }));
        expect(await screen.findByRole('dialog', { name: 'Ya lo pagó aquí' })).toBeInTheDocument();
    });

    it('sin nada pendiente no pregunta', async () => {
        const user = userEvent.setup();
        const paid = appointment({ balance: settled });
        const post = mockApi(detail({ ...settled, ...closed }), {}, paid).mockResolvedValue({ ...paid, status: 'completed' });
        panel(paid);
        await complete(user);
        await waitFor(() => expect(post).toHaveBeenCalled());
        expect(screen.queryByText(/¿Ya los pagó\?/)).toBeNull();
    });
});

describe('cancelar', () => {
    it('pregunta por todo lo que ha pagado y después dice qué devolver y por dónde entró', async () => {
        const user = userEvent.setup();
        const next = appointment({ balance: settled, starts_at: '2026-12-09T15:00:00Z', ends_at: '2026-12-09T16:00:00Z' });
        mockApi(detail({ ...settled, payments: [cash], ...closed }), {}, next);
        panel(next);
        await user.click(await screen.findByRole('button', { name: 'Cancelar cita' }));
        expect(await within(await screen.findByRole('alertdialog')).findByText('Pagó $80.000. ¿Le devuelves el pago?')).toBeInTheDocument();
        cleanup();

        const due = appointment({ status: 'cancelled', payment_status: 'refund_due', balance: { ...settled } });
        const back = { amount: '80000.00', currency: 'COP', payments: [{ ...deposit, id: 'pyl_a', status: 'refund_due', kind: 'deposit' }, { ...deposit, id: cash.id, amount: '56000.00', provider: 'En el negocio', payment_id: null, kind: 'balance' }] };
        const returnable = { total: '80000.00', returned: '0.00', left: '80000.00', due: '80000.00', currency: 'COP', payments: [...back.payments].reverse() };
        const post = mockApi(detail({ ...settled, payments: [{ ...cash, can_undo: false }], ...closed }), { refund: back, returnable }, due).mockResolvedValue({});
        panel(due);
        const s = await sheet();
        expect(await s.findByText('Hay que devolverle $80.000. Devuelve cada pago por donde entró.')).toBeInTheDocument();
        expect(s.getByText(/^Anticipo: \$24\.000 con Mercado Pago/)).toBeInTheDocument();
        expect(s.getByText('Saldo: $56.000 en el negocio (efectivo)')).toBeInTheDocument();
        await user.click(s.getByRole('button', { name: 'Ya la devolví' }));
        const ask = within(await screen.findByRole('alertdialog', { name: '¿Cuánto le devolviste a Andrea Gil?' }));
        expect(within(ask.getByRole('list', { name: 'Devuélvelo por donde entró' })).getAllByRole('listitem')).toHaveLength(2);
        await user.click(ask.getByRole('button', { name: 'Anotar la devolución' }));
        expect(post).toHaveBeenCalledWith(`${BASE}/refunded`, { amount: '80000.00', expected: '80000.00' });
    });
});

describe('«Nueva cita» de un servicio con anticipo', () => {
    const service = {
        id: 'bs_1', name: 'Clase por horas', active: true, staff_ids: [], price: '80000.00', payment_mode: 'before', hold_minutes: 30, location: 'online', duration_min: 60,
        deposit: { type: 'percent', value: '30', amount: '24000.00', balance: '56000.00', above_price: false },
    };
    const open = (abilities: string[], balance: string) => {
        const decision = { allowed: true, reason: null, payment: 'before', amount: balance === '0.00' ? '80000.00' : '24000.00', total: balance === '0.00' ? null : '80000.00', balance, currency: 'COP', hold_minutes: 30, because: null };
        vi.spyOn(api, 'get').mockImplementation((url: string) => {
            if (url.includes('/services/for/')) return Promise.resolve({ data: [{ service, decision, last_at: null }], links: [] });
            if (url.includes('/contacts/ct_1')) return Promise.resolve({ id: 'ct_1', name: 'Mario Ruiz', email: null, phone: null });
            return Promise.resolve({ data: [] });
        });
        render(wrap(<BookDialog data={{ ...overview, services: [service] } as unknown as BookingOverview} tz={tz} today="2026-12-08" initialContactId="ct_1" onClose={() => undefined} />, { abilities }));
    };

    it('dice cuánto paga ahora, de cuánto y lo que queda', async () => {
        open(OWNER, '56000.00');
        expect(await screen.findByText('Para reservar paga $24.000 de $80.000')).toBeInTheDocument();
        expect(screen.getByText('Los $56.000 que faltan se cobran después.')).toBeInTheDocument();
        cleanup();
        open(AGENT, '56000.00');
        expect(await screen.findByText(/Le apartamos la hora por 30 minutos.*Los \$56\.000 que faltan se cobran después\./)).toBeInTheDocument();
        cleanup();
        // A quien el servidor le cobra todo se le dice como siempre.
        open(OWNER, '0.00');
        expect(await screen.findByText('Este servicio se paga antes: $80.000')).toBeInTheDocument();
        await waitFor(() => expect(screen.queryByText(/que faltan/)).toBeNull());
    });
});

describe('en el calendario', () => {
    it('la que debe lleva una marca con su texto; las demás, no', async () => {
        mockApi(detail());
        render(wrap(<CalendarTab data={overview} bookFor={null} onBookClosed={() => undefined} />));
        expect(await screen.findByRole('button', { name: /Andrea Gil.*Faltan \$56\.000$/ })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: /Luis Mora/ }).getAttribute('aria-label')).not.toMatch(/Falta/);
    });

    it('«Falta por cobrar» deja solo esas', async () => {
        const user = userEvent.setup();
        mockApi(detail());
        render(wrap(<CalendarTab data={overview} bookFor={null} onBookClosed={() => undefined} />));
        await user.click(within(await screen.findByRole('group', { name: 'Pagos por resolver' })).getByRole('button', { name: /Falta por cobrar/ }));
        expect(await screen.findByRole('heading', { name: 'Falta por cobrar' })).toBeInTheDocument();
        expect(await screen.findByText('Faltan $56.000')).toBeInTheDocument();
        await waitFor(() => expect(screen.queryByText('Luis Mora')).toBeNull());
    });

    it('el resumen suma «Por cobrar» solo si hay algo', () => {
        const metrics = { days: 30, upcoming: 4, booked: 9, completed: 5, no_show: 0, cancelled: 0, no_show_rate: null, by_service: [], by_channel: [] } as BookingMetrics;
        const payments = { paid: 3, collected: '240000.00', currency: 'COP', unpaid: 0 };
        const { rerender } = render(wrap(<AgendaSummary metrics={{ ...metrics, payments: { ...payments, due: '56000.00' } }} />));
        expect(screen.getByText('Por cobrar')).toBeInTheDocument();
        expect(screen.getByText('$56.000')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Qué es «Por cobrar»' })).toBeInTheDocument();
        rerender(wrap(<AgendaSummary metrics={{ ...metrics, payments: { ...payments, due: '0.00' } }} />));
        expect(screen.queryByText('Por cobrar')).toBeNull();
        rerender(wrap(<AgendaSummary metrics={{ ...metrics, payments: { ...payments, due: null } }} />));
        expect(screen.queryByText('Por cobrar')).toBeNull();
    });

    it('una hora apartada con anticipo dice cuánto paga y de cuánto', async () => {
        const hold: BookingHold = {
            id: 'hd_1', status: 'held', channel: 'agent', starts_at: '2026-12-08T15:00:00Z', ends_at: '2026-12-08T16:00:00Z', service: appointment().service, staff_id: null,
            contact: { id: 'ct_1', name: 'Mario Ruiz', email: null, phone: null }, price: '24000.00', total: '80000.00', currency: 'COP', pay_until: '2026-12-07T13:30:00Z', processing: false, payment_url: null, conversation_id: null,
        };
        mockApi(null);
        const { rerender } = render(wrap(<HoldPanel hold={hold} tz={tz} today="2026-12-07" color="#000" onClose={() => undefined} />));
        expect(await screen.findByText('Para reservar paga $24.000 de $80.000. Si no paga a tiempo, la hora se libera sola.')).toBeInTheDocument();
        rerender(wrap(<HoldPanel hold={{ ...hold, price: '80000.00', total: null }} tz={tz} today="2026-12-07" color="#000" onClose={() => undefined} />));
        expect(await screen.findByText('Son $80.000. Si no paga a tiempo, la hora se libera sola.')).toBeInTheDocument();
    });
});
