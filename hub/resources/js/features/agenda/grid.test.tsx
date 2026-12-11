import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { AgendaPage } from './AgendaPage';
import { CalendarTab } from './CalendarTab';
import type { Appointment, BookingOverview } from './types';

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
    abilities: ['viewWorkspace', 'useLeads', 'editContacts', 'viewAllContacts'],
    requires_two_factor: false,
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Dueña', email: 'duena@andina.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

function wrap(node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

const overview: BookingOverview = {
    settings: { enabled: true, page_title: null, intro: null, color: null, ask_email: false, require_email: false, consent_channels: [], whatsapp_templates: {}, auto_no_show: false, reminder_hours: [24] },
    page_url: 'https://andina.co/citas',
    page_qr: '',
    preview_url: 'https://growth.imagina.cloud/b/andina',
    google_configured: false,
    can_manage: true,
    timezone: 'America/Bogota',
    services: [
        { id: 'bs_1', name: 'Valoración', slug: 'valoracion', description: null, duration_min: 30, buffer_min: 0, price: null, location: 'onsite', staff_ids: [], min_notice_hours: 0, max_days_ahead: 60, active: true },
    ],
    staff: [],
    availability: [],
};

// Martes 8 de diciembre, 10:00 a. m. en Bogotá.
const appointment: Appointment = {
    id: 'ap_1',
    status: 'booked',
    channel: 'page',
    starts_at: '2026-12-08T15:00:00Z',
    ends_at: '2026-12-08T15:30:00Z',
    service: { id: 'bs_1', name: 'Valoración', location: 'onsite' },
    staff_id: null,
    contact: { id: 'ct_1', name: 'Andrea Ruiz', email: null, phone: '+573001234567' },
    lead_id: null,
    calendar_synced: false,
};

function mockApi() {
    return vi.spyOn(api, 'get').mockImplementation((url: string) => {
        if (url.includes('/bookings/appointments')) return Promise.resolve({ data: [appointment] });
        // El miércoles 9 hay un espacio libre a las 11:30 a. m.
        if (url.includes('/bookings/slots')) return Promise.resolve({ data: [{ start: '2026-12-09T16:30:00Z', end: '2026-12-09T17:00:00Z', staff_id: null }] });
        if (url.includes('/bookings/metrics')) return Promise.resolve({ days: 30, upcoming: 12, booked: 40, completed: 31, no_show_rate: 0.08 });
        if (url.endsWith('/bookings')) return Promise.resolve(overview);
        return Promise.resolve({ data: [] });
    });
}

beforeEach(async () => {
    // Lunes 7 de diciembre de 2026, 8:00 a. m. en Bogotá; solo se finge la fecha.
    vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-07T13:00:00Z') });
    await i18n.changeLanguage('es-CO');
});

afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('la agenda por horas (K10)', () => {
    it('muestra la semana como rejilla, sin tarjetas «Sin citas», y la cita abre sus acciones', async () => {
        const user = userEvent.setup();
        mockApi();
        render(wrap(<CalendarTab data={overview} bookFor={null} onBookClosed={() => undefined} />));

        const block = await screen.findByRole('button', { name: /Valoración · Andrea Ruiz · Pendiente/ });
        expect(screen.getByRole('region', { name: 'Agenda por horas' })).toBeInTheDocument();
        expect(screen.queryByText('Sin citas')).toBeNull();
        expect(block).toHaveStyle({ top: `${2 * 48}px` });

        await user.click(block);
        const dialog = await screen.findByRole('dialog', { name: 'Cita' });
        expect(within(dialog).getByText('Andrea Ruiz')).toBeInTheDocument();
        expect(within(dialog).getByRole('button', { name: 'Confirmar' })).toBeInTheDocument();
    });

    it('tocar una hora libre abre «Nueva cita» con el espacio de esa hora elegido', async () => {
        const user = userEvent.setup();
        mockApi();
        render(wrap(<CalendarTab data={overview} bookFor={null} onBookClosed={() => undefined} />));
        await screen.findByRole('button', { name: /Valoración · Andrea Ruiz/ });

        // Las horas que ya pasaron no se pueden tocar.
        expect(screen.queryByRole('button', { name: /Nueva cita el lunes.*7 de diciembre a las 7/ })).toBeNull();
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

        await user.click(screen.getByRole('button', { name: /Nueva cita el miércoles.*9 de diciembre a las 3:00/ }));
        const dialog = await screen.findByRole('dialog', { name: 'Nueva cita' });
        expect(await within(dialog).findByText(/no hay un espacio libre para este servicio/)).toBeInTheDocument();
        expect(within(dialog).getByRole('button', { name: /11:30/ })).toHaveAttribute('aria-pressed', 'false');
    });

    it('en el celular las cifras van en una sola franja compacta', async () => {
        vi.stubGlobal('matchMedia', (query: string) => ({
            matches: query.includes('max-width: 767px'),
            media: query,
            addEventListener: () => undefined,
            removeEventListener: () => undefined,
        }));
        mockApi();
        render(wrap(<AgendaPage />));

        const strip = await screen.findByRole('list', { name: 'Cifras de la agenda' });
        const items = within(strip).getAllByRole('listitem');
        expect(items).toHaveLength(4);
        expect(await within(items[0] as HTMLElement).findByText('12')).toBeInTheDocument();
        expect(within(items[0] as HTMLElement).getByText('Próximas citas')).toHaveClass('igr:sr-only');
    });
});
