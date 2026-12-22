import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, render, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { InboxAlertsHost } from './InboxAlertsHost';

/*
 * El aviso con la app en segundo plano: suena una sola vez. Calla cuando este navegador recibe el push de ESTE negocio
 * (0.78.0); si solo lo tiene activado en otro, tiene que sonar, o la persona no se entera.
 */
let emit: (payload: unknown) => void = () => undefined;
vi.mock('@/lib/realtime', async (original) => ({
    ...(await original<typeof import('@/lib/realtime')>()),
    usePrivateChannel: (_channel: string, _event: string, handler: (payload: unknown) => void) => {
        emit = handler;
    },
    useRealtimeConnected: () => true,
}));

const workspace = { id: 'ws_1', name: 'Pinturas Andinas', settings: {}, role: 'owner', abilities: ['useInbox', 'viewAllContacts'] } as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Ana' }, workspaces: [workspace], require_two_factor: false } as never;
const showNotification = vi.fn<(title: string, options: unknown) => Promise<void>>(() => Promise.resolve());
let activeHere = true;

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    localStorage.clear();
    showNotification.mockClear();
    Object.defineProperty(document, 'visibilityState', { configurable: true, value: 'hidden' });
    vi.stubGlobal('Notification', Object.assign(vi.fn(), { permission: 'granted' }));
    const worker = { showNotification, getNotifications: () => Promise.resolve([]), pushManager: { getSubscription: () => Promise.resolve({ endpoint: 'https://push.test/abc' }) } };
    Object.defineProperty(navigator, 'serviceWorker', { configurable: true, value: { getRegistration: () => Promise.resolve(worker) } });
    vi.spyOn(api, 'get').mockImplementation((path: string) =>
        Promise.resolve(
            path.includes('/inbox/badge') ? { unread: 0, needs_person: 0, teams: [] }
                : path.includes('/peek') ? { id: 'cnv_1', name: 'Laura Gómez', preview: '¿Tienen la pintura azul?', type: 'text', channel: 'whatsapp' }
                    : { settings: { conversations: { preview: true } } },
        ),
    );
    vi.spyOn(api, 'post').mockImplementation(() => Promise.resolve({ active: activeHere }));
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
    Reflect.deleteProperty(navigator, 'serviceWorker');
    Object.defineProperty(document, 'visibilityState', { configurable: true, value: 'visible' });
});

it.each([
    ['con el push de este negocio, sale en silencio: suena el push', true],
    ['si el push solo está activado en otro negocio, este suena', false],
])('%s', async (_name, here) => {
    activeHere = here;
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace, me }}>
                <MemoryRouter initialEntries={['/w/ws_1/inicio']}>
                    <InboxAlertsHost />
                </MemoryRouter>
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
    act(() => emit({ conversation: 'cnv_1', reason: 'inbound', assignee: null }));
    await waitFor(() => expect(showNotification).toHaveBeenCalledTimes(1));
    expect(api.post).toHaveBeenCalledWith('/api/w/ws_1/inbox/push/subscriptions/check', { endpoint: 'https://push.test/abc' });
    expect(showNotification).toHaveBeenCalledWith('Laura Gómez', expect.objectContaining({ body: '¿Tienen la pintura azul?', silent: here, tag: 'chat-cnv_1' }));
});
