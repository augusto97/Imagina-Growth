import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { CalendarTab } from './CalendarTab';
import type { Appointment, BookingOverview } from './types';

/*
 * El calendario con una agenda grande y con la pantalla abierta todo el día (0.84.0, K10, K15 y U21): pide solo lo que se ve, dice cuando
 * algo no cabe y la hora sigue andando.
 */

const workspace = { id: 'ws_1', name: 'Clínica Andina', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, role: 'owner', abilities: ['useLeads', 'manageServices'] } as unknown as Workspace;
const me = { user: { id: 'usr_1' }, workspaces: [workspace] } as never;

const overview = {
    can_manage: true,
    timezone: 'America/Bogota',
    calendars: { google: false, microsoft: false },
    services: [
        { id: 'bs_1', name: 'Valoración', color: null, staff_ids: [], active: true, duration_min: 30 },
        { id: 'bs_2', name: 'Control', color: null, staff_ids: [], active: true, duration_min: 30 },
    ],
    staff: [
        { id: 'sf_1', name: 'Laura Gómez', color: null, active: true, calendar_connected: false },
        { id: 'sf_2', name: 'Carlos Díaz', color: null, active: true, calendar_connected: false },
    ],
    availability: [1, 2, 3, 4, 5].map((weekday) => ({ staff_id: null, weekday, start: '09:00', end: '17:00', exceptions: [] })),
} as unknown as BookingOverview;

const at = (day: string, hour: number, n: number): Appointment => ({
    id: `ap_${day}_${n}`,
    status: 'confirmed',
    channel: 'page',
    starts_at: `${day}T${String(hour + 5).padStart(2, '0')}:00:00Z`,
    ends_at: `${day}T${String(hour + 5).padStart(2, '0')}:30:00Z`,
    service: { id: 'bs_1', name: 'Valoración', location: 'onsite', color: null },
    staff_id: 'sf_1',
    contact: { id: `ct_${n}`, name: `Cliente ${n}`, email: null, phone: null },
    lead_id: null,
    calendar_synced: false,
});

const NO_COUNTS = { held: 0, unplaced: 0, refund_due: 0, balance: 0 };

/** La API falsa: `more` dice que hay más de las que llegaron. */
function fakeApi({ more = false }: { more?: boolean } = {}) {
    const get = vi.spyOn(api, 'get').mockImplementation((url: string) => {
        if (url.includes('/bookings/appointment-days')) {
            return Promise.resolve({
                days: { '2026-12-08': { busy: true, count: 50, holds: 0 }, '2026-12-31': { busy: true, count: 1, holds: 0 }, '2026-12-10': { busy: false, count: 0, holds: 0 } },
                statuses: { pending: 0, confirmed: 51, completed: 0, no_show: 0, cancelled: 2 },
                data: url.includes('top=3') ? [at('2026-12-08', 8, 1), at('2026-12-08', 9, 2), at('2026-12-08', 10, 3), at('2026-12-31', 9, 4)] : [],
                holds: [],
                counts: NO_COUNTS,
            });
        }
        if (url.includes('/bookings/appointments?')) return Promise.resolve({ data: [at('2026-12-08', 10, 1)], holds: [], more, statuses: { pending: 0, confirmed: 1, completed: 0, no_show: 0, cancelled: 0 }, counts: NO_COUNTS });
        return Promise.resolve({ data: [] });
    });
    /** Los parámetros de cada consulta a esa dirección, en orden. */
    const asked = (path: string) => get.mock.calls.map(([url]) => url).filter((url) => url.includes(`/bookings/${path}?`)).map((url) => Object.fromEntries(new URLSearchParams(url.split('?')[1])));
    return { asked };
}

function show(path = '/') {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    const wrap = (node: ReactNode) => (
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={[path]}>
                <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
    return render(wrap(<CalendarTab data={overview} bookFor={null} onBookClosed={() => undefined} />));
}

beforeEach(async () => {
    // Lunes 7 de diciembre de 2026, 8:00 a. m. en Bogotá.
    vi.useFakeTimers({ toFake: ['Date', 'setInterval', 'clearInterval'], now: new Date('2026-12-07T13:00:00Z') });
    window.localStorage.clear();
    await i18n.changeLanguage('es-CO');
});

afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.restoreAllMocks();
});

