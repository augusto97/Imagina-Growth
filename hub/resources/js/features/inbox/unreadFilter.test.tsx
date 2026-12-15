import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { type ReactNode, useState } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { type ConversationListQuery, type ListFilters, listQuery } from './api';
import { activeFilterCount, keepOpened, narrowed, withKept } from './calm';
import { ConversationListPane, DEFAULT_FILTERS } from './ConversationListPane';
import type { ConversationList, ConversationSummary } from './types';

/* «No leídos» en la lista (0.59.1): un botón junto a la búsqueda que se suma a la vista y a los filtros, con el número de
 * lo que se ve; el chat abierto desde esa lista se queda en su lugar mientras esté abierto, como en WhatsApp. */

const workspace = {
    id: 'ws_1',
    name: 'Envíos La 14',
    slug: 'envios',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'useInbox', 'manageInbox'],
    capabilities: { store: true, services: false },
    requires_two_factor: false,
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Dueño', email: 'dueno@imagina.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

function summary(id: string, unread = 0): ConversationSummary {
    return {
        id,
        contact: { id: `cnt_${id}`, name: `Cliente ${id}`, relationship: null },
        channel: 'whatsapp',
        window_state: 'open',
        status: 'open',
        assignee: null,
        labels: [],
        intent: null,
        ai_mode: 'off',
        ai_hold: null,
        unread_count: unread,
        last_message_at: '2026-12-15T15:00:00Z',
        awaiting_since: null,
        preview: null,
    } as unknown as ConversationSummary;
}

function list(rows: ConversationSummary[], counts: Partial<ConversationList['counts']> = {}): ConversationList {
    return { data: rows, next_before: null, next_waiting: null, counts: { mine: 0, unassigned: 0, unread: 0, ...counts }, accounts: [], ai_agents: [] };
}

function query(data: ConversationList): ConversationListQuery {
    return { data, isPending: false, isError: false, error: null, refetch: () => undefined };
}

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

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    Element.prototype.scrollIntoView = vi.fn();
    vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve(path === '/api/me' ? me : { data: [] }));
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('el filtro en la API y en la lista', () => {
    it('va a la API como `unread=1`, recorta la lista y no cuenta en el número de «Filtros» (está a la vista)', () => {
        expect(listQuery({ ...DEFAULT_FILTERS, unread: true })).toBe('?status=open&unread=1');
        expect(listQuery({ ...DEFAULT_FILTERS, view: 'mine', unread: true })).toBe('?view=mine&status=open&unread=1');
        expect(listQuery(DEFAULT_FILTERS)).toBe('?status=open');
        expect(narrowed({ ...DEFAULT_FILTERS, unread: true })).toBe(true);
        expect(activeFilterCount({ ...DEFAULT_FILTERS, unread: true })).toBe(0);
    });

    it('deja el chat abierto en su lugar, ya leído, hasta abrir otro o quitar el filtro', () => {
        const a = summary('cnv_a', 2);
        const b = summary('cnv_b', 1);
        const c = summary('cnv_c', 4);
        const kept = keepOpened(null, [a, b, c], 'cnv_b', true);
        expect(kept).toEqual({ row: b, index: 1 });
        // Nada cambió: el mismo objeto (no vuelve a pintar).
        expect(keepOpened(kept, [a, b, c], 'cnv_b', true)).toBe(kept);
        // El hub ya no lo manda (se leyó): sigue en su lugar, sin el número.
        expect(keepOpened(kept, [a, c], 'cnv_b', true)).toBe(kept);
        expect(withKept([a, c], kept).map((r) => [r.id, r.unread_count])).toEqual([
            ['cnv_a', 2],
            ['cnv_b', 0],
            ['cnv_c', 4],
        ]);
        // Si quedaron menos, va al final; si el hub lo manda, no se repite.
        expect(withKept([], kept).map((r) => r.id)).toEqual(['cnv_b']);
        expect(withKept([a, b, c], kept)).toEqual([a, b, c]);
        // Otro chat, sin chat o sin el filtro: sale.
        expect(keepOpened(kept, [a, c], 'cnv_a', true)).toEqual({ row: a, index: 0 });
        expect(keepOpened(kept, [a, c], 'cnv_x', true)).toBeNull();
        expect(keepOpened(kept, [a, c], undefined, true)).toBeNull();
        expect(keepOpened(kept, [a, b, c], 'cnv_b', false)).toBeNull();
        // Mientras la lista carga, se queda.
        expect(keepOpened(kept, undefined, 'cnv_b', true)).toBe(kept);
    });
});

