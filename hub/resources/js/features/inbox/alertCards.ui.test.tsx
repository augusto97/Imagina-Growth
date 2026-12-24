import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { InboxAlertsHost } from './InboxAlertsHost';

/* Los avisos de otros chats no tapan el que se está respondiendo (0.84.0, auditoría C19). */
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
/** Un chat con un ID como los reales: así lo reconoce la ruta. */
const chat = (n: number) => `cnv_01HZZZZZZZZZZZZZZZZZZZZZZ${n}`;
const NAMES: Record<string, string> = { [chat(1)]: 'Laura Gómez', [chat(2)]: 'Pedro Ruiz', [chat(3)]: 'Marta Díaz', [chat(4)]: 'Luis Peña' };

function screenIs(desktop: boolean) {
    vi.stubGlobal('matchMedia', (query: string) => ({ matches: desktop && query.includes('1024'), addEventListener: () => undefined, removeEventListener: () => undefined }));
}
function show(state: 'visible' | 'hidden') {
    Object.defineProperty(document, 'visibilityState', { configurable: true, value: state });
    act(() => void document.dispatchEvent(new Event('visibilitychange')));
}

function mount(at: string) {
    const router = createMemoryRouter([{ path: '*', element: <InboxAlertsHost /> }], { initialEntries: [at] });
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace, me }}>
                <RouterProvider router={router} />
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
    return router;
}
const wait = (ms: number) => act(() => vi.advanceTimersByTimeAsync(ms));
async function arrives(conversation: string, reason = 'inbound') {
    act(() => emit({ conversation, reason, assignee: null }));
    await wait(10);
}
const region = () => screen.getByRole('log');
const cards = () => within(region()).queryAllByRole('button', { name: /^(?!Cerrar)/ });

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    vi.useFakeTimers();
    localStorage.clear();
    useToasts.setState({ toasts: [] });
    show('visible');
    vi.spyOn(document, 'hasFocus').mockReturnValue(true);
    vi.spyOn(api, 'get').mockImplementation((path: string) => {
        const id = /conversations\/(cnv_\w+)/.exec(path)?.[1] ?? '';
        return Promise.resolve(path.includes('/inbox/badge') ? { unread: 0, needs_person: 0, teams: [] } : { id, name: NAMES[id], preview: `Hola, soy ${NAMES[id]}`, type: 'text', channel: 'whatsapp', question: id === chat(1) ? '¿Reciben mascotas?' : null });
    });
});
afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

it.each([
    ['con un chat abierto en el computador', true, `/w/ws_1/bandeja/${chat(9)}`],
    ['en el celular, en cualquier pantalla', false, '/w/ws_1/inicio'],
])('%s sale una sola tarjeta, con cuántos chats más esperan', async (_name, desktop, at) => {
    screenIs(desktop);
    mount(at);
    await arrives(chat(1));
    expect(region()).not.toHaveTextContent('más');
    await arrives(chat(2));
    await arrives(chat(3));
    expect(cards()).toHaveLength(1);
    expect(region()).toHaveTextContent('Marta Díaz');
    expect(region()).toHaveTextContent('y 2 chats más');
    await arrives(chat(2)); // otro mensaje del mismo chat no cuenta dos veces
    expect(region()).toHaveTextContent('Pedro Ruiz');
    expect(region()).toHaveTextContent('y 2 chats más');
});

it('un chat que espera a una persona va antes que un mensaje', async () => {
    screenIs(true);
    mount(`/w/ws_1/bandeja/${chat(9)}`);
    await arrives(chat(1), 'handoff');
    await arrives(chat(2));
    expect(region()).toHaveTextContent('La IA te pasó el chat de Laura Gómez');
    expect(region()).toHaveTextContent('y 1 chat más');
});

