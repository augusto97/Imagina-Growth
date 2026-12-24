import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import i18n from '@/lib/i18n';
import { api } from '@/lib/api';
import { CalendarTab } from './CalendarTab';
import { StaffTab } from './StaffTab';
import type { Appointment, AppointmentDetail, BookingOverview } from './types';

const workspace = { id: 'ws_1', name: 'Clínica Andina', role: 'admin', timezone: 'America/Bogota', currency: 'COP', site_type: 'services', plan: { modules: [] }, abilities: [] } as unknown as Workspace;
const me = { user: { id: 'us_1', name: 'Laura', email: 'laura@andina.co', two_factor_enabled: true, is_platform_admin: false }, workspaces: [workspace] } as unknown as Me;

const overview = {
    settings: { calendar_event: 'invite' },
    images: { logo: null, cover: null },
    calendars: { google: true, microsoft: false },
    can_manage: true,
    timezone: 'America/Bogota',
    services: [],
    staff: [{ id: 'sf_1', name: 'Laura Gómez', email: null, timezone: 'America/Bogota', color: null, user_id: null, active: true, calendar_connected: true, calendar_provider: 'google', calendar_email: null, teams: null }],
    availability: [],
    hours: { own: false, differs: false, general: null },
} as unknown as BookingOverview;

