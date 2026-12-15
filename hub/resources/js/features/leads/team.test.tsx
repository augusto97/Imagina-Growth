import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { PaceCard } from '@/features/today/PaceCard';
import { LeadsPage } from './LeadsPage';
import { connectedHours, paceSeries, parsePeriod, sortSellers, type SalesPace, type SellerRow, type TeamReport } from './team';
import type { BoardResponse, Stage } from './types';

/* Equipo de ventas (0.54.0): el informe por asesor de Leads → Equipo y «Tu ritmo» de Hoy. */

const base = {
    id: 'ws_1',
    name: 'Asesorías Ruiz',
    slug: 'ruiz',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'useLeads', 'viewAllContacts', 'editContacts'],
    requires_two_factor: false,
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Dueña', email: 'duena@ruiz.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [base],
    require_two_factor: false,
};

function wrap(node: ReactNode, entry: string, workspace: Workspace = base) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={[entry]}>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <TooltipProvider>{node}</TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

function seller(over: Partial<SellerRow>): SellerRow {
    return {
        id: 'usr_2',
        name: 'Camila Ríos',
        member: true,
        new_leads: 7,
        won: 2,
        won_value: '1500000.00',
        lost: 1,
        close_rate: 0.6667,
        open: 4,
        unattended: 2,
        overdue_tasks: 1,
        tasks_done: 3,
        first_response_median: 600,
        chat_sales: { orders: 2, revenue: '300000.00' },
        connected_seconds: 5400,
        ...over,
    };
}

const STAGES: Stage[] = [
    { key: 'new', label: 'Nuevo', kind: 'open' },
    { key: 'won', label: 'Ganado', kind: 'won' },
];
const emptyBoard: BoardResponse = { pipeline: { id: 'pl_1', name: 'Ventas', is_default: true, stages: STAGES }, currency: 'COP', columns: STAGES.map((s) => ({ ...s, count: 0, value: '0.00', leads: [] })) };

const report: TeamReport = {
    period: 'month',
    from: '2026-12-01',
    to: '2026-12-15',
    currency: 'COP',
    sellers: [seller({}), seller({ id: 'usr_3', name: 'Andrés Gil', member: false, won: 0, won_value: '0.00', close_rate: null, unattended: 0, overdue_tasks: 0, chat_sales: { orders: 0, revenue: '0.00' }, connected_seconds: 0 })],
    unassigned: { open: 1, unattended: 1, won: 0, won_value: '0.00', overdue_tasks: 0 },
    totals: { won: 2, won_value: '1500000.00', close_rate: 0.6667, unattended: 3, overdue_tasks: 1, chat_revenue: '300000.00' },
};

const pace: SalesPace = {
    user: 'usr_1',
    from: '2026-12-01',
    to: '2026-12-15',
    previous_from: '2026-11-01',
    previous_to: '2026-11-15',
    currency: 'COP',
    current: { won: 1, won_value: '1000000.00', lost: 1, close_rate: 0.5, attended: 4, tasks_done: 2, chat_sales: { orders: 1, revenue: '200000.00' } },
    previous: { won: 1, won_value: '400000.00', lost: 0, close_rate: 1, attended: 3, tasks_done: 0, chat_sales: { orders: 0, revenue: '0.00' } },
    now: { open: 3, unattended: 2, overdue_tasks: 1 },
    days: [
        { day: 1, value: '0.00', previous: '0.00' },
        { day: 2, value: '1000000.00', previous: '400000.00' },
    ],
};

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('lógica del equipo', () => {
    it('lee el periodo de la URL y ordena por la columna elegida', () => {
        expect(parsePeriod('90')).toBe('90');
        expect(parsePeriod('last_month')).toBe('last_month');
        expect(parsePeriod('7')).toBe('month');
        expect(parsePeriod(null)).toBe('month');

        const rows = [seller({ id: 'a', name: 'Beto', won_value: '100.00', close_rate: null, unattended: 5 }), seller({ id: 'b', name: 'Ana', won_value: '900.00', close_rate: 0.2, unattended: 1 })];
        expect(sortSellers(rows, 'won_value').map((r) => r.id)).toEqual(['b', 'a']);
        // Sin tasa de cierre, al final.
        expect(sortSellers(rows, 'close_rate').map((r) => r.id)).toEqual(['b', 'a']);
        expect(sortSellers(rows, 'unattended').map((r) => r.id)).toEqual(['a', 'b']);
        // Empate: por nombre.
        expect(sortSellers([seller({ id: 'x', name: 'Zoe' }), seller({ id: 'y', name: 'Ana' })], 'won_value').map((r) => r.id)).toEqual(['y', 'x']);
    });

    it('dice las horas conectadas y arma la serie del mes frente al mes pasado', () => {
        expect(connectedHours(0)).toBeNull();
        expect(connectedHours(5400)).toEqual({ h: 1, m: 30 });
        expect(connectedHours(59)).toEqual({ h: 0, m: 1 });

        const s = paceSeries({ from: '2027-03-01', previous_from: '2027-02-01', days: [29, 30, 31].map((day) => ({ day, value: '10.00', previous: '5.00' })) });
        expect(s.data.map((d) => d.date)).toEqual(['2027-03-29', '2027-03-30', '2027-03-31']);
        // Febrero tiene 28 días: los días que le faltan se quedan en el último.
        expect(s.previous.map((d) => d.date)).toEqual(['2027-02-28', '2027-02-28', '2027-02-28']);
        expect(s.data[0]?.value).toBe(10);
        expect(s.previous[0]?.value).toBe(5);
    });
});

