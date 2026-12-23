import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { CalendarTab } from './CalendarTab';
import { MiniCalendar } from './CalendarSidebar';
import { SlotPicker } from './SlotPicker';
import type { Appointment, BookingOverview } from './types';

/*
 * Lo que se lee en la agenda (0.84.0): las horas completas, dos citas a la misma hora con su nombre, la fecha sin cortar en el
 * celular, los días con un nombre que empieza por lo que se ve y «Ver» al agendar para un día que no está a la vista.
 */

const workspace = { id: 'ws_1', name: 'Clínica Andina', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, role: 'owner', abilities: ['useLeads', 'editContacts', 'manageServices'] } as unknown as Workspace;
const me = { user: { id: 'usr_1' }, workspaces: [workspace] } as never;

const overview = {
    can_manage: true,
    timezone: 'America/Bogota',
    calendars: { google: false, microsoft: false },
    services: [{ id: 'bs_1', name: 'Valoración', color: null, staff_ids: [], active: true, duration_min: 60, price: null }],
    staff: [],
    availability: [1, 2, 3, 4, 5].map((weekday) => ({ staff_id: null, weekday, start: '09:00', end: '17:00', exceptions: [] })),
} as unknown as BookingOverview;

/** Una cita del martes 8 de diciembre a esa hora de Bogotá. */
const at = (n: number, hour: number, name: string, over: Partial<Appointment> = {}): Appointment => ({
    id: `ap_${n}`,
    status: 'completed',
    channel: 'page',
    starts_at: `2026-12-08T${String(hour + 5).padStart(2, '0')}:00:00Z`,
    ends_at: `2026-12-08T${String(hour + 6).padStart(2, '0')}:00:00Z`,
    service: { id: 'bs_1', name: 'Valoración', location: 'onsite', color: null },
    staff_id: null,
    contact: { id: `ct_${n}`, name, email: null, phone: null },
    lead_id: null,
    calendar_synced: false,
    ...over,
});

const NO_COUNTS = { held: 0, unplaced: 0, refund_due: 0, balance: 0 };
const three = [at(1, 9, 'Andrea Ruiz'), at(2, 9, 'Marcela Ospina'), at(3, 14, 'Julián Prada')];

function fakeApi(list: Appointment[] = three) {
    vi.spyOn(api, 'get').mockImplementation((url: string) => {
        if (url.includes('/bookings/appointment-days')) return Promise.resolve({ days: { '2026-12-08': { busy: true, count: 3, holds: 0 } }, statuses: {}, data: list, holds: [], counts: NO_COUNTS });
        if (url.includes('/bookings/appointments?')) return Promise.resolve({ data: list, holds: [], more: false, statuses: {}, counts: NO_COUNTS });
        if (url.includes('/bookings/appointments/')) return Promise.resolve({ ...at(9, 10, 'Andrea Ruiz'), starts_at: '2026-12-09T15:00:00Z', ends_at: '2026-12-09T16:00:00Z', answers: [], notes: null });
        if (url.includes('/bookings/slots')) return Promise.resolve({ data: [{ start: url.includes('2027-01-11') ? '2027-01-14T15:00:00Z' : '2026-12-09T15:00:00Z', end: '2026-12-09T16:00:00Z', staff_id: null }] });
        if (url.includes('/contacts/ct_1')) return Promise.resolve({ id: 'ct_1', name: 'Andrea Ruiz', email: null, phone: null });
        return Promise.resolve({ data: [] });
    });
}

