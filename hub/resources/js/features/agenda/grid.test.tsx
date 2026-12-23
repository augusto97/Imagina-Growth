import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { AgendaPage } from './AgendaPage';
import { AppointmentPanel } from './AppointmentPanel';
import { BookDialog } from './BookDialog';
import { CalendarTab } from './CalendarTab';
import { ServicesTab } from './ServicesTab';
import { StaffTab } from './StaffTab';
import type { Appointment, AppointmentDetail, BookingOverview } from './types';

const workspace = {
    id: 'ws_1',
    name: 'Clínica Andina',
    slug: 'andina',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'useLeads', 'editContacts', 'viewAllContacts', 'manageServices'],
    requires_two_factor: false,
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Dueña', email: 'duena@andina.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

function wrap(node: ReactNode, path = '/') {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={[path]}>
                <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

const overview: BookingOverview = {
    settings: {
        enabled: true,
        page_title: null,
        intro: null,
        color: null,
        logo: null,
        cover: null,
        show_price: true,
        show_duration: true,
        require_phone: false,
        ask_notes: true,
        notes_label: null,
        policy: null,
        success_message: null,
        redirect_url: null,
        ask_email: false,
        require_email: false,
        consent_channels: [],
        whatsapp_templates: {},
        auto_no_show: false,
        reminder_hours: [24],
    },
    images: { logo: null, cover: null },
    images_supported: true,
    page_url: 'https://andina.co/p/pk_1/reservar',
    page_qr: '',
    preview_url: 'https://growth.imagina.cloud/p/pk_1/reservar',
    google_configured: false,
    calendars: { google: false, microsoft: false },
    can_manage: true,
    timezone: 'America/Bogota',
    services: [
        {
            id: 'bs_1',
            name: 'Valoración',
            slug: 'valoracion',
            description: null,
            duration_min: 30,
            buffer_min: 0,
            buffer_before_min: 0,
            price: '80000',
            location: 'onsite',
            location_detail: 'Calle 85 # 15-20',
            meeting_provider: null,
            color: '#0ea5e9',
            staff_ids: [],
            min_notice_hours: 0,
            max_days_ahead: 60,
            slot_interval_min: null,
            max_per_day: null,
            questions: [{ id: 'q1', label: '¿Primera vez?', type: 'select', required: true, options: ['Sí', 'No'] }],
            active: true,
        },
    ],
    staff: [{ id: 'sf_1', name: 'Laura Gómez', email: null, timezone: 'America/Bogota', color: '#10b981', user_id: null, active: true, calendar_connected: false, calendar_provider: null, calendar_email: null, teams: null }],
    availability: [1, 2, 3, 4, 5].map((weekday) => ({ staff_id: null, weekday, start: '09:00', end: '17:00', exceptions: [] })),
    hours: { own: true, differs: false, general: null },
};

// Martes 8 de diciembre, 10:00 a. m. en Bogotá.
const appointment: Appointment = {
    id: 'ap_1',
    status: 'booked',
    channel: 'page',
    starts_at: '2026-12-08T15:00:00Z',
    ends_at: '2026-12-08T15:30:00Z',
    service: { id: 'bs_1', name: 'Valoración', location: 'onsite', color: '#0ea5e9' },
    staff_id: null,
    contact: { id: 'ct_1', name: 'Andrea Ruiz', email: null, phone: '+573001234567' },
    lead_id: null,
    calendar_synced: false,
};

const detail: AppointmentDetail = {
    ...appointment,
    balance: null,
    notes: 'Trae los exámenes',
    answers: [{ label: '¿Primera vez?', value: 'Sí' }],
    created_at: '2026-12-01T15:00:00Z',
    location_detail: 'Calle 85 # 15-20',
    manage_url: 'https://andina.co/p/pk_1/cita/abc',
    meeting: null,
    meeting_issue: null,
};

function mockApi() {
    const post = vi.spyOn(api, 'post').mockResolvedValue({ ...appointment, status: 'confirmed' });
    vi.spyOn(api, 'get').mockImplementation((url: string) => {
        if (url.includes('/bookings/appointments/ap_1')) return Promise.resolve(detail);
        if (url.includes('/bookings/appointment-days')) return Promise.resolve({ days: { '2026-12-08': { busy: true, count: 1, holds: 0 } }, statuses: {}, data: [appointment], holds: [] });
        if (url.includes('/bookings/appointments')) return Promise.resolve({ data: [appointment] });
        // El miércoles 9 hay un espacio libre a las 11:30 a. m.
        if (url.includes('/bookings/slots')) return Promise.resolve({ data: [{ start: '2026-12-09T16:30:00Z', end: '2026-12-09T17:00:00Z', staff_id: null }] });
        if (url.includes('/bookings/metrics')) return Promise.resolve({ days: 30, upcoming: 12, booked: 40, completed: 31, no_show: 3, cancelled: 2, no_show_rate: 0.08, by_service: [], by_channel: [] });
        if (url.endsWith('/bookings')) return Promise.resolve(overview);
        return Promise.resolve({ data: [] });
    });
    return post;
}

beforeEach(async () => {
    // Lunes 7 de diciembre de 2026, 8:00 a. m. en Bogotá; solo se finge la fecha.
    vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-07T13:00:00Z') });
    window.localStorage.clear();
    await i18n.changeLanguage('es-CO');
});

afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('el calendario de la agenda (0.59.0)', () => {
    it('muestra la semana como rejilla por horas y la cita abre su panel con el detalle y las acciones', async () => {
        const user = userEvent.setup();
        const post = mockApi();
        render(wrap(<CalendarTab data={overview} bookFor={null} onBookClosed={() => undefined} />));

        const block = await screen.findByRole('button', { name: /Valoración · Andrea Ruiz · Pendiente/ });
        expect(screen.getByRole('region', { name: 'Agenda por horas' })).toBeInTheDocument();
        // Desde la medianoche: la rejilla abre en el horario, pero deja ver las citas tempranas.
        expect(block).toHaveStyle({ top: `${10 * 48 + 1}px` });

        await user.click(block);
        const panel = await screen.findByRole('dialog', { name: 'Valoración' });
        expect(within(panel).getByText('Andrea Ruiz')).toBeInTheDocument();
        expect(await within(panel).findByText('Trae los exámenes')).toBeInTheDocument();
        expect(within(panel).getByText('¿Primera vez?')).toBeInTheDocument();
        expect(within(panel).getByText('Página de reservas')).toBeInTheDocument();

        await user.click(within(panel).getByRole('button', { name: 'Confirmar' }));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/bookings/appointments/ap_1/confirm', {});
    });

    it('tocar una hora libre abre «Nueva cita» con el espacio de esa hora elegido', async () => {
        const user = userEvent.setup();
        mockApi();
        render(wrap(<CalendarTab data={overview} bookFor={null} onBookClosed={() => undefined} />));
        await screen.findByRole('button', { name: /Valoración · Andrea Ruiz/ });

        // Las horas que ya pasaron no se pueden tocar.
        expect(screen.queryByRole('button', { name: /Nueva cita el lunes.*7 de diciembre a las 07:00/ })).toBeNull();
        await user.click(screen.getByRole('button', { name: /Nueva cita el miércoles.*9 de diciembre a las 11:00/ }));
        const dialog = await screen.findByRole('dialog', { name: 'Nueva cita' });
        const slot = await within(dialog).findByRole('button', { name: /11:30/ });
        expect(slot).toHaveAttribute('aria-pressed', 'true');
        expect(within(dialog).queryByText(/no hay un espacio libre/)).toBeNull();
    });

    it('si a esa hora no hay espacio libre lo dice y deja elegir otra', async () => {
        const user = userEvent.setup();
        mockApi();
        render(wrap(<CalendarTab data={overview} bookFor={null} onBookClosed={() => undefined} />));
        await screen.findByRole('button', { name: /Valoración · Andrea Ruiz/ });

        await user.click(screen.getByRole('button', { name: /Nueva cita el miércoles.*9 de diciembre a las 15:00/ }));
        const dialog = await screen.findByRole('dialog', { name: 'Nueva cita' });
        expect(await within(dialog).findByText(/no hay un espacio libre para este servicio/)).toBeInTheDocument();
        expect(within(dialog).getByRole('button', { name: /11:30/ })).toHaveAttribute('aria-pressed', 'false');
    });

    it('cambia a la vista del mes y a las próximas, y filtra por estado', async () => {
        const user = userEvent.setup();
        mockApi();
        render(wrap(<CalendarTab data={overview} bookFor={null} onBookClosed={() => undefined} />));
        await screen.findByRole('button', { name: /Valoración · Andrea Ruiz/ });

        await user.click(screen.getByRole('radio', { name: 'Mes' }));
        expect(screen.getByRole('heading', { name: /diciembre de 2026/ })).toBeInTheDocument();
        expect(await screen.findByRole('button', { name: /Andrea Ruiz/ })).toBeInTheDocument();
        expect(window.localStorage.getItem('igr:agenda:view')).toBe('month');

        await user.click(screen.getByRole('radio', { name: 'Próximas' }));
        expect(await screen.findByRole('heading', { name: 'Próximas citas' })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: /Andrea Ruiz/ })).toBeInTheDocument();

        // Sin «Pendientes» la cita deja de verse.
        const status = screen.getAllByRole('group', { name: 'Estado' })[0] as HTMLElement;
        await user.click(within(status).getByRole('checkbox', { name: /Pendientes/ }));
        expect(screen.queryByRole('button', { name: /Andrea Ruiz/ })).toBeNull();
    });

    it('con ?cita= abre esa cita al entrar', async () => {
        mockApi();
        render(wrap(<CalendarTab data={overview} bookFor={null} onBookClosed={() => undefined} />, '/?fecha=2026-12-08&cita=ap_1'));
        expect(await screen.findByRole('dialog', { name: 'Valoración' })).toBeInTheDocument();
    });
});

