import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { ChatMessages } from '../ChatMessages';
import { ChatMoreMenu } from '../ChatPane';
import { ChatPremiumBridge } from '../ChatPremium';
import { inboxShortcutFor } from '../shortcuts';
import type { ChatHistoryPage, ChatMessage, ChatStretchPage, ConversationDetail, ConversationNote } from '../types';
import { ChatSearchBar } from './ChatSearchBar';
import { closeSearch } from './store';

/* «Buscar en este chat» (0.88.0, docs/diseno/equipo-en-orden.md §8.3): se abre con Ctrl/⌘ F o desde «Más», resalta lo que se busca, va de un
 * resultado a otro aunque sean de hace meses y se maneja con el teclado. */

const workspace = {
    id: 'ws_1', name: 'Pinturas de prueba', slug: 'prueba', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO',
    settings: {}, status: 'active', role: 'owner', abilities: ['viewWorkspace', 'useInbox', 'viewAllContacts'], capabilities: { store: false, services: true }, requires_two_factor: false,
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Laura', email: 'l@x.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false }, workspaces: [workspace], require_two_factor: false };

const START = new Date('2026-12-01T15:00:00Z').getTime();
const at = (n: number) => new Date(START + n * 60_000).toISOString();
const message = (n: number, over: Partial<ChatMessage> = {}): ChatMessage => ({
    id: `msg_${n}`, direction: n % 2 === 0 ? 'in' : 'out', kind: 'service', source: 'inbox', type: 'text', text: `Mensaje ${n}`, edited: false, template: null, status: n % 2 === 0 ? 'received' : 'sent',
    author: null, attachments: [], failed_reason: null, media_url: null, at: at(n), delivered_at: null, read_at: null, ...over,
});
const note = (n: number, body: string, over: Partial<ConversationNote> = {}): ConversationNote => ({ id: `cnn_${n}`, body, author: 'Mateo', by_ai: false, at: at(n), for_ai: false, active: false, ...over });

let chatNumber = 0;
const chat = (messages: ChatMessage[], over: Partial<ConversationDetail> = {}): ConversationDetail =>
    ({
        id: `cnv_${chatNumber}`, contact: { id: 'ct_1', name: 'Ana Ríos', relationship: null }, channel: 'whatsapp', window_state: 'open', status: 'open', assignee: null, labels: [], ai_mode: 'off',
        ai_hold: null, unread_count: 0, last_message_at: null, window_open: true, has_more: false, next_before: null, notes: [], events: [], messages, ...over,
    }) as unknown as ConversationDetail;

let client: QueryClient;
function Screen({ c }: { c: ConversationDetail }): ReactNode {
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <TooltipProvider>
                        <ChatMoreMenu c={c} onOpenPrefs={() => undefined} />
                        <ChatSearchBar conversationId={c.id} />
                        <ChatMessages c={c} />
                        <textarea aria-label="Escribe un mensaje" />
                        <ChatPremiumBridge c={c} agentOn={false} canSuggest={false} />
                    </TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

/** Lo que responde el hub al buscar y al ir a un tramo. */
let search: ReturnType<typeof vi.fn<(body: { q: string; before?: string }, signal?: AbortSignal) => Promise<{ hits: string[]; until: string | null; next: string | null }>>>;
let pages: ReturnType<typeof vi.fn<(path: string) => Promise<ChatHistoryPage | ChatStretchPage>>>;
const scroll = vi.fn();

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    chatNumber++;
    client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    search = vi.fn(() => Promise.resolve({ hits: [], until: null, next: null }));
    pages = vi.fn(() => Promise.reject(new ApiError(404, 'not_found', '')));
    vi.spyOn(api, 'post').mockImplementation((path: string, body?: unknown, options?: { signal?: AbortSignal }) =>
        path.endsWith('/search') ? search(body as { q: string }, options?.signal).then((data) => ({ data })) : Promise.resolve({ data: {} }),
    );
    vi.spyOn(api, 'get').mockImplementation((path: string) => (/\/(history|stretch)\?/.test(path) ? pages(path) : path === '/api/me' ? Promise.resolve(me) : Promise.resolve({ data: [] })));
    scroll.mockReset();
    Element.prototype.scrollIntoView = scroll;
    useToasts.setState({ toasts: [] });
});
afterEach(() => {
    cleanup();
    act(() => closeSearch());
    vi.restoreAllMocks();
    vi.useRealTimers();
});

