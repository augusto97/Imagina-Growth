import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { dropBrowserPush, pushBlock, pushRemembered, rememberPush } from '@/lib/browserPush';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { PrefsDialog } from './PrefsDialog';
import { PushLostNotice } from './PushLostNotice';
import { usePush, usePushKeeper } from './usePush';

/* Avisos con la app cerrada por negocio (0.78.0): el navegador tiene una suscripción; el hub dice dónde está activa. */

const KEY = 'QUJD'; // «ABC»
const OLD_KEY = 'WFla'; // «XYZ»
const bytes = (value: string) => Uint8Array.from(atob(value), (c) => c.charCodeAt(0)).buffer;
const me = { user: { id: 'usr_1', name: 'Ana' }, workspaces: [], require_two_factor: false } as never;
const unsubscribe = vi.fn(() => {
    current = null;
    return Promise.resolve(true);
});
interface Sub {
    endpoint: string;
    options: { applicationServerKey: ArrayBuffer };
    unsubscribe: typeof unsubscribe;
    toJSON: () => unknown;
}
const makeSub = (endpoint: string, key = KEY): Sub => ({
    endpoint,
    options: { applicationServerKey: bytes(key) },
    unsubscribe,
    toJSON: () => ({ endpoint, keys: { p256dh: 'p', auth: 'a' } }),
});
const subscribe = vi.fn<() => Promise<Sub>>();
let current: Sub | null = null;
let activeIn: string[] = [];
let calls: string[] = [];
let permission: NotificationPermission = 'granted';
let onMessage: ((e: { data: unknown }) => void) | null = null;
const requestPermission = vi.fn(() => Promise.resolve((permission = permission === 'default' ? 'granted' : permission)));

function Probe() {
    const push = usePush();
    return (
        <>
            <p>{push.active === null ? 'cargando' : push.active ? 'activo' : 'inactivo'}</p>
            <button onClick={push.enable}>activar</button>
            <button onClick={push.disable}>desactivar</button>
        </>
    );
}

function Keeper() {
    usePushKeeper();
    return <PushLostNotice />;
}

function mount(id: string, node = <Probe />) {
    cleanup();
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace: { id, name: id, abilities: ['useInbox'], settings: {} } as unknown as Workspace, me }}>
                <TooltipProvider>
                    <MemoryRouter>{node}</MemoryRouter>
                </TooltipProvider>
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
}
const settled = () => act(() => new Promise((done) => setTimeout(done, 20)));

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    localStorage.clear();
    useToasts.setState({ toasts: [] });
    unsubscribe.mockClear();
    requestPermission.mockClear();
    current = makeSub('https://push.test/abc');
    subscribe.mockReset().mockImplementation(() => Promise.resolve((current = makeSub('https://push.test/nueva'))));
    activeIn = ['ws_a'];
    calls = [];
    permission = 'granted';
    const registration = { pushManager: { getSubscription: () => Promise.resolve(current), subscribe } };
    Object.defineProperty(navigator, 'serviceWorker', {
        configurable: true,
        value: {
            getRegistration: () => Promise.resolve(registration),
            ready: Promise.resolve(registration),
            addEventListener: (_: string, fn: typeof onMessage) => (onMessage = fn),
            removeEventListener: () => (onMessage = null),
        },
    });
    vi.stubGlobal('PushManager', vi.fn());
    vi.stubGlobal('isSecureContext', true);
    vi.stubGlobal('Notification', {
        get permission() {
            return permission;
        },
        requestPermission,
    });
    vi.spyOn(api, 'get').mockResolvedValue({ push_public_key: KEY });
    vi.spyOn(api, 'post').mockImplementation((path: string, body?: unknown) => {
        const ws = path.split('/')[3] ?? '';
        const { endpoint } = body as { endpoint: string | null };
        calls.push(`${path} ${endpoint}`);
        if (path.endsWith('/check')) return Promise.resolve({ active: endpoint !== null && activeIn.includes(ws), key: KEY });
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
    expect(calls).toContain('/api/w/ws_b/inbox/push/subscriptions https://push.test/nueva');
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
    current = makeSub('https://push.test/abc');
    unsubscribe.mockImplementationOnce(() => new Promise(() => undefined));
    await waitFor(() => dropBrowserPush(10));
});

