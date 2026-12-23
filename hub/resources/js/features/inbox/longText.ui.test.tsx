import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { AiReviewCard } from './AiReview';
import { inboxKeys, useConversation } from './api';
import { ChatMessages } from './ChatMessages';
import { Composer } from './Composer';
import { LaterBar } from './Later';
import { useSendingStore } from './sending';
import type { AiSuggestion, ChatMessage, ConversationAccount, ConversationDetail, QuickReply } from './types';
import { useUnsentStore } from './unsent';

/* Un texto que no cabe en un mensaje del canal sale en varios (0.85.0): el editor lo dice antes de enviarlo, y mientras sale el chat
 * muestra cada parte una sola vez y en su orden. */

const workspace = {
    id: 'ws_1', name: 'Negocio de prueba', slug: 'prueba', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active',
    role: 'owner', abilities: ['viewWorkspace', 'useInbox', 'manageInbox'], capabilities: { store: false, services: true }, requires_two_factor: false,
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueño' }, workspaces: [], require_two_factor: false } as never;

const A = 'a'.repeat(60);
const B = 'b'.repeat(60);
const C = 'c'.repeat(60);
const LONG = `${A}\n\n${B}`;

let count = 0;
let c: ConversationDetail;
/** Los mensajes que el hub tiene del chat. */
let server: ChatMessage[] = [];
let posted: { path: string; body: Record<string, unknown> }[] = [];
let replies: QuickReply[] = [];
let later: unknown = {};
/** Lo que hace el hub con un envío. */
let answer: (body: Record<string, unknown>) => unknown = () => ({});
/** Y con una respuesta de la IA que se aprueba. */
let approve: () => unknown = () => ({});
/** El envío espera a que la prueba lo deje terminar. */
let hold: Promise<void> | null = null;
let client: QueryClient;

function row(id: string, over: Partial<ChatMessage> = {}): ChatMessage {
    return {
        id, client_id: null, direction: 'out', kind: 'service', source: 'inbox', type: 'text', text: id, edited: false, template: null, status: 'queued', author: { kind: 'user', name: 'Dueño' }, attachments: [], failed_reason: null,
        media_url: null, at: new Date().toISOString(), delivered_at: null, read_at: null, ...over,
    };
}
/** El hub crea esos mensajes de ese envío. */
const create = (clientId: unknown, ...texts: string[]) => {
    server = [...server, ...texts.map((text, n) => row(`msg_${server.length + n + 1}`, { text, client_id: `${String(clientId)}${n === 0 ? '' : `:${n + 1}`}` }))];
    return { status: 'queued', message_id: 'msg_1', until: null, reason: null, text: null };
};

function Host() {
    const chat = useConversation('ws_1', c.id).data;
    return chat ? (
        <>
            <ChatMessages c={chat} />
            <LaterBar c={chat} />
            <AiReviewCard c={chat} />
            <Composer c={chat} agentOn />
        </>
    ) : null;
}

async function mount(account: Partial<ConversationAccount> = {}, over: Partial<ConversationDetail> = {}) {
    count += 1; // Cada prueba en su chat: los borradores y los intentos se guardan por chat.
    c = {
        id: `cnv_l${count}`, contact: { id: `ct_${count}`, name: 'Laura Gómez', relationship: null }, channel: 'whatsapp', window_state: 'open', human_agent_until: null, status: 'open', assignee: null, labels: [],
        intent: null, ai_mode: 'off', ai_hold: null, handoff_reason: null, unread_count: 0, last_message_at: null, awaiting_since: null, window_expires_at: new Date(Date.now() + 72_000_000).toISOString(),
        window_open: true, first_response_seconds: null, preview: null, has_more: false, notes: [], events: [], messages: [],
        account: { name: 'WhatsApp', provider: 'meta_cloud', official: true, templates: true, buttons: true, media: true, media_types: ['image', 'document', 'audio'], options_as: 'buttons', max_text: 100, text_bytes: false, max_caption: 40, ...account },
        ...over,
    } as unknown as ConversationDetail;
    client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <TooltipProvider>
                <MemoryRouter>
                    <WorkspaceContext.Provider value={{ workspace, me }}>
                        <Host />
                    </WorkspaceContext.Provider>
                </MemoryRouter>
            </TooltipProvider>
        </QueryClientProvider>,
    );
    await screen.findByRole('log');
}

