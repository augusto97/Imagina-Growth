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
import { AgendaHoursNote } from './AgendaHoursNote';
import { StaffHours } from './StaffHours';
import { StaffTab } from './StaffTab';
import type { AvailabilityRow, BookingOverview } from './types';

/** Un solo horario del negocio (0.84.0, U5): la agenda usa el de Tu negocio, salvo que haya otro para las citas. */

const workspace = { id: 'ws_1', name: 'Clínica Andina', role: 'admin', timezone: 'America/Bogota', site_type: 'services', plan: { modules: [] }, abilities: ['useLeads'] } as unknown as Workspace;
const me = { user: { id: 'us_1', name: 'Laura', email: 'laura@andina.co', two_factor_enabled: true, is_platform_admin: false }, workspaces: [workspace] } as unknown as Me;

const general = { mon: '08:00-18:00', tue: '08:00-18:00', wed: '08:00-18:00', thu: '08:00-18:00', fri: '08:00-18:00', sat: null, sun: null, closed_holidays: true };
const row = (weekday: number, start: string, end: string, exceptions: AvailabilityRow['exceptions'] = []): AvailabilityRow => ({ staff_id: null, weekday, start, end, exceptions });
const week = [1, 2, 3, 4, 5].map((d) => row(d, '08:00', '18:00'));
const closed = [{ date: '2026-12-24', closed: true }];

function overview(data: Partial<BookingOverview>): BookingOverview {
    return {
        settings: { calendar_event: 'invite' },
        images: { logo: null, cover: null },
        calendars: { google: false, microsoft: false },
        can_manage: true,
        timezone: 'America/Bogota',
        services: [],
        staff: [],
        availability: [...week, row(0, '00:00', '00:00', closed)],
        hours: { own: false, differs: false, general },
        ...data,
    } as unknown as BookingOverview;
}

function show(node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

const put = vi.fn<(url: string, body: { staff_id: string | null; rows: { weekday: number; start: string; end: string }[]; exceptions: unknown[] }) => Promise<BookingOverview>>();

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    put.mockReset();
    put.mockImplementation(() => Promise.resolve(overview({})));
    vi.spyOn(api, 'put').mockImplementation(put as unknown as typeof api.put);
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('abrir más espacio para un servicio (0.89.0, «Lo que más te frena»)', () => {
    const person = (id: string, name: string, active = true) => ({ id, name, active, email: null, timezone: 'America/Bogota', color: null, calendar_status: 'none', upcoming: 0 });
    const service = (patch: object) => ({ id: 'bs_1', name: 'Limpieza facial', active: true, staff_ids: ['sf_2'], color: null, questions: [], ...patch });
    const data = (patch: object = {}) => overview({ staff: [person('sf_1', 'Ana'), person('sf_2', 'Beto'), person('sf_3', 'Carla', false)], services: [service(patch)] } as unknown as Partial<BookingOverview>);

    it('abre la semana de quien lo atiende y dice qué hacer', () => {
        show(<StaffHours data={data()} service="bs_1" />);
        const note = screen.getByText('Abre más espacio para «Limpieza facial»').closest('[role="status"]') as HTMLElement;
        expect(note).toHaveTextContent('Atiende Beto: agrega horas en su semana o suma a otra persona al servicio.');
        expect(within(note).getByRole('button', { name: 'Editar el servicio' })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: /^Beto/ })).toHaveAttribute('aria-current', 'true');
    });

    it('si lo atiende cualquiera, el del negocio; si no queda nadie activo, lo dice; y sin servicio no sale nada', () => {
        show(<StaffHours data={data({ staff_ids: [] })} service="bs_1" />);
        expect(screen.getByText(/Atiende cualquiera de tu equipo/)).toBeInTheDocument();
        expect(screen.getByRole('button', { name: /^Negocio/ })).toHaveAttribute('aria-current', 'true');
        cleanup();
        show(<StaffHours data={data({ staff_ids: ['sf_3'] })} service="bs_1" />);
        expect(screen.getByText('Nadie de tu equipo atiende este servicio ahora: suma a una persona.')).toBeInTheDocument();
        cleanup();
        show(<StaffHours data={data()} service="bs_9" />);
        expect(screen.queryByText(/Abre más espacio/)).not.toBeInTheDocument();
    });
});