describe('el botón «No leídos» en el escritorio', () => {
    it('está junto a la búsqueda con su número, se prende y se apaga y se suma a la vista', async () => {
        let last: ListFilters = DEFAULT_FILTERS;
        function Pane() {
            const [filters, setFilters] = useState<ListFilters>({ ...DEFAULT_FILTERS, view: 'mine' });
            last = filters;
            return (
                <ConversationListPane
                    selected={undefined}
                    onSelect={() => undefined}
                    list={query(list([summary('cnv_a', 2)], { unread_view: 3 }))}
                    filters={filters}
                    onFiltersChange={setFilters}
                />
            );
        }
        render(wrap(<Pane />));
        const toggle = screen.getByRole('button', { name: 'No leídos (3 chats)' });
        expect(toggle).toHaveAttribute('aria-pressed', 'false');
        expect(toggle).toHaveTextContent('No leídos3');
        await userEvent.click(toggle);
        await waitFor(() => expect(last.unread).toBe(true));
        expect(last.view).toBe('mine');
        expect(screen.getByRole('button', { name: 'No leídos (3 chats)' })).toHaveAttribute('aria-pressed', 'true');
        await userEvent.click(screen.getByRole('button', { name: 'No leídos (3 chats)' }));
        await waitFor(() => expect(last.unread).toBeUndefined());
    });

    it('sin chats sin leer dice «No leídos» sin número', () => {
        render(wrap(<ConversationListPane selected={undefined} onSelect={() => undefined} list={query(list([summary('cnv_a')], { unread_view: 0 }))} filters={DEFAULT_FILTERS} onFiltersChange={() => undefined} />));
        expect(screen.getByRole('button', { name: 'No leídos' })).toHaveTextContent(/^No leídos$/);
    });

    it('el chat que se abre desde «No leídos» se queda en la lista mientras está abierto', () => {
        const filters: ListFilters = { ...DEFAULT_FILTERS, unread: true };
        const a = summary('cnv_a', 2);
        const b = summary('cnv_b', 1);
        const props = { onSelect: () => undefined, filters, onFiltersChange: () => undefined };
        const { rerender } = render(wrap(<ConversationListPane {...props} selected="cnv_b" list={query(list([a, b], { unread_view: 2 }))} />));
        const items = () => within(screen.getByRole('list', { name: 'Conversaciones' })).getAllByRole('button', { name: /Cliente/ });
        expect(items()).toHaveLength(2);
        // Al abrirlo se lee: el hub ya no lo manda, pero sigue ahí y sin el número.
        rerender(wrap(<ConversationListPane {...props} selected="cnv_b" list={query(list([a], { unread_view: 1 }))} />));
        expect(items().map((el) => el.getAttribute('data-conversation'))).toEqual(['cnv_a', 'cnv_b']);
        expect(screen.queryByLabelText('1 sin leer')).not.toBeInTheDocument();
        expect(screen.getByLabelText('2 sin leer')).toBeInTheDocument();
        // Al abrir otro, sale.
        rerender(wrap(<ConversationListPane {...props} selected="cnv_a" list={query(list([a], { unread_view: 1 }))} />));
        expect(items().map((el) => el.getAttribute('data-conversation'))).toEqual(['cnv_a']);
    });

    it('sin nada por leer dice que todo está al día y deja ver también los leídos', async () => {
        let last: ListFilters = { ...DEFAULT_FILTERS, unread: true };
        function Pane() {
            const [filters, setFilters] = useState<ListFilters>({ ...DEFAULT_FILTERS, unread: true });
            last = filters;
            return <ConversationListPane selected={undefined} onSelect={() => undefined} list={query(list([], { unread_view: 0 }))} filters={filters} onFiltersChange={setFilters} />;
        }
        render(wrap(<Pane />));
        expect(screen.getByText('¡Todo al día!')).toBeInTheDocument();
        expect(screen.getByText('No hay mensajes sin leer en esta lista.')).toBeInTheDocument();
        await userEvent.click(screen.getByRole('button', { name: 'Ver también los leídos' }));
        await waitFor(() => expect(last.unread).toBeUndefined());
    });
});

describe('«No leídos» en el celular', () => {
    it('va en la hoja de la vista y el botón de arriba lo dice', async () => {
        vi.stubGlobal('matchMedia', (q: string) => ({ matches: q.includes('max-width: 767px'), media: q, addEventListener: () => undefined, removeEventListener: () => undefined }));
        let last: ListFilters = DEFAULT_FILTERS;
        function Pane() {
            const [filters, setFilters] = useState<ListFilters>(DEFAULT_FILTERS);
            last = filters;
            return (
                <ConversationListPane
                    selected={undefined}
                    onSelect={() => undefined}
                    list={query(list([summary('cnv_a', 1)], { unread_view: 5 }))}
                    filters={filters}
                    onFiltersChange={setFilters}
                />
            );
        }
        render(wrap(<Pane />));
        // Arriba solo la búsqueda y el botón de la vista.
        expect(screen.queryByRole('button', { name: 'No leídos (5 chats)' })).not.toBeInTheDocument();
        await userEvent.click(screen.getByRole('button', { name: 'Vista y filtros: Todas' }));
        const sheet = await screen.findByRole('dialog', { name: 'Vista y filtros' });
        await userEvent.click(within(sheet).getByRole('button', { name: 'No leídos (5 chats)' }));
        await waitFor(() => expect(last.unread).toBe(true));
        await userEvent.click(within(sheet).getByRole('button', { name: 'Ver las conversaciones' }));
        await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
        const button = screen.getByRole('button', { name: 'Vista y filtros: Todas. No leídos' });
        expect(button).toHaveTextContent('Todas · No leídos');
    });
});
