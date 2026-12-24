import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { AppointmentPanel } from './AppointmentPanel';
import { BookDialog } from './BookDialog';
import { AgendaSummary } from './CalendarSidebar';
import { CalendarTab } from './CalendarTab';
import { holdText, paidWith, untilLabel } from './model';
import { PaymentLine } from './PaymentParts';
import type { Appointment, AppointmentPayment, BookingDecision, BookingHold, BookingMetrics, BookingOverview } from './types';

/* Citas que se pagan antes en la agenda del panel (0.79.0): horas apartadas, pagos por resolver, devoluciones y «Nueva cita». */

const OWNER = ['viewWorkspace', 'useInbox', 'useLeads', 'editContacts', 'viewAllContacts', 'manageServices'];
const AGENT = ['viewWorkspace', 'useInbox', 'useLeads'];
const tz = 'America/Bogota';
const t = i18n.t.bind(i18n);

function wrap(node: ReactNode, { path = '/', abilities = OWNER } = {}) {
    const workspace = { id: 'ws_1', name: 'Imagina', country: 'CO', timezone: tz, currency: 'COP', locale: 'es-CO', settings: {}, status: 'active', role: 'owner', abilities } as unknown as Workspace;
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={[path]}>
                <WorkspaceContext.Provider value={{ workspace, me: { workspaces: [workspace] } as never }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

const service = { id: 'bs_1', name: 'Soporte por horas', active: true, staff_ids: [], price: '80000', payment_mode: 'before', hold_minutes: 30, location: 'online', duration_min: 60 };
const overview = { services: [service], staff: [], availability: [], timezone: tz, calendars: { google: false, microsoft: false }, settings: {} } as unknown as BookingOverview;

const payment: AppointmentPayment = { status: 'paid', amount: '80000.00', currency: 'COP', provider: 'Mercado Pago', method: 'PSE', paid_at: '2026-12-07T12:32:00Z', payment_id: '123456789' };

// Martes 8 de diciembre a las 10:00 a. m. en Bogotá; ahora es lunes 7 a las 8:00 a. m.
const hold: BookingHold = {
    id: 'hd_1',
    status: 'held',
    channel: 'agent',
    starts_at: '2026-12-08T15:00:00Z',
    ends_at: '2026-12-08T16:00:00Z',
    service: { id: 'bs_1', name: 'Soporte por horas', location: 'online', color: null },
    staff_id: null,
    contact: { id: 'ct_1', name: 'Mario Ruiz', email: null, phone: '+573001234567' },
    price: '80000.00',
    currency: 'COP',
    pay_until: '2026-12-07T13:30:00Z',
    processing: false,
    payment_url: 'https://pagos.example.com/1',
    conversation_id: 'conv_1',
};
const unplaced: BookingHold = { ...hold, id: 'hd_2', status: 'unplaced', payment_url: null, payment };
const paidAppointment: Appointment = {
    id: 'ap_1',
    status: 'confirmed',
    channel: 'page',
    starts_at: '2026-12-09T15:00:00Z',
    ends_at: '2026-12-09T16:00:00Z',
    service: hold.service,
    staff_id: null,
    contact: { id: 'ct_2', name: 'Andrea Gil', email: null, phone: null },
    lead_id: null,
    calendar_synced: false,
    payment_status: 'paid',
};

const decision = (over: Partial<BookingDecision> = {}): BookingDecision => ({ allowed: true, reason: null, payment: 'before', amount: '80000.00', currency: 'COP', hold_minutes: 30, because: null, ...over });

/** La API de mentiras: la agenda con una hora apartada y, con filtro, lo que le toca. */
function mockApi({ detail = {}, rule = decision() }: { detail?: Record<string, unknown>; rule?: BookingDecision } = {}) {
    vi.spyOn(api, 'get').mockImplementation((url: string) => {
        const counts = { held: 1, unplaced: 1, refund_due: 0 };
        if (url.includes('/bookings/appointments?payment=unplaced')) return Promise.resolve({ data: [], holds: [unplaced], counts });
        if (url.includes('/bookings/appointments/')) return Promise.resolve({ ...paidAppointment, notes: null, answers: [], location_detail: null, manage_url: null, meeting: null, meeting_issue: null, payment, ...detail });
        if (url.includes('/bookings/appointments')) return Promise.resolve({ data: [paidAppointment], holds: [hold], counts });
        if (url.includes('/bookings/slots')) return Promise.resolve({ data: [{ start: '2026-12-08T19:00:00Z', end: '2026-12-08T20:00:00Z', staff_id: null }] });
        if (url.includes('/services/for/')) return Promise.resolve({ data: [{ service, decision: rule, last_at: null }], links: [] });
        if (url.includes('/contacts/ct_1')) return Promise.resolve({ id: 'ct_1', name: 'Mario Ruiz', email: null, phone: null });
        return Promise.resolve({ data: [] });
    });
    return vi.spyOn(api, 'post');
}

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
    it('hasta cuándo se guarda la hora: hoy solo la hora, otro día con la fecha', () => {
        expect(untilLabel(hold.pay_until, tz, 'es-CO').today).toBe(true);
        expect(untilLabel('2026-12-08T13:30:00Z', tz, 'es-CO')).toMatchObject({ today: false });
        expect(untilLabel('2026-12-08T13:30:00Z', tz, 'es-CO').time).toMatch(/^8.*dic.*, 8:30/);
    });

    it('cómo va el pago de una hora apartada', () => {
        expect(holdText(hold, tz, 'es-CO', t)).toMatch(/^Espera el pago hasta las 8:30/);
        expect(holdText({ ...hold, processing: true }, tz, 'es-CO', t)).toBe('El pago está en proceso');
        expect(holdText(unplaced, tz, 'es-CO', t)).toBe('Pagó $80.000 y le falta hora');
    });

    it('con qué pagó, solo lo que se sepa', () => {
        expect(paidWith(payment, 'es-CO', t)).toBe('Pagó $80.000 con Mercado Pago (PSE)');
        expect(paidWith({ ...payment, method: null }, 'es-CO', t)).toBe('Pagó $80.000 con Mercado Pago');
        expect(paidWith({ ...payment, provider: null }, 'es-CO', t)).toBe('Pagó $80.000');
    });

    it('si le devolvieron una parte, lo que pagó sigue a la vista con lo que queda (0.84.0)', () => {
        render(wrap(<PaymentLine payment={{ ...payment, amount: '50000.00', refunded: '30000.00' }} />));
        expect(screen.getByText(/^Pagó \$80\.000 con Mercado Pago \(PSE\)/)).toBeInTheDocument();
        expect(screen.getByText('Se le devolvieron $30.000: quedan $50.000.')).toBeInTheDocument();
    });
});

