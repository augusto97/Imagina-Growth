import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { useConversation } from './api';
import { toComposerQuote } from './bubble';
import { ChatMessages } from './ChatMessages';
import { erasable, withoutErased } from './erase';
import { emptyBubbleLabel, previewKind } from './lib';
import type { ChatEvent, ChatMessage, ConversationDetail } from './types';

/* «Borrar este archivo» (0.88.0, §8.2): se pide el motivo, el comprobante de un pago por revisar no se borra, y en el chat queda quién lo
 * borró, también en lo de más arriba que ya estaba en la pantalla. */

const workspace = (abilities: string[]) =>
    ({
        id: 'ws_1', name: 'Negocio de prueba', slug: 'prueba', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active',
        role: 'agent', abilities, capabilities: { store: true, services: true }, requires_two_factor: false,
    }) as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Laura' }, workspaces: [], require_two_factor: false } as never;
const AGENT = ['viewWorkspace', 'useInbox'];

const message = (id: string, over: Partial<ChatMessage> = {}): ChatMessage =>
    ({
        id, direction: 'in', kind: 'service', source: 'inbox', type: 'image', text: null, edited: false, template: null, status: 'received', author: null, failed_reason: null, media_url: null,
        attachments: [{ id: `att_${id}`, kind: 'image', mime: 'image/jpeg', caption: null, size: 9, ready: true }], at: '2026-12-10T15:00:00Z', delivered_at: null, read_at: null, ...over,
    });

const event = (messageId: string): ChatEvent =>
    ({ id: 9, kind: 'file_erased', at: '2026-12-10T16:00:00Z', actor: { kind: 'user', name: 'Mateo Cano' }, data: { message: messageId, what: 'image', reason: 'card' } });

const gone = (id: string, over: Partial<ChatMessage> = {}): ChatMessage =>
    message(id, { type: 'erased', attachments: [], erased: { what: 'image', reason: 'id_document', by: 'Laura Restrepo', at: '2026-12-10T16:00:00Z' }, ...over });

let count = 0;
let chat: ConversationDetail;
let preview: Record<string, unknown>;
let answer: () => Promise<unknown>;
const get = vi.fn();
const post = vi.fn();

function detail(messages: ChatMessage[], over: Partial<ConversationDetail> = {}): ConversationDetail {
    count += 1;
    return {
        id: `cnv_e${count}`, contact: { id: `ct_${count}`, name: 'Natalia Bedoya', relationship: null }, channel: 'whatsapp', window_state: 'open', status: 'open', assignee: null, labels: [], ai_mode: 'off',
        unread_count: 0, window_open: true, has_more: false, notes: [], events: [], messages,
        account: { name: 'WhatsApp', provider: 'meta_cloud', official: true, templates: true, buttons: true, media: true, media_types: ['image'], options_as: 'buttons' }, ...over,
    } as unknown as ConversationDetail;
}

function Host() {
    const { data } = useConversation('ws_1', chat.id);
    return data ? <ChatMessages c={data} /> : null;
}

function mount(abilities = AGENT) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <TooltipProvider>
                <MemoryRouter>
                    <WorkspaceContext.Provider value={{ workspace: workspace(abilities), me }}>
                        <Host />
                    </WorkspaceContext.Provider>
                </MemoryRouter>
            </TooltipProvider>
        </QueryClientProvider>,
    );
    return userEvent.setup();
}

