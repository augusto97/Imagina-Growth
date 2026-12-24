import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import type { ReactNode } from 'react';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { ChatPane } from '../ChatPane';
import type { ChatHistoryPage, ConversationDetail, ConversationNote } from '../types';
import { AGENTS, chat, NAMED, TEAMS } from './mentions.fixtures';

/* A quien nombraron en una nota (0.88.0, docs/diseno/equipo-en-orden.md §3): abre el chat en esa nota y, al verlo, deja de contar. */

const workspace = {
    id: 'ws_1', name: 'Clínica Sonrisa', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, role: 'agent',
    abilities: ['viewWorkspace', 'useInbox'], capabilities: { store: false, services: true },
} as unknown as Workspace;
const me = { user: { id: 'usr_ana', name: 'Ana Ruiz', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;

const NOTE: ConversationNote = {
    id: 'cnn_1', body: '@Ana Ruiz y @Ventas, ¿le damos el 10 %? El usuario es @anabel', author: 'Carlos Vélez', at: '2026-12-24T15:00:00Z',
    mentions: [{ label: 'Ana Ruiz', me: true }, { label: 'Ventas', me: false }],
};
const message = (id: string, at: string, text: string) => ({
    id, direction: 'in', kind: 'service', source: 'inbox', type: 'text', text, edited: false, template: null, status: 'delivered', author: null, attachments: [], failed_reason: null, media_url: null, at, delivered_at: null, read_at: null,
});

let current: ConversationDetail;
let history: ChatHistoryPage;
let posted: string[];
let asked: string[];
let hidden: DocumentVisibilityState;
const jumps: string[] = [];

function show(state: DocumentVisibilityState) {
    hidden = state;
    document.dispatchEvent(new Event('visibilitychange'));
}

function mount(node: ReactNode, at = '/w/ws_1/bandeja/cnv_1') {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    const page = <TooltipProvider>{node}</TooltipProvider>;
    const router = createMemoryRouter([{ path: '/w/:workspace/bandeja/:conversation?', element: page }], { initialEntries: [at] });
    render(
        <QueryClientProvider client={client}>
            <WorkspaceContext.Provider value={{ workspace, me }}>
                <RouterProvider router={router} />
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
    return { router, client };
}
const pane = async (patch: Partial<ConversationDetail>, at?: string) => {
    current = chat({ events: [], messages: [message('msg_1', '2026-12-24T14:00:00Z', '¿Me dejas el 10 %?')] as never, notes: [NOTE], ...patch });
    const mounted = mount(<ChatPane id="cnv_1" onBack={vi.fn()} onTogglePanel={vi.fn()} />, at);
    await screen.findByRole('log');
    return mounted;
};

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    localStorage.clear();
    posted = [];
    asked = [];
    jumps.length = 0;
    hidden = 'visible';
    history = { messages: [], notes: [], events: [], has_more: false, next_before: null };
    vi.spyOn(document, 'visibilityState', 'get').mockImplementation(() => hidden);
    useToasts.setState({ toasts: [] });
    Element.prototype.scrollIntoView = vi.fn(function (this: Element, opts?: ScrollIntoViewOptions | boolean) {
        if (this.id !== '') jumps.push(`${this.id} ${typeof opts === 'object' ? (opts.behavior ?? 'auto') : 'auto'}`);
    });
    vi.spyOn(api, 'get').mockImplementation((path: string) => {
        asked.push(path);
        if (path === '/api/me') return Promise.resolve(me);
        if (path.endsWith('/conversations/cnv_1')) return Promise.resolve(current);
        // Va directo a la nota y trae lo que hay en medio (`chatHistory.ts`).
        if (path.includes('/stretch?item=')) return Promise.resolve({ ...history, next_after: null });
        if (path.endsWith('/inbox/agents')) return Promise.resolve({ data: AGENTS });
        if (path.endsWith('/inbox/teams')) return Promise.resolve({ data: TEAMS });
        if (path.endsWith('/later')) return Promise.resolve({ data: { reminders: [], scheduled: [], presets: [] } });
        if (path.endsWith('/notices/unread')) return Promise.resolve({ unread: 0 });
        return Promise.resolve({ data: [] });
    });
    vi.spyOn(api, 'post').mockImplementation((path: string) => {
        posted.push(path);
        if (path.endsWith('/mentions/seen') && current.mention) current = { ...current, mention: { ...current.mention, seen: true } };
        return Promise.resolve({ ok: true });
    });
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

const seen = () => posted.filter((p) => p.endsWith('/mentions/seen'));

describe('La nota donde te nombraron', () => {
    it('resalta los nombres, y más el de quien la lee', async () => {
        await pane({});
        const mine = screen.getByText('@Ana Ruiz');
        expect(mine.tagName).toBe('MARK');
        expect(mine).toHaveClass('igr:text-primary');
        const team = screen.getByText('@Ventas');
        expect(team.tagName).toBe('MARK');
        expect(team).not.toHaveClass('igr:text-primary');
        // Un usuario de una red, aunque empiece igual, no es un nombre del equipo.
        expect(screen.queryByText('@anabel')).not.toBeInTheDocument();
    });

    it('al abrir el chat lleva a la nota, sin recorrido, y deja de contar como pendiente', async () => {
        const again = vi.spyOn(QueryClient.prototype, 'invalidateQueries');
        await pane({ mention: NAMED });
        await waitFor(() => expect(jumps).toContain('msg-cnn_1 auto'));
        await waitFor(() => expect(seen()).toHaveLength(1));
        // Lo que decía cuántas faltan se vuelve a pedir: la lista y la campana.
        await waitFor(() => expect(again).toHaveBeenCalledWith({ queryKey: ['ws', 'ws_1', 'notices', 'unread'] }));
        expect(again).toHaveBeenCalledWith({ queryKey: expect.arrayContaining(['ws_1', 'inbox']) as unknown });
        await new Promise((done) => setTimeout(done, 20));
        expect(seen()).toHaveLength(1);
        expect(jumps.filter((j) => j.startsWith('msg-cnn_'))).toHaveLength(1);
    });

    it('si ya la vio, el chat abre al final como siempre', async () => {
        await pane({ mention: { ...NAMED, seen: true } });
        await new Promise((done) => setTimeout(done, 20));
        expect(jumps).toEqual([]);
        expect(seen()).toEqual([]);
    });

    it('desde el aviso abre en esa nota aunque ya la haya visto, y el enlace queda limpio', async () => {
        const { router } = await pane({ mention: { ...NAMED, seen: true } }, '/w/ws_1/bandeja/cnv_1?mencion=cnn_1&x=1');
        await waitFor(() => expect(jumps).toContain('msg-cnn_1 auto'));
        expect(router.state.location.search).toBe('?x=1');
    });

    it('si es de más arriba, trae lo anterior hasta encontrarla; si no aparece, lo dice', async () => {
        history = { messages: [message('msg_0', '2026-12-20T14:00:00Z', 'Hola')], notes: [{ ...NOTE, id: 'cnn_0', at: '2026-12-20T15:00:00Z' }], events: [], has_more: false, next_before: null } as unknown as ChatHistoryPage;
        await pane({ has_more: true, next_before: 'msg_1' }, '/w/ws_1/bandeja/cnv_1?mencion=cnn_0');
        await waitFor(() => expect(jumps).toContain('msg-cnn_0 auto'));
        cleanup();
        jumps.length = 0;
        await pane({}, '/w/ws_1/bandeja/cnv_1?mencion=cnn_7');
        await waitFor(() => expect(useToasts.getState().toasts.map((x) => x.title)).toEqual(['No encontramos esa nota en este chat.']));
        expect(jumps).toEqual([]);
    });

    it('con la pestaña en segundo plano no cuenta como vista; al volver, sí', async () => {
        hidden = 'hidden';
        await pane({ mention: NAMED });
        await new Promise((done) => setTimeout(done, 20));
        expect(seen()).toEqual([]);
        show('visible');
        await waitFor(() => expect(seen()).toHaveLength(1));
    });

    it('si lo nombran con el chat ya abierto, no lo mueve de donde está', async () => {
        const { client } = await pane({ mention: null });
        await waitFor(() => expect(asked.filter((p) => p.endsWith('/conversations/cnv_1'))).toHaveLength(1));
        current = { ...current, mention: NAMED };
        await client.invalidateQueries({ queryKey: ['ws', 'ws_1', 'inbox'] });
        await waitFor(() => expect(seen()).toHaveLength(1));
        expect(jumps).toEqual([]);
    });
});
