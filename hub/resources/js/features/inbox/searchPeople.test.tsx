import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { type ReactNode, useState } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { blockedByError, showingStale } from '@/lib/staleQuery';
import type { ConversationListQuery, ListFilters } from './api';
import { activeFilterCount, withSearch } from './calm';
import { ChatPane } from './ChatPane';
import { ConversationListPane, DEFAULT_FILTERS } from './ConversationListPane';
import type { ConversationDetail, ConversationList, ConversationSummary } from './types';

/* 0.78.0: buscar a una persona mira también sus chats cerrados, y una actualización que falla no borra lo que hay en pantalla. */

const workspace = {
    id: 'ws_1', name: 'Envíos La 14', slug: 'envios', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active',
    role: 'owner', abilities: ['viewWorkspace', 'useInbox', 'manageInbox'], capabilities: { store: true, services: false }, requires_two_factor: false,
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueño', email: 'dueno@imagina.co' }, workspaces: [workspace], require_two_factor: false };

const row = (id: string, status = 'open') =>
    ({
        id, contact: { id: `cnt_${id}`, name: `Cliente ${id}`, relationship: null }, channel: 'whatsapp', window_state: 'open', status, assignee: null, labels: [], intent: null,
        ai_mode: 'off', ai_hold: null, unread_count: 0, last_message_at: '2026-12-15T15:00:00Z', awaiting_since: null, preview: null,
    }) as unknown as ConversationSummary;
const list = (rows: ConversationSummary[]): ConversationList => ({ data: rows, next_before: null, next_waiting: null, counts: { mine: 0, unassigned: 0, unread: 0 }, accounts: [], ai_agents: [] });
const query = (data: ConversationList, over: Partial<ConversationListQuery> = {}): ConversationListQuery => ({ data, isPending: false, isError: false, error: null, refetch: () => undefined, ...over });

function wrap(node: ReactNode, client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })) {
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me: me as never }}>
                    <TooltipProvider>{node}</TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    Element.prototype.scrollIntoView = vi.fn();
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('buscar a una persona', () => {
    it('pasa de «Abiertas» a «Todas» y vuelve al borrar, sin contar como filtro ni pisar lo elegido', () => {
        const searching = withSearch(DEFAULT_FILTERS, 'María');
        expect(searching).toMatchObject({ q: 'María', status: 'all', widened: true });
        expect(activeFilterCount(searching)).toBe(0);
        expect(withSearch(searching, 'María R')).toMatchObject({ q: 'María R', status: 'all' });
        expect(withSearch(searching, '')).toEqual({ ...DEFAULT_FILTERS });
        // «Cerradas» la eligió la persona: se respeta, y «Todas» no cambia al borrar.
        expect(withSearch({ ...DEFAULT_FILTERS, status: 'closed' }, 'María').status).toBe('closed');
        const all: ListFilters = { ...DEFAULT_FILTERS, status: 'all' };
        expect(withSearch(withSearch(all, 'María'), '').status).toBe('all');
    });

    it('la fila dice si el chat está cerrado y, sin resultados, se borra solo la búsqueda', async () => {
        vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve(path === '/api/me' ? me : { data: [] }));
        const seen: ListFilters[] = [];
        function Host({ rows }: { rows: ConversationSummary[] }) {
            const [filters, setFilters] = useState<ListFilters>(DEFAULT_FILTERS);
            seen.push(filters);
            return <ConversationListPane selected={undefined} onSelect={() => undefined} list={query(list(filters.q === 'nadie' ? [] : rows))} filters={filters} onFiltersChange={setFilters} />;
        }
        render(wrap(<Host rows={[row('a', 'closed'), row('b')]} />));
        expect(screen.queryByText('Cerrada')).toBeNull();
        const box = screen.getByRole('textbox');
        await userEvent.type(box, 'maria');
        await waitFor(() => expect(seen.at(-1)).toMatchObject({ q: 'maria', status: 'all' }));
        expect(screen.getAllByText('Cerrada')).toHaveLength(1);

        await userEvent.clear(box);
        await userEvent.type(box, 'nadie');
        expect(await screen.findByText('No encontramos a nadie con «nadie».')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Quitar filtros' })).toBeNull();
        await userEvent.click(screen.getByRole('button', { name: 'Borrar la búsqueda' }));
        expect(box).toHaveValue('');
        expect(seen.at(-1)).toMatchObject({ q: '', status: 'open' });
    });

    it('«Quitar filtros» deja lo escrito en el buscador', async () => {
        vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve(path === '/api/me' ? me : { data: [] }));
        let last: ListFilters = DEFAULT_FILTERS;
        function Host() {
            const [filters, setFilters] = useState<ListFilters>({ ...DEFAULT_FILTERS, view: 'mine', q: 'ana', status: 'all', widened: true });
            last = filters;
            return <ConversationListPane selected={undefined} onSelect={() => undefined} list={query(list([]))} filters={filters} onFiltersChange={setFilters} />;
        }
        render(wrap(<Host />));
        await userEvent.click(screen.getByRole('button', { name: 'Quitar filtros' }));
        expect(last).toMatchObject({ view: 'all', q: 'ana', status: 'all' });
        expect(screen.getByRole('textbox')).toHaveValue('ana');
    });
});