/* 0.84.0 (auditoría C31): dejaban de llegar y nadie lo decía. */
describe('los avisos que estaban activos aquí siguen activos', () => {
    const lost = () => screen.queryByText(/ya no recibe avisos/);

    it('al volver a entrar después de cerrar sesión se encienden solos, sin preguntar nada', async () => {
        mount('ws_a', <Keeper />);
        await waitFor(() => expect(pushRemembered('usr_1', 'ws_a')).toBe(true));
        await dropBrowserPush();
        activeIn = [];
        calls = [];
        mount('ws_a', <Keeper />);
        await waitFor(() => expect(calls).toContain('/api/w/ws_a/inbox/push/subscriptions https://push.test/nueva'));
        await settled();
        expect(subscribe).toHaveBeenCalledTimes(1);
        expect(lost()).toBeNull();
        expect(requestPermission).not.toHaveBeenCalled();
        expect(useToasts.getState().toasts).toHaveLength(0);
    });

    it('si el navegador quitó el permiso, la bandeja lo dice y se activan con un toque', async () => {
        rememberPush('usr_1', 'ws_a', true);
        current = null;
        activeIn = [];
        permission = 'default';
        mount('ws_a', <Keeper />);
        await screen.findByText(/ya no recibe avisos/);
        expect(subscribe).not.toHaveBeenCalled();
        await userEvent.click(screen.getByRole('button', { name: 'Activar' }));
        await waitFor(() => expect(lost()).toBeNull());
        expect(calls).toContain('/api/w/ws_a/inbox/push/subscriptions https://push.test/nueva');
    });

    it('quien no los quiere aquí la cierra y no vuelve a salir', async () => {
        rememberPush('usr_1', 'ws_a', true);
        current = null;
        permission = 'denied';
        mount('ws_a', <Keeper />);
        await screen.findByText(/ya no recibe avisos/);
        await userEvent.click(screen.getByRole('button', { name: 'No los quiero en este navegador' }));
        expect(lost()).toBeNull();
        mount('ws_a', <Keeper />);
        await settled();
        expect(lost()).toBeNull();
        expect(pushRemembered('usr_1', 'ws_a')).toBe(false);
    });

    it('a quien nunca los activó aquí no le pregunta ni le pide nada al hub', async () => {
        current = null;
        mount('ws_a', <Keeper />);
        await settled();
        expect(lost()).toBeNull();
        expect(calls).toEqual([]);
        expect(subscribe).not.toHaveBeenCalled();
    });

    it('desactivarlos es definitivo: no se encienden solos', async () => {
        mount('ws_a');
        await screen.findByText('activo');
        await userEvent.click(screen.getByText('desactivar'));
        await screen.findByText('inactivo');
        activeIn = [];
        mount('ws_a', <Keeper />);
        await settled();
        expect(subscribe).not.toHaveBeenCalled();
        expect(lost()).toBeNull();
    });

    it('si cambió la llave del hub, la suscripción de antes no sirve: la cambia por una nueva', async () => {
        rememberPush('usr_1', 'ws_a', true);
        current = makeSub('https://push.test/abc', OLD_KEY);
        mount('ws_a');
        await screen.findByText('inactivo');
        mount('ws_a', <Keeper />);
        await waitFor(() => expect(calls).toContain('/api/w/ws_a/inbox/push/subscriptions https://push.test/nueva'));
        expect(unsubscribe).toHaveBeenCalledOnce();
    });

    it('un corte de red al revisar no dice que se perdieron', async () => {
        rememberPush('usr_1', 'ws_a', true);
        vi.mocked(api.post).mockRejectedValue(new TypeError('Failed to fetch'));
        mount('ws_a', <Keeper />);
        await settled();
        expect(lost()).toBeNull();
    });

    it('si el navegador la cambia con la app abierta, se registra la nueva en el momento', async () => {
        mount('ws_a', <Keeper />);
        await waitFor(() => expect(pushRemembered('usr_1', 'ws_a')).toBe(true));
        current = null;
        activeIn = [];
        act(() => onMessage?.({ data: { type: 'igr:push-changed' } }));
        await waitFor(() => expect(calls).toContain('/api/w/ws_a/inbox/push/subscriptions https://push.test/nueva'));
    });
});

describe('por qué no se pueden activar', () => {
    const agent = (userAgent: string, touch = 0) => {
        vi.spyOn(navigator, 'userAgent', 'get').mockReturnValue(userAgent);
        Object.defineProperty(navigator, 'maxTouchPoints', { configurable: true, value: touch });
    };
    const noPush = () => {
        vi.unstubAllGlobals();
        Reflect.deleteProperty(window, 'PushManager');
        vi.stubGlobal('isSecureContext', true);
    };
    const installed = (yes: boolean) => vi.stubGlobal('matchMedia', (query: string) => ({ matches: yes && query.includes('standalone'), addEventListener: () => undefined, removeEventListener: () => undefined }));

    it('en un iPhone sin instalar dice cómo agregarla, no que falta configurar', async () => {
        noPush();
        agent('Mozilla/5.0 (iPhone; CPU iPhone OS 18_2 like Mac OS X) AppleWebKit/605.1.15 Version/18.2 Mobile/15E148 Safari/604.1');
        installed(false);
        expect(pushBlock()).toBe('install');
        mount('ws_a', <PrefsDialog open onOpenChange={() => undefined} />);
        expect(await screen.findByText(/llegan a la app instalada, no al navegador/)).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Instalar la app y probar las notificaciones' })).toHaveAttribute('href', '/w/ws_a/celular');
        expect(screen.queryByRole('button', { name: 'Activar notificaciones' })).toBeNull();
        installed(true);
        expect(pushBlock()).toBe('update');
        // El iPad se presenta como un Mac: lo delata la pantalla táctil.
        agent('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 Version/18.2 Safari/605.1.15', 5);
        installed(false);
        expect(pushBlock()).toBe('install');
        agent('Mozilla/5.0 (X11; Linux x86_64) Firefox/140', 0);
        expect(pushBlock()).toBe('browser');
    });

    it('si a la plataforma le faltan las llaves, lo dice y no muestra un botón que no hace nada', async () => {
        vi.mocked(api.get).mockResolvedValue({ push_public_key: null });
        mount('ws_a', <PrefsDialog open onOpenChange={() => undefined} />);
        expect(await screen.findByText(/lo pone quien la administra/)).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Activar notificaciones' })).toBeNull();
    });
});
