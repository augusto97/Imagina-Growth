import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { type ReactNode, useState } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { type ConversationListQuery, type ListFilters, listQuery } from './api';
import { ChatMessages } from './ChatMessages';
import { ConversationListPane, DEFAULT_FILTERS } from './ConversationListPane';
import { addHistoryPage, mergeListPages, withHistory } from './lib';
import type { ChatHistoryPage, ChatMessage, ConversationDetail, ConversationList, ConversationNote, ConversationSummary } from './types';

/* La bandeja por páginas (0.26.1): la lista pide la siguiente con el cursor del hub y el chat carga los mensajes
 * anteriores sin repetir nada y sin perder lo que salió de la ventana mientras se leía. */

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

function summary(id: string): ConversationSummary {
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
        unread_count: 0,
        last_message_at: '2026-12-10T15:00:00Z',
        awaiting_since: null,
        preview: null,
    } as unknown as ConversationSummary;
}

function page(ids: string[], next: string | null, unassigned = 40): ConversationList {
    return { data: ids.map(summary), next_before: next, counts: { mine: 0, unassigned, unread: 0 }, accounts: [], ai_agents: [] };
}

function msg(id: string, minute: number, text = `Mensaje ${id}`): ChatMessage {
    return {
        id,
        direction: 'in',
        kind: 'service',
        source: 'inbound',
        type: 'text',
        text,
        edited: false,
        template: null,
        status: 'received',
        author: null,
        attachments: [],
        failed_reason: null,
        media_url: null,
        at: `2026-12-10T15:${String(minute).padStart(2, '0')}:00Z`,
        delivered_at: null,
        read_at: null,
    };
}

function note(id: string, minute: number, body: string): ConversationNote {
    return { id, body, author: 'Dueño', by_ai: false, at: `2026-12-10T15:${String(minute).padStart(2, '0')}:00Z`, for_ai: false, active: false };
}

