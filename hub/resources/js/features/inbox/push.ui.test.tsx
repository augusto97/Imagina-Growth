import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { dropBrowserPush } from '@/lib/browserPush';
import i18n from '@/lib/i18n';
import { usePush } from './usePush';

/* Avisos con la app cerrada por negocio (0.78.0): el navegador tiene una suscripción; el hub dice dónde está activa. */

const me = { user: { id: 'usr_1', name: 'Ana' }, workspaces: [], require_two_factor: false } as never;
const unsubscribe = vi.fn(() => Promise.resolve(true));
const sub = { endpoint: 'https://push.test/abc', unsubscribe, toJSON: () => ({ endpoint: 'https://push.test/abc', keys: { p256dh: 'p', auth: 'a' } }) };
let activeIn: string[] = [];
let calls: string[] = [];

function Probe() {
    const push = usePush();
    return (
        <>
            <p>{push.active === null ? 'cargando' : push.active ? 'activo' : 'inactivo'}</p>
            <button onClick={() => void push.enable()}>activar</button>
            <button onClick={push.disable}>desactivar</button>
        </>
    );
}

function mount(id: string) {
    cleanup();
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace: { id, name: id, abilities: ['useInbox'], settings: {} } as unknown as Workspace, me }}>
                <Probe />
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    activeIn = ['ws_a'];
    calls = [];
    const registration = { pushManager: { getSubscription: () => Promise.resolve(sub), subscribe: () => Promise.resolve(sub) } };
    Object.defineProperty(navigator, 'serviceWorker', { configurable: true, value: { getRegistration: () => Promise.resolve(registration), ready: Promise.resolve(registration) } });
    vi.stubGlobal('PushManager', vi.fn());
    vi.stubGlobal('isSecureContext', true);
    vi.stubGlobal('Notification', { permission: 'granted', requestPermission: () => Promise.resolve('granted') });
    vi.spyOn(api, 'get').mockResolvedValue({ push_public_key: 'BKeyDePrueba' });
    vi.spyOn(api, 'post').mockImplementation((path: string) => {
        const ws = path.split('/')[3] ?? '';
        calls.push(path);
        if (path.endsWith('/check')) return Promise.resolve({ active: activeIn.includes(ws) });
        activeIn.push(ws);
        return Promise.resolve({ id: 'psh_1' });
    });
    vi.stubGlobal('fetch', vi.fn((url: string, init: RequestInit) => {
        calls.push(`${init.method} ${url} ${init.body as string}`);
        return Promise.resolve(new Response('{"ok":true}', { status: 200, headers: { 'Content-Type': 'application/json' } }));
    }));
});
afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
    Reflect.deleteProperty(navigator, 'serviceWorker');
});

it('activo en un negocio no es activo en otro: ahí se puede activar', async () => {
    mount('ws_a');
    await screen.findByText('activo');
    mount('ws_b');
    await screen.findByText('inactivo');
    await userEvent.click(screen.getByText('activar'));
    await screen.findByText('activo');
    expect(calls).toContain('/api/w/ws_b/inbox/push/subscriptions');
});

it('«Desactivar» es solo de este negocio y no quita la suscripción del navegador', async () => {
    mount('ws_a');
    await screen.findByText('activo');
    await userEvent.click(screen.getByText('desactivar'));
    await screen.findByText('inactivo');
    expect(calls.some((c) => c.startsWith('DELETE') && c.includes('/api/w/ws_a/inbox/push/subscriptions') && c.includes('https://push.test/abc'))).toBe(true);
    expect(unsubscribe).not.toHaveBeenCalled();
});

it('al cerrar sesión se quita la del navegador, sin frenar la salida si el navegador no responde', async () => {
    await dropBrowserPush();
    expect(unsubscribe).toHaveBeenCalledOnce();
    unsubscribe.mockImplementationOnce(() => new Promise(() => undefined));
    await waitFor(() => dropBrowserPush(10));
});