describe('las horas apartadas en el calendario', () => {
    it('la semana muestra la hora que espera el pago y su detalle reenvía el enlace o la suelta', async () => {
        const user = userEvent.setup();
        const post = mockApi().mockResolvedValue({ hold, sent_via: 'chat' });
        render(wrap(<CalendarTab data={overview} bookFor={null} onBookClosed={() => undefined} />));

        await user.click(await screen.findByRole('button', { name: /Soporte por horas · Mario Ruiz.*Espera el pago/ }));
        const panel = await screen.findByRole('dialog', { name: 'Soporte por horas' });
        expect(within(panel).getByText('Esperando pago')).toBeInTheDocument();
        expect(within(panel).getByText(/Si no paga a tiempo, la hora se libera sola/)).toBeInTheDocument();
        await user.click(within(panel).getByRole('button', { name: 'Reenviar el enlace' }));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/bookings/holds/hd_1/resend', {});

        await user.click(within(panel).getByRole('button', { name: 'Soltar la hora' }));
        const ask = await screen.findByRole('alertdialog', { name: '¿Soltar la hora de Mario Ruiz?' });
        await user.click(within(ask).getByRole('button', { name: 'Soltar la hora' }));
        expect(post).toHaveBeenLastCalledWith('/api/w/ws_1/bookings/holds/hd_1/release', {});
    });

    it('con el pago en proceso no ofrece mandar otro enlace: podría pagar dos veces', async () => {
        mockApi();
        vi.mocked(api.get).mockImplementation(() => Promise.resolve({ data: [], holds: [{ ...hold, processing: true }], counts: { held: 1, unplaced: 0, refund_due: 0 } }));
        render(wrap(<CalendarTab data={overview} bookFor={null} onBookClosed={() => undefined} />, { path: '/?cita=hd_1' }));
        const panel = await screen.findByRole('dialog', { name: 'Soporte por horas' });
        expect(within(panel).getByText('Pago en proceso')).toBeInTheDocument();
        expect(within(panel).queryByRole('button', { name: 'Reenviar el enlace' })).toBeNull();
        expect(within(panel).getByRole('button', { name: 'Soltar la hora' })).toBeInTheDocument();
    });

    it('«Pagó y le falta hora»: se le da otra sin cobrar de nuevo', async () => {
        const user = userEvent.setup();
        const post = mockApi().mockResolvedValue({ ...paidAppointment });
        render(wrap(<CalendarTab data={overview} bookFor={null} onBookClosed={() => undefined} />));
        // «Por devolver» no aparece: no hay ninguna.
        const filters = await screen.findByRole('group', { name: 'Pagos por resolver' });
        expect(within(filters).queryByRole('button', { name: /Por devolver/ })).toBeNull();
        await user.click(within(filters).getByRole('button', { name: /Pagó y le falta hora/ }));
        expect(await screen.findByRole('heading', { name: 'Pagó y le falta hora' })).toBeInTheDocument();

        await user.click(await screen.findByRole('button', { name: /Mario Ruiz/ }));
        const panel = await screen.findByRole('dialog', { name: 'Soporte por horas' });
        expect(within(panel).getByText(/Pagó \$80\.000 con Mercado Pago \(PSE\)/)).toBeInTheDocument();
        expect(within(panel).getByText('Pago 123456789')).toBeInTheDocument();
        await user.click(within(panel).getByRole('button', { name: 'Darle otra hora' }));
        await user.click(await within(panel).findByRole('button', { name: /^2:00/ }));
        await user.click(within(panel).getByRole('button', { name: 'Agendar cita' }));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/bookings/holds/hd_2/place', { id: undefined, start: '2026-12-08T19:00:00Z', staff_id: null });
    });

    it('el aviso al equipo abre directo los pagos sin hora', async () => {
        mockApi();
        render(wrap(<CalendarTab data={overview} bookFor={null} onBookClosed={() => undefined} />, { path: '/?pago=unplaced' }));
        expect(await screen.findByRole('heading', { name: 'Pagó y le falta hora' })).toBeInTheDocument();
        expect(await screen.findByRole('button', { name: /Mario Ruiz/ })).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /Andrea Gil/ })).toBeNull();
    });
});

