import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter, useLocation } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { bought, detail as purchase, yoga } from '@/features/packages/packages.fixtures';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { AgendaPage } from './AgendaPage';
import { AppointmentList } from './AppointmentList';
import { AppointmentPanel } from './AppointmentPanel';
import { BookDialog } from './BookDialog';
import { AgendaSummary } from './CalendarSidebar';
import type { Appointment, AppointmentPackage, BookingDecision, BookingMetrics, BookingOverview } from './types';

/* Las citas que usan una sesión de un paquete (0.83.0, docs/diseno/paquetes-sesiones.md §4 y §5). */

const OWNER = ['viewWorkspace', 'useInbox', 'useLeads', 'editContacts', 'viewAllContacts', 'manageServices'];
const AGENT = ['viewWorkspace', 'useInbox', 'useLeads'];
const tz = 'America/Bogota';
const BASE = '/api/w/ws_1/bookings';

/** Dónde quedó la dirección, a la vista de la prueba. */
function Where() {
    const l = useLocation();
    return <output data-testid="address">{l.pathname + l.search}</output>;
}
const address = () => screen.getByTestId('address').textContent;

function show(node: ReactNode, { path = '/w/ws_1/agenda', abilities = OWNER } = {}) {
    const workspace = { id: 'ws_1', name: 'Estudio', country: 'CO', timezone: tz, currency: 'COP', locale: 'es-CO', settings: {}, status: 'active', role: 'owner', abilities, modules: null } as unknown as Workspace;
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return render(
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={[path]}>
                <WorkspaceContext.Provider value={{ workspace, me: { workspaces: [workspace] } as never }}>
                    <TooltipProvider>{node}</TooltipProvider>
                    <Where />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

const service = { id: 'bs_1', name: 'Clase de yoga', active: true, staff_ids: [], price: '50000.00', payment_mode: 'before', hold_minutes: 30, location: 'onsite', duration_min: 60, questions: [] };
const overview = { services: [service], staff: [], availability: [], timezone: tz, calendars: { google: false, microsoft: false }, settings: {}, can_manage: true } as unknown as BookingOverview;
const appointment = (patch: Partial<Appointment> = {}): Appointment => ({
    id: 'ap_1', status: 'confirmed', channel: 'agent', starts_at: '2026-12-28T15:00:00Z', ends_at: '2026-12-28T16:00:00Z', service: { id: 'bs_1', name: 'Clase de yoga', location: 'onsite', color: null }, staff_id: null,
    contact: { id: 'ct_1', name: 'Laura Ríos', email: null, phone: null }, lead_id: null, calendar_synced: false, payment_status: 'package', package_purchase_id: 'pku_1', balance: null, ...patch,
});
const session: AppointmentPackage = { purchase_id: 'pku_1', name: '10 clases de yoga', status: 'active', session: 4, total: 10, available: 6, expires_at: null, returned: false, can_return: false, returns_if_contact_cancels: true };

function mockApi(a: Appointment, item: AppointmentPackage | null) {
    vi.spyOn(api, 'get').mockImplementation((url: string) =>
        Promise.resolve(url.includes('/bookings/appointments/') ? { ...a, notes: null, answers: [], location_detail: null, manage_url: null, meeting: null, meeting_issue: null, payment: null, refund: null, package: item } : { data: [] }),
    );
    return vi.spyOn(api, 'post').mockResolvedValue(a);
}
const panel = (a: Appointment, data: BookingOverview = overview, abilities = OWNER) => show(<AppointmentPanel appointment={a} data={data} tz={tz} today="2026-12-23" color="#000" onClose={() => undefined} />, { abilities });
const sheet = async () => within(await screen.findByRole('dialog', { name: 'Clase de yoga' }));

beforeEach(async () => {
    vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-23T13:00:00Z') });
    window.localStorage.clear();
    window.sessionStorage.clear();
    await i18n.changeLanguage('es-CO');
});
afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.restoreAllMocks();
});

