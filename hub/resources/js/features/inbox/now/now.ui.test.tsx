import { focusManager, QueryClient, QueryClientProvider } from '@tanstack/react-query';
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
import { InboxPage } from '../InboxPage';
import { type StatusHub, statusHub } from '../status.fixtures';
import type { ConversationList } from '../types';
import type { InboxNow, QueueWatch } from './now';
import { ago, inboxNow, person, team, transfer } from './now.fixtures';
import { NowTab } from './NowTab';

/*
 * «Ahora» (0.88.0, docs/diseno/equipo-en-orden.md §5): dice si hay que hacer algo, cada cifra abre esos mismos chats, pasar los de alguien
 * dice cuántos y a quién y se puede deshacer, y con la pestaña del navegador oculta no pide nada.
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
    id: 'ws_1', name: 'Pinturas Andinas', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active', role: 'owner',
    abilities: ['viewWorkspace', 'useInbox', 'viewAllContacts', 'manageInbox', 'manageWorkspace'], capabilities: { store: false, services: true },
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Ana', locale: 'es-CO', is_platform_admin: false }, workspaces: [workspace], require_two_factor: false } as never;

const chats = { data: [], next_before: null, next_waiting: null, counts: { mine: 0, unassigned: 0, unread: 0 } as ConversationList['counts'], accounts: [], ai_agents: [] };

let status: StatusHub;
let now: InboxNow;
let asked: string[];
let posted: [string, unknown][];
let answer: (path: string, body: Record<string, unknown>) => unknown;

const askedNow = () => asked.filter((path) => path.endsWith('/inbox/now')).length;
const lists = () => asked.filter((path) => /inbox\/conversations\?/.test(path)).map((path) => path.split('?')[1]);

function mount(element: React.ReactNode, at = '/w/ws_1/bandeja') {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    const page = <TooltipProvider>{element}</TooltipProvider>;
    const router = createMemoryRouter(
        [
            { path: '/w/:workspace/bandeja', element: page },
            { path: '/w/:workspace/bandeja/:conversation', element: page },
            { path: '*', element: <p>otra pantalla</p> },
        ],
        { initialEntries: [at] },
    );
    const view = render(
        <QueryClientProvider client={client}>
            <WorkspaceContext.Provider value={{ workspace, me }}>
                <RouterProvider router={router} />
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
    return { router, client, ...view };
}

const shown = vi.fn();
const tab = () => mount(<NowTab onShow={shown} />);
const toasts = () => useToasts.getState().toasts.map((t) => [t.title, t.description].filter(Boolean).join(' · '));

function phone() {
    vi.stubGlobal('matchMedia', (q: string) => ({ matches: q.includes('max-width: 767px'), media: q, addEventListener: () => undefined, removeEventListener: () => undefined }));
}

function show(state: 'visible' | 'hidden') {
    Object.defineProperty(document, 'visibilityState', { configurable: true, value: state });
    act(() => void window.dispatchEvent(new Event('visibilitychange')));
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    localStorage.clear();
    shown.mockClear();
    useToasts.setState({ toasts: [] });
    events.clear();
    status = statusHub({ status: 'available' });
    now = inboxNow({ at: new Date().toISOString() });
    asked = [];
    posted = [];
    answer = () => ({ data: transfer() });
    Element.prototype.scrollIntoView = vi.fn();
    vi.spyOn(api, 'get').mockImplementation((path: string) => {
        asked.push(path);
        if (path === '/api/me') return Promise.resolve(me);
        if (path.endsWith('/inbox/now')) return Promise.resolve({ data: now });
        if (path.endsWith('/inbox/status')) return Promise.resolve({ data: status.show() });
        if (/inbox\/conversations(\?|$)/.test(path)) return Promise.resolve(chats);
        if (path.endsWith('/later')) return Promise.resolve({ reminders: [], scheduled: [], presets: [], window: null });
        return Promise.resolve({ data: [] });
    });
    const send = (path: string, body?: unknown) => {
        posted.push([path.replace('/api/w/ws_1/inbox/', ''), body]);
        if (path.endsWith('/inbox/presence')) return Promise.resolve({ data: status.beat() } as never);
        if (path.endsWith('/inbox/status')) return Promise.resolve({ data: status.save(body as Record<string, unknown>) } as never);
        return Promise.resolve()
            .then(() => answer(path, (body ?? {}) as Record<string, unknown>))
            .then((x) => x as never);
    };
    vi.spyOn(api, 'post').mockImplementation(send);
    vi.spyOn(api, 'put').mockImplementation(send);
});

afterEach(() => {
    cleanup();
    show('visible');
    vi.useRealTimers();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('quién la ve', () => {
    it('quien ve todos los chats, si atienden dos personas o más; un enlace a ella la abre sin pasar por las conversaciones', async () => {
        const user = userEvent.setup();
        const { router } = mount(<InboxPage />, '/w/ws_1/bandeja?tab=ahora');
        // Mientras no se sabe si hay equipo, espera ahí mismo.
        expect(screen.queryByRole('tab', { name: 'Conversaciones', selected: true })).toBeNull();
        expect(await screen.findByText('Todo en orden')).toBeInTheDocument();
        expect(screen.getAllByRole('tab').map((x) => x.textContent)).toEqual(['Conversaciones', 'Ahora', 'Métricas', 'Ajustes']);
        await user.click(screen.getByRole('tab', { name: 'Conversaciones' }));
        expect(router.state.location.search).toBe('');
        expect(screen.queryByText('Todo en orden')).toBeNull();
    });

    it('con una sola persona no aparece, ni siquiera con el enlace', async () => {
        status.team = false;
        mount(<InboxPage />, '/w/ws_1/bandeja?tab=ahora');
        expect(await screen.findByRole('tab', { name: 'Conversaciones', selected: true })).toBeInTheDocument();
        expect(screen.queryByRole('tab', { name: 'Ahora' })).toBeNull();
        expect(askedNow()).toBe(0);
    });

    it('un asesor que solo ve sus chats no la tiene', async () => {
        const { abilities } = workspace;
        workspace.abilities = ['viewWorkspace', 'useInbox'];
        try {
            mount(<InboxPage />, '/w/ws_1/bandeja?tab=ahora');
            expect(await screen.findByRole('button', { name: 'Tu estado: Disponible' })).toBeInTheDocument();
            expect(screen.queryByRole('tab', { name: 'Ahora' })).toBeNull();
            expect(askedNow()).toBe(0);
        } finally {
            workspace.abilities = abilities;
        }
    });

    it('en el celular está en «Más»', async () => {
        phone();
        const user = userEvent.setup();
        mount(<InboxPage />);
        await screen.findByRole('button', { name: 'Tu estado: Disponible' });
        await user.click(screen.getByRole('button', { name: 'Más de la bandeja' }));
        await user.click(screen.getByRole('menuitem', { name: 'Ahora' }));
        expect(await screen.findByRole('heading', { level: 1, name: 'Ahora' })).toBeInTheDocument();
        expect(await screen.findByText('Todo en orden')).toBeInTheDocument();
    });
});

describe('cada cifra abre esos chats', () => {
    it('«5 clientes llevan más de 20 minutos» pide esa misma lista, dice qué filtra y con «Atrás» se vuelve', async () => {
        now = { ...now, at: ago(0), minutes: 20, waiting: { total: 7, late: 5, since: ago(65), rows: [] } };
        const user = userEvent.setup();
        const { router } = mount(<InboxPage />, '/w/ws_1/bandeja?tab=ahora');
        const line = (await screen.findByText('5 clientes llevan más de 20 minutos esperando')).closest('li') as HTMLElement;
        expect(line).toHaveTextContent('El primero lleva 1 h 5 min.');
        await user.click(within(line).getByRole('button', { name: 'Verlos' }));
        expect(await screen.findByText('Esperan hace más de 20 minutos')).toBeInTheDocument();
        await waitFor(() => expect(lists().at(-1)).toBe('view=needs_person&status=open&sort=waiting&waited=20'));
        expect(router.state.location.search).toBe('');
        await act(() => router.navigate(-1));
        expect(await screen.findByText('5 clientes llevan más de 20 minutos esperando')).toBeInTheDocument();
    });

    it('las de cada persona, la cola de un equipo y los de la IA', async () => {
        now = {
            ...now, at: ago(0), max_open: 10, ai: { state: 'auto', reason: null, team_hours: false, alone: 12 }, waiting: { total: 4, late: 0, since: ago(3), rows: [] }, ownerless: { waiting: 2, late: 0, since: ago(3) },
            people: [person('usr_1', 'Ana', { me: true }), person('usr_2', 'Laura', { open: 10, waiting: 2, since: ago(3) })], teams: [team('itm_1', 'Ventas', { waiting: 1, since: ago(3) })],
        };
        const user = userEvent.setup();
        tab();
        await user.click(await screen.findByRole('button', { name: /^Ver los chats abiertos de Laura: 10 de 10 abiertos/ }));
        expect(shown).toHaveBeenLastCalledWith({ assignee: 'usr_2', assigneeName: 'Laura' });
        expect(screen.getByText('Disponible · llegó a su tope de chats')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Ver los chats de Laura que esperan: 2 esperan, hasta 3 min' }));
        expect(shown).toHaveBeenLastCalledWith({ view: 'needs_person', sort: 'waiting', assignee: 'usr_2', assigneeName: 'Laura' });
        await user.click(screen.getByRole('button', { name: 'Ver los chats en la cola de Ventas: 1 en cola hace 3 min' }));
        expect(shown).toHaveBeenLastCalledWith({ view: 'needs_person', sort: 'waiting', assignee: 'none', team: 'itm_1', teamName: 'Ventas' });
        await user.click(screen.getByRole('button', { name: 'Atiende sola 12 chats' }));
        expect(shown).toHaveBeenLastCalledWith({ ai_alone: true });
        await user.click(screen.getByRole('button', { name: 'Ver los 4' }));
        expect(shown).toHaveBeenLastCalledWith({ view: 'needs_person', sort: 'waiting' });
        await user.click(screen.getByRole('button', { name: '2 no los tiene nadie' }));
        expect(shown).toHaveBeenLastCalledWith({ view: 'needs_person', sort: 'waiting', assignee: 'none' });
        // Ana no tiene ninguno: no hay nada que abrir.
        expect(screen.queryByRole('button', { name: /de Ana/ })).toBeNull();
    });

    it('quién espera: con quién lo tiene y cuánto lleva; cada uno abre su chat, y en el celular salen los primeros cinco', async () => {
        const row = (n: number, over = {}) => ({ id: `cnv_${n}`, name: `Cliente ${n}`, channel: 'whatsapp' as const, since: new Date(Date.now() - n * 60_000 - 5_000).toISOString(), late: n > 15, hold: null, asks: false, assignee: null, team: null, ...over });
        now = { ...now, waiting: { total: 7, late: 1, since: ago(18), rows: [row(18, { assignee: { id: 'usr_2', name: 'Laura' }, team: 'Ventas' }), row(7, { asks: true }), row(6), row(5), row(4), row(3), row(2)] } };
        const { unmount } = tab();
        const first = await screen.findByRole('link', { name: /Cliente 18/ });
        expect(first).toHaveAttribute('href', '/w/ws_1/bandeja/cnv_18');
        expect(first).toHaveTextContent('Laura · Ventas');
        expect(first).toHaveTextContent('hace 18 min');
        expect(screen.getByRole('link', { name: /Cliente 7/ })).toHaveTextContent('Sin asignar');
        // La IA le preguntó algo al equipo en ese chat (0.87.0): se dice, y abre con el cursor en la respuesta.
        expect(first).not.toHaveTextContent('La IA te pregunta');
        expect(screen.getByRole('link', { name: /Cliente 7/ })).toHaveTextContent('La IA te pregunta');
        expect(screen.getByRole('link', { name: /Cliente 7/ })).toHaveAttribute('href', '/w/ws_1/bandeja/cnv_7?accion=contestar');
        expect(screen.getAllByRole('link', { name: /Cliente/ })).toHaveLength(7);
        unmount();
        phone();
        tab();
        await screen.findByRole('link', { name: /Cliente 18/ });
        expect(screen.getAllByRole('link', { name: /Cliente/ })).toHaveLength(5);
        expect(screen.getByRole('button', { name: 'Ver los 7' })).toBeInTheDocument();
    });
});

describe('el aviso «Te pasaron 3 chats»', () => {
    it('abre los míos también con la Bandeja ya abierta, y con «Atrás» no vuelve a ponerlos encima de lo que elegí', async () => {
        const user = userEvent.setup();
        const { router } = mount(<InboxPage />);
        await waitFor(() => expect(lists()).toEqual(['status=open']));
        await act(() => router.navigate('/w/ws_1/bandeja?vista=mios'));
        await waitFor(() => expect(lists().at(-1)).toBe('view=mine&status=open'));
        expect(router.state.location.search).toBe('');
        await user.click(screen.getByRole('button', { name: /^Todas/ }));
        await waitFor(() => expect(screen.getByRole('button', { name: /^Todas/ })).toHaveAttribute('aria-pressed', 'true'));
        await act(() => router.navigate('/w/ws_1/bandeja/cnv_1'));
        await act(() => router.navigate(-1));
        expect(screen.getByRole('button', { name: /^Todas/ })).toHaveAttribute('aria-pressed', 'true');
        // El mismo aviso otra vez, también.
        await act(() => router.navigate('/w/ws_1/bandeja?vista=mios'));
        await waitFor(() => expect(screen.getByRole('button', { name: /^Mías/ })).toHaveAttribute('aria-pressed', 'true'));
    });
});

describe('pasar los chats de alguien', () => {
    beforeEach(() => {
        now = {
            ...now, max_open: 10, online: 2, waiting: { total: 3, late: 3, since: ago(40), rows: [] },
            people: [
                person('usr_1', 'Ana', { me: true, open: 4 }),
                person('usr_3', 'Pedro', { open: 9 }),
                person('usr_2', 'Laura', { status: 'lunch', online: false, back_at: new Date(Date.now() + 3_600_000).toISOString(), open: 6, waiting: 3, late: 3, since: ago(40) }),
                person('usr_4', 'Sofía', { status: 'off', online: false }),
            ],
        };
    });
    const open = async (user: ReturnType<typeof userEvent.setup>) => {
        const line = (await screen.findByText(/^3 clientes de Laura llevan más de 15 minutos esperando$/)).closest('li') as HTMLElement;
        expect(line).toHaveTextContent(/Almuerzo, vuelve (mañana )?a la/);
        await user.click(within(line).getByRole('button', { name: 'Pasar sus chats' }));
        return screen.getByRole('dialog', { name: 'Pasar los chats de Laura' });
    };

    it('propone los que esperan, repartidos entre quienes están; dice cuántos son y se deshace', async () => {
        const user = userEvent.setup();
        tab();
        const dialog = await open(user);
        expect(within(dialog).getByRole('radio', { name: /Los que esperan respuesta.*3 chats/ })).toBeChecked();
        expect(within(dialog).getByRole('radio', { name: /Repartir entre quienes están disponibles.*2 personas/ })).toBeChecked();
        const done = transfer({ to: null, moved: 3, total: 3, position: 3, at: new Date(Date.now() - 125_000).toISOString() });
        answer = (path) => {
            const next = path.endsWith('/undo') ? { ...done, status: 'undone' as const, undone: 3, can_undo: false } : done;
            now = { ...now, transfers: [next] };
            return { data: next };
        };
        await user.click(within(dialog).getByRole('button', { name: 'Pasar 3 chats' }));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(posted.at(-1)).toEqual(['now/people/usr_2/hand-over', { only: 'waiting' }]);
        const result = screen.getByRole('region', { name: 'Cambios de hace un momento' });
        expect(result).toHaveTextContent('3 chats de Laura se repartieron entre el equipo');
        expect(result).toHaveTextContent('Marta, hace 2 min');
        expect(toasts()).toEqual(['3 chats de Laura se repartieron entre el equipo']);
        await user.click(within(result).getByRole('button', { name: 'Deshacer' }));
        await waitFor(() => expect(posted.at(-1)?.[0]).toBe('now/transfers/itr_1/undo'));
        // El aviso que ofrecía deshacerlo se va: ya se hizo.
        await waitFor(() => expect(toasts()).toEqual(['3 chats volvieron a Laura']));
        expect(within(result).queryByRole('button', { name: 'Deshacer' })).toBeNull();
    });

    it('si solo son algunos, lleva a la lista con los suyos para elegirlos', async () => {
        const user = userEvent.setup();
        tab();
        const dialog = await open(user);
        await user.click(within(dialog).getByRole('button', { name: 'Elegir cuáles en la lista' }));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(shown).toHaveBeenLastCalledWith(expect.objectContaining({ assignee: 'usr_2', assigneeName: 'Laura' }));
        expect(posted.filter(([path]) => path.includes('hand-over'))).toEqual([]);
    });

    it('a una persona: dice con cuántos queda, avisa si pasa de su tope y deja elegir a quien no está', async () => {
        const user = userEvent.setup();
        tab();
        const dialog = await open(user);
        await user.click(within(dialog).getByRole('radio', { name: /Todos los abiertos/ }));
        const names = within(dialog).getAllByRole('radio').map((r) => r.closest('label')?.textContent ?? '');
        expect(names.map((n) => /Ana|Pedro|Sofía/.exec(n)?.[0]).filter(Boolean)).toEqual(['Ana', 'Pedro', 'Sofía']);
        await user.click(within(dialog).getByRole('radio', { name: /Ana/ }));
        expect(dialog).toHaveTextContent('Quedará con 10 chats');
        await user.click(within(dialog).getByRole('radio', { name: /Pedro/ }));
        expect(dialog).toHaveTextContent('Quedará con 15, más que el tope de 10');
        await user.click(within(dialog).getByRole('radio', { name: /Sofía.*No disponible/ }));
        await user.click(within(dialog).getByRole('button', { name: 'Pasar 6 chats' }));
        await waitFor(() => expect(posted.at(-1)).toEqual(['now/people/usr_2/hand-over', { to: 'usr_4' }]));
    });

    it('sin nadie con cupo pide elegir a alguien, y lo que dice el hub se lee ahí mismo', async () => {
        now.people = now.people.map((p) => (p.online ? { ...p, open: 10 } : p));
        const user = userEvent.setup();
        tab();
        const dialog = await open(user);
        expect(within(dialog).getByRole('radio', { name: /Repartir entre/ })).toBeDisabled();
        expect(dialog).toHaveTextContent('Quienes están disponibles ya tienen 10 chats, el tope por persona');
        await user.click(within(dialog).getByRole('button', { name: 'Pasar 3 chats' }));
        expect(within(dialog).getByRole('alert')).toHaveTextContent('Elige a quién pasárselos.');
        expect(posted).toEqual([]);
        await user.click(within(dialog).getByRole('radio', { name: /Ana/ }));
        expect(within(dialog).queryByRole('alert')).toBeNull();
        answer = () => {
            throw new ApiError(422, 'validation', 'Ninguno de sus chats espera respuesta.', { chats: 'Ninguno de sus chats espera respuesta.' }, null);
        };
        await user.click(within(dialog).getByRole('button', { name: 'Pasar 3 chats' }));
        expect(await within(dialog).findByRole('alert')).toHaveTextContent('Ninguno de sus chats espera respuesta.');
        // Al cerrar no pregunta «¿Cerrar sin guardar?»: son dos toques.
        await user.keyboard('{Escape}');
        expect(screen.queryByRole('dialog')).toBeNull();
        expect(screen.queryByRole('alertdialog')).toBeNull();
    });

    it('muchos: se ve por dónde va mientras se mueven y se pide más seguido hasta que terminan', async () => {
        vi.useFakeTimers({ shouldAdvanceTime: true });
        const user = userEvent.setup({ advanceTimers: vi.advanceTimersByTime });
        tab();
        const dialog = await open(user);
        const running = transfer({ status: 'running', to: null, total: 120, position: 50, moved: 50, can_undo: false });
        answer = () => ({ data: running });
        now = { ...now, transfers: [running] };
        await user.click(within(dialog).getByRole('button', { name: 'Pasar 3 chats' }));
        expect(await screen.findByText('Repartiendo los chats de Laura')).toBeInTheDocument();
        expect(screen.getByRole('progressbar', { name: 'Repartiendo los chats de Laura' })).toHaveAttribute('aria-valuenow', '42');
        expect(toasts()).toEqual(['Se están pasando. Puedes seguir trabajando.']);
        now = { ...now, transfers: [transfer({ to: null, total: 120, position: 120, moved: 118 })] };
        await act(() => vi.advanceTimersByTimeAsync(3_100));
        expect(await screen.findByText('118 chats de Laura se repartieron entre el equipo')).toBeInTheDocument();
        expect(screen.queryByRole('progressbar')).toBeNull();
    });
});

describe('las demás acciones', () => {
    it('repartir los que nadie tiene; si ya no hay, lo dice', async () => {
        now = { ...now, waiting: { total: 3, late: 2, since: ago(30), rows: [] }, ownerless: { waiting: 3, late: 2, since: ago(30) } };
        const user = userEvent.setup();
        tab();
        const line = (await screen.findByText('3 clientes esperan y nadie los tiene')).closest('li') as HTMLElement;
        // Ya se ofrece arriba: no se repite abajo.
        expect(screen.getAllByRole('button', { name: 'Repartir ahora' })).toHaveLength(1);
        answer = () => {
            throw new ApiError(422, 'validation', 'Ya no espera nadie sin asignar.', { chats: 'Ya no espera nadie sin asignar.' }, null);
        };
        await user.click(within(line).getByRole('button', { name: 'Repartir ahora' }));
        await waitFor(() => expect(toasts()).toEqual(['Ya no espera nadie sin asignar.']));
        expect(posted.at(-1)).toEqual(['now/share', {}]);
    });

    it('la cola de un equipo se reparte entre los suyos', async () => {
        now = { ...now, teams: [team('itm_1', 'Ventas', { waiting: 2, since: ago(4) }), team('itm_2', 'Soporte', { online: 0, waiting: 1, since: ago(4) })] };
        const user = userEvent.setup();
        tab();
        await user.click(await screen.findByRole('button', { name: 'Repartir los chats en la cola de Ventas' }));
        await waitFor(() => expect(posted.at(-1)).toEqual(['now/share', { team: 'itm_1' }]));
        // Sin nadie disponible en Soporte no hay a quién dárselos.
        expect(screen.queryByRole('button', { name: 'Repartir los chats en la cola de Soporte' })).toBeNull();
        expect(screen.getByText('Nadie disponible')).toBeInTheDocument();
    });

    it('sin nadie disponible, quien mira puede ponerse disponible ahí mismo', async () => {
        status.move('off');
        now = { ...now, online: 0, people: now.people.map((p) => ({ ...p, status: 'off' as const, online: false })), waiting: { total: 2, late: 0, since: ago(3), rows: [] }, ownerless: { waiting: 2, late: 0, since: ago(3) } };
        const user = userEvent.setup();
        tab();
        expect(await screen.findByText('Nadie está disponible y 2 clientes esperan sin asignar')).toBeInTheDocument();
        await user.click(await screen.findByRole('button', { name: 'Ponerme disponible' }));
        await waitFor(() => expect(status.status).toBe('available'));
        expect(screen.queryByRole('button', { name: 'Repartir ahora' })).toBeNull();
        await user.click(screen.getByRole('button', { name: 'Verlos' }));
        expect(shown).toHaveBeenLastCalledWith({ view: 'needs_person', sort: 'waiting', assignee: 'none' });
    });

    it('la IA que no puede responder dice por qué y dónde se arregla', async () => {
        now = { ...now, ai: { state: 'no_ai', reason: 'own_error', team_hours: false, alone: 0 } };
        tab();
        const line = (await screen.findByText('La IA está prendida, pero no puede responder')).closest('li') as HTMLElement;
        expect(line).toHaveTextContent('Tu clave de IA dejó de funcionar');
        expect(within(line).getByRole('link', { name: 'Ir a Ajustes → IA' })).toHaveAttribute('href', '/w/ws_1/ia');
        expect(screen.getByText('No puede responder: responde tu equipo.')).toBeInTheDocument();
    });

    it('quien administra cambia el estado de otra persona con lo que estaba viendo; si ella lo cambió, gana ella', async () => {
        now.people = [person('usr_1', 'Ana', { me: true }), person('usr_2', 'Laura', { version: 'v7', open: 2 })];
        const user = userEvent.setup();
        tab();
        // El mío se cambia arriba, y no tengo chats que pasar.
        await user.click(await screen.findByRole('button', { name: 'Opciones de Laura' }));
        expect(screen.queryByRole('button', { name: 'Opciones de Ana' })).toBeNull();
        expect(screen.getByRole('menuitemradio', { name: /Disponible/, checked: true })).toBeInTheDocument();
        answer = () => ({ ok: true });
        await user.click(screen.getByRole('menuitemradio', { name: 'No disponible' }));
        await waitFor(() => expect(posted.at(-1)).toEqual(['people/usr_2/status', { status: 'off', seen: 'v7' }]));
        await waitFor(() => expect(toasts()).toEqual(['Laura quedó en «No disponible» · Le avisamos. Sus chats siguen a su nombre.']));
        useToasts.setState({ toasts: [] });
        answer = () => {
            throw new ApiError(409, 'server', 'Laura acaba de cambiar su estado a «Almuerzo».', {}, null);
        };
        await user.click(screen.getByRole('button', { name: 'Opciones de Laura' }));
        await user.click(screen.getByRole('menuitemradio', { name: /En pausa/ }));
        await waitFor(() => expect(toasts()).toEqual(['Laura acaba de cambiar su estado a «Almuerzo».']));
    });

    it('quien no administra ve los estados y no los cambia', async () => {
        now = { ...now, can: { status: false }, people: [person('usr_1', 'Ana', { me: true }), person('usr_2', 'Laura', { open: 2 })] };
        const user = userEvent.setup();
        tab();
        await user.click(await screen.findByRole('button', { name: 'Opciones de Laura' }));
        expect(screen.getAllByRole('menuitem').map((x) => x.textContent)).toEqual(['Ver sus chats abiertos', 'Pasar sus chats']);
        expect(screen.queryByRole('menuitemradio')).toBeNull();
    });

    it('«Avísame» se prende y se ajusta al tocarlo; si no se guarda, vuelve a como estaba', async () => {
        const user = userEvent.setup();
        tab();
        const toggle = await screen.findByRole('switch', { name: 'Avísame si se acumulan los clientes' });
        expect(toggle).not.toBeChecked();
        answer = (_path, body) => {
            now = { ...now, watch: body as unknown as QueueWatch };
            return { data: body };
        };
        await user.click(toggle);
        expect(toggle).toBeChecked();
        await user.selectOptions(await screen.findByRole('combobox', { name: 'Cuántos clientes' }), '3 clientes');
        await user.selectOptions(screen.getByRole('combobox', { name: 'Cuánto tiempo' }), '1 hora');
        await waitFor(() => expect(posted.map(([, body]) => body)).toEqual([{ on: true, chats: 5, minutes: 15 }, { on: true, chats: 3, minutes: 15 }, { on: true, chats: 3, minutes: 60 }]));
        await waitFor(() => expect(screen.getByRole('combobox', { name: 'Cuánto tiempo' })).toHaveValue('60'));
        answer = () => {
            throw new ApiError(0, 'network', 'No hay conexión. Revisa tu internet.', {}, null);
        };
        await user.click(toggle);
        await waitFor(() => expect(toasts()).toEqual(['No se guardó tu aviso · No hay conexión. Revisa tu internet.']));
        expect(toggle).toBeChecked();
    });
});

describe('se pone al día sola', () => {
    const settle = (ms = 0) => act(() => vi.advanceTimersByTimeAsync(ms));

    it('cada 30 segundos a la vista; oculta no pide nada, tampoco con avisos en vivo, y al volver pide una vez', async () => {
        vi.useFakeTimers();
        const focus = vi.spyOn(focusManager, 'isFocused').mockImplementation(() => document.visibilityState !== 'hidden');
        tab();
        await settle();
        expect(askedNow()).toBe(1);
        await settle(30_000);
        expect(askedNow()).toBe(2);
        show('hidden');
        live('inbox.updated', { conversation: 'cnv_1', reason: 'inbound' });
        live('inbox.people', { user: 'usr_2' });
        await settle(10 * 60_000);
        expect(askedNow()).toBe(2);
        show('visible');
        await settle(100);
        expect(askedNow()).toBe(3);
        focus.mockRestore();
    });

    it('con un aviso en vivo pide enseguida y una vez más cuando el hub ya olvidó lo de antes; con muchos, cada 5 segundos', async () => {
        vi.useFakeTimers();
        tab();
        await settle();
        const before = askedNow();
        for (let i = 0; i < 40; i += 1) live('inbox.updated', { conversation: `cnv_${i}`, reason: 'inbound' });
        await settle();
        expect(askedNow() - before).toBe(1);
        await settle(5_000);
        expect(askedNow() - before).toBe(2);
        await settle(10_000);
        expect(askedNow() - before).toBe(2);
        // «Leído» no cambia quién espera.
        live('inbox.updated', { conversation: 'cnv_1', reason: 'delivery' });
        await settle(6_000);
        expect(askedNow() - before).toBe(2);
        live('inbox.people', { user: 'usr_2' });
        await settle();
        expect(askedNow() - before).toBe(3);
    });

    it('si falla la actualización se sigue viendo lo último, con su hora; si nunca llegó, dice qué pasó', async () => {
        const { client, unmount } = tab();
        await screen.findByText('Todo en orden');
        const get = vi.mocked(api.get).getMockImplementation();
        vi.mocked(api.get).mockImplementation(() => Promise.reject(new ApiError(0, 'network', 'No hay conexión. Revisa tu internet.', {}, null)));
        await act(() => client.invalidateQueries());
        expect(await screen.findByText(/Ves lo de las/)).toBeInTheDocument();
        expect(screen.getByText('Todo en orden')).toBeInTheDocument();
        unmount();
        tab();
        expect(await screen.findByRole('button', { name: 'Reintentar' })).toBeInTheDocument();
        if (get) vi.mocked(api.get).mockImplementation(get);
    });

    it('los tiempos se cuentan con el reloj del hub, no con el del aparato', async () => {
        const ahead = 3 * 3_600_000;
        now = { ...now, at: new Date(Date.now() + ahead).toISOString(), waiting: { total: 1, late: 0, since: null, rows: [{ id: 'cnv_1', name: 'Cliente', channel: 'web', since: new Date(Date.now() + ahead - 4 * 60_000 - 5_000).toISOString(), late: false, hold: null, asks: false, assignee: null, team: null }] } };
        tab();
        expect(await screen.findByRole('link', { name: /Cliente/ })).toHaveTextContent('hace 4 min');
    });
});