describe('el horario del negocio en la agenda', () => {
    it('es el de Tu negocio, en palabras y con el enlace para cambiarlo; las fechas especiales se editan ahí', async () => {
        const user = userEvent.setup();
        show(<StaffTab data={overview({})} />);

        expect(screen.getByRole('radio', { name: 'El de Tu negocio' })).toBeChecked();
        expect(screen.getByText(/lunes a viernes de 8:00 a 18:00\. Festivos, cerrado\./)).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Cambiar en Tu negocio' })).toHaveAttribute('href', '/w/ws_1/ajustes#horario');
        // La semana no se edita aquí; el cierre del 24, sí.
        expect(screen.queryByLabelText('Lunes')).not.toBeInTheDocument();
        expect(screen.getByText(/24 (de )?dic/)).toBeInTheDocument();

        await user.click(screen.getByRole('button', { name: 'Quitar fecha' }));
        await user.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        await waitFor(() => expect(put).toHaveBeenCalledWith(expect.stringContaining('/bookings/availability'), { staff_id: null, rows: [], exceptions: [] }));
    });

    it('«Otro para las citas» empieza con una copia y guarda sus franjas', async () => {
        const user = userEvent.setup();
        show(<StaffTab data={overview({})} />);

        await user.click(screen.getByRole('radio', { name: 'Otro para las citas' }));
        await user.click(screen.getByRole('switch', { name: /viernes/i }));
        await user.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        await waitFor(() => expect(put).toHaveBeenCalled());
        const sent = put.mock.calls[0]?.[1];
        expect(sent?.rows).toEqual([1, 2, 3, 4].map((weekday) => ({ weekday, start: '08:00', end: '18:00' })));
        expect(sent?.exceptions).toEqual(closed);
    });

    it('«Guardar» sale abajo solo con cambios, y se pueden descartar (0.84.0)', async () => {
        const user = userEvent.setup();
        show(<StaffTab data={overview({ hours: { own: true, differs: false, general } })} />);
        expect(screen.queryByRole('button', { name: /Guardar/ })).toBeNull();
        expect(screen.queryByRole('region', { name: 'Cambios sin guardar' })).toBeNull();

        const friday = () => screen.getByRole('switch', { name: /viernes/i });
        await user.click(friday());
        const bar = screen.getByRole('region', { name: 'Cambios sin guardar' });
        expect(friday()).not.toBeChecked();
        await user.click(within(bar).getByRole('button', { name: 'Descartar' }));
        expect(friday()).toBeChecked();
        expect(screen.queryByRole('region', { name: 'Cambios sin guardar' })).toBeNull();
        expect(put).not.toHaveBeenCalled();
    });

    it('con otro para las citas, dice qué dice Tu negocio; al volver, las fechas especiales siguen', async () => {
        const user = userEvent.setup();
        show(<StaffTab data={overview({ hours: { own: true, differs: true, general }, availability: [row(6, '08:00', '12:00', closed)] })} />);

        expect(screen.getByRole('radio', { name: 'Otro para las citas' })).toBeChecked();
        expect(screen.getByText(/En Tu negocio dice: lunes a viernes de 8:00 a 18:00/)).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Ver Tu negocio' })).toHaveAttribute('href', '/w/ws_1/ajustes#horario');

        await user.click(screen.getByRole('radio', { name: 'El de Tu negocio' }));
        await user.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        await waitFor(() => expect(put).toHaveBeenCalledWith(expect.any(String), { staff_id: null, rows: [], exceptions: closed }));
    });

    it('sin horario en Tu negocio dice que nadie puede reservar y dónde ponerlo', () => {
        show(<StaffTab data={overview({ hours: { own: false, differs: false, general: null }, availability: [] })} />);

        expect(within(screen.getByRole('status')).getByText('Falta el horario de tu negocio')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Poner el horario' })).toHaveAttribute('href', '/w/ws_1/ajustes#horario');
        expect(within(screen.getByRole('navigation', { name: 'Horarios' })).getByText('Sin horario')).toBeInTheDocument();
    });
});

describe('Tu negocio', () => {
    it('avisa si las citas usan otro horario, con el enlace a la agenda', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ own: true, differs: true, text: 'Sábado de 8:00 a 12:00.', in_use: true });
        show(<AgendaHoursNote />);
        expect(await screen.findByText(/Tus citas usan otro horario: sábado de 8:00 a 12:00\./)).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Verlo en la agenda' })).toHaveAttribute('href', '/w/ws_1/agenda?pestana=personas');
    });

    it.each([
        ['si es el mismo', { own: false, differs: false, text: null, in_use: true }],
        ['si no hay nada que agendar', { own: true, differs: true, text: 'Sábado de 8:00 a 12:00.', in_use: false }],
    ])('no dice nada %s', async (_name, response) => {
        const get = vi.spyOn(api, 'get').mockResolvedValue(response);
        show(<AgendaHoursNote />);
        await waitFor(() => expect(get).toHaveBeenCalled());
        expect(screen.queryByText(/otro horario/)).not.toBeInTheDocument();
    });
});
