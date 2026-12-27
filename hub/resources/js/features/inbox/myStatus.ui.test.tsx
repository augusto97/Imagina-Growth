import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { InboxHost, StatusStrip } from './InboxHost';
import { MyStatusControl } from './MyStatus';
import { HEARTBEAT_MS } from './myStatus';
import { useInboxTeams } from './routing';
import { type StatusHub, statusHub } from './status.fixtures';

/*
 * Mi estado (0.88.0, docs/diseno/equipo-en-orden.md §6): vale para todos los aparatos porque lo guarda el hub, un toque basta, y a la hora
 * de volver la app pregunta; nunca pone a nadie «Disponible» sola.
 */

const events = new Map<string, Set<(payload: unknown) => void>>();
vi.mock('@/lib/realtime', async (original) => {
    const { useEffect } = await import('react');
    return {
        ...(await original<typeof import('@/lib/realtime')>()),
        usePrivateChannel: (_channel: string, event: string, handler: (payload: unknown) => void) => {
            useEffect(() => {
                const set = events.get(event) ?? new Set();
                events.set(event, set.add(handler));
                return () => void set.delete(handler);
            });
        },
        useRealtimeConnected: () => true,
        usePollInterval: (_fast: number, slow = 60_000) => slow,
    };
});
const live = (event: string, payload: unknown) => act(() => events.get(event)?.forEach((handler) => handler(payload)));

const workspace = {
    id: 'ws_1', name: 'Pinturas Andinas', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, role: 'agent',
    abilities: ['viewWorkspace', 'useInbox', 'answerCalls'], calls: { enabled: true }, capabilities: { store: false, services: true },
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Ana', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;
const COPY = 'igr:inbox:status:ws_1:usr_1';

let hub: StatusHub;
let beats = 0;
let offline = false;

const later = async <T,>(answer: () => T): Promise<T> => {
    await Promise.resolve();
    if (offline) throw new ApiError(0, 'network', 'No hay conexión. Revisa tu internet.', {}, null);
    return answer();
};

function show(state: 'visible' | 'hidden') {
    Object.defineProperty(document, 'visibilityState', { configurable: true, value: state });
    act(() => void document.dispatchEvent(new Event('visibilitychange')));
}

/** Todo lo del estado a la vez: el que late (`InboxHost`), la franja y el menú, como en la Bandeja. */
function mount(at = '/w/ws_1/bandeja', compact = false) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    const page = (
        <TooltipProvider>
            <StatusStrip />
            <MyStatusControl compact={compact} />
            <InboxHost />
        </TooltipProvider>
    );
    const router = createMemoryRouter([{ path: '*', element: page }], { initialEntries: [at] });
    render(
        <QueryClientProvider client={client}>
            <WorkspaceContext.Provider value={{ workspace, me }}>
                <RouterProvider router={router} />
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
    return router;
}

const button = (name: RegExp | string) => screen.findByRole('button', { name });
const said = () => (screen.getByRole('button', { name: /^Tu estado/ }).getAttribute('aria-label') ?? '').replace(/\s/g, ' ');
const toasts = () => useToasts.getState().toasts.map((t) => [t.title, t.description].filter(Boolean).join(' · '));

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    localStorage.clear();
    sessionStorage.clear();
    useToasts.setState({ toasts: [] });
    events.clear();
    offline = false;
    beats = 0;
    hub = statusHub();
    show('visible');
    vi.spyOn(api, 'get').mockImplementation((path: string) => later(() => (path === '/api/me' ? me : path.endsWith('/inbox/status') ? { data: hub.show() } : { data: [] }) as never));
    vi.spyOn(api, 'post').mockImplementation((path: string) =>
        later(() => {
            if (path.endsWith('/inbox/presence')) beats += 1;
            return { ok: true, data: hub.beat() } as never;
        }),
    );
    vi.spyOn(api, 'put').mockImplementation((_path: string, body?: unknown) => later(() => ({ data: hub.save(body as Record<string, unknown>) }) as never));
});
afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.restoreAllMocks();
});