const user = userEvent.setup();
const open = () => user.keyboard('{Control>}f{/Control}');
const field = () => screen.getByRole('textbox', { name: 'Buscar en este chat' });
const marked = () => [...document.querySelectorAll('mark')].map((m) => [m.closest('[id^="msg-"]')?.id.slice(4), m.textContent]);
/** El resultado en el que se va y a dónde se desplazó la pantalla. */
const current = () => document.querySelector('[data-hit]')?.id.slice(4) ?? null;
const counter = () => screen.getByRole('search').textContent;

describe('buscar en un chat', () => {
    it('Ctrl + F la abre con el cursor listo, también mientras se escribe; otra vez es la del navegador, y Esc vuelve a lo que se hacía', async () => {
        render(<Screen c={chat([message(1)])} />);
        const editor = screen.getByLabelText('Escribe un mensaje');
        await user.click(editor);
        expect(fireEvent.keyDown(editor, { key: 'f', ctrlKey: true })).toBe(false);
        expect(field()).toHaveFocus();
        // La segunda vez no se toca: el navegador abre la suya.
        expect(fireEvent.keyDown(field(), { key: 'f', ctrlKey: true })).toBe(true);
        await user.keyboard('{Escape}');
        expect(screen.queryByRole('search')).toBeNull();
        expect(editor).toHaveFocus();
    });

    it('en Mac es ⌘F, y Ctrl + F sigue moviendo el cursor', () => {
        const key = (over: object) => ({ key: 'f', metaKey: false, ctrlKey: false, altKey: false, shiftKey: false, ...over });
        expect(inboxShortcutFor(key({ metaKey: true }), true, false, true)).toBe('search');
        expect(inboxShortcutFor(key({ ctrlKey: true }), true, false, true)).toBeNull();
        expect(inboxShortcutFor(key({ ctrlKey: true }), true, false, false)).toBe('search');
        expect(inboxShortcutFor(key({ metaKey: true }), false, false, false)).toBeNull();
        expect(inboxShortcutFor(key({ ctrlKey: true, shiftKey: true }), false, false, false)).toBeNull();
    });

    it('también está en «Más»', async () => {
        render(<Screen c={chat([message(1)])} />);
        await user.click(screen.getByRole('button', { name: 'Más opciones de este chat' }));
        await user.click(await screen.findByRole('menuitem', { name: /Buscar en este chat/ }));
        await waitFor(() => expect(field()).toHaveFocus());
        await user.click(screen.getByRole('button', { name: 'Cerrar la búsqueda' }));
        expect(screen.queryByRole('search')).toBeNull();
        expect(screen.getByRole('button', { name: 'Más opciones de este chat' })).toHaveFocus();
    });

    it('espera a que se termine de escribir, resalta lo encontrado y va de uno a otro, del más nuevo al más viejo', async () => {
        search.mockResolvedValue({ hits: ['msg_5', 'cnn_4', 'msg_2'], until: null, next: null });
        const c = chat([message(1, { text: 'La cotización ya no va' }), message(2, { text: '¿Me mandas la *cotización* de la sala?' }), message(5, { text: 'Tu COTIZACION: $ 272.000' })], { notes: [note(4, 'Le mandé la cotización')] });
        render(<Screen c={c} />);
        await open();
        await user.type(field(), 'cotización');
        await waitFor(() => expect(counter()).toContain('1 de 3'));
        expect(search.mock.calls.map(([body]) => body)).toEqual([{ q: 'cotización' }]);
        // Solo en lo que dijo el hub: el primero no está entre los resultados.
        expect(marked()).toEqual([['msg_2', 'cotización'], ['cnn_4', 'cotización'], ['msg_5', 'COTIZACION']]);
        expect(current()).toBe('msg_5');
        expect((scroll.mock.contexts.at(-1) as Element).textContent).toBe('COTIZACION');

        await user.keyboard('{Enter}');
        await waitFor(() => expect(counter()).toContain('2 de 3'));
        expect(current()).toBe('cnn_4');
        await user.click(screen.getByRole('button', { name: 'Resultado más antiguo' }));
        await waitFor(() => expect(current()).toBe('msg_2'));
        // Se oye en cuál va y qué dice.
        await waitFor(() => expect(within(screen.getByRole('search')).getByRole('status').textContent).toMatch(/^Resultado 3 de 3: Ana Ríos: ¿Me mandas la cotización de la sala\?/));
        // En la punta, la flecha no hace nada y no suelta el foco.
        const older = screen.getByRole('button', { name: 'Resultado más antiguo' });
        expect(older).toHaveAttribute('aria-disabled', 'true');
        await user.click(older);
        expect(current()).toBe('msg_2');
        expect(older).toHaveFocus();
        await user.click(field());
        await user.keyboard('{Shift>}{Enter}{/Shift}');
        await waitFor(() => expect(current()).toBe('cnn_4'));
        await user.keyboard('{ArrowUp}');
        await waitFor(() => expect(current()).toBe('msg_2'));
        await user.keyboard('{Escape}');
        expect(marked()).toEqual([]);
        expect(current()).toBeNull();
        expect(search).toHaveBeenCalledTimes(1);
    });

    it('si se cambia lo que se busca, lo anterior se cancela y no pisa lo nuevo', async () => {
        const answers: ((hits: string[]) => void)[] = [];
        search.mockImplementation(() => new Promise((resolve) => answers.push((hits) => resolve({ hits, until: null, next: null }))));
        render(<Screen c={chat([message(1, { text: 'azul celeste' }), message(2, { text: 'azul rey' })])} />);
        await open();
        await user.type(field(), 'azul{Enter}');
        await user.type(field(), ' rey{Enter}');
        expect(search.mock.calls.map(([body, signal]) => [body.q, signal?.aborted])).toEqual([['azul', true], ['azul rey', false]]);
        await act(async () => {
            answers[1]?.(['msg_2']);
            answers[0]?.(['msg_2', 'msg_1']);
            await Promise.resolve();
        });
        await waitFor(() => expect(counter()).toContain('1 de 1'));
        expect(marked()).toEqual([['msg_2', 'azul rey']]);
        // Un espacio de más no busca otra vez.
        await user.type(field(), ' {Enter}');
        expect(search).toHaveBeenCalledTimes(2);
    });

    it('dice si no hay nada, hasta cuándo se buscó y qué falló, con qué hacer', async () => {
        render(<Screen c={chat([message(1), message(2, { text: 'La factura' })])} />);
        await open();
        await user.type(field(), 'factura{Enter}');
        expect(await screen.findByText('No hay nada con «factura» en este chat')).toBeTruthy();

        search.mockResolvedValueOnce({ hits: [], until: '2026-03-03T14:00:00Z', next: 'p1' });
        await user.clear(field());
        await user.type(field(), 'recibo{Enter}');
        expect(await screen.findByText('No hay nada con «recibo» hasta el 3 de marzo de 2026')).toBeTruthy();
        search.mockRejectedValueOnce(new ApiError(500, 'server_error', 'Algo falló de nuestro lado'));
        await user.click(screen.getByRole('button', { name: 'Buscar más atrás' }));
        expect(await screen.findByText('No se pudo buscar. Algo falló de nuestro lado')).toBeTruthy();
        search.mockResolvedValueOnce({ hits: ['msg_2'], until: null, next: null });
        await user.click(screen.getByRole('button', { name: 'Reintentar' }));
        await waitFor(() => expect(counter()).toContain('1 de 1'));
        expect(search.mock.calls.map(([body]) => body)).toEqual([{ q: 'factura' }, { q: 'recibo' }, { q: 'recibo', before: 'p1' }, { q: 'recibo', before: 'p1' }]);
    });

    it('en la punta, la flecha sigue buscando más atrás y suma lo que encuentra', async () => {
        search.mockResolvedValueOnce({ hits: ['msg_2'], until: '2026-03-03T14:00:00Z', next: 'p1' }).mockResolvedValueOnce({ hits: ['msg_1'], until: null, next: null });
        render(<Screen c={chat([message(1, { text: 'factura vieja' }), message(2, { text: 'factura nueva' })])} />);
        await open();
        await user.type(field(), 'factura{Enter}');
        expect(await screen.findByText('Se buscó hasta el 3 de marzo de 2026')).toBeTruthy();
        await user.keyboard('{Enter}');
        await waitFor(() => expect(counter()).toContain('2 de 2'));
        expect(current()).toBe('msg_1');
    });

    it('lo que se busca no queda en la caché del navegador', async () => {
        search.mockResolvedValue({ hits: ['msg_1'], until: null, next: null });
        render(<Screen c={chat([message(1, { text: 'girasol' })])} />);
        await open();
        await user.type(field(), 'girasol{Enter}');
        await waitFor(() => expect(counter()).toContain('1 de 1'));
        expect(JSON.stringify([client.getQueryCache().getAll().map((q) => [q.queryKey, q.state.data]), client.getMutationCache().getAll().map((m) => m.state)])).not.toContain('girasol');
        expect(JSON.stringify([Object.entries(localStorage), Object.entries(sessionStorage)])).not.toContain('girasol');
    });
});