describe('la ficha de una cita con paquete', () => {
    it('dice cuál sesión es y cuántas quedan, sin precio ni saldo', async () => {
        mockApi(appointment(), session);
        panel(appointment());
        const s = await sheet();
        expect(await s.findByText('Es la 4 de 10 de su paquete · le quedan 6')).toBeInTheDocument();
        expect(s.getByText('Con paquete')).toBeInTheDocument();
        expect(s.getByRole('link', { name: 'Ver 10 clases de yoga' })).toHaveAttribute('href', '/w/ws_1/agenda?paquete=pku_1');
        expect(s.queryByText(/\$|Pagada|Falta/)).toBeNull();
    });

    it('al cancelar dice que la sesión vuelve, sin preguntar por el dinero; si el paquete ya se devolvió, que no', async () => {
        const user = userEvent.setup();
        const post = mockApi(appointment(), session);
        panel(appointment());
        const s = await sheet();
        await s.findByText(/Es la 4 de 10/);
        await user.click(s.getByRole('button', { name: i18n.t('agenda.panel.cancel') }));
        const ask = within(await screen.findByRole('alertdialog'));
        expect(ask.getByText('La sesión vuelve a su paquete.')).toBeInTheDocument();
        expect(ask.queryByRole('radio')).toBeNull();
        await user.click(ask.getByRole('button', { name: i18n.t('agenda.panel.cancelConfirm') }));
        expect(post).toHaveBeenCalledWith(`${BASE}/appointments/ap_1/cancel`, {});
        cleanup();
        vi.restoreAllMocks();
        mockApi(appointment(), { ...session, status: 'refunded' });
        panel(appointment());
        const other = await sheet();
        await other.findByText('Es la 4 de 10 de su paquete');
        await user.click(other.getByRole('button', { name: i18n.t('agenda.panel.cancel') }));
        expect(await screen.findByText('Su paquete ya se devolvió: la sesión no vuelve.')).toBeInTheDocument();
    });

    it('si no asistió, quien administra puede devolver la sesión; un asesor, no', async () => {
        const user = userEvent.setup();
        const missed = appointment({ status: 'no_show', starts_at: '2026-12-20T15:00:00Z' });
        const post = mockApi(missed, { ...session, can_return: true });
        panel(missed);
        await user.click(await (await sheet()).findByRole('button', { name: 'Devolver la sesión' }));
        const ask = within(await screen.findByRole('alertdialog', { name: '¿Devolver esta sesión?' }));
        await user.type(ask.getByLabelText('Por qué'), 'Avisó');
        await user.click(ask.getByRole('button', { name: 'Sí, devolverla' }));
        expect(post).toHaveBeenCalledWith(`${BASE}/appointments/ap_1/package-return`, { reason: 'Avisó' });
        cleanup();
        vi.restoreAllMocks();
        mockApi(missed, { ...session, can_return: true });
        panel(missed, { ...overview, can_manage: false }, AGENT);
        const s = await sheet();
        expect(await s.findByText('No asistió y gastó la sesión.')).toBeInTheDocument();
        expect(s.queryByRole('button', { name: 'Devolver la sesión' })).toBeNull();
    });

    it('una cita sin paquete se ve como siempre', async () => {
        const plain = appointment({ payment_status: null, package_purchase_id: null });
        mockApi(plain, null);
        const { unmount } = panel(plain);
        const s = await sheet();
        await waitFor(() => expect(api.get).toHaveBeenCalled());
        expect(s.queryByText(/paquete/i)).toBeNull();
        unmount();
        show(<AppointmentList days={['2026-12-28']} byDay={{ '2026-12-28': [plain, appointment({ id: 'ap_2' })] }} today="2026-12-23" empty={null} tz={tz} colorOf={() => '#000'} staffName={() => null} onOpen={vi.fn()} />);
        expect(screen.getAllByText('Con paquete')).toHaveLength(1);
    });
});

