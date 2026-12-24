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
import { ChatPane } from './ChatPane';
import { ConversationListPane, DEFAULT_FILTERS } from './ConversationListPane';
import { aiChatState, eventLine, previewAuthor } from './lib';
import type { ChatEvent, ConversationDetail, ConversationList, ConversationSummary } from './types';

/* Un chat que tiene otro asistente (0.87.0), por ejemplo el agente de IA de Meta: el chat dice qué pasa y cómo recuperarlo, lo que
 * contestó se ve como «Otro asistente» y lo que Meta no dejó salir lo explica. */

const workspace = {
    id: 'ws_1', name: 'Mi negocio', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, role: 'owner',
    abilities: ['viewWorkspace', 'useInbox', 'manageInbox', 'manageWorkspace'], capabilities: { store: false, services: true },
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Ana', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;

const at = '2026-12-23T15:20:00Z';
const account = { name: 'WhatsApp', provider: 'meta_cloud', official: true, templates: true, buttons: true, media: true, options_as: 'buttons', status: 'active', problem: null, other_assistant: null };
const all = { level: 'all', since: at, visible: true, quiet: false };
const chat = (over: object = {}) =>
    ({
        id: 'cnv_1', contact: { id: 'cnt_1', name: 'Laura', relationship: null }, channel: 'whatsapp', window_state: 'open', human_agent_until: null, status: 'open', assignee: null, labels: [],
        intent: null, ai_mode: 'auto', ai_hold: null, handoff_reason: null, unread_count: 0, last_message_at: at, awaiting_since: null, window_expires_at: new Date(Date.now() + 72_000_000).toISOString(),
        window_open: true, first_response_seconds: null, preview: null, account, messages: [], has_more: false, notes: [], events: [], blocked: null, ad: null, other_assistant: null, ...over,
    }) as unknown as ConversationDetail;
const message = (over: object) => ({
    id: 'msg_1', direction: 'out', kind: 'service', source: 'inbox', type: 'text', text: 'Hola, soy el asistente', edited: false, template: null, status: 'delivered', author: null, attachments: [], failed_reason: null,
    media_url: null, at, delivered_at: null, read_at: null, ...over,
});

let current: ConversationDetail;
const mount = (node: ReactNode) =>
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <TooltipProvider>{node}</TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
const pane = async (c: ConversationDetail) => {
    current = c;
    mount(<ChatPane id="cnv_1" onBack={vi.fn()} onTogglePanel={vi.fn()} />);
    await screen.findByRole('log');
};

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    localStorage.clear();
    Element.prototype.scrollIntoView = vi.fn();
    vi.spyOn(api, 'get').mockImplementation((path: string) =>
        Promise.resolve(
            path === '/api/me' ? me
                : path.endsWith('/conversations/cnv_1') ? current
                : path.endsWith('/later') ? { data: { reminders: [], scheduled: [], presets: [] } }
                : path.endsWith('/inbox/conversations') || path.includes('/inbox/conversations?') ? { data: [], ai_agent: { enabled: true }, ai_agents: [], accounts: [] }
                : { data: [] },
        ),
    );
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('el chat que contesta otro asistente', () => {
    it('lo dice arriba, sin decir que la IA lo atiende, y abre los pasos', async () => {
        const user = userEvent.setup();
        await pane(chat({ other_assistant: at }));
        const bar = screen.getByRole('status', { name: 'Otro asistente está contestando este chat' });
        expect(bar).toHaveTextContent('Tu agente y tus automatizaciones no responden aquí');
        expect(bar).toHaveTextContent('puede que Meta no deje salir el mensaje');
        expect(screen.queryByText('La IA atiende este chat')).toBeNull();
        // Una persona sí puede escribir: el editor no se bloquea.
        expect(screen.getByRole('textbox', { name: 'Mensaje' })).toBeEnabled();
        await user.click(within(bar).getByRole('button', { name: 'Cómo recuperarlo' }));
        expect(await screen.findByRole('dialog', { name: 'Cómo hacer que los chats vuelvan' })).toBeTruthy();
    });

    it('también en un chat personal, donde la IA no atiende y no hay barra', async () => {
        await pane(chat({ other_assistant: at, ai_mode: 'off', contact: { id: 'cnt_1', name: 'Mamá', relationship: 'family' } }));
        expect(screen.getByRole('status', { name: 'Otro asistente está contestando este chat' })).toBeTruthy();
    });

    it('cerrado o bloqueado no lo dice: ahí no contesta nadie', async () => {
        await pane(chat({ other_assistant: at, status: 'closed' }));
        expect(screen.queryByText(/Otro asistente está contestando/)).toBeNull();
        expect(screen.getByText('Chat cerrado')).toBeTruthy();
    });

    it('en los demás chats de ese número avisa que los mensajes nuevos pueden no llegar', async () => {
        await pane(chat({ account: { ...account, other_assistant: all } }));
        const notice = screen.getByRole('status', { name: 'Otro asistente está contestando en este número' });
        expect(notice).toHaveTextContent('Puede que lo nuevo que escriban tus clientes no te llegue');
        expect(within(notice).getByRole('button', { name: 'Cómo recuperarlo' })).toBeTruthy();
        cleanup();
        // Con solo algunos chats del otro, este sí es nuestro: no se dice nada.
        await pane(chat({ account: { ...account, other_assistant: { ...all, level: 'some' } } }));
        expect(screen.queryByText(/Otro asistente/)).toBeNull();
        cleanup();
        // Quien reparte los chats a propósito pidió que no le avisen más.
        await pane(chat({ account: { ...account, other_assistant: { ...all, quiet: true } } }));
        expect(screen.queryByText(/Otro asistente/)).toBeNull();
    });

    it('lo que contestó el otro se ve como «Otro asistente», no como tu equipo', async () => {
        await pane(chat({ other_assistant: at, messages: [message({ author: { kind: 'other', name: 'Otro asistente' } })] }));
        expect(within(screen.getByRole('log')).getByText('Otro asistente')).toBeTruthy();
    });

    it('lo que Meta no dejó salir dice por qué y qué hacer, sin ofrecer volver a mandarlo', async () => {
        const user = userEvent.setup();
        await pane(chat({
            other_assistant: at,
            messages: [message({ author: { kind: 'user', name: 'Ana' }, status: 'failed', failed_reason: '(#131070)', problem: { text: 'Meta no lo dejó salir porque otro asistente tiene este chat.', detail: '(#131070)', retry: false, fix: 'other_assistant' } })],
        }));
        const log = screen.getByRole('log');
        expect(log).toHaveTextContent('Meta no lo dejó salir porque otro asistente tiene este chat.');
        expect(within(log).queryByRole('button', { name: 'Volver a enviar' })).toBeNull();
        await user.click(within(log).getByRole('button', { name: 'Cómo recuperarlo' }));
        expect(await screen.findByRole('dialog', { name: 'Cómo hacer que los chats vuelvan' })).toBeTruthy();
    });
});

describe('la lista y las líneas del chat', () => {
    const row = { ...chat({ other_assistant: at }), preview: { direction: 'out', type: 'text', text: 'Con gusto te ayudo', by: null, author: { kind: 'other', name: 'Otro asistente' }, at } } as unknown as ConversationSummary;

    it('la fila dice quién contestó y que lo tiene otro, sin el robot de tu IA', async () => {
        const list = { data: [row], next_before: null, next_waiting: null, counts: {}, accounts: [], ai_agents: [] } as unknown as ConversationList;
        mount(<ConversationListPane selected={undefined} onSelect={() => undefined} list={{ data: list, isPending: false, isError: false, error: null, refetch: () => undefined }} filters={DEFAULT_FILTERS} onFiltersChange={() => undefined} />);
        const line = await waitFor(() => screen.getByRole('button', { name: /Laura/ }));
        expect(line).toHaveTextContent('Otro asistente: Con gusto te ayudo');
        expect(within(line).getByText('Contesta otro asistente')).toBeTruthy();
        expect(within(line).queryByRole('img', { name: i18n.t('inbox.ai.autoLong') })).toBeNull();
    });

    it('el estado del chat es del otro: ni «la IA atiende» ni «devolver a la IA»', () => {
        expect(aiChatState({ ai_mode: 'auto', ai_hold: null, other_assistant: at }, true)).toBe('other');
        expect(aiChatState({ ai_mode: 'auto', ai_hold: 'handoff', other_assistant: at }, false)).toBe('other');
        expect(aiChatState({ ai_mode: 'auto', ai_hold: null, other_assistant: at, status: 'closed' }, true)).toBe('closed');
        expect(aiChatState({ ai_mode: 'auto', ai_hold: null, other_assistant: null }, true)).toBe('auto');
    });

    it('dice cuándo se lo quedó, cuándo volvió y cuándo te lo pasó', () => {
        const line = (state: string) => {
            const event = eventLine({ id: 'e', kind: 'other_assistant', at, actor: { kind: 'system', name: null }, data: { state } } as unknown as ChatEvent);
            return event ? i18n.t(event.key, event.values) : null;
        };
        expect(line('taken')).toBe('Otro asistente se quedó con este chat');
        expect(line('returned')).toBe('El chat volvió a llegar aquí');
        expect(line('passed')).toBe('El otro asistente te pasó este chat');
        expect(line('algo_nuevo')).toBeNull();
        expect(previewAuthor(row.preview)).toEqual({ key: 'otherAssistant.author' });
    });

    it('lo que terminó o no se puede por eso tiene su texto', () => {
        const ended = eventLine({ id: 'e', kind: 'chat_task', at, actor: { kind: 'system', name: null }, data: { status: 'cancelled', reason: 'other_assistant' } } as unknown as ChatEvent);
        expect(ended ? i18n.t(ended.key) : null).toBe('La acción se detuvo: otro asistente tiene este chat');
        expect(i18n.t('chatActions.reasons.other_assistant')).toBe('Otro asistente tiene este chat: recupéralo primero.');
        for (const key of ['inbox.followUp.reasons', 'campaigns.reasons', 'reviews.requests.reasons', 'notices.log.reason', 'segments.oneByOne.why']) expect(i18n.exists(`${key}.other_assistant`), key).toBe(true);
    });
});