it('lo que pregunta la IA (0.87.0) trae la pregunta, va antes que un mensaje y abre el chat para contestarla', async () => {
    screenIs(true);
    const router = mount(`/w/ws_1/bandeja/${chat(9)}`);
    await arrives(chat(1), 'question');
    await arrives(chat(2));
    expect(region()).toHaveTextContent('La IA te pregunta · Laura Gómez');
    expect(region()).toHaveTextContent('¿Reciben mascotas?');
    fireEvent.click(cards()[0] as HTMLElement);
    await wait(10);
    expect(router.state.location.pathname + router.state.location.search).toBe(`/w/ws_1/bandeja/${chat(1)}?accion=contestar`);
    // Contestarla no vuelve a avisar.
    await act(() => router.navigate('/w/ws_1/inicio'));
    await arrives(chat(3), 'question_done');
    expect(region()).not.toHaveTextContent('Marta');
});

it('en el celular, con un chat abierto, sale donde empiezan los mensajes y no sobre «Tomar el chat»', async () => {
    screenIs(false);
    const at = (top: number, bottom: number) => () => ({ top, bottom, left: 0, right: 390, width: 390, height: bottom - top }) as DOMRect;
    const messages = document.createElement('div');
    messages.dataset.igrMessages = '';
    messages.getBoundingClientRect = at(110, 690);
    document.body.append(messages);
    mount(`/w/ws_1/bandeja/${chat(9)}`);
    region().getBoundingClientRect = at(68, 130);
    await arrives(chat(1));
    expect(region().style.getPropertyValue('--igr-move')).toBe('50px');
    messages.remove();
    // En otra pantalla, debajo de la cabecera.
    await arrives(chat(2));
    expect(region().style.getPropertyValue('--igr-move')).toBe('0px');
});

it('en el computador, sin un chat abierto, hasta tres apiladas', async () => {
    screenIs(true);
    mount('/w/ws_1/inicio');
    for (const c of [chat(1), chat(2), chat(3), chat(4)]) await arrives(c);
    expect(cards()).toHaveLength(3);
    expect(region()).not.toHaveTextContent('Laura');
    expect(region()).toHaveTextContent('y 1 chat más');
});

it('tocar la tarjeta abre ese chat y deja las demás; abrirlo desde la lista también la quita', async () => {
    screenIs(true);
    const router = mount(`/w/ws_1/bandeja/${chat(9)}`);
    await arrives(chat(1));
    await arrives(chat(2));
    fireEvent.click(cards()[0] as HTMLElement);
    await wait(10);
    expect(router.state.location.pathname).toBe(`/w/ws_1/bandeja/${chat(2)}`);
    expect(region()).toHaveTextContent('Laura Gómez');
    expect(region()).not.toHaveTextContent('Pedro');
    await act(() => router.navigate(`/w/ws_1/bandeja/${chat(1)}`));
    expect(cards()).toHaveLength(0);
});

it('se va sola a los 8 segundos, pero no mientras alguien la mira ni con la pestaña en segundo plano', async () => {
    screenIs(true);
    mount(`/w/ws_1/bandeja/${chat(9)}`);
    await arrives(chat(1));
    fireEvent.pointerEnter(region());
    await wait(60_000);
    expect(cards()).toHaveLength(1);
    fireEvent.pointerLeave(region());
    show('hidden');
    await wait(60_000);
    expect(cards()).toHaveLength(1);
    show('visible');
    await wait(7_000);
    expect(cards()).toHaveLength(1);
    await wait(1_500);
    expect(cards()).toHaveLength(0);
});

it('con el teclado: F8 lleva a la tarjeta y Escape la cierra y devuelve el foco', async () => {
    screenIs(true);
    mount(`/w/ws_1/bandeja/${chat(9)}`);
    const editor = document.createElement('textarea');
    document.body.append(editor);
    editor.focus();
    await arrives(chat(1));
    fireEvent.keyDown(window, { key: 'F8' });
    expect(document.activeElement).toHaveTextContent('Laura Gómez');
    fireEvent.keyDown(document.activeElement as Element, { key: 'Escape' });
    expect(cards()).toHaveLength(0);
    expect(document.activeElement).toBe(editor);
    editor.remove();
});