describe('«Nueva cita» a quien tiene un paquete', () => {
    const decision: BookingDecision = {
        allowed: true, reason: null, payment: 'package', amount: null, currency: null, hold_minutes: 30, because: null, package: { id: 'pku_1', name: '10 clases de yoga', left_text: 'Te quedan 6 de 10.', available: 6, bookable_until: '2026-12-31T04:59:59Z' },
        without_package: { payment: 'before', amount: '50000.00', currency: 'COP' },
    };
    const open = async (start: string, abilities = OWNER) => {
        vi.spyOn(api, 'get').mockImplementation((url: string) => {
            if (url.includes('/services/for/')) return Promise.resolve({ data: [{ service, decision, last_at: null }], links: [] });
            if (url.includes('/contacts/ct_1')) return Promise.resolve({ id: 'ct_1', name: 'Laura Ríos', email: null, phone: null });
            if (url.includes('/slots')) return Promise.resolve({ data: [{ start, end: new Date(Date.parse(start) + 3_600_000).toISOString(), staff_id: null }] });
            return Promise.resolve({ data: [] });
        });
        const post = vi.spyOn(api, 'post').mockResolvedValue(appointment());
        show(<BookDialog data={overview} tz={tz} today="2026-12-23" initialContactId="ct_1" initialStart={start} onClose={vi.fn()} />, { abilities });
        await screen.findByText('Tiene un paquete para este servicio');
        return post;
    };

    it('usa una sesión sin cobrar nada', async () => {
        const user = userEvent.setup();
        const post = await open('2026-12-28T15:00:00Z');
        expect(screen.getByRole('radio', { name: /Usa una sesión de su paquete/ })).toBeChecked();
        expect(screen.getByText('10 clases de yoga · le quedan 6')).toBeInTheDocument();
        expect(screen.queryByText(/se paga antes/)).toBeNull();
        const submit = screen.getByRole('button', { name: i18n.t('agenda.book.submit') });
        await waitFor(() => expect(submit).toBeEnabled());
        await user.click(submit);
        expect(post).toHaveBeenCalledWith(`${BASE}/appointments`, { contact_id: 'ct_1', service_id: 'bs_1', start: '2026-12-28T15:00:00Z', staff_id: null, notes: undefined });
    });

    it('se abre en un servicio que cubre su paquete, o en el que se pidió, y no cambia lo que ya se eligió', async () => {
        const user = userEvent.setup();
        const first = { ...service, id: 'bs_0', name: 'Asesoría' };
        const massage = { ...service, id: 'bs_2', name: 'Masaje' };
        const none = { ...decision, payment: 'none', package: null, without_package: null } as unknown as BookingDecision;
        const both = { ...overview, services: [first, service, massage] } as unknown as BookingOverview;
        vi.spyOn(api, 'get').mockImplementation((url: string) => {
            if (url.includes('/services/for/')) return Promise.resolve({ data: [{ service: first, decision: none, last_at: null }, { service, decision, last_at: null }, { service: massage, decision, last_at: null }], links: [] });
            if (url.includes('/contacts/ct_1')) return Promise.resolve({ id: 'ct_1', name: 'Laura Ríos', email: null, phone: null });
            return Promise.resolve({ data: [] });
        });
        show(<BookDialog data={both} tz={tz} today="2026-12-23" initialContactId="ct_1" onClose={vi.fn()} />);
        const select = screen.getByLabelText('Servicio');
        expect(select).toHaveValue('bs_0');
        await waitFor(() => expect(select).toHaveValue('bs_1'));
        await user.selectOptions(select, 'bs_0');
        expect(select).toHaveValue('bs_0');
        cleanup();
        show(<BookDialog data={both} tz={tz} today="2026-12-23" initialContactId="ct_1" initialServiceId="bs_2" onClose={vi.fn()} />);
        await screen.findByText('Tiene un paquete para este servicio');
        expect(screen.getByLabelText('Servicio')).toHaveValue('bs_2');
        // Sin persona elegida de antes, el primero de la lista, como siempre.
        cleanup();
        show(<BookDialog data={both} tz={tz} today="2026-12-23" initialContactId={null} onClose={vi.fn()} />);
        expect(screen.getByLabelText('Servicio')).toHaveValue('bs_0');
    });

    it('o se cobra aparte, como a cualquiera', async () => {
        const user = userEvent.setup();
        const post = await open('2026-12-28T15:00:00Z');
        await user.click(screen.getByRole('radio', { name: /Cobrarla aparte/ }));
        expect(screen.getByText('No gasta una sesión: paga $50.000 antes de confirmar.')).toBeInTheDocument();
        expect(screen.getByText('Este servicio se paga antes: $50.000')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: i18n.t('agenda.pay.book.submitHold') }));
        expect(post).toHaveBeenCalledWith(`${BASE}/appointments`, expect.objectContaining({ use_package: false }));
    });

    it('si la fecha pasa del vencimiento avisa: quien administra puede seguir, un asesor no', async () => {
        const user = userEvent.setup();
        const post = await open('2027-01-04T15:00:00Z');
        expect(await screen.findByText(/Su paquete vence antes de esa fecha: solo sirve hasta el 30/)).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: i18n.t('agenda.pay.book.submitAnyway') }));
        expect(post).toHaveBeenCalledWith(`${BASE}/appointments`, expect.objectContaining({ skip_rule: true }));
        cleanup();
        vi.restoreAllMocks();
        await open('2027-01-04T15:00:00Z', AGENT);
        expect(await screen.findByText(/Elige una fecha antes o cóbrala aparte/)).toBeInTheDocument();
        expect(screen.getByRole('button', { name: i18n.t('agenda.pay.book.submitAnyway') })).toBeDisabled();
    });
});