const box = () => screen.getByRole<HTMLTextAreaElement>('textbox', { name: 'Mensaje' });
const type = (value: string) => fireEvent.change(box(), { target: { value } });
const button = (name: string) => screen.getByRole<HTMLButtonElement>('button', { name });
const log = () => screen.getByRole('log');
/** Las burbujas del chat, en orden: su mensaje y lo que dicen. */
const bubbles = () => Array.from(log().querySelectorAll<HTMLElement>('[data-message]')).map((el) => [el.dataset['message'], el.textContent] as const);
const texts = () => bubbles().map(([, text]) => /([abc])\1{9,}/.exec(text)?.[0] ?? '');
const refresh = () => act(() => client.invalidateQueries({ queryKey: inboxKeys.detail('ws_1', c.id) }));
const sent = () => posted.filter((p) => p.path.endsWith('/messages')).map((p) => p.body);
const attach = async (name: string, mime: string) => {
    fireEvent.change(document.querySelector('input[type="file"]') as HTMLInputElement, { target: { files: [new File(['x'], name, { type: mime })] } });
    await waitFor(() => expect(button('Enviar').disabled).toBe(false));
};

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    server = [];
    posted = [];
    replies = [];
    later = { reminders: [], scheduled: [], presets: [] };
    hold = null;
    answer = (body) => create(body['client_id'], String(body['text']));
    approve = () => ({ ok: true });
    useToasts.setState({ toasts: [] });
    useUnsentStore.setState({ chats: {} });
    useSendingStore.setState({ chats: {} });
    Element.prototype.scrollIntoView = vi.fn();
    vi.stubGlobal('URL', Object.assign(URL, { createObjectURL: vi.fn(() => 'blob:x'), revokeObjectURL: vi.fn() }));
    vi.spyOn(api, 'get').mockImplementation((path: string) =>
        Promise.resolve(
            path === '/api/me' ? me : path.endsWith(`/conversations/${c.id}`) ? { ...c, messages: server } : path.endsWith('/quick-replies') ? { data: replies } : path.endsWith('/later') ? { data: later } : { data: [] },
        ),
    );
    vi.spyOn(api, 'post').mockImplementation(async (path: string, body?: unknown) => {
        posted.push({ path, body: body as Record<string, unknown> });
        if (path.endsWith('/attachments')) {
            const f = (body as FormData).get('file') as File;
            return { id: `up_${f.name}`, name: f.name, kind: f.type.startsWith('image/') ? 'image' : f.type.startsWith('audio/') ? 'audio' : 'document', mime: f.type, size: 1 };
        }
        if (path.endsWith('/use')) return { data: { text: replies[0]?.body, upload: null, attachment_blocked: null, location: replies[0]?.location } };
        if (path.endsWith('/scheduled')) return { data: { id: 'ism_1', at: '', local: '', message: '' } };
        if (path.endsWith('/ai-review/approve')) return approve();
        if (!path.endsWith('/messages')) return {};
        if (hold) await hold;
        return answer(body as Record<string, unknown>);
    });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('el editor dice en cuántos mensajes sale', () => {
    it('solo cuando no cabe en uno, y deja enviarlo y programarlo', async () => {
        await mount();
        type(A);
        expect(screen.queryByText(/Saldrá en/)).toBeNull();
        expect(box()).not.toHaveAttribute('aria-describedby');
        type(LONG);
        expect(box()).toHaveAccessibleDescription('Saldrá en 2 mensajes');
        expect(button('Enviar')).toBeEnabled();
        expect(button('Enviar más tarde')).toBeEnabled();
        answer = (body) => create(body['client_id'], A, B);
        fireEvent.click(button('Enviar'));
        await waitFor(() => expect(sent()).toEqual([expect.objectContaining({ type: 'text', text: LONG })]));
        expect(box().value).toBe('');
        expect(box()).not.toHaveAttribute('aria-describedby');
    });

    it('con más de cinco no sale: dice cuántas letras recortar', async () => {
        await mount();
        type('a'.repeat(512));
        expect(box()).toHaveAccessibleDescription('Recorta 12 letras: salen 5 mensajes como mucho');
        expect(box()).toHaveAttribute('aria-invalid', 'true');
        expect(button('Enviar')).toBeDisabled();
        expect(button('Enviar más tarde')).toBeDisabled();
        fireEvent.keyDown(box(), { key: 'Enter' });
        await Promise.resolve();
        expect(sent()).toEqual([]);
        type('a'.repeat(500));
        expect(box()).toHaveAccessibleDescription('Saldrá en 5 mensajes');
        expect(button('Enviar')).toBeEnabled();
    });

    it('al lector de pantalla se lo dice una vez, no con cada letra', async () => {
        await mount();
        const said = () => screen.getAllByRole('status').map((el) => el.textContent).filter((text) => text !== '');
        type(A);
        expect(said()).toEqual([]);
        type(LONG);
        expect(said()).toEqual(['Saldrá en 2 mensajes']);
        type(`${LONG}bb`);
        expect(said()).toEqual(['Saldrá en 2 mensajes']);
        type('a'.repeat(512));
        const long = said();
        expect(long).toEqual(['Es muy largo: salen 5 mensajes como mucho']);
        type('a'.repeat(513));
        expect(said()).toEqual(long);
    });

    it('una nota interna y una instrucción para la IA no se parten', async () => {
        const user = userEvent.setup();
        await mount();
        await user.click(screen.getByRole('tab', { name: 'Nota interna' }));
        fireEvent.change(screen.getByRole('textbox', { name: 'Agregar nota' }), { target: { value: LONG } });
        expect(screen.queryByText(/Saldrá en|Recorta/)).toBeNull();
        expect(button('Agregar nota')).toBeEnabled();
        await user.click(button('Para la IA'));
        expect(screen.queryByText(/Saldrá en|Recorta/)).toBeNull();
    });

    it('cuenta el archivo cuyo texto no cabe en el pie, y el audio, que no lleva', async () => {
        await mount();
        type('b'.repeat(41));
        expect(screen.queryByText(/Saldrá en/)).toBeNull();
        await attach('lista.pdf', 'application/pdf');
        expect(box()).toHaveAccessibleDescription('Saldrá en 2 mensajes');
        type('Te comparto la lista');
        expect(screen.queryByText(/Saldrá en/)).toBeNull();
        fireEvent.click(button('Quitar el archivo'));
        await attach('nota.ogg', 'audio/ogg');
        expect(box()).toHaveAccessibleDescription('Saldrá en 2 mensajes');
    });

    it('en Instagram cuentan las tildes y los emojis, y la foto va aparte', async () => {
        await mount({ max_text: 20, text_bytes: true, max_caption: 0 }, { channel: 'instagram' });
        type('Mañana te la envío'); // 18 letras, 20 bytes
        expect(screen.queryByText(/Saldrá en/)).toBeNull();
        type('Mañana te la envío 😀');
        expect(box()).toHaveAccessibleDescription('Saldrá en 2 mensajes');
        type('Aquí está');
        await attach('foto.jpg', 'image/jpeg');
        expect(box()).toHaveAccessibleDescription('Saldrá en 2 mensajes');
    });

    it('la ubicación de una respuesta rápida es otro mensaje', async () => {
        const user = userEvent.setup();
        replies = [{ id: 'qr_1', shortcut: 'sede', title: 'Dónde estamos', body: LONG, location: { lat: 4.6, lng: -74.1, name: 'Sede Centro' } }];
        await mount();
        await user.click(button('Respuestas rápidas'));
        await user.click(await screen.findByRole('menuitem', { name: /Dónde estamos/ }));
        await waitFor(() => expect(box().value).toBe(LONG));
        expect(box()).toHaveAccessibleDescription('Saldrá en 3 mensajes');
    });

    it('la sugerencia de la IA lo dice antes de enviarla; si se pasa, solo se puede editar', async () => {
        const suggestion = (text: string) => ({ ai_suggestion: { id: `sug_${text.length}`, text, flagged: false } as unknown as AiSuggestion });
        await mount({}, suggestion(LONG));
        const card = () => within(screen.getByText('Sugerencia de la IA').parentElement as HTMLElement);
        expect(card().getByText('Saldrá en 2 mensajes')).toBeTruthy();
        answer = (body) => create(body['client_id'], A, B);
        fireEvent.click(card().getByRole('button', { name: 'Enviar' }));
        await waitFor(() => expect(sent()).toEqual([expect.objectContaining({ type: 'text', text: LONG })]));

        cleanup();
        await mount({}, suggestion('a'.repeat(503)));
        expect(card().getByText('Recorta 3 letras: salen 5 mensajes como mucho')).toBeTruthy();
        expect(card().getByRole('button', { name: 'Enviar' })).toBeDisabled();
        fireEvent.click(card().getByRole('button', { name: 'Editar' }));
        expect(box().value).toHaveLength(503);
    });
});