describe('elegir mi estado', () => {
    it('con un toque en «Almuerzo» queda puesto por una hora, y ahí mismo se cambia el tiempo', async () => {
        hub.move('available');
        const user = userEvent.setup();
        mount();
        await user.click(await button('Tu estado: Disponible'));
        const menu = screen.getByRole('menu');
        expect(within(menu).getAllByRole('menuitemradio').map((i) => i.textContent)).toEqual([
            'DisponibleTe llegan chats nuevos y llamadas', 'En pausa15 minutos', 'Almuerzo1 hora', 'En reunión30 minutos', 'No disponibleHasta que lo cambies',
        ]);
        expect(within(menu).getByRole('menuitemradio', { name: /^Disponible/ })).toBeChecked();
        await user.click(within(menu).getByRole('menuitemradio', { name: /^Almuerzo/ }));
        await waitFor(() => expect(hub.sent).toEqual([{ status: 'lunch', minutes: undefined, at: undefined, seen: undefined }]));
        // El menú sigue abierto, dice a qué hora vuelve y ofrece otras.
        expect(within(menu).getByRole('menuitemradio', { name: /^Almuerzo\s*Vuelves (mañana )?a la/ })).toBeChecked();
        const until = within(menu).getByRole('group', { name: '¿Hasta cuándo?' });
        expect(within(until).getAllByRole('menuitem').map((i) => i.textContent)).toEqual(['15 min', '30 min', '1 hora', 'Otra hora']);
        await user.click(within(until).getByRole('menuitem', { name: '15 minutos' }));
        await waitFor(() => expect(hub.sent.at(-1)).toMatchObject({ status: 'lunch', minutes: 15 }));
        // Tocar otra vez el que ya está no le vuelve a dar una hora.
        await user.click(within(menu).getByRole('menuitemradio', { name: /^Almuerzo/ }));
        expect(hub.sent).toHaveLength(2);
        await user.keyboard('{Escape}');
        expect(said()).toMatch(/^Tu estado: Almuerzo, vuelves (mañana )?a las? \d/);
    });

    it('se ve enseguida, antes de que conteste el hub, y gana lo último que se tocó', async () => {
        const waiting: (() => void)[] = [];
        vi.mocked(api.put).mockImplementation((_path: string, body?: unknown) => new Promise((done) => waiting.push(() => done({ data: hub.save(body as Record<string, unknown>) }))));
        const user = userEvent.setup();
        mount();
        await user.click(await button('Tu estado: No disponible'));
        await user.click(screen.getByRole('menuitemradio', { name: /^En reunión/ }));
        await user.click(screen.getByRole('menuitemradio', { name: /^No disponible/ }));
        await waitFor(() => expect(said()).toBe('Tu estado: No disponible'));
        // Van de uno en uno: el segundo sale cuando contesta el primero.
        expect(waiting).toHaveLength(1);
        act(() => waiting[0]?.());
        await waitFor(() => expect(waiting).toHaveLength(2));
        expect(said()).toBe('Tu estado: No disponible');
        act(() => waiting[1]?.());
        await waitFor(() => expect(hub.status).toBe('off'));
        await waitFor(() => expect(said()).toBe('Tu estado: No disponible'));
    });

    it('sin conexión se dice y vuelve a lo que tiene el hub: no sale solo media hora después', async () => {
        hub.move('available');
        const user = userEvent.setup();
        mount();
        await user.click(await button('Tu estado: Disponible'));
        offline = true;
        await user.click(screen.getByRole('menuitemradio', { name: /^No disponible/ }));
        await waitFor(() => expect(toasts()).toEqual(['No se cambió tu estado · No hay conexión. Revisa tu internet.']));
        await waitFor(() => expect(said()).toBe('Tu estado: Disponible'));
        offline = false;
        window.dispatchEvent(new Event('online'));
        await waitFor(() => expect(beats).toBeGreaterThan(0));
        expect(hub.status).toBe('available');
        expect(hub.sent).toHaveLength(0);
    });

    it('otra hora: en la del negocio; si no sirve, se dice en el campo', async () => {
        hub.move('available');
        const user = userEvent.setup();
        mount();
        await user.click(await button('Tu estado: Disponible'));
        await user.click(screen.getByRole('menuitemradio', { name: /^En pausa/ }));
        await user.click(await screen.findByRole('menuitem', { name: 'Otra hora' }));
        const dialog = await screen.findByRole('dialog', { name: '¿A qué hora vuelves?' });
        await user.click(within(dialog).getByRole('button', { name: 'Guardar' }));
        expect(within(dialog).getByText('Elige una hora.')).toBeInTheDocument();
        const field = within(dialog).getByLabelText('Hora');
        await user.type(field, '23:30');
        vi.mocked(api.put).mockRejectedValueOnce(new ApiError(422, 'validation', 'Elige una hora dentro de las próximas 12 horas.', { at: 'Elige una hora dentro de las próximas 12 horas.' }, null));
        await user.click(within(dialog).getByRole('button', { name: 'Guardar' }));
        expect(await within(dialog).findByText('Elige una hora dentro de las próximas 12 horas.')).toBeInTheDocument();
        expect(toasts()).toEqual([]);
        await user.click(within(dialog).getByRole('button', { name: 'Guardar' }));
        await waitFor(() => expect(hub.sent.at(-1)).toMatchObject({ status: 'pause', at: '23:30' }));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    });

    it('si atiende una sola persona sigue el interruptor de siempre; quien no recibe chats no tiene ninguno', async () => {
        hub = statusHub({ team: false });
        const user = userEvent.setup();
        mount();
        const toggle = await screen.findByRole('switch', { name: 'Disponible' });
        expect(toggle).not.toBeChecked();
        await user.click(toggle);
        await waitFor(() => expect(hub.status).toBe('available'));
        expect(toggle).toBeChecked();
        await user.click(toggle);
        await waitFor(() => expect(hub.status).toBe('off'));
        cleanup();
        localStorage.clear();
        hub = statusHub({ agent: false });
        mount();
        await waitFor(() => expect(localStorage.getItem(COPY)).not.toBeNull());
        expect(screen.queryByRole('switch')).toBeNull();
        expect(screen.queryByRole('button', { name: /^Tu estado/ })).toBeNull();
    });

    it('dice quién se lo puso, si fue otra persona', async () => {
        hub.move('off', null, 'Marta Díaz');
        const user = userEvent.setup();
        mount();
        await user.click(await button('Tu estado: No disponible'));
        expect(screen.getByText('Marta Díaz te puso en «No disponible».')).toBeInTheDocument();
        // El nombre no se queda guardado en el navegador.
        expect(localStorage.getItem(COPY)).not.toContain('Marta');
    });
});