describe('una cita pagada', () => {
    const panel = (abilities = OWNER, appointment = paidAppointment) =>
        render(wrap(<AppointmentPanel appointment={appointment} data={overview} tz={tz} today="2026-12-07" color="#000" onClose={() => undefined} />, { abilities }));

    it('dice «Pagada $80.000», con qué, cuándo y el número del pago, y no ofrece confirmarla', async () => {
        mockApi();
        panel();
        const sheet = await screen.findByRole('dialog', { name: 'Soporte por horas' });
        expect(await within(sheet).findByText('Pagada $80.000')).toBeInTheDocument();
        expect(within(sheet).getByText('Confirmada')).toBeInTheDocument();
        expect(within(sheet).getByText(/Pagó \$80\.000 con Mercado Pago \(PSE\) · .*7.*dic/)).toBeInTheDocument();
        expect(within(sheet).getByText('Pago 123456789')).toBeInTheDocument();
        expect(within(sheet).queryByRole('button', { name: 'Confirmar' })).toBeNull();
    });

    it('al cancelarla pregunta si se devuelve el pago; de fábrica, sí', async () => {
        const user = userEvent.setup();
        const post = mockApi().mockResolvedValue({ ...paidAppointment, status: 'cancelled' });
        panel();
        await user.click(await screen.findByRole('button', { name: 'Cancelar cita' }));
        const ask = await screen.findByRole('alertdialog');
        expect(await within(ask).findByText('Pagó $80.000. ¿Le devuelves el pago?')).toBeInTheDocument();
        expect(within(ask).getByRole('radio', { name: /^Sí, todo/ })).toBeChecked();
        await user.click(within(ask).getByRole('radio', { name: /^No/ }));
        await user.click(within(ask).getByRole('button', { name: 'Cancelar cita' }));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/bookings/appointments/ap_1/cancel', { refund: false });
    });

    it('«Ya la devolví» es de quien administra', async () => {
        const user = userEvent.setup();
        const due = { ...paidAppointment, status: 'cancelled' as const, payment_status: 'refund_due' as const };
        const back = { ...payment, status: 'refund_due' as const };
        const returnable = { total: '80000.00', returned: '0.00', left: '80000.00', due: '80000.00', currency: 'COP', payments: [{ ...back, kind: 'deposit' }] };
        const post = mockApi({ detail: { ...due, payment: back, returnable } }).mockResolvedValue({});
        panel(AGENT, due);
        expect(await screen.findByText(/Hay que devolverle \$80\.000/)).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Ya la devolví' })).toBeNull();
        cleanup();

        panel(OWNER, due);
        await user.click(await screen.findByRole('button', { name: 'Ya la devolví' }));
        // Cuánto se devolvió se pregunta ahí mismo (0.85.0, refund.test.tsx).
        const ask = await screen.findByRole('alertdialog', { name: '¿Cuánto le devolviste a Andrea Gil?' });
        await user.click(within(ask).getByRole('button', { name: 'Anotar la devolución' }));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/bookings/appointments/ap_1/refunded', { amount: '80000.00', expected: '80000.00' });
    });
});