describe('lo mismo en lo que sale sin pasar por la caja', () => {
    it('«Enviar más tarde» lo dice y no programa lo que no cabe', async () => {
        const user = userEvent.setup();
        await mount();
        type(LONG);
        await user.click(button('Enviar más tarde'));
        const dialog = within(await screen.findByRole('dialog', { name: 'Enviar más tarde' }));
        expect(dialog.getByText('Saldrá en 2 mensajes')).toBeTruthy();
        await user.click(dialog.getByRole('button', { name: 'Programar' }));
        await waitFor(() => expect(posted.find((p) => p.path.endsWith('/scheduled'))?.body).toMatchObject({ type: 'text', text: LONG }));
        await waitFor(() => expect(box().value).toBe(''));

        // Con un audio, los cinco lo cuentan a él: lo mismo en la caja y al programar.
        await attach('nota.ogg', 'audio/ogg');
        type('a'.repeat(401));
        expect(box()).toHaveAccessibleDescription('Recorta 1 letra: salen 5 mensajes como mucho');
        expect(button('Enviar más tarde')).toBeDisabled();
        type('a'.repeat(400));
        await user.click(button('Enviar más tarde'));
        expect(within(await screen.findByRole('dialog', { name: 'Enviar más tarde' })).getByText('Saldrá en 5 mensajes')).toBeTruthy();
    });

    it('al editar uno programado cuenta mientras se escribe', async () => {
        const user = userEvent.setup();
        const at = new Date(Date.now() + 3_600_000).toISOString();
        const scheduled = { id: 'ism_1', type: 'media', at, local: '2026-12-30T15:00', status: 'scheduled', waiting: null, text: 'Hola', file: { name: 'lista.pdf', kind: 'document' }, template: null, keep_ai: false, cancel_on_reply: false, by: { id: 'usr_1', name: 'Dueño' }, mine: true };
        later = { reminders: [], scheduled: [scheduled], presets: [] };
        await mount();
        await user.click(await screen.findByRole('button', { name: 'Editar el mensaje programado' }));
        const dialog = within(await screen.findByRole('dialog', { name: 'Editar el mensaje programado' }));
        const field = dialog.getByRole<HTMLTextAreaElement>('textbox', { name: /lista\.pdf/ });
        expect(field).not.toHaveAttribute('aria-describedby');
        fireEvent.change(field, { target: { value: LONG } });
        expect(field).toHaveAccessibleDescription('Saldrá en 3 mensajes'); // el archivo y los dos del texto
        expect(dialog.getByRole('button', { name: 'Guardar cambios' })).toBeEnabled();
        fireEvent.change(field, { target: { value: 'a'.repeat(401) } });
        expect(field).toHaveAccessibleDescription('Recorta 1 letra: salen 5 mensajes como mucho');
        expect(field).toHaveAttribute('aria-invalid', 'true');
        expect(dialog.getByRole('button', { name: 'Guardar cambios' })).toBeDisabled();
    });

    it('la respuesta que espera aprobación lo dice; si se pasa, se edita', async () => {
        const review = (text: string) => ({ ai_mode: 'auto', ai_hold: 'review', ai_review: { turn: 'atn_1', topic: 'refund', topic_title: null, due_at: null, stale: false, text } }) as Partial<ConversationDetail>;
        await mount({}, review(LONG));
        const card = () => within(screen.getByRole('region', { name: 'Respuesta de la IA que espera tu aprobación' }));
        expect(card().getByText('Saldrá en 2 mensajes')).toBeTruthy();
        expect(card().getByRole('button', { name: 'Aprobar y enviar' })).toBeEnabled();
        cleanup();
        await mount({}, review('a'.repeat(501)));
        expect(card().getByText('Recorta 1 letra: salen 5 mensajes como mucho')).toBeTruthy();
        expect(card().getByRole('button', { name: 'Aprobar y enviar' })).toBeDisabled();
        expect(card().getByRole('button', { name: 'Editar' })).toBeEnabled();
    });

    it('«Mejorar» dice por qué no puede con un texto de varios mensajes', async () => {
        await mount({ max_text: 4096 });
        type('a'.repeat(4096));
        expect(button('Mejorar')).toBeEnabled();
        type('a'.repeat(4097));
        expect(button('Mejorar')).toBeDisabled();
        expect(button('Mejorar')).toHaveAttribute('title', 'Para mejorarlo, el texto no puede pasar de 4.096 letras');
    });
});