// Enero: fuera del mes que se está viendo, así que solo llega por su enlace o por el aviso de arriba.
const appointment: Appointment = {
    id: 'ap_1',
    status: 'confirmed',
    channel: 'page',
    starts_at: '2027-01-12T15:00:00Z',
    ends_at: '2027-01-12T15:30:00Z',
    service: { id: 'bs_1', name: 'Valoración', location: 'onsite', color: null },
    staff_id: 'sf_1',
    contact: { id: 'ct_1', name: 'Andrea Ruiz', email: null, phone: null },
    lead_id: null,
    calendar_synced: true,
    calendar_change: { kind: 'moved', start: '2027-01-13T20:00:00Z', end: '2027-01-13T20:30:00Z', at: '2026-12-07T12:00:00Z', new_link: false },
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

function mockApi(a: Appointment) {
    const detail: AppointmentDetail = { ...a, balance: null, notes: null, answers: [], created_at: '2026-12-01T15:00:00Z', location_detail: null, manage_url: null, meeting: null, meeting_issue: null };
    vi.spyOn(api, 'get').mockImplementation((url: string) => {
        if (url.includes('/bookings/calendar-changes')) return Promise.resolve({ data: a.calendar_change ? [a] : [] });
        if (url.includes('/bookings/appointments/ap_1')) return Promise.resolve(detail);
        return Promise.resolve({ data: [], by_service: [], by_channel: [] });
    });
    return vi.spyOn(api, 'post').mockResolvedValue({ ...a, calendar_change: null });
}

const calendar = <CalendarTab data={overview} bookFor={null} onBookClosed={() => undefined} />;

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

describe('la cita que movieron o borraron en el calendario (0.80.0)', () => {
    it('avisa arriba de la agenda, pregunta en la cita y al aceptar la mueve a esa hora', async () => {
        const user = userEvent.setup();
        const post = mockApi(appointment);
        render(wrap(calendar));
        expect(await screen.findByText('1 cita cambió en el calendario')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: /Andrea Ruiz · del mar.*12.*ene.*10:00.* al mié.*13.*ene.*(15:00|0?3:00)/ }));

        const panel = await screen.findByRole('dialog', { name: 'Valoración' });
        expect(within(panel).getByText(/¿Aviso al cliente y la muevo\?/)).toBeInTheDocument();
        expect(post).not.toHaveBeenCalled();
        await user.click(within(panel).getByRole('button', { name: 'Moverla y avisar' }));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/bookings/appointments/ap_1/reschedule', { start: '2027-01-13T20:00:00Z', other_time: true });
    });

    it('la cita dice en qué calendario quedó copiada: Google Calendar u Outlook, según quien atiende (0.84.0)', async () => {
        const outlook = { ...overview, staff: overview.staff.map((s) => ({ ...s, calendar_provider: 'microsoft' as const })) };
        mockApi({ ...appointment, calendar_change: null });
        const { unmount } = render(wrap(calendar, '/?cita=ap_1'));
        expect(within(await screen.findByRole('dialog', { name: 'Valoración' })).getByText('Copiada a Google Calendar')).toBeInTheDocument();
        unmount();
        render(wrap(<CalendarTab data={outlook} bookFor={null} onBookClosed={() => undefined} />, '/?cita=ap_1'));
        const panel = await screen.findByRole('dialog', { name: 'Valoración' });
        expect(within(panel).getByText('Copiada a Outlook')).toBeInTheDocument();
        expect(within(panel).queryByText(/Google/)).toBeNull();
    });

    it('la que borraron se puede dejar como estaba, sin escribirle al cliente', async () => {
        const user = userEvent.setup();
        const post = mockApi({ ...appointment, calendar_change: { kind: 'deleted', start: null, end: null, at: '2026-12-07T12:00:00Z', new_link: true } });
        // El enlace del evento del calendario trae la cita sin su fecha: se abre igual.
        render(wrap(calendar, '/?cita=ap_1'));
        const panel = await screen.findByRole('dialog', { name: 'Valoración' });
        expect(within(panel).getByText('Borraron esta cita del calendario')).toBeInTheDocument();
        expect(within(panel).getByText(/con otro enlace de reunión/)).toBeInTheDocument();
        expect(within(panel).queryByRole('button', { name: 'Moverla y avisar' })).toBeNull();
        await user.click(within(panel).getByRole('button', { name: 'Dejarla como está' }));
        expect(post).toHaveBeenCalledExactlyOnceWith('/api/w/ws_1/bookings/appointments/ap_1/calendar-keep', {});
    });

    it('cancelarla pide confirmar antes', async () => {
        const user = userEvent.setup();
        const post = mockApi({ ...appointment, calendar_change: { kind: 'deleted', start: null, end: null, at: '2026-12-07T12:00:00Z', new_link: false } });
        render(wrap(calendar, '/?cita=ap_1'));
        await user.click(await screen.findByRole('button', { name: 'Cancelarla y avisar' }));
        expect(post).not.toHaveBeenCalled();
        const confirm = await screen.findByRole('alertdialog');
        await user.click(within(confirm).getByRole('button', { name: 'Cancelar cita' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/bookings/appointments/ap_1/cancel', {}));
    });

    it('si la hora del calendario ya pasó no ofrece moverla', async () => {
        mockApi({ ...appointment, calendar_change: { kind: 'moved', start: '2026-12-05T20:00:00Z', end: '2026-12-05T20:30:00Z', at: '2026-12-07T12:00:00Z', new_link: false } });
        render(wrap(calendar, '/?cita=ap_1'));
        expect(await screen.findByText(/una hora que ya pasó/)).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Moverla y avisar' })).toBeNull();
        expect(screen.getByRole('button', { name: 'Dejarla como está' })).toBeInTheDocument();
    });
});

describe('lo que dice la cita en el calendario (0.80.0)', () => {
    it('de fábrica dice con quién es e invita, y se puede dejar solo el servicio', async () => {
        const user = userEvent.setup();
        mockApi(appointment);
        const put = vi.spyOn(api, 'put').mockResolvedValue({ settings: {}, images: {} });
        render(wrap(<StaffTab data={overview} />));
        const select = screen.getByLabelText<HTMLSelectElement>('Las citas en tu calendario');
        expect(select.value).toBe('invite');
        expect(screen.getByText(/Los invita a los dos por correo/)).toBeTruthy();
        await user.selectOptions(select, 'Solo el servicio');
        expect(put).toHaveBeenCalledWith('/api/w/ws_1/bookings/settings', { calendar_event: 'service' });
    });

    it('sin calendarios conectados no se ofrece', () => {
        mockApi(appointment);
        render(wrap(<StaffTab data={{ ...overview, staff: [] }} />));
        expect(screen.queryByLabelText('Las citas en tu calendario')).toBeNull();
    });
});