describe('el mismo en todos los aparatos', () => {
    it('la pausa del computador apaga el celular: por el aviso en vivo o por lo que contesta el latido', async () => {
        vi.useFakeTimers();
        const pass = (ms: number) => act(async () => {
            await vi.advanceTimersByTimeAsync(ms);
        });
        hub.move('available');
        mount();
        await pass(20);
        expect(said()).toBe('Tu estado: Disponible');
        expect(beats).toBe(1);
        // Sin tiempo real: el latido que sigue contesta que está en pausa, y deja de latir.
        hub.move('pause', new Date(Date.now() + 600_000).toISOString());
        await pass(HEARTBEAT_MS + 20);
        expect(beats).toBe(2);
        expect(said()).toMatch(/^Tu estado: En pausa, vuelves/);
        await pass(HEARTBEAT_MS * 3);
        expect(beats).toBe(2);
        // Con tiempo real, al momento. El cambio de otra persona no le pide nada al hub por ella.
        hub.move('available');
        live('inbox.people', { user: 'usr_2' });
        await pass(20);
        expect(said()).toMatch(/En pausa/);
        live('inbox.people', { user: 'usr_1' });
        await pass(20);
        expect(said()).toBe('Tu estado: Disponible');
        expect(beats).toBe(3);
    });

    it('cuántos hay disponibles en cada equipo cambia con el estado de cada quien', async () => {
        const asked = () => vi.mocked(api.get).mock.calls.filter(([path]) => path.endsWith('/inbox/teams')).length;
        const member = (id: string, online: boolean) => ({ id, name: id, status: online ? 'available' : 'pause', back_at: null, online });
        const teams = { data: [{ id: 'itm_1', name: 'Ventas', method: 'round_robin', mine: false, waiting: 0, members: [member('usr_2', true), member('usr_3', true)] }], max: 20 };
        const get = vi.mocked(api.get).getMockImplementation();
        vi.mocked(api.get).mockImplementation((path: string, signal) => (path.endsWith('/inbox/teams') ? Promise.resolve({ ...teams } as never) : (get?.(path, signal) ?? Promise.reject(new Error(path)))));
        function Teams() {
            return <p>{useInboxTeams('ws_1').data?.data.map((team) => `${team.name}: ${team.members.filter((m) => m.online).length}`)}</p>;
        }
        render(
            <QueryClientProvider client={new QueryClient()}>
                <Teams />
            </QueryClientProvider>,
        );
        expect(await screen.findByText('Ventas: 2')).toBeInTheDocument();
        teams.data = teams.data.map((team) => ({ ...team, members: [member('usr_2', false), member('usr_3', true)] }));
        live('inbox.people', { user: 'usr_2' });
        expect(await screen.findByText('Ventas: 1')).toBeInTheDocument();
        expect(asked()).toBe(2);
    });

    it('una respuesta vieja no pisa lo que acabo de tocar', async () => {
        hub.move('available');
        const old = hub.show();
        let answer: ((value: unknown) => void) | undefined;
        const user = userEvent.setup();
        mount();
        await button('Tu estado: Disponible');
        // El latido sale antes del cambio y contesta después.
        vi.mocked(api.post).mockImplementation(() => new Promise((done) => (answer = done as never)));
        show('hidden');
        show('visible');
        await waitFor(() => expect(answer).toBeDefined());
        await user.click(await button('Tu estado: Disponible'));
        await user.click(screen.getByRole('menuitemradio', { name: /^No disponible/ }));
        await waitFor(() => expect(hub.status).toBe('off'));
        act(() => answer?.({ ok: true, data: { ...old, now: new Date(Date.now() + 5000).toISOString() } }));
        await waitFor(() => expect(said()).toBe('Tu estado: No disponible'));
        await new Promise((done) => setTimeout(done, 30));
        expect(said()).toBe('Tu estado: No disponible');
    });

    it('otra pestaña de este navegador se entera, y al abrir se ve lo último que se supo', async () => {
        hub.move('available');
        mount();
        await button('Tu estado: Disponible');
        const copy = JSON.parse(localStorage.getItem(COPY) ?? '{}') as Record<string, unknown>;
        act(() => void window.dispatchEvent(new StorageEvent('storage', { key: COPY, newValue: JSON.stringify({ ...copy, status: 'off', version: 'v9', now: new Date(Date.now() + 10).toISOString() }) })));
        await waitFor(() => expect(said()).toBe('Tu estado: No disponible'));
        // Lo deja guardado tal como llegó: dos pestañas abiertas no se contestan sin parar.
        expect(JSON.parse(localStorage.getItem(COPY) ?? '{}')).toMatchObject({ status: 'off', offset: copy.offset });
        act(() => void window.dispatchEvent(new StorageEvent('storage', { key: COPY, newValue: JSON.stringify({ ...copy, status: 'pause', version: 'v3' }) })));
        await new Promise((done) => setTimeout(done, 20));
        expect(said()).toBe('Tu estado: No disponible');
        cleanup();
        offline = true;
        mount();
        expect(said()).toBe('Tu estado: No disponible');
    });

    it('quien tenía «Disponible» prendido en este navegador sigue disponible; si ya eligió otro, no', async () => {
        localStorage.setItem('igr:inbox:available:ws_1', '1');
        mount();
        await waitFor(() => expect(hub.sent).toEqual([{ status: 'available', minutes: undefined, at: undefined, seen: 'none' }]));
        await waitFor(() => expect(localStorage.getItem('igr:inbox:available:ws_1')).toBeNull());
        cleanup();
        localStorage.clear();
        localStorage.setItem('igr:inbox:available:ws_1', '1');
        hub = statusHub();
        hub.move('pause', new Date(Date.now() + 600_000).toISOString());
        mount();
        await button(/^Tu estado: En pausa/);
        await waitFor(() => expect(localStorage.getItem('igr:inbox:available:ws_1')).toBeNull());
        expect(hub.sent).toHaveLength(0);
        expect(toasts()).toEqual([]);
    });
});