describe('la pantalla de la agenda', () => {
    it('no repite las cifras en tarjetas grandes: van en un resumen discreto junto al calendario', async () => {
        mockApi();
        render(wrap(<AgendaPage />));
        const summary = await screen.findByRole('group', { name: 'Resumen de la agenda' });
        expect(await within(summary).findByText('12')).toBeInTheDocument();
        expect(within(summary).getByText('8 %')).toBeInTheDocument();
        expect(screen.getByRole('tab', { name: 'Calendario' })).toHaveAttribute('aria-selected', 'true');
    });

    it('sin servicios, la página de reservas no enseña un enlace que no abre y lleva a crear el primero (0.81.0)', async () => {
        const user = userEvent.setup();
        mockApi();
        const get = vi.mocked(api.get).getMockImplementation() as (url: string) => Promise<unknown>;
        vi.mocked(api.get).mockImplementation((url: string) => 
            url.endsWith('/bookings') ? Promise.resolve({ ...overview, services: [] }) : url.endsWith('/notices/setup') ? Promise.reject(new Error('sin avisos')) : get(url),
        );
        render(wrap(<AgendaPage />, '/?pestana=pagina'));
        expect(await screen.findByText(/aparece aquí con su enlace cuando crees el primer servicio/)).toBeInTheDocument();
        expect(screen.queryByRole('link', { name: 'Ver página de reservas' })).toBeNull();
        expect(screen.queryByDisplayValue(overview.page_url)).toBeNull();
        expect(document.querySelector('iframe')).toBeNull();
        const buttons = screen.getAllByRole('button', { name: 'Crear un servicio' });
        await user.click(buttons[buttons.length - 1] as HTMLElement);
        expect(screen.getByRole('tab', { name: 'Servicios' })).toHaveAttribute('aria-selected', 'true');
    });

    it('en «Servicios» cada servicio muestra duración, precio, lugar y preguntas, y abre su editor', async () => {
        const user = userEvent.setup();
        mockApi();
        render(wrap(<ServicesTab data={overview} />));
        expect(screen.getByText('30 min')).toBeInTheDocument();
        expect(screen.getByText('1 pregunta')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Valoración' }));
        const editor = await screen.findByRole('dialog', { name: 'Editar servicio' });
        expect(within(editor).getByRole('radio', { name: 'Presencial' })).toHaveAttribute('aria-checked', 'true');
        expect(within(editor).getByLabelText('Dirección')).toHaveValue('Calle 85 # 15-20');
        expect(within(editor).getByDisplayValue('¿Primera vez?')).toBeInTheDocument();
    });

    it('en «Personas y horarios» el negocio muestra su semana con su resumen y una persona usa la del negocio', async () => {
        const user = userEvent.setup();
        mockApi();
        render(wrap(<StaffTab data={overview} />));
        expect(screen.getByText('Lun – vie · 09:00 – 17:00')).toBeInTheDocument();
        expect(screen.getByRole('switch', { name: 'Lunes' })).toHaveAttribute('aria-checked', 'true');
        expect(screen.getByRole('switch', { name: 'Sábado' })).toHaveAttribute('aria-checked', 'false');

        await user.click(screen.getByRole('button', { name: /Laura Gómez/ }));
        expect(screen.getByRole('radio', { name: 'El del negocio' })).toHaveAttribute('aria-checked', 'true');
        await user.click(screen.getByRole('radio', { name: 'Uno propio' }));
        expect(screen.getByRole('switch', { name: 'Lunes' })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Guardar cambios' })).toBeEnabled();
    });
});

describe('Meet y Teams en la agenda (0.60.0)', () => {
    function defined<T>(value: T | null | undefined): T {
        if (value === null || value === undefined) throw new Error('Falta un dato de prueba');
        return value;
    }
    const laura = defined(overview.staff[0]);
    const online = { ...defined(overview.services[0]), location: 'online' as const, location_detail: null, meeting_provider: null };
    const both = { ...overview, calendars: { google: true, microsoft: true } };

    it('un servicio en línea elige Google Meet, avisa quién no tiene el calendario y lo guarda', async () => {
        const user = userEvent.setup();
        mockApi();
        const patch = vi.spyOn(api, 'patch').mockResolvedValue({});
        render(wrap(<ServicesTab data={{ ...both, services: [online] }} />));
        await user.click(screen.getByRole('button', { name: 'Valoración' }));
        const editor = await screen.findByRole('dialog', { name: 'Editar servicio' });

        expect(within(editor).getByRole('button', { name: 'Enlace fijo' })).toHaveAttribute('aria-pressed', 'true');
        await user.click(within(editor).getByRole('button', { name: 'Google Meet' }));
        expect(within(editor).getByText('Sin Google Calendar conectado: Laura Gómez. Sus citas irán sin enlace.')).toBeInTheDocument();
        expect(within(editor).getByLabelText('Enlace de respaldo (opcional)')).toBeInTheDocument();

        await user.click(within(editor).getByRole('button', { name: 'Guardar cambios' }));
        expect(patch).toHaveBeenCalledWith('/api/w/ws_1/bookings/services/bs_1', expect.objectContaining({ location: 'online', meeting_provider: 'google_meet' }));
    });

    it('sin calendarios configurados no ofrece Meet ni Teams; un servicio presencial no guarda la reunión', async () => {
        const user = userEvent.setup();
        mockApi();
        const patch = vi.spyOn(api, 'patch').mockResolvedValue({});
        render(wrap(<ServicesTab data={{ ...overview, services: [{ ...online, meeting_provider: 'teams' }] }} />));
        await user.click(screen.getByRole('button', { name: 'Valoración' }));
        const editor = await screen.findByRole('dialog', { name: 'Editar servicio' });
        // La que ya tenía se sigue viendo para poder quitarla; la otra no se ofrece.
        expect(within(editor).getByRole('button', { name: 'Microsoft Teams' })).toHaveAttribute('aria-pressed', 'true');
        expect(within(editor).queryByRole('button', { name: 'Google Meet' })).toBeNull();

        await user.click(within(editor).getByRole('radio', { name: 'Presencial' }));
        expect(within(editor).queryByRole('button', { name: 'Microsoft Teams' })).toBeNull();
        await user.click(within(editor).getByRole('button', { name: 'Guardar cambios' }));
        expect(patch).toHaveBeenCalledWith('/api/w/ws_1/bookings/services/bs_1', expect.objectContaining({ location: 'onsite', meeting_provider: null }));
    });

    it('una persona conecta Microsoft y otra muestra su Outlook sin Teams', async () => {
        const user = userEvent.setup();
        mockApi();
        const post = vi.spyOn(api, 'post').mockResolvedValue({ url: 'https://login.microsoftonline.com/common/oauth2/v2.0/authorize?x=1' });
        const assign = vi.fn();
        vi.stubGlobal('location', { href: window.location.href, origin: window.location.origin, pathname: window.location.pathname, search: window.location.search, hash: window.location.hash, assign });
        const ana = { ...laura, id: 'sf_2', name: 'Ana Ríos', calendar_connected: true, calendar_provider: 'microsoft' as const, calendar_email: 'a***@outlook.com', teams: false };
        render(wrap(<StaffTab data={{ ...both, staff: [laura, ana] }} />));

        await user.click(screen.getByRole('button', { name: /Laura Gómez/ }));
        await user.click(screen.getByRole('button', { name: 'Conectar calendario' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Outlook (Microsoft 365)' }));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/bookings/staff/sf_1/calendar/microsoft', {});
        expect(assign).toHaveBeenCalledWith('https://login.microsoftonline.com/common/oauth2/v2.0/authorize?x=1');

        await user.click(screen.getByRole('button', { name: /Ana Ríos/ }));
        expect(screen.getByText('Outlook')).toHaveAttribute('title', 'a***@outlook.com');
        expect(screen.getByText('Sin Teams')).toBeInTheDocument();
    });

    it('un calendario que dejó de aceptar el acceso se ve y se vuelve a conectar; con uno conectado se puede cambiar (0.77.0)', async () => {
        const user = userEvent.setup();
        mockApi();
        const post = vi.spyOn(api, 'post').mockResolvedValue({ url: 'https://accounts.google.com/o/oauth2/v2/auth?x=1' });
        const assign = vi.fn();
        vi.stubGlobal('location', { href: window.location.href, origin: window.location.origin, pathname: window.location.pathname, search: window.location.search, hash: window.location.hash, assign });
        const beto = { ...laura, id: 'sf_3', name: 'Beto Díaz', calendar_connected: true, calendar_provider: 'google' as const, calendar_status: 'reconnect' as const, calendar_email: 'b***@gmail.com' };
        const ana = { ...beto, id: 'sf_2', name: 'Ana Ríos', calendar_status: 'ok' as const };
        render(wrap(<StaffTab data={{ ...both, staff: [ana, beto] }} />));

        await user.click(screen.getByRole('button', { name: /Beto Díaz/ }));
        expect(screen.getAllByRole('img', { name: 'Hay que volver a conectar su calendario' })).toHaveLength(1);
        expect(screen.getByText('Hay que volver a conectar Google Calendar')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Volver a conectar' }));
        expect(post).toHaveBeenLastCalledWith('/api/w/ws_1/bookings/staff/sf_3/calendar/google', {});
        expect(assign).toHaveBeenCalledWith('https://accounts.google.com/o/oauth2/v2/auth?x=1');

        await user.click(screen.getByRole('button', { name: /Ana Ríos/ }));
        expect(screen.queryByText('Hay que volver a conectar Google Calendar')).toBeNull();
        await user.click(screen.getByRole('button', { name: 'Más acciones de Ana Ríos' }));
        expect(await screen.findByRole('menuitem', { name: 'Volver a conectar' })).toBeInTheDocument();
        await user.click(screen.getByRole('menuitem', { name: 'Cambiar de calendario' }));
        const dialog = await screen.findByRole('dialog', { name: 'Cambiar el calendario de Ana Ríos' });
        expect(within(dialog).getByText(/se quitan del anterior/)).toBeInTheDocument();
        expect(within(dialog).getByText(/El enlace de Meet o Teams que ya tienen tus clientes no cambia/)).toBeInTheDocument();
        expect(within(dialog).getByRole('button', { name: 'Otra cuenta de Google Calendar' })).toBeInTheDocument();
        await user.click(within(dialog).getByRole('button', { name: 'Outlook (Microsoft 365)' }));
        expect(post).toHaveBeenLastCalledWith('/api/w/ws_1/bookings/staff/sf_2/calendar/microsoft', {});
    });

    it('si un calendario lleva rato sin responder, el calendario y la persona lo dicen (0.84.0)', async () => {
        mockApi();
        const beto = { ...laura, id: 'sf_3', name: 'Beto Díaz', calendar_connected: true, calendar_provider: 'google' as const, calendar_status: 'ok' as const, busy_problem: 'down' as const };
        const { unmount } = render(wrap(<CalendarTab data={{ ...both, staff: [laura, beto] }} bookFor={null} onBookClosed={() => undefined} />));
        expect(await screen.findByText('El calendario de Beto Díaz no responde')).toBeInTheDocument();
        unmount();
        render(wrap(<StaffTab data={{ ...both, staff: [beto] }} />));
        await userEvent.setup().click(screen.getByRole('button', { name: /Beto Díaz/ }));
        expect(screen.getByText('Google Calendar no responde')).toBeInTheDocument();
        // No hay nada que volver a conectar: se reintenta solo.
        expect(screen.queryByRole('button', { name: 'Volver a conectar' })).toBeNull();
    });

    it('la cita muestra «Unirse» con el enlace de Teams', async () => {
        mockApi();
        const teams = { ...detail, service: { ...defined(appointment.service), location: 'online' as const }, location_detail: 'https://teams.microsoft.com/l/meetup-join/abc', meeting: { url: 'https://teams.microsoft.com/l/meetup-join/abc', provider: 'teams' as const } };
        vi.spyOn(api, 'get').mockImplementation((url: string) => {
            if (url.includes('/bookings/appointments/ap_1')) return Promise.resolve(teams);
            if (url.includes('/bookings/appointments')) return Promise.resolve({ data: [{ ...appointment, service: teams.service }] });
            return Promise.resolve({ data: [] });
        });
        render(wrap(<CalendarTab data={overview} bookFor={null} onBookClosed={() => undefined} />, '/?cita=ap_1'));
        const panel = await screen.findByRole('dialog', { name: 'Valoración' });
        const join = await within(panel).findByRole('link', { name: 'Unirse' });
        expect(join).toHaveAttribute('href', 'https://teams.microsoft.com/l/meetup-join/abc');
        expect(join).toHaveAttribute('rel', 'noopener noreferrer');
        expect(within(panel).getByText('Microsoft Teams')).toBeInTheDocument();
    });

    it('si la cita no tiene su reunión, dice por qué', async () => {
        mockApi();
        const missing = { ...detail, service: { ...defined(appointment.service), location: 'online' as const }, location_detail: null, meeting: null, meeting_issue: 'other_calendar' as const };
        vi.spyOn(api, 'get').mockImplementation((url: string) => {
            if (url.includes('/bookings/appointments/ap_1')) return Promise.resolve(missing);
            if (url.includes('/bookings/appointments')) return Promise.resolve({ data: [{ ...appointment, service: missing.service }] });
            return Promise.resolve({ data: [] });
        });
        render(wrap(<CalendarTab data={overview} bookFor={null} onBookClosed={() => undefined} />, '/?cita=ap_1'));
        const panel = await screen.findByRole('dialog', { name: 'Valoración' });
        expect(await within(panel).findByText(/Sin enlace: quien atiende conectó otro calendario/)).toBeInTheDocument();
        expect(within(panel).queryByRole('link', { name: 'Unirse' })).toBeNull();
    });
});

describe('lo que el equipo puede hacer con una cita (0.78.0)', () => {
    const laura = overview.staff[0] as BookingOverview['staff'][number];
    const carlos = { ...laura, id: 'sf_2', name: 'Carlos Pérez' };

    it('una hora que el cliente ya no puede tomar sale con el motivo, y «Otra hora» agenda la que se escriba', async () => {
        const user = userEvent.setup();
        const post = mockApi();
        const get = vi.mocked(api.get).getMockImplementation() as typeof api.get;
        vi.mocked(api.get).mockImplementation((url: string) =>
            url.includes('/bookings/slots')
                ? Promise.resolve({ data: [{ start: '2026-12-07T14:00:00Z', end: '2026-12-07T14:30:00Z', staff_id: null, skips: ['notice'] }] })
                : url.includes('/contacts/ct_1')
                  ? Promise.resolve({ id: 'ct_1', name: 'Andrea Ruiz', email: null, phone: '+573001234567' })
                  : get(url),
        );
        render(wrap(<BookDialog data={overview} tz="America/Bogota" today="2026-12-07" initialContactId="ct_1" onClose={() => undefined} />));

        await user.click(await screen.findByRole('button', { name: /9:00/ }));
        expect(screen.getByText(/tus clientes ya no la pueden reservar, pero tú sí/)).toBeInTheDocument();

        await user.click(screen.getByRole('button', { name: 'Otra hora' }));
        const submit = screen.getByRole('button', { name: 'Agendar cita' });
        expect(submit).toBeDisabled();
        fireEvent.change(screen.getByLabelText('Día'), { target: { value: '2026-12-13' } });
        fireEvent.change(screen.getByLabelText('Hora'), { target: { value: '18:20' } });
        await user.click(submit);
        // Domingo 13 a las 6:20 p. m. en Bogotá.
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/bookings/appointments', expect.objectContaining({ contact_id: 'ct_1', start: '2026-12-13T23:20:00Z', other_time: true }));
    });

    it('en la cita se cambia quién atiende', async () => {
        const user = userEvent.setup();
        const post = mockApi();
        render(wrap(<AppointmentPanel appointment={{ ...appointment, staff_id: 'sf_1' }} data={{ ...overview, staff: [laura, carlos] }} tz="America/Bogota" today="2026-12-07" color="#0ea5e9" onClose={() => undefined} />));
        const panel = await screen.findByRole('dialog', { name: 'Valoración' });
        await user.click(await within(panel).findByRole('button', { name: 'Cambiar' }));
        await user.selectOptions(within(panel).getByLabelText('Quién atiende'), 'sf_2');
        await user.click(within(panel).getByRole('button', { name: 'Cambiar quién atiende' }));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/bookings/appointments/ap_1/staff', { staff_id: 'sf_2' });
    });

    it('al quitar a alguien pregunta quién recibe sus citas y dice las que no se pudieron pasar', async () => {
        const user = userEvent.setup();
        mockApi();
        const del = vi.spyOn(api, 'delete').mockResolvedValue({ moved: 2, left: [{ ...appointment, reason: 'busy' }] });
        render(wrap(<StaffTab data={{ ...overview, staff: [{ ...laura, upcoming: 3 }, carlos] }} />));
        await user.click(screen.getByRole('button', { name: /Laura Gómez/ }));
        await user.click(screen.getByRole('button', { name: 'Más acciones de Laura Gómez' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Quitar persona' }));

        const ask = await screen.findByRole('alertdialog');
        expect(within(ask).getByText(/Tiene 3 citas por atender/)).toBeInTheDocument();
        expect(within(ask).getByRole('button', { name: 'Quitar persona' })).toBeDisabled();
        await user.selectOptions(within(ask).getByLabelText('¿Quién recibe sus citas?'), 'sf_2');
        await user.click(within(ask).getByRole('button', { name: 'Quitar persona' }));
        expect(del).toHaveBeenCalledWith('/api/w/ws_1/bookings/staff/sf_1?move_to=sf_2');

        const left = await screen.findByRole('dialog', { name: '1 cita no se pudo pasar' });
        expect(within(left).getByText('Carlos Pérez ya tiene algo a esa hora.')).toBeInTheDocument();
        expect(within(left).getByText(/Andrea Ruiz/)).toBeInTheDocument();
    });
});