describe('una actualización que falla', () => {
    it('solo tapa la pantalla si no hay nada que mostrar o la respuesta es definitiva', () => {
        const server = new ApiError(503, 'server', '');
        expect(blockedByError({ isError: true, data: undefined, error: server })).toBe(true);
        expect(blockedByError({ isError: true, data: {}, error: server })).toBe(false);
        expect(showingStale({ isError: true, data: {}, error: server })).toBe(true);
        expect(blockedByError({ isError: true, data: {}, error: new ApiError(404, 'not_found', '') })).toBe(true);
        expect(showingStale({ isError: false, data: {}, error: null })).toBe(false);
    });

    it('la lista sigue a la vista y lo dice en una línea', () => {
        vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve(path === '/api/me' ? me : { data: [] }));
        render(
            wrap(
                <ConversationListPane
                    selected={undefined}
                    onSelect={() => undefined}
                    list={query(list([row('a')]), { isError: true, error: new ApiError(500, 'server', '') })}
                    filters={DEFAULT_FILTERS}
                    onFiltersChange={() => undefined}
                />,
            ),
        );
        expect(screen.getByText('Cliente a')).toBeInTheDocument();
        expect(screen.getByRole('status')).toHaveTextContent('Sin conexión, reintentando');
    });

    it('el chat conserva la nota que se está escribiendo', async () => {
        const detail = {
            ...row('cnv_1'), window_open: true, window_expires_at: new Date(Date.now() + 20 * 3_600_000).toISOString(), messages: [], has_more: false, notes: [], events: [],
            account: { name: 'WhatsApp', provider: 'meta_cloud', official: true, templates: true, buttons: true, media: true, media_types: ['image'], options_as: 'buttons' },
        } as unknown as ConversationDetail;
        let fail = false;
        vi.spyOn(api, 'get').mockImplementation((path: string) => {
            if (path === '/api/me') return Promise.resolve(me);
            if (path.endsWith('/conversations/cnv_1')) return fail ? Promise.reject(new ApiError(502, 'server', '')) : Promise.resolve(detail);
            return Promise.resolve(path.endsWith('/later') ? { reminders: [], scheduled: [], presets: [] } : { data: [] });
        });
        const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
        render(wrap(<ChatPane id="cnv_1" onBack={() => undefined} onTogglePanel={() => undefined} />, client));
        await userEvent.click(await screen.findByRole('tab', { name: 'Nota interna' }));
        await userEvent.type(screen.getByRole('textbox', { name: 'Agregar nota' }), 'pide rebaja');
        fail = true;
        await client.invalidateQueries({ queryKey: ['ws', 'ws_1', 'inbox', 'conversation', 'cnv_1'] });
        expect(await screen.findByText('Sin conexión, reintentando…')).toBeInTheDocument();
        expect(screen.getByDisplayValue('pide rebaja')).toBeInTheDocument();
        expect(screen.getByRole('tab', { name: 'Nota interna' })).toHaveAttribute('aria-selected', 'true');
    });
});