describe('«Nueva cita» de un servicio que se paga antes', () => {
    const open = (abilities = OWNER) => render(wrap(<BookDialog data={overview} tz={tz} today="2026-12-08" initialContactId="ct_1" onClose={() => undefined} />, { abilities }));

    it('aparta y manda el enlace; si no salió por ningún lado, lo deja para copiar', async () => {
        const user = userEvent.setup();
        const post = mockApi().mockResolvedValue({ hold, sent_via: null });
        open(AGENT);
        const dialog = await screen.findByRole('dialog', { name: 'Nueva cita' });
        expect(await within(dialog).findByText('Este servicio se paga antes: $80.000')).toBeInTheDocument();
        // Agendar sin cobrar es de quien administra.
        expect(within(dialog).queryByRole('radio', { name: /Agendar sin cobrar/ })).toBeNull();
        await user.click(await within(dialog).findByRole('button', { name: /^2:00/ }));
        await user.click(within(dialog).getByRole('button', { name: 'Apartar y enviar el enlace' }));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/bookings/appointments', { contact_id: 'ct_1', service_id: 'bs_1', start: '2026-12-08T19:00:00Z', staff_id: null, notes: undefined });
        expect(await screen.findByRole('dialog', { name: 'La hora quedó apartada' })).toBeInTheDocument();
        expect(screen.getByDisplayValue('https://pagos.example.com/1')).toBeInTheDocument();
        // O se comparte, con el mensaje ya escrito (0.84.0).
        expect(decodeURIComponent(screen.getByRole('link', { name: 'Compartir' }).getAttribute('href') ?? '')).toMatch(/^https:\/\/wa\.me\/\?text=.+: \$80\.000\. Puedes pagarlo aquí: https:\/\/pagos\.example\.com\/1$/);
    });

    it('agendar sin cobrar pide el motivo', async () => {
        const user = userEvent.setup();
        const post = mockApi().mockResolvedValue({ ...paidAppointment, payment_status: 'waived' });
        open();
        const dialog = await screen.findByRole('dialog', { name: 'Nueva cita' });
        await user.click(await within(dialog).findByRole('button', { name: /^2:00/ }));
        await user.click(within(dialog).getByRole('radio', { name: /Agendar sin cobrar/ }));
        const submit = within(dialog).getByRole('button', { name: 'Agendar cita' });
        expect(submit).toBeDisabled();
        await user.type(within(dialog).getByLabelText('Por qué no se cobra'), 'Garantía');
        await user.click(submit);
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/bookings/appointments', expect.objectContaining({ waive: true, waive_reason: 'Garantía' }));
    });

    it('a quien no lo paga no le ofrece cobrar y dice por qué', async () => {
        mockApi({ rule: decision({ payment: 'free', because: 'Plan Mensual' }) });
        open();
        expect(await screen.findByText('No se le cobra: Plan Mensual.')).toBeInTheDocument();
        expect(screen.queryByText(/se paga antes/)).toBeNull();
        expect(screen.getByRole('button', { name: 'Agendar cita' })).toBeInTheDocument();
    });

    it('si la regla no la deja, un administrador puede agendarla de todas formas; un agente, no', async () => {
        const user = userEvent.setup();
        const post = mockApi({ rule: decision({ allowed: false, reason: 'restricted' }) }).mockResolvedValue({ hold, sent_via: 'email' });
        open(AGENT);
        expect(await screen.findByText('Solo el dueño o un administrador puede agendarla de todas formas.')).toBeInTheDocument();
        await user.click(await screen.findByRole('button', { name: /^2:00/ }));
        expect(screen.getByRole('button', { name: 'Agendar cita' })).toBeDisabled();
        cleanup();

        open();
        expect(await screen.findByText('Mario no está entre las personas que pueden agendar «Soporte por horas».')).toBeInTheDocument();
        await user.click(await screen.findByRole('button', { name: /^2:00/ }));
        await user.click(screen.getByRole('button', { name: 'Agendar de todas formas' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/bookings/appointments', expect.objectContaining({ skip_rule: true })));
    });
});

describe('el resumen de la agenda', () => {
    const metrics = { days: 30, upcoming: 4, booked: 9, completed: 5, no_show: 0, cancelled: 0, no_show_rate: null, by_service: [], by_channel: [] } as BookingMetrics;

    it('suma lo de las citas pagadas solo si el negocio las usa y lo cobrado solo a quien ve el dinero', () => {
        const { rerender } = render(wrap(<AgendaSummary metrics={{ ...metrics, payments: { paid: 3, collected: '240000.00', currency: 'COP', unpaid: 2 } }} />));
        expect(screen.getByText('Citas pagadas')).toBeInTheDocument();
        expect(screen.getByText('$240.000')).toBeInTheDocument();
        expect(screen.getByText('Apartadas que no pagaron')).toBeInTheDocument();
        rerender(wrap(<AgendaSummary metrics={{ ...metrics, payments: { paid: 3, collected: null, currency: 'COP', unpaid: 2 } }} />));
        expect(screen.queryByText('Cobrado por citas')).toBeNull();
        rerender(wrap(<AgendaSummary metrics={{ ...metrics, payments: { paid: 0, collected: '0.00', currency: 'COP', unpaid: 0 } }} />));
        expect(screen.queryByText('Citas pagadas')).toBeNull();
    });
});