function chat(messages: ChatMessage[], patch: Partial<ConversationDetail> = {}): ConversationDetail {
    return {
        ...summary('cnv_1'),
        messages,
        has_more: true,
        next_before: '2026-12-10T15:10:00+00:00|msg_10',
        notes: [],
        events: [],
        ...patch,
    };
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
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('la lista por páginas', () => {
    it('pide la página siguiente con el cursor del hub', () => {
        expect(listQuery(DEFAULT_FILTERS, '2026-12-10T15:00:00+00:00|cnv_01')).toBe('?status=open&before=2026-12-10T15%3A00%3A00%2B00%3A00%7Ccnv_01');
        expect(listQuery(DEFAULT_FILTERS, null)).toBe('?status=open');
    });

    it('junta las páginas sin repetir chats, con los conteos de la primera y el cursor de la última', () => {
        // Al volver a pedir las páginas, un chat que subió (cnv_c) puede seguir en la de abajo: va una sola vez, arriba.
        const merged = mergeListPages({ pages: [page(['cnv_c', 'cnv_a', 'cnv_b'], 'x|cnv_b', 41), page(['cnv_c', 'cnv_d'], null, 7)] });
        expect(merged.data.map((c) => c.id)).toEqual(['cnv_c', 'cnv_a', 'cnv_b', 'cnv_d']);
        expect(merged.counts.unassigned).toBe(41);
        expect(merged.next_before).toBeNull();
    });

    it('«Ver más conversaciones» pide la siguiente y dice que está cargando', async () => {
        const fetchNextPage = vi.fn();
        function Pane({ loading }: { loading: boolean }) {
            const [filters, setFilters] = useState<ListFilters>(DEFAULT_FILTERS);
            const list: ConversationListQuery = {
                data: page(['cnv_a', 'cnv_b'], 'x|cnv_b'),
                isPending: false,
                isError: false,
                error: null,
                refetch: vi.fn(),
                hasNextPage: true,
                isFetchingNextPage: loading,
                fetchNextPage,
            };
            return <ConversationListPane selected={undefined} onSelect={() => undefined} list={list} filters={filters} onFiltersChange={setFilters} />;
        }
        const { rerender } = render(wrap(<Pane loading={false} />));
        await userEvent.setup().click(screen.getByRole('button', { name: 'Ver más conversaciones' }));
        expect(fetchNextPage).toHaveBeenCalledTimes(1);

        rerender(wrap(<Pane loading />));
        const busy = screen.getByRole('button', { name: 'Cargando más conversaciones…' });
        expect(busy).toBeDisabled();
        expect(busy.getAttribute('aria-busy')).toBe('true');
    });

    it('sin más páginas no ofrece cargar más', () => {
        const list: ConversationListQuery = { data: page(['cnv_a'], null), isPending: false, isError: false, error: null, refetch: vi.fn(), hasNextPage: false };
        render(wrap(<ConversationListPane selected={undefined} onSelect={() => undefined} list={list} filters={DEFAULT_FILTERS} onFiltersChange={() => undefined} />));
        expect(screen.queryByRole('button', { name: 'Ver más conversaciones' })).toBeNull();
    });
});

describe('los mensajes anteriores', () => {
    const shown = chat([msg('msg_10', 10), msg('msg_11', 11)], { notes: [note('cnn_new', 11, 'Nota nueva')] });
    const older: ChatHistoryPage = {
        messages: [msg('msg_08', 8), msg('msg_09', 9)],
        notes: [note('cnn_old', 8, 'Nota vieja')],
        events: [],
        has_more: false,
        next_before: null,
    };

    it('lo anterior se junta sin repetir y sin hueco cuando llegan mensajes nuevos', () => {
        const history = addHistoryPage(null, shown, older);
        // Llegó msg_12 y el chat corrió su ventana: msg_10 ya no viene en el chat, pero sigue a la vista.
        const later = chat([msg('msg_11', 11), msg('msg_12', 12)], { notes: [note('cnn_new', 11, 'Nota nueva')] });
        const view = withHistory(later, history);
        expect(view.messages.map((m) => m.id)).toEqual(['msg_08', 'msg_09', 'msg_10', 'msg_11', 'msg_12']);
        expect(view.notes.map((n) => n.id).sort()).toEqual(['cnn_new', 'cnn_old']);
        expect(view.hasMore).toBe(false);
    });

    it('lo que se está enviando no queda guardado como anterior', () => {
        const sending = chat([msg('msg_10', 10), { ...msg('tmp_abc', 12, 'Hola'), direction: 'out', status: 'sending' }]);
        const history = addHistoryPage(null, sending, older);
        expect(history.messages.map((m) => m.id)).toEqual(['msg_08', 'msg_09', 'msg_10']);
    });

    it('«Ver mensajes anteriores» los trae con el cursor del chat y deja de ofrecerse al llegar al principio', async () => {
        const get = vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve(path === '/api/me' ? me : older));
        render(wrap(<ChatMessages c={shown} />));
        expect(screen.queryByText('Mensaje msg_08')).toBeNull();
        await userEvent.setup().click(screen.getByRole('button', { name: 'Ver mensajes anteriores' }));
        await waitFor(() => expect(screen.getByText('Mensaje msg_08')).toBeTruthy());
        expect(get).toHaveBeenCalledWith('/api/w/ws_1/inbox/conversations/cnv_1/history?before=2026-12-10T15%3A10%3A00%2B00%3A00%7Cmsg_10');
        expect(screen.getByText('Nota vieja')).toBeTruthy();
        expect(screen.getByText('Mensaje msg_11')).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'Ver mensajes anteriores' })).toBeNull();
    });

    it('sin más mensajes no ofrece cargar los anteriores', () => {
        render(wrap(<ChatMessages c={chat([msg('msg_10', 10)], { has_more: false, next_before: null })} />));
        expect(screen.queryByRole('button', { name: 'Ver mensajes anteriores' })).toBeNull();
    });
});