function tree(node: React.ReactNode, path = '/') {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={[path]}>
                <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

const show = (bookFor: string | null = null, path = '/') => render(tree(<CalendarTab data={overview} bookFor={bookFor} onBookClosed={() => undefined} />, path));

/** Una pantalla de celular: solo responde a la consulta de ancho del celular. */
function onPhone() {
    vi.stubGlobal('matchMedia', (query: string) => ({ matches: query.includes('767'), media: query, addEventListener: () => undefined, removeEventListener: () => undefined }));
}

beforeEach(async () => {
    // Lunes 7 de diciembre de 2026, 8:00 a. m. en Bogotá.
    vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-07T13:00:00Z') });
    window.localStorage.clear();
    useToasts.setState({ toasts: [] });
    await i18n.changeLanguage('es-CO');
});

afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('la rejilla por horas', () => {
    it('la columna de las horas alcanza para «12 p. m.»', async () => {
        fakeApi();
        show();
        await screen.findByRole('button', { name: /Julián Prada/ });
        const grid = within(screen.getByRole('region', { name: 'Agenda por horas' })).getByText(/^12\s?p/).parentElement?.parentElement;
        expect(grid?.style.gridTemplateColumns).toMatch(/^4rem /);
    });

    it('dos citas a la misma hora muestran el nombre, sin íconos delante; una sola conserva su visto bueno', async () => {
        fakeApi();
        show();
        const pair = [await screen.findByRole('button', { name: /Andrea Ruiz/ }), screen.getByRole('button', { name: /Marcela Ospina/ })];
        for (const block of pair) expect(block.querySelector('svg')).toBeNull();
        expect(within(pair[0] as HTMLElement).getByText('Andrea Ruiz')).toHaveClass('igr:line-clamp-2');
        // Lo que no cabe se lee al pasar el puntero.
        expect(pair[0]).toHaveAttribute('title', expect.stringMatching(/Valoración · Andrea Ruiz · Asistió · 9:00/) as unknown);
        expect(screen.getByRole('button', { name: /Julián Prada/ }).querySelector('svg')).not.toBeNull();
    });
});

describe('la barra del calendario en el celular', () => {
    it('la fecha va con sus flechas y «Hoy» solo sale cuando se está en otro día', async () => {
        onPhone();
        const user = userEvent.setup();
        fakeApi();
        show();
        const title = await screen.findByRole('heading', { name: 'lun, 7 de dic' });
        expect(within(title.parentElement as HTMLElement).getByRole('button', { name: 'Siguiente' })).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Hoy' })).toBeNull();
        await user.click(screen.getByRole('button', { name: 'Siguiente' }));
        expect(screen.getByRole('heading', { name: 'mar, 8 de dic' })).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Hoy' }));
        expect(screen.getByRole('heading', { name: 'lun, 7 de dic' })).toBeInTheDocument();
    });
});

describe('los días dicen lo mismo que muestran', () => {
    it('en la semana, la tira del celular, el mes y las horas libres el nombre empieza por lo que se ve', async () => {
        const user = userEvent.setup();
        fakeApi();
        const { unmount } = show();
        expect(await screen.findByRole('button', { name: 'mar 8 de diciembre: 3 citas' })).toHaveTextContent('mar8');
        await user.click(screen.getByRole('radio', { name: 'Mes' }));
        expect(await screen.findByRole('button', { name: '8 de diciembre, martes: 3 citas' })).toHaveTextContent('8');
        unmount();

        render(tree(<MiniCalendar date="2026-12-07" today="2026-12-07" busy={new Set()} onPick={() => undefined} />));
        expect(screen.getByRole('button', { name: '9 de diciembre, miércoles' })).toHaveTextContent('9');
        cleanup();

        render(tree(<SlotPicker ws="ws_1" serviceId="bs_1" staffId="" tz="America/Bogota" value="" onChange={() => undefined} today="2027-01-11" />));
        expect(await screen.findByRole('button', { name: 'jue 14 de enero: 1 turno libre' })).toHaveTextContent('jue14');
        cleanup();

        onPhone();
        window.localStorage.setItem('igr:agenda:view', 'day');
        show();
        expect(await screen.findByRole('button', { name: 'mar 8 de diciembre' })).toHaveTextContent('mar8');
    });
});

describe('agendar para otro día', () => {
    it('el aviso dice cuándo quedó y «Ver» lleva a ese día con la cita abierta', async () => {
        const user = userEvent.setup();
        fakeApi();
        window.localStorage.setItem('igr:agenda:view', 'day');
        const booked = { ...at(9, 10, 'Andrea Ruiz', { status: 'booked' }), starts_at: '2026-12-09T15:00:00Z', ends_at: '2026-12-09T16:00:00Z' };
        vi.spyOn(api, 'post').mockResolvedValue(booked);
        show('ct_1');
        const dialog = await screen.findByRole('dialog', { name: 'Nueva cita' });
        await user.click(await within(dialog).findByRole('button', { name: /10:00/ }));
        await waitFor(() => expect(within(dialog).getByRole('button', { name: 'Agendar cita' })).toBeEnabled());
        await user.click(within(dialog).getByRole('button', { name: 'Agendar cita' }));

        await waitFor(() => expect(useToasts.getState().toasts).toHaveLength(1));
        const toast = useToasts.getState().toasts[0];
        expect(toast?.description).toMatch(/miércoles, 9 de diciembre.*10:00/);
        expect(toast?.action?.label).toBe('Ver');
        act(() => toast?.action?.onClick());
        expect(await screen.findByRole('heading', { name: 'miércoles, 9 de diciembre' })).toBeInTheDocument();
        expect(await screen.findByRole('dialog', { name: 'Valoración' })).toBeInTheDocument();
    });

    it('si la cita queda a la vista, el aviso es el de siempre', async () => {
        const user = userEvent.setup();
        fakeApi();
        vi.spyOn(api, 'post').mockResolvedValue({ ...at(9, 10, 'Andrea Ruiz', { status: 'booked' }), starts_at: '2026-12-09T15:00:00Z', ends_at: '2026-12-09T16:00:00Z' });
        show('ct_1');
        const dialog = await screen.findByRole('dialog', { name: 'Nueva cita' });
        await user.click(await within(dialog).findByRole('button', { name: /10:00/ }));
        await waitFor(() => expect(within(dialog).getByRole('button', { name: 'Agendar cita' })).toBeEnabled());
        await user.click(within(dialog).getByRole('button', { name: 'Agendar cita' }));
        await waitFor(() => expect(useToasts.getState().toasts).toHaveLength(1));
        expect(useToasts.getState().toasts[0]?.action).toBeUndefined();
    });
});
