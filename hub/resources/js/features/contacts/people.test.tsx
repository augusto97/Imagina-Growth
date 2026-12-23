import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { loadAllTexts } from '@/lib/i18n';
import type { ContactListRow } from './api';
import { ContactsPage } from './ContactsPage';

/* Personas (0.84.0): buscar dice cuántas quedan, y elegir varias deja en el celular una sola fila de acciones. */

const workspace = {
    id: 'ws_1',
    name: 'Clínica Sonrisa',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    role: 'owner',
    abilities: ['viewWorkspace', 'manageWorkspace', 'viewAllContacts', 'editContacts', 'exportContacts', 'manageMarketing', 'useInbox', 'useLeads'],
    business_type: 'services',
    modules: ['inbox', 'services', 'bookings'],
    connections: { site: 'connected', channels: ['whatsapp'] },
} as unknown as Workspace;

const person = (id: string, name: string, over: Partial<ContactListRow> = {}): ContactListRow =>
    ({ id, name, email: `${id}@correo.co`, phone: '+573001112233', city: 'Bogotá', tags: [], consents: ['whatsapp'], orders_count: 0, revenue_total_ws: '0', rfm_segment: null, last_order_at: null, last_seen_at: null, lead: null, next_appointment_at: null, last_message: null, ...over }) as unknown as ContactListRow;
const everyone = [person('ct_1', 'Ana Gómez'), person('ct_2', 'Andrea Ruiz'), person('ct_3', 'Luis Mora')];

let phone = false;
const mount = () => {
    render(
        <MemoryRouter initialEntries={['/w/ws_1/contactos']}>
            <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}>
                <TooltipProvider>
                    <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'usr_1' }, workspaces: [workspace] } as unknown as Me }}>
                        <ContactsPage />
                    </WorkspaceContext.Provider>
                </TooltipProvider>
            </QueryClientProvider>
        </MemoryRouter>,
    );
    return userEvent.setup({ pointerEventsCheck: 0 });
};
const choose = async (user: ReturnType<typeof userEvent.setup>, name: string) => user.click((await screen.findAllByRole('checkbox', { name: `Elegir a ${name}` }))[0] as HTMLElement);

beforeAll(async () => {
    await loadAllTexts();
    vi.stubGlobal('ResizeObserver', class { observe() {} unobserve() {} disconnect() {} });
    Element.prototype.scrollIntoView = () => undefined;
});
beforeEach(() => {
    phone = false;
    vi.stubGlobal('matchMedia', (query: string) => ({ matches: phone && query.includes('767'), media: query, addEventListener: () => undefined, removeEventListener: () => undefined }));
    vi.spyOn(api, 'get').mockImplementation((url: string) => {
        if (!/\/contacts(\?|$)/.test(url)) return Promise.resolve({ data: [] });
        const q = (new URL(url, 'https://x.test').searchParams.get('q') ?? '').toLowerCase();
        const data = everyone.filter((p) => p.name.toLowerCase().includes(q));
        return Promise.resolve({ data, meta: { total: data.length, page: 1, per_page: 50 } });
    });
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('Personas', () => {
    it('al buscar, el lector oye cuántas quedaron; sin filtros no dice nada', async () => {
        const user = mount();
        await screen.findAllByText('Luis Mora');
        const said = screen.getByRole('status');
        expect(said).toBeEmptyDOMElement();
        await user.type(screen.getByRole('searchbox'), 'an');
        await waitFor(() => expect(said).toHaveTextContent('2 personas'));
        expect(screen.queryAllByText('Luis Mora')).toEqual([]);
    });

    it('en el celular, el buscador se lee completo y conserva su nombre', async () => {
        phone = true;
        mount();
        expect(await screen.findByRole('searchbox', { name: 'Nombre, correo o teléfono' })).toHaveAttribute('placeholder', 'Buscar persona');
    });

    it('en el celular, con alguien elegido queda una fila: lo principal a la vista y lo demás en «Más acciones»', async () => {
        phone = true;
        const user = mount();
        await choose(user, 'Ana Gómez');
        const bar = within(screen.getByRole('region', { name: 'Acciones con las personas elegidas' }));
        expect(bar.getAllByRole('button').map((b) => b.getAttribute('aria-label') ?? b.textContent)).toEqual(['Agregar a un grupo', 'Más acciones', 'Quitar la selección']);
        await user.click(bar.getByRole('button', { name: 'Más acciones' }));
        expect(screen.getAllByRole('menuitem').map((m) => m.textContent)).toEqual(['Etiquetas', 'Agregar a una automatización', 'Marcar como…', 'Exportar']);
        await user.click(screen.getByRole('menuitem', { name: 'Etiquetas' }));
        expect(await screen.findByRole('dialog', { name: 'Cambiar etiquetas' })).toBeInTheDocument();
    });

    it('en el computador siguen todas a la vista, y solo una resalta', async () => {
        const user = mount();
        await choose(user, 'Ana Gómez');
        const bar = within(screen.getByRole('region', { name: 'Acciones con las personas elegidas' }));
        expect(bar.getByText('1 elegida')).toBeInTheDocument();
        for (const name of ['Etiquetas', 'Agregar a una automatización', 'Marcar como…', 'Agregar a un grupo']) expect(bar.getByRole('button', { name })).toBeInTheDocument();
        expect(bar.getByRole('link', { name: 'Exportar' })).toHaveAttribute('href', expect.stringContaining('ct_1'));
        expect(bar.queryByRole('button', { name: 'Más acciones' })).toBeNull();
    });
});
