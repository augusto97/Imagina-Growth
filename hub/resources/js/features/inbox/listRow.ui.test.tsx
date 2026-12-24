import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, render, screen, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import type { ConversationListQuery } from './api';
import { ConversationListPane, DEFAULT_FILTERS } from './ConversationListPane';
import type { ConversationList, ConversationSummary } from './types';
import { useUnsentStore } from './unsent';

/* La fila de la lista (0.84.0): el tiempo corre aunque el chat no cambie, lo que no salió se ve sin abrir el chat y las
 * vistas son botones que se prenden (antes decían ser pestañas de algo que no existía). */

const NOW = new Date('2026-12-23T15:00:00Z');

const workspace = {
    id: 'ws_1', name: 'Envíos La 14', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active', role: 'owner',
    abilities: ['viewWorkspace', 'useInbox', 'manageInbox'], capabilities: { store: true, services: false },
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueño', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;

const row = {
    id: 'cnv_1', contact: { id: 'cnt_1', name: 'Laura Gómez', relationship: null }, channel: 'whatsapp', window_state: 'open', status: 'open', assignee: null, labels: [], intent: null, ai_mode: 'off',
    ai_hold: null, unread_count: 0, last_message_at: NOW.toISOString(), awaiting_since: NOW.toISOString(), waiting_since: NOW.toISOString(), preview: { direction: 'in', type: 'text', text: '¿Tienen azul?' },
} as unknown as ConversationSummary;

const list = { data: [row], next_before: null, next_waiting: null, counts: { mine: 2, unassigned: 0, unread: 0, needs_person: 3 }, accounts: [], ai_agents: [] } as unknown as ConversationList;
const query: ConversationListQuery = { data: list, isPending: false, isError: false, error: null, refetch: () => undefined };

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

const mount = () => render(wrap(<ConversationListPane selected={undefined} onSelect={() => undefined} list={query} filters={DEFAULT_FILTERS} onFiltersChange={() => undefined} />));
const theRow = () => screen.getByRole('button', { name: /Laura Gómez/ });

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    Element.prototype.scrollIntoView = vi.fn();
    vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve(path === '/api/me' ? me : { data: [] }));
});

afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.restoreAllMocks();
    useUnsentStore.setState({ chats: {} });
});

describe('la fila de un chat', () => {
    it('la espera avanza sola, sin que el chat cambie (se quedaba congelada)', () => {
        vi.useFakeTimers({ toFake: ['Date', 'setInterval', 'clearInterval'] });
        vi.setSystemTime(NOW);
        mount();
        expect(theRow()).not.toHaveTextContent('12 min');
        act(() => void vi.advanceTimersByTime(12 * 60_000));
        expect(theRow()).toHaveTextContent(/12\s*min/);
    });

    it('cuánto espera es lo que dice el hub, el mismo tiempo de «Ahora»: también si la IA lo pasó y le siguió contestando, o si no pudo responder', () => {
        const ago = (minutes: number) => new Date(Date.now() - minutes * 60_000 - 5_000).toISOString();
        const show = (over: Partial<ConversationSummary>) =>
            wrap(<ConversationListPane selected={undefined} onSelect={() => undefined} list={{ ...query, data: { ...list, data: [{ ...row, ...over }] } }} filters={DEFAULT_FILTERS} onFiltersChange={() => undefined} />);
        const { rerender } = render(show({ ai_mode: 'auto', ai_hold: 'handoff', awaiting_since: null, waiting_since: ago(43) }));
        expect(theRow()).toHaveTextContent('Necesita a una persona · 43 min');
        rerender(show({ ai_mode: 'auto', ai_hold: null, awaiting_since: ago(20), waiting_since: ago(20) }));
        expect(theRow()).toHaveTextContent('espera hace 20 min');
        // Todavía le toca a la IA, o ya le respondieron.
        rerender(show({ ai_mode: 'auto', ai_hold: null, awaiting_since: ago(1), waiting_since: null }));
        expect(theRow()).not.toHaveTextContent('espera');
    });

    it('dice que un mensaje no salió, y deja de decirlo mientras se reintenta', () => {
        mount();
        expect(theRow()).toHaveTextContent('¿Tienen azul?');
        const item = { clientId: 'x1', body: { type: 'text' as const, text: 'Sí, hay azul' }, keepAi: false, quote: null, reason: 'Sin conexión', at: NOW.toISOString() };
        act(() => useUnsentStore.setState({ chats: { cnv_1: [item] } }));
        expect(theRow()).toHaveTextContent('No salió tu mensaje');
        expect(theRow()).not.toHaveTextContent('¿Tienen azul?');
        act(() => useUnsentStore.setState({ chats: { cnv_1: [] } })); // «Reintentar» lo saca de aquí
        expect(theRow()).not.toHaveTextContent('No salió tu mensaje');
    });

    it('lo que WhatsApp o Meta rechazaron se marca igual, y dice «tu mensaje» solo si lo escribió quien mira', () => {
        const undelivered = (author: { kind: string; name: string | null } | null, by: string | null = null) =>
            ({ ...list, data: [{ ...row, preview: { direction: 'out', type: 'text', text: 'Ya sale', by, author, at: NOW.toISOString(), undelivered: 'Ese número no tiene WhatsApp.' } }] }) as unknown as ConversationList;
        const show = (data: ConversationList) => wrap(<ConversationListPane selected={undefined} onSelect={() => undefined} list={{ ...query, data }} filters={DEFAULT_FILTERS} onFiltersChange={() => undefined} />);
        const { rerender } = render(show(undelivered({ kind: 'me', name: null })));
        expect(theRow()).toHaveTextContent('No salió tu mensaje');
        expect(theRow()).not.toHaveTextContent('Ya sale');
        rerender(show(undelivered(null, 'ai')));
        expect(theRow()).toHaveTextContent('No salió el mensaje');
        rerender(show(undelivered({ kind: 'user', name: 'Camila' })));
        expect(theRow()).toHaveTextContent('No salió el mensaje');
    });

    it('se puede volver a ella desde la caja de escribir', () => {
        mount();
        expect(document.getElementById('chat-row-cnv_1')).toBe(theRow());
    });
});

describe('las vistas de la lista', () => {
    it('son botones que se prenden, y se llaman como lo que se lee', () => {
        mount();
        const views = screen.getByRole('group', { name: 'Vistas' });
        expect(within(views).queryByRole('tab')).toBeNull();
        const all = within(views).getByRole('button', { name: 'Todas' });
        expect(all).toHaveAttribute('aria-pressed', 'true');
        // Quien dicta lo que ve («Esperan») tiene que encontrar el botón; el texto completo queda de descripción.
        const waiting = within(views).getByRole('button', { name: /^Esperan/ });
        expect(waiting).toHaveTextContent('3');
        expect(waiting).toHaveAttribute('title', 'Necesitan a una persona');
        expect(waiting).toHaveAttribute('aria-pressed', 'false');
    });
});