describe('«¿Ya volviste?»', () => {
    it('a la hora de volver pregunta en cualquier pantalla, sin ponerme disponible; «15 minutos más» y «Sí, disponible»', async () => {
        vi.useFakeTimers();
        const pass = (ms: number) => act(async () => {
            await vi.advanceTimersByTimeAsync(ms);
        });
        hub.move('lunch', new Date(Date.now() + 60_000).toISOString());
        mount('/w/ws_1/tableros');
        await pass(20);
        expect(screen.queryByText('¿Ya volviste?')).toBeNull();
        await pass(60_100);
        const ask = screen.getByText('¿Ya volviste?').closest<HTMLElement>('[role=status]');
        expect(ask).toHaveTextContent('Estás en «Almuerzo» y no te llegan chats nuevos.');
        expect(said()).toBe('Tu estado: Almuerzo');
        // Nadie la puso disponible sola: ni el tiempo ni los latidos.
        await pass(30 * 60_000);
        expect(hub.status).toBe('lunch');
        expect(hub.sent).toHaveLength(0);
        const seen = hub.version;
        act(() => within(ask as HTMLElement).getByRole('button', { name: '15 minutos más' }).click());
        await pass(20);
        expect(hub.sent).toEqual([{ status: 'lunch', minutes: 15, at: undefined, seen }]);
        expect(screen.queryByText('¿Ya volviste?')).toBeNull();
        await pass(15 * 60_000 + 100);
        act(() => screen.getByRole('button', { name: 'Sí, disponible' }).click());
        await pass(20);
        expect(hub.status).toBe('available');
        expect(screen.queryByText('¿Ya volviste?')).toBeNull();
        expect(beats).toBeGreaterThan(0);
    });

    it('un celular con el reloj corrido no pregunta antes de tiempo', async () => {
        // El celular va 20 minutos adelantado: para él ya pasó la hora; para el hub faltan 10.
        hub = statusHub({ status: 'pause', ahead: -20 * 60_000 });
        hub.back_at = new Date(Date.now() - 10 * 60_000).toISOString();
        mount();
        await button(/^Tu estado: En pausa, vuelves/);
        expect(screen.queryByText('¿Ya volviste?')).toBeNull();
    });

    it('la X la quita hasta el próximo cambio, y el estado sigue a la vista', async () => {
        hub.move('meeting', new Date(Date.now() - 1000).toISOString());
        const user = userEvent.setup();
        mount();
        await user.click(await button('Cerrar'));
        expect(screen.queryByText('¿Ya volviste?')).toBeNull();
        cleanup();
        mount();
        await button('Tu estado: En reunión');
        expect(screen.queryByText('¿Ya volviste?')).toBeNull();
        expect(hub.sent).toHaveLength(0);
    });

    it('si la app me puso en «Ausente», dice por qué y vuelvo con un toque', async () => {
        hub.move('absent');
        const user = userEvent.setup();
        mount();
        expect(await screen.findByText('Te pusimos en «Ausente»')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: '15 minutos más' })).toBeNull();
        await user.click(screen.getByRole('button', { name: 'Aquí estoy' }));
        await waitFor(() => expect(hub.status).toBe('available'));
    });

    it('si ya había cambiado en otro aparato, no lo pisa y dice cómo quedó', async () => {
        hub.move('lunch', new Date(Date.now() - 1000).toISOString());
        const user = userEvent.setup();
        mount();
        await button('Sí, disponible');
        hub.move('meeting', new Date(Date.now() + 1_800_000).toISOString());
        await user.click(screen.getByRole('button', { name: 'Sí, disponible' }));
        await waitFor(() => expect(toasts()).toEqual(['Ya habías cambiado tu estado en otro dispositivo.']));
        await waitFor(() => expect(said()).toMatch(/^Tu estado: En reunión, vuelves/));
        expect(hub.status).toBe('meeting');
    });

    it('lo que se toca en el aviso del celular se hace al abrir la app, una sola vez y con lo que diga el hub', async () => {
        // La copia de este celular es de antes de la pausa: no se le cree.
        localStorage.setItem(COPY, JSON.stringify({ status: 'available', back_at: null, version: 'v0', by: null, now: new Date(Date.now() - 3_600_000).toISOString(), agent: true, team: true, offset: 0 }));
        hub.move('lunch', new Date(Date.now() - 1000).toISOString());
        const router = mount('/w/ws_1/bandeja?accion=mas');
        await waitFor(() => expect(hub.sent).toHaveLength(1));
        expect(hub.sent[0]).toMatchObject({ status: 'lunch', minutes: 15, seen: 'v1' });
        expect(router.state.location.search).toBe('');
        await waitFor(() => expect(toasts()[0]).toMatch(/^Almuerzo, vuelves (mañana )?a las? \d/));
        cleanup();
        useToasts.setState({ toasts: [] });
        mount('/w/ws_1/bandeja?tab=ahora&accion=volver');
        await waitFor(() => expect(hub.status).toBe('available'));
        await waitFor(() => expect(toasts()).toEqual(['Estás disponible: ya te llegan chats nuevos.']));
        expect(hub.sent).toHaveLength(2);
        cleanup();
        // Un aviso viejo no revive una pausa que ya terminó.
        mount('/w/ws_1/bandeja?accion=mas');
        await button('Tu estado: Disponible');
        await new Promise((done) => setTimeout(done, 30));
        expect(hub.sent).toHaveLength(2);
    });
});