describe('la agenda', () => {
    const metrics = { days: 30, upcoming: 4, booked: 9, completed: 5, no_show: 0, cancelled: 0, no_show_rate: null, by_service: [], by_channel: [] } as BookingMetrics;
    const payments = { paid: 0, collected: '0.00', due: '0.00', currency: 'COP', unpaid: 0 };

    it('el resumen muestra lo vendido en paquetes aparte, y solo si hay ventas', () => {
        const { unmount } = show(<AgendaSummary metrics={{ ...metrics, payments: { ...payments, paid: 2, collected: '100000.00', packages: { count: 3, sold: '1350000.00' } } }} />);
        const rows = within(screen.getByRole('group', { name: 'Resumen de la agenda' }));
        expect(rows.getByText('Vendido en paquetes').parentElement).toHaveTextContent('$1.350.000');
        expect(rows.getByText('Cobrado por citas').parentElement).toHaveTextContent('$100.000');
        unmount();
        // Quien no ve los tableros ve cuántos, sin plata.
        show(<AgendaSummary metrics={{ ...metrics, payments: { ...payments, collected: null, due: null, packages: { count: 3, sold: null } } }} />);
        expect(screen.getByText('Vendido en paquetes').parentElement).toHaveTextContent(/^Vendido en paquetes3$/);
        expect(screen.queryByText('Cobrado por citas')).toBeNull();
        cleanup();
        show(<AgendaSummary metrics={{ ...metrics, payments }} />);
        expect(screen.queryByText('Vendido en paquetes')).toBeNull();
    });

    it('la pestaña va junto a Servicios y `?paquete=` abre esa compra; al cerrarla queda en Vendidos', async () => {
        const user = userEvent.setup();
        vi.spyOn(api, 'get').mockImplementation((url: string) => {
            if (url === BASE) return Promise.resolve({ ...overview, services: [service] });
            if (url === `${BASE}/packages`) return Promise.resolve({ data: [yoga], currency: 'COP', can_manage: true });
            if (url.startsWith(`${BASE}/package-purchases?`)) return Promise.resolve({ data: [bought], next_cursor: null, counts: { all: 1, active: 1, expiring: 0, unused: 0, finished: 0, pending: 0, refunded: 0 } });
            if (url.startsWith(`${BASE}/package-purchases/`)) return Promise.resolve({ data: purchase });
            return Promise.reject(new Error('sin datos'));
        });
        show(<AgendaPage />, { path: '/w/ws_1/agenda?paquete=pku_1' });
        const dialog = await screen.findByRole('dialog', { name: '10 clases de yoga' });
        expect(within(dialog).getByText('Laura Ríos')).toBeInTheDocument();
        await user.click(within(dialog).getByRole('button', { name: 'Cerrar' }));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(address()).toBe('/w/ws_1/agenda?pestana=paquetes&ver=vendidos');
        expect(screen.getAllByRole('tab').map((x) => x.textContent)).toEqual(['Calendario', 'Servicios', 'Paquetes', 'Personas y horarios', 'Página de reservas']);
        expect(screen.getByRole('tab', { name: 'Paquetes' })).toHaveAttribute('aria-selected', 'true');
        expect(await screen.findByRole('button', { name: /Laura Ríos/ })).toBeInTheDocument();
        await user.click(screen.getByRole('tab', { name: 'Servicios' }));
        expect(address()).toBe('/w/ws_1/agenda?pestana=servicios');
    });
});