describe('pestaña «Equipo» de Leads', () => {
    it('muestra cada asesor con su dinero, cierre, pendientes y ventas en el chat, y cambia de periodo', async () => {
        const get = vi.spyOn(api, 'get').mockImplementation((url: string) => {
            if (url.includes('/leads/team-report')) return Promise.resolve(report);
            if (url.includes('/leads/board')) return Promise.resolve(emptyBoard);
            if (url.includes('/leads/review')) return Promise.resolve({ suggested: [], weak: [] });
            return Promise.resolve({ data: [] });
        });
        render(wrap(<LeadsPage />, '/w/ws_1/leads?tab=equipo'));

        const rows = await screen.findAllByTestId('seller-row');
        expect(rows).toHaveLength(2);
        const camila = rows[0] as HTMLElement;
        expect(within(camila).getByRole('link', { name: 'Camila Ríos' }).getAttribute('href')).toBe('/w/ws_1/leads?tab=lista&status=all&owner=usr_2');
        expect(within(camila).getByText(/^67\s?%$/)).toBeTruthy();
        expect(within(camila).getByText('10 min')).toBeTruthy();
        expect(within(camila).getByText('1 h 30 min')).toBeTruthy();
        expect(within(camila).getByText(/\(2 pedidos\)/)).toBeTruthy();
        expect(within(rows[1] as HTMLElement).getByText('Ya no está')).toBeTruthy();
        expect(within(screen.getByTestId('unassigned-row')).getByRole('link', { name: 'Sin asignar' }).getAttribute('href')).toBe('/w/ws_1/leads?tab=lista&status=all&owner=none');
        expect(get).toHaveBeenCalledWith('/api/w/ws_1/leads/team-report?period=month', expect.anything());

        await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Periodo' }), 'last_month');
        await waitFor(() => expect(get).toHaveBeenCalledWith('/api/w/ws_1/leads/team-report?period=last_month', expect.anything()));
    });

    it('no aparece para quien no ve todos los contactos', async () => {
        vi.spyOn(api, 'get').mockImplementation((url: string) => {
            if (url.includes('/leads/board')) return Promise.resolve(emptyBoard);
            if (url.includes('/leads/review')) return Promise.resolve({ suggested: [], weak: [] });
            return Promise.resolve({ data: [] });
        });
        const agent = { ...base, role: 'agent', abilities: ['viewWorkspace', 'useLeads'] } as unknown as Workspace;
        render(wrap(<LeadsPage />, '/w/ws_1/leads?tab=equipo', agent));

        expect(await screen.findByRole('tab', { name: 'Tablero' })).toBeTruthy();
        expect(screen.queryByRole('tab', { name: 'Equipo' })).toBeNull();
    });
});

describe('«Tu ritmo» en Hoy', () => {
    it('muestra el mes frente al mes pasado, lo pendiente de ahora y el día a día al abrirlo', async () => {
        const get = vi.spyOn(api, 'get').mockResolvedValue(pace);
        render(wrap(<PaceCard user="me" />, '/w/ws_1/hoy'));

        expect(await screen.findByRole('heading', { name: 'Tu ritmo del mes' })).toBeTruthy();
        expect(get).toHaveBeenCalledWith('/api/w/ws_1/leads/pace?user=me', expect.anything());
        expect(await screen.findByText('Dinero ganado')).toBeTruthy();
        expect(screen.getByText('1 lead ganado')).toBeTruthy();
        const now = screen.getByTestId('pace-now');
        expect(within(now).getByRole('link').getAttribute('href')).toBe('/w/ws_1/leads?tab=lista&owner=me');
        expect(now.textContent).toBe('Ahora: sin atender 2 · tareas vencidas 1 · leads abiertos 3');

        const toggle = screen.getByRole('button', { name: /Ver día a día/ });
        expect(toggle.getAttribute('aria-expanded')).toBe('false');
        await userEvent.click(toggle);
        expect(screen.getByRole('button', { name: /Ocultar día a día/ }).getAttribute('aria-expanded')).toBe('true');
    });

    it('con todo al día lo dice, y el de otra persona lleva su nombre', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ ...pace, user: 'usr_2', now: { open: 2, unattended: 0, overdue_tasks: 0 } });
        render(wrap(<PaceCard user="usr_2" name="Camila Ríos" />, '/w/ws_1/hoy'));

        expect(await screen.findByRole('heading', { name: 'El ritmo de Camila Ríos' })).toBeTruthy();
        expect((await screen.findByTestId('pace-now')).textContent).toBe('Ahora: nada vencido ni sin atender en 2 leads abiertos');
    });
});