describe('mientras sale', () => {
    const release = async (finish: () => void) => {
        await act(async () => {
            finish();
            await Promise.resolve();
        });
    };

    it('se ve una burbuja por cada parte y se cambian por las del hub sin repetirse ni desordenarse', async () => {
        await mount();
        let finish = () => {};
        hold = new Promise<void>((resolve) => (finish = resolve));
        type(LONG);
        fireEvent.click(button('Enviar'));
        await waitFor(() => expect(texts()).toEqual([A, B]));
        expect(bubbles().every(([id]) => id?.startsWith('tmp_'))).toBe(true);

        // El hub ya creó el primero y el chat se vuelve a pedir antes de que el envío termine.
        create(sent()[0]?.['client_id'], A);
        await refresh();
        await waitFor(() => expect(bubbles()[0]?.[0]).toBe('msg_1'));
        expect(texts()).toEqual([A, B]);

        // El primero ya salió, y su hora es más tarde que la del que sigue en la fila.
        answer = (body) => {
            server = [{ ...(server[0] as ChatMessage), status: 'sent', at: new Date(Date.now() + 4000).toISOString() }, row('msg_2', { text: B, client_id: `${String(body['client_id'])}:2` })];
            return { status: 'queued', message_id: 'msg_1', until: null, reason: null, text: null };
        };
        await release(finish);
        await waitFor(() => expect(bubbles().map(([id]) => id)).toEqual(['msg_1', 'msg_2']));
        expect(texts()).toEqual([A, B]);
        expect(useSendingStore.getState().chats[c.id]).toEqual([]);
    });

    it('si el chat no se puede volver a pedir, lo enviado sigue a la vista', async () => {
        await mount();
        vi.mocked(api.get).mockImplementation(() => Promise.reject(new ApiError(0, 'network', '')));
        type(LONG);
        fireEvent.click(button('Enviar'));
        await waitFor(() => expect(sent()).toHaveLength(1));
        await act(() => new Promise((resolve) => setTimeout(resolve, 20)));
        expect(texts()).toEqual([A, B]);
    });

    it('dos seguidos salen de a uno: el segundo espera a que el hub termine con el primero', async () => {
        await mount();
        let finish = () => {};
        hold = new Promise<void>((resolve) => (finish = resolve));
        answer = (body) => (body['text'] === LONG ? create(body['client_id'], A, B) : create(body['client_id'], C));
        type(LONG);
        fireEvent.click(button('Enviar'));
        type(C);
        fireEvent.click(button('Enviar'));
        await waitFor(() => expect(texts()).toEqual([A, B, C]));
        expect(sent()).toHaveLength(1);
        await release(finish);
        await waitFor(() => expect(bubbles().map(([id]) => id)).toEqual(['msg_1', 'msg_2', 'msg_3']));
        expect(sent().map((b) => b['text'])).toEqual([LONG, C]);
        expect(texts()).toEqual([A, B, C]);
    });
});

