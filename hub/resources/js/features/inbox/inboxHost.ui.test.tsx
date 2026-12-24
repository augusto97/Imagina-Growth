import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { ChatMoreMenu, ChatPane } from './ChatPane';
import { InboxHost } from './InboxHost';
import { alertFor } from './lib';
import { HEARTBEAT_MS } from './myStatus';
import { type StatusHub, statusHub } from './status.fixtures';
import type { ConversationDetail } from './types';

/* 0.78.0: «Disponible» y las llamadas en toda la app, «leído» solo si se ve, y los chats de la cola de mi equipo. */

const workspace = {
    id: 'ws_1', name: 'Pinturas Andinas', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, role: 'agent',
    abilities: ['viewWorkspace', 'useInbox', 'answerCalls'], calls: { enabled: true }, capabilities: { store: false, services: true },
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Ana', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;

const chat = {
    id: 'cnv_1', contact: { id: 'cnt_1', name: 'Laura', relationship: null }, channel: 'whatsapp', window_state: 'open', human_agent_until: null, status: 'open', assignee: null, labels: [],
    intent: null, ai_mode: 'off', handoff_reason: null, unread_count: 2, last_message_at: '2026-12-15T15:00:00Z', awaiting_since: null, window_expires_at: null, window_open: true,
    first_response_seconds: null, preview: null, account: null, messages: [], has_more: false, notes: [],
} as unknown as ConversationDetail;

const call = {
    id: 'call_1', status: 'ringing', direction: 'in', conversation_id: 'cnv_1', contact: { id: 'cnt_1', name: 'Laura Gómez' }, channel: null, last_message: null, started_at: new Date().toISOString(),
    answered_at: null, ended_at: null, duration_seconds: null, answered_by: null, mine: false, can_answer: true, end_reason: null, offer: null, ring_timeout_seconds: 45,
};

let posted: { path: string; body: unknown }[] = [];
let hub: StatusHub;
const paths = (end: string) => posted.filter((p) => p.path.endsWith(end));

function show(state: 'visible' | 'hidden') {
    Object.defineProperty(document, 'visibilityState', { configurable: true, value: state });
    act(() => void document.dispatchEvent(new Event('visibilitychange')));
}

function mount(node: ReactNode, at = '/w/ws_1/tableros') {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    const router = createMemoryRouter([{ path: '*', element: <TooltipProvider>{node}</TooltipProvider> }], { initialEntries: [at] });
    render(
        <QueryClientProvider client={client}>
            <WorkspaceContext.Provider value={{ workspace, me }}>
                <RouterProvider router={router} />
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
    return router;
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    localStorage.clear();
    posted = [];
    hub = statusHub();
    show('visible');
    Element.prototype.scrollIntoView = vi.fn();
    vi.spyOn(api, 'get').mockImplementation((path: string) =>
        Promise.resolve(
            path === '/api/me' ? me : path.endsWith('/inbox/status') ? { data: hub.show() } : path.endsWith('/inbox/calls') ? { data: [call] } : path.endsWith('/inbox/badge') ? { unread: 0, needs_person: 0 }
                : path.endsWith('/conversations/cnv_1') ? chat : path.endsWith('/later') ? { data: { reminders: [], scheduled: [], presets: [] } } : { data: [] },
        ),
    );
    vi.spyOn(api, 'post').mockImplementation((path: string, body?: unknown) => {
        posted.push({ path, body });
        return Promise.resolve(path.endsWith('/inbox/presence') ? { ok: true, data: hub.beat() } : { ok: true, read: true });
    });
});
afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('«Disponible» en toda la app', () => {
    it('se sigue avisando desde otra pantalla, y deja de avisar cuando el hub dice que ya no está disponible', async () => {
        vi.useFakeTimers();
        const pass = (ms: number) => act(async () => {
            await vi.advanceTimersByTimeAsync(ms);
        });
        hub.move('available');
        mount(<InboxHost />);
        await pass(10);
        expect(paths('/inbox/presence').map((p) => p.body)).toEqual([{ available: true }]);
        await pass(HEARTBEAT_MS * 2);
        expect(paths('/inbox/presence')).toHaveLength(3);
        // El celular vuelve de estar bloqueado: se avisa enseguida.
        show('hidden');
        show('visible');
        await pass(10);
        expect(paths('/inbox/presence')).toHaveLength(4);
        // 0.88.0: se puso en pausa en el computador; el hub se lo contesta a este aparato, que deja de avisar.
        hub.move('pause', new Date(Date.now() + 900_000).toISOString());
        await pass(HEARTBEAT_MS);
        expect(paths('/inbox/presence')).toHaveLength(5);
        await pass(HEARTBEAT_MS * 3);
        expect(paths('/inbox/presence')).toHaveLength(5);
        expect(posted.every((p) => (p.body as { available?: boolean }).available !== false)).toBe(true);
    });

    it('sin estar disponible no avisa nada ni le suenan las llamadas', async () => {
        hub.move('lunch', new Date(Date.now() + 900_000).toISOString());
        mount(<InboxHost />);
        await waitFor(() => expect(localStorage.getItem('igr:inbox:status:ws_1:usr_1')).toContain('lunch'));
        expect(paths('/inbox/presence')).toHaveLength(0);
        expect(api.get).not.toHaveBeenCalledWith(expect.stringContaining('/inbox/calls'), expect.anything());
    });

    it('una llamada suena en otra pantalla y lleva al chat, donde se contesta', async () => {
        hub.move('available');
        const router = mount(<InboxHost />);
        await screen.findByRole('alertdialog', { name: 'Laura Gómez' });
        await userEvent.click(screen.getByRole('button', { name: 'Ir a contestar' }));
        expect(router.state.location.pathname).toBe('/w/ws_1/bandeja/cnv_1');
        // En la Bandeja la muestra `CallsHost`: aquí no se repite.
        await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());
    });

    it('en Android, donde la página no puede crear avisos, lo muestra el service worker y nada se cae', async () => {
        const showNotification = vi.fn(() => Promise.resolve());
        function Blocked() {
            throw new TypeError('Illegal constructor');
        }
        vi.stubGlobal('Notification', Object.assign(Blocked, { permission: 'granted' }));
        const registration = { showNotification, getNotifications: () => Promise.resolve([]), pushManager: { getSubscription: () => Promise.resolve(null) } };
        Object.defineProperty(navigator, 'serviceWorker', { configurable: true, value: { getRegistration: () => Promise.resolve(registration), addEventListener: vi.fn(), removeEventListener: vi.fn() } });
        hub.move('available');
        show('hidden');
        mount(<InboxHost />);
        await screen.findByRole('alertdialog', { name: 'Laura Gómez' });
        await waitFor(() => expect(showNotification).toHaveBeenCalledWith(expect.any(String), expect.objectContaining({ tag: 'igr-call-call_1', data: { url: '/w/ws_1/bandeja/cnv_1' } })));
        Reflect.deleteProperty(navigator, 'serviceWorker');
    });
});

