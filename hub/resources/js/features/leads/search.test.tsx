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
import { LeadsPage } from './LeadsPage';
import { activeLeadFilters, filtersQuery, leadSearchTerm } from './logic';
import type { BoardResponse, Stage } from './types';

const workspace = {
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
    workspaces: [workspace],
    require_two_factor: false,
};

function wrap(node: ReactNode, entry = '/w/ws_1/leads') {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={[entry]}>
                <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

const STAGES: Stage[] = [
    { key: 'new', label: 'Nuevo', kind: 'open' },
    { key: 'won', label: 'Ganado', kind: 'won' },
    { key: 'lost', label: 'Perdido', kind: 'lost' },
];
const emptyBoard: BoardResponse = {
    pipeline: { id: 'pl_1', name: 'Ventas', is_default: true, stages: STAGES },
    currency: 'COP',
    columns: STAGES.map((s) => ({ ...s, count: 0, value: '0.00', leads: [] })),
};

function mockApi(board: BoardResponse = emptyBoard) {
    return vi.spyOn(api, 'get').mockImplementation((url: string) => {
        if (url.includes('/leads/board')) return Promise.resolve(board);
        if (url.includes('/leads/settings')) return Promise.resolve({ pipelines: [] });
        if (url.includes('/leads/review')) return Promise.resolve({ suggested: [], weak: [] });
        if (/\/leads(\?|$)/.test(url)) return Promise.resolve({ pipeline: emptyBoard.pipeline, data: [], meta: { page: 1, last_page: 1, total: 0 } });
        return Promise.resolve({ data: [] });
    });
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('buscar y filtrar leads (K14)', () => {
    it('busca desde 2 letras, limpia con vacío y cuenta los filtros de la hoja', () => {
        expect(leadSearchTerm('  ')).toBe('');
        expect(leadSearchTerm('a')).toBeNull();
        expect(leadSearchTerm('  ana   ruiz ')).toBe('ana ruiz');
        expect(filtersQuery({ q: 'ana ruiz', owner: '' })).toBe('?q=ana%20ruiz');
        expect(activeLeadFilters({ q: 'ana', owner: 'me', temperature: 'hot', source: '' })).toBe(2);
        expect(activeLeadFilters({ pipeline: 'ventas', owner: 'me' })).toBe(2);
        expect(activeLeadFilters({ pipeline: 'ventas', owner: 'me' }, false)).toBe(1);
    });

    it('al escribir pide el tablero con la búsqueda y, sin resultados, lo dice', async () => {
        const user = userEvent.setup();
        const get = mockApi();
        render(wrap(<LeadsPage />));

        await user.type(await screen.findByRole('searchbox', { name: 'Buscar leads' }), 'ana');
        await waitFor(() => expect(get).toHaveBeenCalledWith('/api/w/ws_1/leads/board?q=ana', expect.anything()));
        expect(get).not.toHaveBeenCalledWith('/api/w/ws_1/leads/board?q=a', expect.anything());
        expect(await screen.findByText('Nadie con «ana»')).toBeInTheDocument();
    });

    it('el tablero vacío ofrece «Nuevo lead»', async () => {
        mockApi();
        render(wrap(<LeadsPage />));
        expect(await screen.findByText('Todavía no hay leads')).toBeInTheDocument();
        expect(screen.getAllByRole('button', { name: 'Nuevo lead' })).toHaveLength(2);
    });

    it('en el escritorio los filtros también van en una hoja y la fila queda en una línea (0.59.0)', async () => {
        const user = userEvent.setup();
        const get = mockApi();
        render(wrap(<LeadsPage />));

        const search = within(await screen.findByRole('search', { name: 'Filtros de leads' }));
        expect(search.queryByRole('combobox', { name: 'Fuente' })).toBeNull();
        await user.click(search.getByRole('button', { name: 'Filtros' }));
        const sheet = await screen.findByRole('dialog', { name: 'Filtrar leads' });
        expect(within(sheet).getByRole('option', { name: 'Otro programa' })).toHaveValue('import'); // lo que se trajo de otro CRM (0.92.0)
        await user.selectOptions(within(sheet).getByRole('combobox', { name: 'Fuente' }), 'whatsapp');
        await waitFor(() => expect(get).toHaveBeenCalledWith('/api/w/ws_1/leads/board?source=whatsapp', expect.anything()));
        await user.click(within(sheet).getByRole('button', { name: 'Listo' }));
        expect(await screen.findByRole('button', { name: /Filtros\s*1/ })).toBeInTheDocument();
    });

    it('en el celular la etapa, el estado y el orden de la lista van dentro de la hoja (0.59.0)', async () => {
        vi.stubGlobal('matchMedia', (query: string) => ({
            matches: query.includes('max-width: 767px'),
            media: query,
            addEventListener: () => undefined,
            removeEventListener: () => undefined,
        }));
        const user = userEvent.setup();
        const get = mockApi();
        render(wrap(<LeadsPage />, '/w/ws_1/leads?tab=lista'));

        const search = within(await screen.findByRole('search', { name: 'Filtros de leads' }));
        expect(search.queryByRole('combobox', { name: 'Estado' })).toBeNull();
        await user.click(search.getByRole('button', { name: 'Filtros' }));
        const sheet = await screen.findByRole('dialog', { name: 'Filtrar leads' });
        await user.selectOptions(within(sheet).getByRole('combobox', { name: 'Estado' }), 'won');
        await waitFor(() => expect(get).toHaveBeenCalledWith(expect.stringMatching(/\/leads\?.*status=won/), expect.anything()));
        await user.click(within(sheet).getByRole('button', { name: 'Listo' }));
        expect(await screen.findByRole('button', { name: /Filtros\s*1/ })).toBeInTheDocument();
    });

    const busy: BoardResponse = {
        ...emptyBoard,
        closed: '30',
        closed_before: 73,
        columns: STAGES.map((s) => ({ ...s, count: s.key === 'new' ? 26 : 3, value: s.key === 'lost' ? '0.00' : '14370000.00', leads: [] })),
    };

    it('en el computador el periodo de los ganados y perdidos va en la fila de los filtros (0.84.0)', async () => {
        const user = userEvent.setup();
        const get = mockApi(busy);
        render(wrap(<LeadsPage />));

        const search = within(await screen.findByRole('search', { name: 'Filtros de leads' }));
        const period = await search.findByRole('combobox', { name: 'Ganados y perdidos de' });
        expect(period).toHaveDisplayValue('Últimos 30 días');
        expect(search.getByText('Hay 73 de antes')).toBeInTheDocument();
        await user.selectOptions(period, 'Todo el tiempo');
        await waitFor(() => expect(get).toHaveBeenCalledWith('/api/w/ws_1/leads/board?closed=all', expect.anything()));
        // Una sola vez en la pantalla.
        expect(screen.getAllByRole('combobox', { name: 'Ganados y perdidos de' })).toHaveLength(1);
    });

    it('en el celular el periodo va en la hoja, y la etapa elegida no se repite debajo de sus pestañas (0.84.0)', async () => {
        vi.stubGlobal('matchMedia', (query: string) => ({
            matches: query.includes('max-width: 767px'),
            media: query,
            addEventListener: () => undefined,
            removeEventListener: () => undefined,
        }));
        const user = userEvent.setup();
        const get = mockApi(busy);
        render(wrap(<LeadsPage />));

        const stage = await screen.findByRole('region', { name: 'Nuevo' });
        expect(within(stage).queryByText('Nuevo')).toBeNull();
        expect(within(stage).queryByText('26')).toBeNull();
        expect(within(stage).getByText('$14.370.000')).toBeInTheDocument();
        expect(screen.queryByText('Hay 73 de antes')).toBeNull();

        await user.click(screen.getByRole('button', { name: 'Filtros' }));
        const sheet = await screen.findByRole('dialog', { name: 'Filtrar leads' });
        expect(within(sheet).getByText('Hay 73 de antes')).toBeInTheDocument();
        await user.selectOptions(within(sheet).getByRole('combobox', { name: 'Ganados y perdidos de' }), 'Último año');
        await waitFor(() => expect(get).toHaveBeenCalledWith('/api/w/ws_1/leads/board?closed=365', expect.anything()));
        await user.click(within(sheet).getByRole('button', { name: 'Listo' }));
        expect(await screen.findByRole('button', { name: /Filtros\s*1/ })).toBeInTheDocument();
    });

    it('en el celular los filtros van en una hoja y el botón cuenta los puestos', async () => {
        vi.stubGlobal('matchMedia', (query: string) => ({
            matches: query.includes('max-width: 767px'),
            media: query,
            addEventListener: () => undefined,
            removeEventListener: () => undefined,
        }));
        const user = userEvent.setup();
        const get = mockApi();
        render(wrap(<LeadsPage />));

        const search = within(await screen.findByRole('search', { name: 'Filtros de leads' }));
        expect(search.queryByRole('combobox', { name: 'Temperatura' })).toBeNull();
        await user.click(search.getByRole('button', { name: 'Filtros' }));
        const sheet = await screen.findByRole('dialog', { name: 'Filtrar leads' });
        await user.selectOptions(within(sheet).getByRole('combobox', { name: 'Temperatura' }), 'hot');
        await waitFor(() => expect(get).toHaveBeenCalledWith('/api/w/ws_1/leads/board?temperature=hot', expect.anything()));
        await user.click(within(sheet).getByRole('button', { name: 'Listo' }));
        expect(await screen.findByRole('button', { name: /Filtros\s*1/ })).toBeInTheDocument();
    });
});