const openMenu = async (user: ReturnType<typeof userEvent.setup>, at = 0) => {
    const buttons = await screen.findAllByRole('button', { name: 'Más opciones del mensaje' });
    await user.click(buttons[at] as HTMLElement);
};
const ask = async (user: ReturnType<typeof userEvent.setup>) => {
    await openMenu(user);
    await user.click(await screen.findByRole('menuitem', { name: 'Borrar este archivo' }));
    return within(await screen.findByRole('dialog'));
};
const bodies = () => post.mock.calls.map((c) => c[1] as Record<string, unknown>);

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
    Element.prototype.scrollIntoView = vi.fn();
    preview = { what: 'image', state: 'free', state_text: null, text: null, text_too: false };
    answer = () => {
        const erased = gone('msg_1');
        chat = { ...chat, messages: chat.messages.map((m) => (m.id === 'msg_1' ? erased : m)) };
        return Promise.resolve({ data: erased });
    };
    get.mockReset().mockImplementation((path: string) => Promise.resolve(path.endsWith('/erase') ? { data: preview } : path.endsWith(chat.id) ? chat : { data: [] }));
    post.mockReset().mockImplementation(() => answer());
    vi.spyOn(api, 'get').mockImplementation(get);
    vi.spyOn(api, 'post').mockImplementation(post);
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('borrar un archivo del cliente', () => {
    it('pide el motivo y deja en su lugar quién lo borró y por qué', async () => {
        chat = detail([message('msg_1')]);
        const user = mount();
        const box = await ask(user);
        expect(box.getByRole('heading', { name: 'Borrar esta foto' })).toBeTruthy();
        // Lo que tiene que saber antes: no vuelve, y en el celular del cliente sigue.
        expect(box.getByText(/No se puede recuperar/)).toBeTruthy();
        expect(await box.findByText('En el celular de Natalia Bedoya y en WhatsApp sigue: tú no lo puedes borrar de allá.')).toBeTruthy();
        expect(box.getByText('A quienes administran la bandeja les llega un aviso.')).toBeTruthy();

        await user.click(box.getByRole('button', { name: 'Borrar la foto' }));
        expect(box.getByRole('alert').textContent).toBe('Elige por qué lo borras.');
        expect(post).not.toHaveBeenCalled();

        await user.click(box.getByRole('radio', { name: 'Documento de identidad' }));
        await user.click(box.getByRole('button', { name: 'Borrar la foto' }));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(post.mock.calls[0]?.[0]).toBe(`/api/w/ws_1/inbox/conversations/${chat.id}/messages/msg_1/erase`);
        expect(bodies()).toEqual([{ reason: 'id_document', note: null, text: false, reviewed: false }]);
        const log = within(screen.getByRole('log'));
        expect(log.getByText('Laura Restrepo borró una foto: documento de identidad')).toBeTruthy();
        expect(log.queryByRole('img', { name: 'Imagen' })).toBeNull();
        // Y ya no hay nada más que hacerle.
        expect(screen.queryByRole('button', { name: 'Más opciones del mensaje' })).toBeNull();
        expect(useToasts.getState().toasts.map((x) => x.title)).toEqual(['Foto borrada']);
    });

    it('ofrece borrar lo que escribió junto a la foto, y «Otro motivo» deja decir cuál', async () => {
        chat = detail([message('msg_1', { text: 'Es la 1012345678' })]);
        preview = { ...preview, text: 'Es la 1012345678', text_too: true };
        const user = mount([...AGENT, 'manageInbox']);
        const box = await ask(user);
        const too = await box.findByRole('checkbox', { name: /Borrar también lo que escribió/ });
        expect((too as HTMLInputElement).checked).toBe(true);
        expect(box.queryByText('A quienes administran la bandeja les llega un aviso.')).toBeNull();
        await user.click(box.getByRole('radio', { name: 'Otro motivo' }));
        await user.type(box.getByRole('textbox', { name: /Cuál/ }), 'Era de su hermana ');
        await user.click(too);
        await user.click(box.getByRole('button', { name: 'Borrar la foto' }));
        await waitFor(() => expect(bodies()).toEqual([{ reason: 'other', note: 'Era de su hermana', text: false, reviewed: false }]));
    });

    it('un comprobante por revisar no se borra; el de otro valor pide decir que ya se revisó', async () => {
        chat = detail([message('msg_1')]);
        preview = { ...preview, state: 'hold', state_text: 'Es el comprobante del pedido #1055 por $85.000, que sigue esperando el pago.' };
        const user = mount();
        let box = await ask(user);
        expect(await box.findByText(/pedido #1055/)).toBeTruthy();
        expect(box.queryByRole('radio')).toBeNull();
        expect(box.queryByRole('button', { name: 'Borrar la foto' })).toBeNull();
        // «Cerrar» del pie, además de la X.
        await user.click(box.getAllByRole('button', { name: 'Cerrar' })[0] as HTMLElement);
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());

        preview = { ...preview, state: 'check', state_text: 'Parece un comprobante de pago por $20.000.' };
        box = await ask(user);
        await user.click(await box.findByRole('radio', { name: 'Tarjeta o datos del banco' }));
        await user.click(box.getByRole('button', { name: 'Borrar la foto' }));
        expect(box.getByRole('alert').textContent).toContain('Revisa el pago');
        expect(post).not.toHaveBeenCalled();
        await user.click(box.getByRole('checkbox', { name: 'Ya revisé este pago' }));
        await user.click(box.getByRole('button', { name: 'Borrar la foto' }));
        await waitFor(() => expect(bodies()).toEqual([{ reason: 'card', note: null, text: false, reviewed: true }]));
    });

    it('si no se pudo, lo dice con las palabras del hub y la foto sigue ahí', async () => {
        chat = detail([message('msg_1')]);
        answer = () => Promise.reject(new ApiError(503, 'erase_disk', 'No se pudo borrar el archivo. No cambió nada: inténtalo de nuevo en un momento.'));
        const user = mount();
        const box = await ask(user);
        await user.click(await box.findByRole('radio', { name: 'Llegó por error' }));
        await user.click(box.getByRole('button', { name: 'Borrar la foto' }));
        expect((await box.findByRole('alert')).textContent).toContain('No cambió nada');
        expect(screen.getAllByRole('img', { name: 'Imagen', hidden: true }).length).toBeGreaterThan(0);
    });

    it('también desde la foto ampliada, y no en lo que mandó el negocio', async () => {
        chat = detail([message('msg_0', { direction: 'out', author: { kind: 'user', name: 'Laura' } }), message('msg_1')]);
        const user = mount();
        const photos = await screen.findAllByRole('button', { name: 'Imagen' });
        await user.click(photos[0] as HTMLElement);
        expect(within(await screen.findByRole('dialog')).queryByRole('button', { name: 'Borrar esta foto' })).toBeNull();
        await user.keyboard('{Escape}');
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        await user.click(photos[1] as HTMLElement);
        await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Borrar esta foto' }));
        expect(await screen.findByRole('heading', { name: 'Borrar esta foto' })).toBeTruthy();
    });

    it('sin poder atender la bandeja no se ofrece', async () => {
        chat = detail([message('msg_1')]);
        const user = mount(['viewWorkspace']);
        await openMenu(user);
        expect((await screen.findAllByRole('menuitem')).map((x) => x.textContent)).toEqual(['Responder']);
    });

    it('quita el archivo de lo de más arriba que ya estaba en la pantalla cuando lo borra otra persona', async () => {
        const old = [message('msg_viejo', { transcript: { status: 'done', text: 'Mi clave es 4455' } }), message('msg_otro')];
        chat = detail([message('msg_1', { type: 'text', text: 'Hola', attachments: [] })], { has_more: true, next_before: 'c1' });
        get.mockImplementation((path: string) =>
            Promise.resolve(path.includes('/history') ? { messages: old, notes: [], events: [], has_more: false, next_before: null } : path.endsWith(chat.id) ? chat : { data: [] }),
        );
        const user = mount();
        await user.click(await screen.findByRole('button', { name: 'Ver mensajes anteriores' }));
        await waitFor(() => expect(screen.getAllByRole('button', { name: 'Imagen' })).toHaveLength(2));
        expect(withoutErased(old, [])).toBe(old);
        const now = withoutErased(old, [event('msg_viejo')]);
        expect(now[0]).toMatchObject({ type: 'erased', attachments: [], transcript: null, erased: { what: 'image', reason: 'card', by: 'Mateo Cano' } });
        // Los demás son los mismos: no se vuelven a pintar.
        expect(now[1]).toBe(old[1]);
    });
});

describe('lo borrado en los demás lugares', () => {
    it('no se cita, no queda como burbuja vacía y la lista dice qué era', () => {
        const m = gone('msg_1');
        expect(toComposerQuote(m)).toBeNull();
        expect(emptyBubbleLabel(m)).toBeNull();
        expect(erasable(m)).toBe(false);
        expect(previewKind({ text: null, type: 'erased' })).toBe('erased');
        expect(previewKind({ text: 'Aquí va', type: 'erased' })).toBe('text');
    });
});
