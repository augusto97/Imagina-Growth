import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import type { ConversationListQuery } from './api';
import { ConversationListPane, DEFAULT_FILTERS } from './ConversationListPane';
import type { ConversationList, ConversationSummary, InboxView } from './types';

/* «Devolver varios a la IA» (0.77.0): en la vista de los que esperan a una persona, elegir varios chats y devolverlos de
 * una vez. */

const workspace = {
    id: 'ws_1',
    name: 'Envíos La 14',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    role: 'agent',
    abilities: ['viewWorkspace', 'useInbox'],
    capabilities: { store: true, services: false },
} as unknown as Workspace;

const me = { user: { id: 'usr_1', name: 'Laura', email: 'laura@imagina.co', locale: 'es-CO', is_platform_admin: false }, workspaces: [workspace], require_two_factor: false } as never;

function row(id: string, hold: string): ConversationSummary {
    return {
        id,
        contact: { id: `cnt_${id}`, name: `Cliente ${id}`, relationship: null },
        channel: 'whatsapp',
        status: 'open',
        assignee: null,
        labels: [],
        intent: null,
        ai_mode: 'off',
        ai_hold: hold,
        unread_count: 0,
        last_message_at: '2026-12-10T15:00:00Z',
        awaiting_since: null,
        preview: null,
    } as unknown as ConversationSummary;
}

let agentOn = true;

function show(view: InboxView, rows = [row('cnv_a', 'handoff'), row('cnv_b', 'handoff'), row('cnv_c', 'review')]) {
    const onSelect = vi.fn();
    const data = { data: rows, next_before: null, next_waiting: null, counts: { mine: 0, unassigned: 0, unread: 0 }, accounts: [], ai_agents: [] } as unknown as ConversationList;
    const list: ConversationListQuery = { data, isPending: false, isError: false, error: null, refetch: () => undefined };
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <ConversationListPane selected={undefined} onSelect={onSelect} list={list} filters={{ ...DEFAULT_FILTERS, view }} onFiltersChange={() => undefined} />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
    return onSelect;
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    agentOn = true;
    vi.spyOn(api, 'get').mockImplementation((path: string) =>
        Promise.resolve(path.endsWith('/agent/settings') ? { settings: { enabled: agentOn, default_mode: 'auto' } } : path === '/api/me' ? me : { data: [] }),
    );
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('devolver varios chats a la IA', () => {
    it('se eligen tocando las filas y se devuelven de una vez', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ returned: 1, skipped: 0 });
        const onSelect = show('needs_person');
        await userEvent.click(await screen.findByRole('button', { name: 'Devolver varios a la IA' }));
        expect(screen.getByRole('button', { name: 'Devolver a la IA' })).toBeDisabled();
        // Solo los que ella pasó: el que espera una aprobación no se puede elegir.
        expect(screen.getAllByRole('checkbox')).toHaveLength(2);
        const box = screen.getByRole('checkbox', { name: /Cliente cnv_b/ });
        await userEvent.click(box);
        expect(onSelect).not.toHaveBeenCalled();
        expect(box).toHaveAttribute('aria-checked', 'true');
        await userEvent.click(screen.getByRole('button', { name: 'Devolver 1 chat a la IA' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/inbox/conversations/give-back', { conversations: ['cnv_b'] }));
        // Al terminar, las filas vuelven a abrir el chat.
        await waitFor(() => expect(screen.queryAllByRole('checkbox')).toHaveLength(0));
        await userEvent.click(screen.getByRole('button', { name: /Cliente cnv_a/ }));
        expect(onSelect).toHaveBeenCalledWith('cnv_a');
    });

    it('«Elegir todos» los marca todos y «Cancelar» sale sin cambiar nada', async () => {
        const post = vi.spyOn(api, 'post');
        show('needs_person');
        await userEvent.click(await screen.findByRole('button', { name: 'Devolver varios a la IA' }));
        await userEvent.click(screen.getByRole('button', { name: 'Elegir todos' }));
        expect(screen.getByRole('button', { name: 'Devolver 2 chats a la IA' })).toBeEnabled();
        await userEvent.click(screen.getByRole('button', { name: 'Cancelar' }));
        expect(screen.queryAllByRole('checkbox')).toHaveLength(0);
        expect(post).not.toHaveBeenCalled();
    });

    it('no se ofrece en otra vista, con un solo chat ni con el agente apagado', async () => {
        show('all');
        expect(screen.queryByRole('button', { name: 'Devolver varios a la IA' })).toBeNull();
        cleanup();
        show('needs_person', [row('cnv_a', 'handoff'), row('cnv_c', 'review')]);
        expect(screen.queryByRole('button', { name: 'Devolver varios a la IA' })).toBeNull();
        cleanup();
        agentOn = false;
        show('needs_person');
        await waitFor(() => expect(api.get).toHaveBeenCalledWith('/api/w/ws_1/agent/settings', expect.anything()));
        expect(screen.queryByRole('button', { name: 'Devolver varios a la IA' })).toBeNull();
    });
});