describe('si sale solo una parte', () => {
    const REASON = 'Este número llegó a su tope de hoy.';
    /** El hub mandó el primero y otro no pudo salir. */
    const half = (rest: string, ...out: string[]) => (body: Record<string, unknown>) => {
        create(body['client_id'], ...out);
        throw new ApiError(409, 'conflict', REASON, {}, { status: 'deferred', message_id: 'msg_1', until: null, reason: 'account_cap', text: null, rest, message: REASON });
    };

    it('en el chat queda «No salió» solo con lo que faltó, y reintentarlo no repite lo que llegó', async () => {
        const user = userEvent.setup();
        await mount();
        answer = half(B, A);
        type(LONG);
        fireEvent.click(button('Enviar'));
        await waitFor(() => expect(within(log()).getByText(`No salió: ${REASON}`)).toBeTruthy());
        await waitFor(() => expect(texts()).toEqual([A, B]));
        expect(bubbles()[0]?.[0]).toBe('msg_1');

        answer = (body) => create(body['client_id'], B);
        await user.click(button('Reintentar'));
        await waitFor(() => expect(bubbles().map(([id]) => id)).toEqual(['msg_1', 'msg_2']));
        expect(sent()[1]).toMatchObject({ type: 'text', text: B });
        expect(sent()[1]?.['client_id']).not.toBe(sent()[0]?.['client_id']);
        expect(within(log()).queryByText(/No salió/)).toBeNull();
    });

    it('un archivo que salió sin su texto se quita del editor y el texto queda en el chat', async () => {
        await mount();
        answer = half(B, '');
        type(B);
        fireEvent.change(document.querySelector('input[type="file"]') as HTMLInputElement, { target: { files: [new File(['x'], 'uno.jpg', { type: 'image/jpeg' }), new File(['x'], 'dos.jpg', { type: 'image/jpeg' })] } });
        await waitFor(() => expect(button('Enviar').disabled).toBe(false));
        fireEvent.click(button('Enviar'));
        await waitFor(() => expect(within(log()).getByText(`No salió: ${REASON}`)).toBeTruthy());
        expect(texts().at(-1)).toBe(B);
        expect(box().value).toBe('');
        // El otro archivo no se manda: se queda para cuando se pueda.
        expect(sent()).toHaveLength(1);
        expect(screen.queryByText('uno.jpg')).toBeNull();
        expect(screen.getByText('dos.jpg')).toBeTruthy();
    });

    it('si la respuesta se perdió pero el hub lo mandó todo, no dice «No salió»', async () => {
        await mount();
        answer = (body) => {
            create(body['client_id'], A, B);
            throw new ApiError(0, 'network', '');
        };
        type(LONG);
        fireEvent.click(button('Enviar'));
        await waitFor(() => expect(bubbles().map(([id]) => id)).toEqual(['msg_1', 'msg_2']));
        expect(within(log()).queryByText(/No salió/)).toBeNull();
        await waitFor(() => expect(useUnsentStore.getState().chats[c.id]).toEqual([]));
    });

    it('si alcanzó a mandar una parte, «Reintentar» pide el mismo envío y el hub manda lo que falta', async () => {
        const user = userEvent.setup();
        await mount();
        answer = (body) => {
            create(body['client_id'], A);
            throw new ApiError(500, 'server', '');
        };
        type(LONG);
        fireEvent.click(button('Enviar'));
        await waitFor(() => expect(bubbles()[0]?.[0]).toBe('msg_1'));
        expect(texts()).toEqual([A, B]); // solo lo que falta dice «No salió»
        answer = (body) => {
            server = [...server, row('msg_2', { text: B, client_id: `${String(body['client_id'])}:2` })];
            return { status: 'duplicate', message_id: 'msg_1', until: null, reason: null, text: null };
        };
        await user.click(button('Reintentar'));
        await waitFor(() => expect(bubbles().map(([id]) => id)).toEqual(['msg_1', 'msg_2']));
        expect(sent()[1]).toMatchObject({ text: LONG, client_id: sent()[0]?.['client_id'] });
    });

    it('«Editar» devuelve a la caja solo lo que falta', async () => {
        const user = userEvent.setup();
        await mount();
        answer = (body) => {
            create(body['client_id'], A);
            throw new ApiError(500, 'server', '');
        };
        type(LONG);
        fireEvent.click(button('Enviar'));
        await waitFor(() => expect(bubbles()[0]?.[0]).toBe('msg_1'));
        await user.click(button('Editar'));
        expect(box().value).toBe(B);
        expect(texts()).toEqual([A]);
    });

    it('una respuesta de la IA que se corrigió: en la caja queda lo que faltó y sigue esperando', async () => {
        const user = userEvent.setup();
        await mount({}, { ai_mode: 'auto', ai_hold: 'review', ai_review: { turn: 'atn_1', topic: 'refund', topic_title: null, due_at: null, stale: false, text: A } });
        await user.click(within(screen.getByRole('region', { name: 'Respuesta de la IA que espera tu aprobación' })).getByRole('button', { name: 'Editar' }));
        type(LONG);
        approve = () => {
            throw new ApiError(409, 'conflict', REASON, {}, { message: REASON, until: null, rest: B });
        };
        fireEvent.click(button('Enviar'));
        await waitFor(() => expect(box().value).toBe(B));
        expect(useToasts.getState().toasts.map((x) => x.title)).toContain(REASON);

        approve = () => ({ ok: true });
        fireEvent.click(button('Enviar'));
        await waitFor(() => expect(box().value).toBe(''));
        expect(posted.filter((p) => p.path.endsWith('/ai-review/approve')).map((p) => p.body)).toEqual([{ text: LONG }, { text: B }]);
        expect(sent()).toEqual([]);
    });
});