describe('leído', () => {
    it('no se marca con la pestaña en segundo plano; al volver a verla, sí', async () => {
        show('hidden');
        mount(<ChatPane id="cnv_1" onBack={vi.fn()} onTogglePanel={vi.fn()} />, '/w/ws_1/bandeja/cnv_1');
        await waitFor(() => expect(screen.getAllByText('Laura').length).toBeGreaterThan(0));
        expect(paths('/read')).toHaveLength(0);
        show('visible');
        await waitFor(() => expect(paths('/read')).toHaveLength(1));
    });

    it('«Marcar como no leído» sale del chat para que no se vuelva a marcar', async () => {
        const leave = vi.fn();
        mount(<ChatMoreMenu c={chat} onOpenPrefs={vi.fn()} onLeave={leave} />);
        await userEvent.click(screen.getByRole('button', { name: /Más/ }));
        await userEvent.click(await screen.findByRole('menuitem', { name: 'Marcar como no leído' }));
        await waitFor(() => expect(paths('/unread')).toHaveLength(1));
        expect(leave).toHaveBeenCalledOnce();
    });
});

it('avisa de un chat sin dueño a quien está en el equipo donde espera', () => {
    const e = { conversation: 'cnv_1', reason: 'inbound', assignee: null, team: 'itm_ventas' };
    expect(alertFor(e, 'usr_1', false, null, ['itm_ventas'])).toBe('message');
    expect(alertFor(e, 'usr_1', false, null, ['itm_soporte'])).toBeNull();
    expect(alertFor({ ...e, assignee: 'usr_2' }, 'usr_1', false, null, ['itm_ventas'])).toBeNull();
});