describe('dónde está la palabra', () => {
    const find = async (c: ConversationDetail, q: string, hits: string[]) => {
        search.mockResolvedValue({ hits, until: null, next: null });
        render(<Screen c={c} />);
        await open();
        await user.type(field(), `${q}{Enter}`);
        await waitFor(() => expect(counter()).toContain(`1 de ${hits.length}`));
    };

    it('abre la transcripción si lo que se busca está en lo que no se veía', async () => {
        const text = `${'Quiero saber cuánto vale pintar la sala y el comedor con todo incluido, y si vienen este sábado. '.repeat(2)}La puerta la quiero en cobalto.`;
        await find(chat([message(2, { type: 'audio', text: null, transcript: { status: 'done', text } })]), 'cobalto', ['msg_2']);
        expect(marked()).toEqual([['msg_2', 'cobalto']]);
    });

    it('en lo que la IA vio, en el banco y la referencia de un comprobante, y en el nombre de un archivo aunque normalmente no se vea', async () => {
        const receipt = message(2, { type: 'image', text: null, vision: { status: 'done', kind: 'payment_receipt', description: 'Un comprobante de Bancolombia.', receipt: { amount: '272000.00', reference: 'M4471903', bank: 'Bancolombia' } } });
        const photo = message(4, { type: 'image', text: null, attachments: [{ id: 'att_1', kind: 'image', mime: 'image/jpeg', caption: null, name: 'Bancolombia.jpg', size: 10, ready: true }] });
        const file = message(6, { type: 'document', text: null, attachments: [{ id: 'att_2', kind: 'document', mime: 'application/pdf', caption: null, name: 'Extracto Bancolombia.pdf', size: 10, ready: true }] });
        await find(chat([receipt, photo, file]), 'bancolombia', ['msg_6', 'msg_4', 'msg_2']);
        expect(marked().map(([id]) => id)).toEqual(['msg_2', 'msg_2', 'msg_4', 'msg_6']);
        cleanup();
        await find(chat([receipt]), 'm4471903', ['msg_2']);
        expect(marked()).toEqual([['msg_2', 'M4471903']]);
    });

    it('en una ubicación, un contacto, un enlace o una instrucción para la IA', async () => {
        const c = chat(
            [
                message(2, { type: 'location', text: null, location: { lat: 1, lng: 2, name: 'Bodega Norte', address: 'Calle 80' } }),
                message(4, { type: 'contacts', text: null, contacts: [{ name: 'Norte Pérez', phones: ['+57 311 555 0101'], company: null, email: null }] }),
                message(6, { text: 'Mira https://norte.co/sala' }),
            ],
            { notes: [note(7, 'No ofrezcas la bodega norte', { for_ai: true, active: true })] },
        );
        await find(c, 'norte', ['cnn_7', 'msg_6', 'msg_4', 'msg_2']);
        expect(marked()).toEqual([['msg_2', 'Norte'], ['msg_4', 'Norte'], ['msg_6', 'norte'], ['cnn_7', 'norte']]);
        expect(screen.getByRole('link', { name: 'https://norte.co/sala' }).querySelector('mark')?.textContent).toBe('norte');
    });
});