describe('una agenda grande', () => {
    it('la semana pide solo sus citas, y los puntos del mes, cuántas hay cada día', async () => {
        const user = userEvent.setup();
        const { asked } = fakeApi();
        show();
        await screen.findByRole('button', { name: /Cliente 1/ });
        expect(asked('appointments')).toEqual([{ from: '2026-12-07T05:00:00Z', to: '2026-12-14T05:00:00Z' }]);
        expect(asked('appointment-days')).toEqual([{ from: '2026-11-30T05:00:00Z', to: '2027-01-04T05:00:00Z' }]);

        await user.click(screen.getByRole('button', { name: 'Siguiente' }));
        await waitFor(() => expect(asked('appointments')).toContainEqual({ from: '2026-12-14T05:00:00Z', to: '2026-12-21T05:00:00Z' }));
        // Otra semana del mismo mes no vuelve a pedir los puntos.
        expect(asked('appointment-days')).toHaveLength(1);
    });

    it('el mes muestra las primeras de cada día y cuántas más hay, con lo que se eligió ver', async () => {
        const user = userEvent.setup();
        const { asked } = fakeApi();
        show();
        await user.click(screen.getByRole('radio', { name: 'Mes' }));
        expect(await screen.findByText('48 más')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: '8 de diciembre, martes: 50 citas' })).toBeInTheDocument();
        // Los últimos días también: antes salían vacíos.
        expect(screen.getByRole('button', { name: /Cliente 4/ })).toBeInTheDocument();
        const last = () => asked('appointment-days').at(-1);
        expect(last()).toMatchObject({ top: '3', statuses: 'pending,confirmed,completed,no_show' });
        expect(last()).not.toHaveProperty('staff');

        const people = screen.getByRole('group', { name: 'Personas' });
        await user.click(within(people).getByRole('checkbox', { name: /Laura Gómez/ }));
        await waitFor(() => expect(last()).toMatchObject({ staff: 'sf_2,none' }));
    });

    it('si no caben todas las de la semana, lo dice', async () => {
        fakeApi({ more: true });
        show();
        expect(await screen.findByText(/Esta semana tiene más de 1\.000 citas/)).toBeInTheDocument();
    });

    it('«Próximas» trae las que siguen de a 200', async () => {
        const user = userEvent.setup();
        const { asked } = fakeApi({ more: true });
        show();
        await user.click(screen.getByRole('radio', { name: 'Próximas' }));
        await user.click(await screen.findByRole('button', { name: 'Ver más' }));
        await waitFor(() => expect(asked('appointments').map((q) => q.limit)).toEqual(expect.arrayContaining(['200', '400'])));
        expect(asked('appointments').at(-1)).toMatchObject({ limit: '400', statuses: 'pending,confirmed,completed,no_show' });
    });

    it('con el teclado no se pasa por cada hora vacía', async () => {
        fakeApi();
        show();
        await screen.findByRole('button', { name: /Cliente 1/ });
        const free = screen.getAllByRole('button', { name: /^Nueva cita el/ });
        expect(free.length).toBeGreaterThan(100);
        expect(free.every((b) => b.tabIndex === -1)).toBe(true);
    });
});

describe('la agenda abierta todo el día', () => {
    it('la hora sigue andando y al otro día «Hoy» es el día nuevo', async () => {
        const user = userEvent.setup();
        fakeApi();
        show();
        await screen.findByRole('button', { name: /Cliente 1/ });
        // A las 8:00 todavía se puede tocar las 9; tres horas después, ya no.
        expect(screen.getByRole('button', { name: /Nueva cita el lunes.*7 de diciembre a las 09:00/ })).toBeInTheDocument();
        act(() => void vi.advanceTimersByTime(3 * 3600_000));
        expect(screen.queryByRole('button', { name: /Nueva cita el lunes.*7 de diciembre a las 09:00/ })).toBeNull();

        await user.click(screen.getByRole('radio', { name: 'Día' }));
        expect(screen.getByRole('heading', { name: 'lunes, 7 de diciembre' })).toBeInTheDocument();
        act(() => void vi.advanceTimersByTime(18 * 3600_000));
        expect(screen.getByRole('heading', { name: 'martes, 8 de diciembre' })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Hoy' })).toBeDisabled();
    });
});