describe('ir a un mensaje viejo', () => {
    const recent = [message(1001), message(1002)];
    const stretch = (over: Partial<ChatStretchPage>): ChatStretchPage => ({ messages: [], notes: [], events: [], has_more: false, next_before: null, joined: true, next_after: null, ...over });
    const texts = () => [...document.querySelectorAll('[data-message]')].map((el) => el.getAttribute('data-message'));
    /** Dónde va la barra de desplazamiento (jsdom no mide nada). */
    const place = (left: number) => {
        const log = screen.getByRole('log');
        Object.defineProperties(log, { scrollHeight: { configurable: true, value: 2000 }, clientHeight: { configurable: true, value: 500 }, scrollTop: { configurable: true, writable: true, value: 1500 - left } });
        fireEvent.scroll(log);
    };

    it('si está cerca, trae lo que falta y queda unido a lo que ya se veía', async () => {
        search.mockResolvedValue({ hits: ['msg_998'], until: null, next: null });
        pages.mockResolvedValue(stretch({ messages: [message(998, { text: 'El recibo' }), message(999), message(1000)], has_more: true, next_before: 'p998' }));
        render(<Screen c={chat(recent, { has_more: true, next_before: '2026|msg_1001' })} />);
        await open();
        await user.type(field(), 'recibo{Enter}');
        await waitFor(() => expect(current()).toBe('msg_998'));
        expect(pages.mock.calls).toEqual([[`/api/w/ws_1/inbox/conversations/cnv_${chatNumber}/stretch?item=msg_998&before=2026%7Cmsg_1001`]]);
        expect(texts()).toEqual(['msg_998', 'msg_999', 'msg_1000', 'msg_1001', 'msg_1002']);
        expect(screen.queryByRole('button', { name: 'Ver mensajes más nuevos' })).toBeNull();
        // Lo de más atrás sigue desde ahí.
        pages.mockResolvedValueOnce({ messages: [message(997)], notes: [], events: [], has_more: false, next_before: null });
        await user.click(screen.getByRole('button', { name: 'Ver mensajes anteriores' }));
        await waitFor(() => expect(texts()[0]).toBe('msg_997'));
        expect(pages.mock.lastCall?.[0]).toContain('/history?before=p998');
    });

    it('si está lejos, se ve ese tramo solo; desde ahí se sigue hacia adelante hasta lo último', async () => {
        search.mockResolvedValue({ hits: ['msg_1002', 'msg_10'], until: null, next: null });
        pages.mockResolvedValueOnce(stretch({ messages: [message(9), message(10, { text: 'El recibo viejo' }), message(11)], has_more: true, next_before: 'p9', joined: false, next_after: 'p11' }));
        const c = chat([message(1001), message(1002, { text: 'El recibo nuevo' })], { has_more: true, next_before: '2026|msg_1001' });
        render(<Screen c={c} />);
        await open();
        await user.type(field(), 'recibo{Enter}');
        await waitFor(() => expect(current()).toBe('msg_1002'));
        await user.keyboard('{Enter}');
        await waitFor(() => expect(current()).toBe('msg_10'));
        expect(texts()).toEqual(['msg_9', 'msg_10', 'msg_11']);
        // Lo viejo no se lee en voz alta como si acabara de llegar.
        expect(screen.getByRole('log')).toHaveAttribute('aria-live', 'off');
        // Volver al primero no pide nada: ya estaba cargado.
        await user.keyboard('{Shift>}{Enter}{/Shift}');
        await waitFor(() => expect(texts()).toEqual(['msg_1001', 'msg_1002']));
        expect(pages).toHaveBeenCalledTimes(1);

        pages.mockResolvedValueOnce(stretch({ messages: [message(9), message(10), message(11)], has_more: true, next_before: 'p9', joined: false, next_after: 'p11' }));
        await user.keyboard('{Enter}');
        await waitFor(() => expect(texts()).toEqual(['msg_9', 'msg_10', 'msg_11']));
        pages.mockResolvedValueOnce(stretch({ messages: [message(12)], joined: false, next_after: 'p12' }));
        await user.click(screen.getByRole('button', { name: 'Ver mensajes más nuevos' }));
        await waitFor(() => expect(texts()).toEqual(['msg_9', 'msg_10', 'msg_11', 'msg_12']));
        expect(pages.mock.lastCall?.[0]).toContain('/stretch?after=p11&before=2026%7Cmsg_1001');
        pages.mockResolvedValueOnce(stretch({ messages: [message(1000)] }));
        await user.click(screen.getByRole('button', { name: 'Ver mensajes más nuevos' }));
        await waitFor(() => expect(texts()).toEqual(['msg_9', 'msg_10', 'msg_11', 'msg_12', 'msg_1000', 'msg_1001', 'msg_1002']));
        expect(screen.queryByRole('button', { name: 'Ver mensajes más nuevos' })).toBeNull();
        expect(screen.getByRole('button', { name: 'Ver mensajes anteriores' })).toBeTruthy();
        expect(screen.getByRole('log')).toHaveAttribute('aria-live', 'polite');
    });

    it('al ir a un resultado desde el final del chat, nada lo devuelve al final a mitad de camino', async () => {
        search.mockResolvedValue({ hits: ['msg_1001'], until: null, next: null });
        const c = chat([message(1001, { text: 'El recibo' }), message(1002)]);
        const { rerender } = render(<Screen c={c} />);
        place(0);
        await open();
        await user.type(field(), 'recibo{Enter}');
        await waitFor(() => expect(current()).toBe('msg_1001'));
        // Se mueve poco a poco: los primeros pasos todavía están cerca del final.
        place(40);
        scroll.mockClear();
        rerender(<Screen c={{ ...c, messages: [...c.messages, message(1004, { text: '¿Siguen ahí?' })] }} />);
        expect(await screen.findByRole('button', { name: '1 mensaje nuevo' })).toBeTruthy();
        expect(scroll).not.toHaveBeenCalled();
    });

    it('en un tramo viejo no se baja solo; el botón dice lo que llegó y lleva a lo último', async () => {
        search.mockResolvedValue({ hits: ['msg_10'], until: null, next: null });
        pages.mockResolvedValueOnce(stretch({ messages: [message(10, { text: 'El recibo viejo' })], joined: false, next_after: 'p10' }));
        const c = chat(recent, { has_more: true, next_before: '2026|msg_1001' });
        const { rerender } = render(<Screen c={c} />);
        await open();
        await user.type(field(), 'recibo{Enter}');
        await waitFor(() => expect(texts()).toEqual(['msg_10']));
        // Al final del tramo no es el final del chat.
        place(0);
        scroll.mockClear();
        rerender(<Screen c={{ ...c, messages: [...recent, message(1004, { text: '¿Siguen ahí?' })] }} />);
        const toEnd = await screen.findByRole('button', { name: '1 mensaje nuevo' });
        expect(texts()).toEqual(['msg_10']);
        expect(scroll).not.toHaveBeenCalled();
        await user.click(toEnd);
        await waitFor(() => expect(texts()).toEqual(['msg_1001', 'msg_1002', 'msg_1004']));
        expect(scroll).toHaveBeenCalled();
        expect(screen.queryByRole('button', { name: /mensaje nuevo/ })).toBeNull();
    });

    it('si se manda un mensaje desde un tramo viejo, se vuelve a lo último', async () => {
        const { startSending } = await import('../sending');
        search.mockResolvedValue({ hits: ['msg_10'], until: null, next: null });
        pages.mockResolvedValueOnce(stretch({ messages: [message(10, { text: 'El recibo viejo' })], joined: false, next_after: 'p10' }));
        const c = chat(recent, { has_more: true, next_before: '2026|msg_1001' });
        render(<Screen c={c} />);
        await open();
        await user.type(field(), 'recibo{Enter}');
        await waitFor(() => expect(texts()).toEqual(['msg_10']));
        act(() => startSending(c.id, { clientId: 'c-1', text: 'Aquí va', replyTo: null }));
        await waitFor(() => expect(screen.getByText('Aquí va')).toBeTruthy());
        expect(texts().slice(0, 2)).toEqual(['msg_1001', 'msg_1002']);
    });
});
