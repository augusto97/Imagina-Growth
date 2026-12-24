import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { inboxKeys, useConversation } from './api';
import { ChatMessages } from './ChatMessages';
import { ChatPremiumBridge } from './ChatPremium';
import { Composer } from './Composer';
import { useHeldStore } from './held';
import { draftFor, keepDraft } from './lib';
import { useChatPrefs } from './prefs';
import { PrefsDialog } from './PrefsDialog';
import { useSendingStore } from './sending';
import type { AiSuggestion, ChatMessage, ConversationAccount, ConversationDetail, HeldData, HeldItem, QuickReply } from './types';
import { useUnsentStore } from './unsent';

/*
 * «Deshacer un envío» en la pantalla (0.88.0): se ve con «Enviando… Deshacer», lo guarda el hub, sale a los 5 segundos y, si se deshace,
 * vuelve al editor. El hub de estas pruebas responde como `HeldSendController`; `net` corta la conexión antes o después de que le llegue.
 */

const workspace = {
    id: 'ws_1', name: 'Negocio de prueba', slug: 'prueba', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active',
    role: 'owner', abilities: ['viewWorkspace', 'useInbox', 'manageInbox'], capabilities: { store: false, services: true }, requires_two_factor: false,
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueño' }, workspaces: [], require_two_factor: false } as never;

type Step = 'held' | 'release' | 'undo';
interface Sent {
    type: string;
    client_id: string;
    text?: string;
    upload_id?: string;
    reply_to?: string;
    location?: unknown;
}

let count = 0;
let c: ConversationDetail;
let server: ChatMessage[] = [];
let holds = new Map<string, HeldData>();
let posted: { path: string; body: Record<string, unknown> }[] = [];
/** Qué pasa con la conexión: `cut` no llega al hub; `lost` llega y se pierde la respuesta. */
let net: Partial<Record<Step, 'cut' | 'lost'>> = {};
/** Una petición espera a que la prueba la deje seguir. */
let wait: Partial<Record<Step | 'messages', Promise<void>>> = {};
/** El hub dice que no. */
let refuse: { status: number; body: unknown } | null = null;
let replies: QuickReply[] = [];
let client: QueryClient;

const uploads = new Map<string, { id: string; name: string; kind: string; mime: string; size: number }>();

function row(id: string, over: Partial<ChatMessage> = {}): ChatMessage {
    return {
        id, client_id: null, direction: 'out', kind: 'service', source: 'inbox', type: 'text', text: id, edited: false, template: null, status: 'queued', author: { kind: 'user', name: 'Dueño' }, attachments: [], failed_reason: null,
        media_url: null, at: new Date().toISOString(), delivered_at: null, read_at: null, ...over,
    };
}
/** Sale: el chat lo trae, una sola vez por `client_id`. */
function create(item: { client_id: string; text?: string | null; type: string }): void {
    if (server.some((m) => m.client_id === item.client_id)) return;
    server = [...server, row(`msg_${server.length + 1}`, { client_id: item.client_id, text: item.text ?? null, type: item.type === 'media' ? 'image' : item.type })];
}
const network = () => new ApiError(0, 'network', 'Sin conexión');

async function hub(path: string, body: Record<string, unknown>): Promise<unknown> {
    const [, id, step] = /\/held(?:\/([^/]+)\/(release|undo))?$/.exec(path) ?? [];
    const what = (step ?? 'held') as Step;
    if (wait[what]) await wait[what];
    if (net[what] === 'cut') throw network();
    if (what === 'held' && refuse) throw new ApiError(refuse.status, 'unknown', 'No', {}, refuse.body);
    const key = id ?? String(body['client_id']);
    let now = holds.get(key);
    if (what === 'held' && !now) {
        const items = (body['items'] as Sent[]).map((i): HeldItem => ({
            type: i.type as HeldItem['type'], client_id: i.client_id, text: i.text ?? null, reply_to: i.reply_to ?? null, location: (i.location ?? null) as HeldItem['location'], upload: (uploads.get(i.upload_id ?? '') ?? null) as HeldItem['upload'],
        }));
        now = { client_id: key, status: 'held', at: new Date().toISOString(), keep_ai: body['keep_ai'] === true, release_in: Number(body['seconds']) * 1000, items, problem: null };
    } else if (what === 'release' && now && (now.status === 'held' || (now.status === 'failed' && body['again'] === true))) {
        now.items.forEach(create);
        now = { ...now, status: 'sent', items: [] };
    } else if (what === 'undo') {
        now = now === undefined ? { client_id: key, status: 'undone', at: '', keep_ai: false, release_in: 0, items: [], problem: null } : now.status === 'held' || now.status === 'failed' ? { ...now, status: 'undone', problem: null } : now;
    }
    if (!now) throw new ApiError(404, 'not_found', 'No existe');
    holds.set(key, now);
    if (net[what] === 'lost') throw network();
    return { data: now };
}

function Host() {
    const chat = useConversation('ws_1', c.id).data;
    return chat ? (
        <>
            <ChatMessages c={chat} />
            <Composer c={chat} agentOn />
            <ChatPremiumBridge c={chat} agentOn canSuggest={false} />
        </>
    ) : null;
}

function newChat(over: Partial<ConversationDetail> = {}, account: Partial<ConversationAccount> = {}): ConversationDetail {
    count += 1; // Cada prueba en su chat: los borradores y los envíos se guardan por chat.
    return {
        id: `cnv_h${count}`, contact: { id: `ct_${count}`, name: 'Laura Gómez', relationship: null }, channel: 'whatsapp', window_state: 'open', human_agent_until: null, status: 'open', assignee: null, labels: [],
        intent: null, ai_mode: 'off', ai_hold: null, handoff_reason: null, unread_count: 0, last_message_at: null, awaiting_since: null, window_expires_at: new Date(Date.now() + 72_000_000).toISOString(),
        window_open: true, first_response_seconds: null, preview: null, has_more: false, notes: [], events: [], messages: [],
        account: { name: 'WhatsApp', provider: 'meta_cloud', official: true, templates: true, buttons: true, media: true, media_types: ['image', 'document', 'audio'], options_as: 'buttons', max_text: 4096, text_bytes: false, max_caption: 1024, replies: true, ...account },
        ...over,
    } as unknown as ConversationDetail;
}

let view: ReturnType<typeof render>;
async function mount(over: Partial<ConversationDetail> = {}, account: Partial<ConversationAccount> = {}) {
    c = newChat(over, account);
    client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    show();
    await screen.findByRole('log');
}
function show() {
    view = render(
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
}

const box = () => screen.getByRole<HTMLTextAreaElement>('textbox', { name: 'Mensaje' });
const type = (value: string) => fireEvent.change(box(), { target: { value } });
const button = (name: string) => screen.getByRole<HTMLButtonElement>('button', { name });
const log = () => screen.getByRole('log');
const bubbles = () => Array.from(log().querySelectorAll<HTMLElement>('[data-message]')).map((el) => el.dataset['message']);
const line = () => within(log()).queryByText(/Enviando…|Deshaciendo…|No salió/)?.textContent ?? null;
const calls = (step: Step | 'messages') => posted.filter((p) => (step === 'held' || step === 'messages' ? p.path.endsWith(`/${step}`) : p.path.endsWith(`/${step}`))).map((p) => p.body);
const pass = (ms: number) => act(() => vi.advanceTimersByTimeAsync(ms));
const write = async (text: string) => {
    type(text);
    fireEvent.click(button('Enviar'));
    await pass(0);
};
const attach = async (name: string, mime: string) => {
    fireEvent.change(document.querySelector('input[type="file"]') as HTMLInputElement, { target: { files: [new File(['x'], name, { type: mime })] } });
    await pass(0);
};
function gate(step: Step | 'messages'): () => Promise<void> {
    let open: () => void = () => undefined;
    wait[step] = new Promise((resolve) => (open = resolve));
    return async () => {
        wait[step] = undefined;
        open();
        await pass(0);
    };
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    vi.useFakeTimers({ shouldAdvanceTime: true });
    server = [];
    holds = new Map();
    posted = [];
    net = {};
    wait = {};
    refuse = null;
    replies = [];
    uploads.clear();
    useToasts.setState({ toasts: [] });
    useUnsentStore.setState({ chats: {} });
    useSendingStore.setState({ chats: {} });
    useHeldStore.setState({ chats: {} });
    useChatPrefs.setState({ undoSeconds: 5 });
    Element.prototype.scrollIntoView = vi.fn();
    vi.stubGlobal('URL', Object.assign(URL, { createObjectURL: vi.fn(() => 'blob:foto'), revokeObjectURL: vi.fn() }));
    vi.spyOn(api, 'get').mockImplementation((path: string) =>
        Promise.resolve(
            path === '/api/me'
                ? me
                : path.endsWith(`/conversations/${c.id}`)
                  ? { ...c, messages: server, held: [...holds.values()].filter((h) => ['held', 'releasing', 'failed'].includes(h.status)) }
                  : path.endsWith('/quick-replies')
                    ? { data: replies }
                    : path.endsWith('/later')
                      ? { data: { reminders: [], scheduled: [], presets: [] } }
                      : { data: [] },
        ),
    );
    vi.spyOn(api, 'post').mockImplementation(async (path: string, body?: unknown) => {
        if (path.endsWith('/attachments')) {
            const f = (body as FormData).get('file') as File;
            const up = { id: `up_${f.name}`, name: f.name, kind: f.type.startsWith('image/') ? 'image' : f.type.startsWith('audio/') ? 'audio' : 'document', mime: f.type, size: 1 };
            uploads.set(up.id, up);
            return up;
        }
        posted.push({ path, body: (body ?? {}) as Record<string, unknown> });
        if (path.includes('/held')) return hub(path, (body ?? {}) as Record<string, unknown>);
        if (path.includes('/quick-replies/')) return { data: { text: replies[0]?.body ?? '', upload: null, attachment_blocked: null, location: replies[0]?.location ?? null } };
        if (path.includes('/library-files/')) {
            const upload = { id: 'up_lib', name: 'Catálogo.pdf', kind: 'document', mime: 'application/pdf', size: 9 };
            uploads.set(upload.id, upload);
            return { data: { text: '', upload } };
        }
        if (!path.endsWith('/messages')) return {};
        if (wait.messages) await wait.messages;
        create(body as { client_id: string; text: string; type: string });
        return { status: 'queued', message_id: 'msg_1', until: null, reason: null, text: null };
    });
});

afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.restoreAllMocks();
    useChatPrefs.setState({ undoSeconds: 0 });
});

describe('mientras se puede deshacer', () => {
    it('se ve en el chat, lo tiene el hub y sale solo a los 5 segundos, una vez', async () => {
        await mount();
        await write('Hola Laura');
        expect(box().value).toBe('');
        expect(log().textContent).toContain('Hola Laura');
        expect(line()).toContain('Enviando…');
        expect(button('Deshacer')).toBeVisible();
        const [saved] = calls('held');
        expect(saved).toEqual({ client_id: expect.any(String) as string, seconds: 5, items: [{ type: 'text', client_id: saved?.['client_id'], text: 'Hola Laura' }] });
        await pass(4_900);
        expect(calls('release')).toEqual([]);
        expect(server).toEqual([]);
        await pass(200);
        expect(calls('release')).toEqual([{}]);
        expect(server.map((m) => m.text)).toEqual(['Hola Laura']);
        await waitFor(() => expect(bubbles()).toEqual(['msg_1']));
        expect(line()).toBeNull();
        await pass(20_000);
        expect(calls('messages')).toEqual([]);
        expect(calls('release')).toHaveLength(1);
        expect(server).toHaveLength(1);
        expect(useHeldStore.getState().chats[c.id]).toEqual([]);
    });

    it('«Deshacer» lo devuelve al editor, antes de lo que ya se está escribiendo, y no sale nunca', async () => {
        await mount();
        await write('Son $ 50.000');
        type('¿Te lo mando?');
        fireEvent.click(button('Deshacer'));
        await pass(0);
        expect(box().value).toBe('Son $ 50.000\n¿Te lo mando?');
        expect(bubbles()).toEqual([]);
        await pass(60_000);
        expect(server).toEqual([]);
        expect(calls('release')).toEqual([]);
        // Corregido, sale como otro.
        await write('Son $ 45.000');
        expect(calls('held')[1]?.['client_id']).not.toBe(calls('held')[0]?.['client_id']);
        await pass(5_100);
        expect(server.map((m) => m.text)).toEqual(['Son $ 45.000']);
    });

    it('con 10 segundos espera 10, y con «No esperar» sale como siempre', async () => {
        useChatPrefs.setState({ undoSeconds: 10 });
        await mount();
        await write('Uno');
        expect(calls('held')[0]).toMatchObject({ seconds: 10 });
        await pass(9_800);
        expect(server).toEqual([]);
        await pass(300);
        expect(server.map((m) => m.text)).toEqual(['Uno']);
        act(() => { useChatPrefs.setState({ undoSeconds: 0 }); });
        await write('Dos');
        expect(line()).toBeNull();
        expect(screen.queryByRole('button', { name: 'Deshacer' })).toBeNull();
        expect(calls('messages')).toEqual([expect.objectContaining({ type: 'text', text: 'Dos' })]);
        expect(calls('held')).toHaveLength(1);
    });

    it('se elige en «Preferencias»', async () => {
        await mount();
        render(
            <QueryClientProvider client={client}>
                <MemoryRouter>
                    <WorkspaceContext.Provider value={{ workspace, me }}>
                        <PrefsDialog open onOpenChange={() => undefined} initialTab="look" />
                    </WorkspaceContext.Provider>
                </MemoryRouter>
            </QueryClientProvider>,
        );
        const group = await screen.findByRole('radiogroup', { name: 'Tiempo para deshacer un envío' });
        expect(within(group).getByRole('radio', { name: '5 segundos' })).toBeChecked();
        fireEvent.click(within(group).getByRole('radio', { name: 'No esperar' }));
        expect(useChatPrefs.getState().undoSeconds).toBe(0);
        fireEvent.click(within(group).getByRole('radio', { name: '10 segundos' }));
        expect(useChatPrefs.getState().undoSeconds).toBe(10);
    });

    it('⌘Z o Ctrl+Z con la caja vacía deshace el último; con algo escrito es la de siempre', async () => {
        await mount();
        await write('Uno');
        await write('Dos');
        const press = () => fireEvent.keyDown(box(), { key: 'z', ctrlKey: true });
        type('algo');
        expect(press()).toBe(true); // nadie tocó la tecla
        type('');
        expect(press()).toBe(false);
        await pass(0);
        expect(box().value).toBe('Dos');
        type('');
        press();
        await pass(0);
        expect(box().value).toBe('Uno');
        type('');
        expect(press()).toBe(true); // ya no hay qué deshacer
        await pass(30_000);
        expect(server).toEqual([]);
    });
});

describe('lo que sale junto se deshace junto', () => {
    it('las fotos con su texto, la ubicación de una respuesta rápida y la cita vuelven como estaban', async () => {
        replies = [{ id: 'qr_1', shortcut: 'sede', body: 'Estamos aquí', category: null, shared: true, location: { lat: 4.6, lng: -74, name: 'Sede norte' }, attachment: null } as unknown as QuickReply];
        server = [row('msg_in', { direction: 'in', author: null, text: '¿Dónde quedan?', status: 'read' })];
        await mount();
        fireEvent.click(within(log()).getByRole('button', { name: 'Responder a este mensaje' }));
        await attach('fachada.png', 'image/png');
        type('/sede');
        fireEvent.keyDown(box(), { key: 'Enter' });
        await waitFor(() => expect(screen.getByText('Sede norte')).toBeVisible());
        fireEvent.click(button('Enviar'));
        await pass(0);
        const [saved] = calls('held');
        expect((saved?.['items'] as Sent[]).map((i) => ({ ...i, client_id: undefined }))).toEqual([
            { type: 'media', text: 'Estamos aquí', reply_to: 'msg_in', upload_id: 'up_fachada.png' },
            { type: 'location', location: { lat: 4.6, lng: -74, name: 'Sede norte' } },
        ]);
        expect(box().value).toBe('');
        expect(within(log()).getByRole('img', { name: 'Imagen' })).toHaveAttribute('src', 'blob:foto');
        // Dos mensajes, una sola línea para deshacerlos.
        expect(bubbles()).toHaveLength(3);
        expect(within(log()).getAllByText('Enviando…', { exact: false })).toHaveLength(1);
        fireEvent.click(button('Deshacer'));
        await pass(0);
        expect(bubbles()).toEqual(['msg_in']);
        expect(box().value).toBe('Estamos aquí');
        expect(screen.getByText('fachada.png')).toBeVisible();
        expect(screen.getByText('Sede norte')).toBeVisible();
        expect(screen.getByText(/Respondes a/)).toBeVisible();
        expect(vi.mocked(URL).revokeObjectURL.mock.calls).toEqual([]);
        // Se vuelve a enviar sin subir otra vez la foto.
        fireEvent.click(button('Enviar'));
        await pass(5_100);
        expect(server.map((m) => m.type)).toEqual(['text', 'image', 'location']);
    });

    it('al deshacer, lo que se está adjuntando y citando ahora sigue ahí', async () => {
        await mount();
        await attach('uno.png', 'image/png');
        fireEvent.click(button('Enviar'));
        await pass(0);
        await attach('dos.pdf', 'application/pdf');
        fireEvent.click(button('Deshacer'));
        await pass(0);
        expect(screen.getAllByText(/\.(png|pdf)$/).map((el) => el.textContent)).toEqual(['uno.png', 'dos.pdf']);
    });

    it('si un archivo no sube, no sale nada y todo sigue en la caja', async () => {
        await mount();
        const post = vi.mocked(api.post).getMockImplementation();
        vi.mocked(api.post).mockImplementation((path: string, body?: unknown) => (path.endsWith('/attachments') ? Promise.reject(network()) : (post?.(path, body) ?? Promise.resolve({}))));
        fireEvent.change(document.querySelector('input[type="file"]') as HTMLInputElement, { target: { files: [new File(['x'], 'foto.png', { type: 'image/png' })] } });
        await pass(0);
        type('Mira');
        fireEvent.click(button('Enviar'));
        await pass(0);
        expect(calls('held')).toEqual([]);
        expect(box().value).toBe('Mira');
        expect(screen.getByText('foto.png')).toBeVisible();
    });

    it('la respuesta que sugiere la IA y su archivo', async () => {
        const suggestion = { id: 'sug_1', text: 'Aquí tienes el catálogo', flagged: false, files: [{ id: 'lib_1', name: 'Catálogo.pdf', kind: 'document', size: 9 }] } as unknown as AiSuggestion;
        await mount({ ai_suggestion: suggestion });
        fireEvent.click(screen.getAllByRole('button', { name: 'Enviar' })[0] as HTMLElement); // el de la sugerencia
        await pass(0);
        expect((calls('held')[0]?.['items'] as Sent[]).map((i) => [i.type, i.text ?? i.upload_id])).toEqual([['text', 'Aquí tienes el catálogo'], ['media', 'up_lib']]);
        expect(screen.queryByText('Descartar')).toBeNull();
        fireEvent.click(button('Deshacer'));
        await pass(0);
        expect(box().value).toBe('Aquí tienes el catálogo');
        expect(screen.getByText('Catálogo.pdf')).toBeVisible();
        await pass(30_000);
        expect(server).toEqual([]);
    });
});

describe('sin perderse ni salir dos veces', () => {
    it('no vuelve al editor hasta que el hub dice que no salió', async () => {
        await mount();
        await write('Hola');
        const answer = gate('undo');
        fireEvent.click(button('Deshacer'));
        await pass(100);
        expect(line()).toContain('Deshaciendo…');
        expect(box().value).toBe('');
        await pass(10_000); // se acabó la espera: ya no se suelta
        expect(calls('release')).toEqual([]);
        await answer();
        expect(box().value).toBe('Hola');
        expect(server).toEqual([]);
    });

    it('si ya había salido, lo dice y el mensaje se queda en el chat', async () => {
        await mount();
        await write('Hola');
        // El hub lo soltó antes de que llegara «Deshacer».
        const id = String(calls('held')[0]?.['client_id']);
        holds.get(id)?.items.forEach(create);
        holds.set(id, { ...(holds.get(id) as HeldData), status: 'sent', items: [] });
        fireEvent.click(button('Deshacer'));
        await pass(0);
        expect(useToasts.getState().toasts.map((x) => x.title)).toEqual(['Ese mensaje ya había salido']);
        await waitFor(() => expect(bubbles()).toEqual(['msg_1']));
        expect(box().value).toBe('');
        expect(server).toHaveLength(1);
    });

    it('deshacerlo antes de que llegue al hub también vale: después no entra', async () => {
        await mount();
        const arrive = gate('held');
        await write('Hola');
        fireEvent.click(button('Deshacer'));
        await pass(0);
        expect(box().value).toBe('Hola');
        await arrive(); // la petición de guardarlo llega tarde
        await pass(30_000);
        expect([...holds.values()].map((h) => h.status)).toEqual(['undone']);
        expect(server).toEqual([]);
        expect(bubbles()).toEqual([]);
    });

    it('con mala señal insiste con el mismo envío; si la respuesta se perdió, no se repite', async () => {
        await mount();
        net = { held: 'lost' };
        await write('Hola');
        await pass(1_500);
        expect(calls('held').length).toBeGreaterThan(1);
        net = { release: 'lost' };
        await pass(6_000);
        expect(calls('release').length).toBeGreaterThan(0);
        net = {};
        await pass(6_000);
        expect(new Set(calls('held').map((b) => b['client_id'])).size).toBe(1);
        expect(server.map((m) => m.text)).toEqual(['Hola']);
        await waitFor(() => expect(bubbles()).toEqual(['msg_1']));
        expect(line()).toBeNull();
    });

    it('sin conexión queda como «No salió»; «Reintentar» es el mismo envío', async () => {
        await mount();
        net = { held: 'cut' };
        await write('Hola');
        await pass(15_000);
        expect(line()).toBe('No salió: Se cortó la conexión. Si alcanzó a salir, no se repite.');
        net = {};
        fireEvent.click(button('Reintentar'));
        await pass(0);
        expect(line()).toContain('Enviando…');
        await pass(5_100);
        expect(new Set(calls('held').map((b) => b['client_id'])).size).toBe(1);
        expect(server.map((m) => m.text)).toEqual(['Hola']);
    });

    it('escribir otra vez lo mismo que no se supo si llegó tampoco lo repite', async () => {
        await mount();
        net = { held: 'lost' };
        await write('Hola');
        await pass(15_000);
        expect(line()).toContain('No salió');
        const [stored] = [...holds.values()];
        stored?.items.forEach(create); // el hub lo mandó por su cuenta
        holds.set(String(stored?.client_id), { ...(stored as HeldData), status: 'sent', items: [] });
        net = {};
        await write('Hola');
        await pass(6_000);
        expect(server).toHaveLength(1);
        await waitFor(() => expect(bubbles()).toEqual(['msg_1']));
    });

    it('un «Deshacer» del que no se supo nada y se vuelve a enviar: sale, como otro', async () => {
        await mount();
        await write('Hola');
        net = { undo: 'lost' };
        fireEvent.click(button('Deshacer'));
        await pass(16 * 60_000);
        expect(line()).toContain('No salió');
        net = {};
        fireEvent.click(button('Reintentar'));
        await pass(6_000);
        expect(server.map((m) => m.text)).toEqual(['Hola']);
        expect([...holds.values()].map((h) => h.status)).toEqual(['undone', 'sent']);
    });

    it('en orden: el segundo se guarda cuando quedó el primero, y lo que no espera sale después de los dos', async () => {
        await mount();
        const arrive = gate('held');
        await write('Uno');
        await write('Dos');
        expect(calls('held')).toHaveLength(1);
        act(() => { useChatPrefs.setState({ undoSeconds: 0 }); });
        await write('Tres, sin espera');
        expect(calls('messages')).toEqual([]);
        await arrive();
        expect(posted.filter((p) => /\/(held|messages)$/.test(p.path)).map((p) => (p.body['text'] ?? (p.body['items'] as Sent[])[0]?.text) as string)).toEqual(['Uno', 'Dos', 'Tres, sin espera']);
        await pass(6_000);
        expect(server.map((m) => m.text).sort()).toEqual(['Dos', 'Tres, sin espera', 'Uno']);
    });

    it('al cerrar la pestaña, lo que esperaba su turno se manda ya', async () => {
        await mount();
        gate('held');
        await write('Uno');
        await write('Dos');
        expect(calls('held')).toHaveLength(1);
        window.dispatchEvent(new Event('pagehide'));
        expect(calls('held').map((b) => (b['items'] as Sent[])[0]?.text)).toEqual(['Uno', 'Dos']);
    });
});

describe('lo que no puede salir', () => {
    it('el hub dice que no al guardarlo: se ve por qué, y «Editar» lo devuelve sin preguntarle', async () => {
        await mount();
        refuse = { status: 422, body: { status: 'denied', message: 'Laura no recibe mensajes de este número.' } };
        await write('Hola');
        expect(line()).toBe('No salió: Laura no recibe mensajes de este número.');
        type('Otra cosa');
        fireEvent.click(button('Editar'));
        await pass(0);
        expect(box().value).toBe('Hola\nOtra cosa');
        expect(calls('undo')).toEqual([]);
        expect(bubbles()).toEqual([]);
    });

    it('no pudo salir después: el motivo del hub y «Reintentar» lo vuelve a mandar', async () => {
        await mount();
        await write('Hola');
        const id = String(calls('held')[0]?.['client_id']);
        holds.set(id, { ...(holds.get(id) as HeldData), status: 'failed', problem: { status: 'denied', reason: 'closed', until: null, message: 'Se cerró la ventana de 24 horas.' } });
        await pass(5_100);
        expect(line()).toBe('No salió: Se cerró la ventana de 24 horas.');
        fireEvent.click(button('Reintentar'));
        await pass(0);
        expect(calls('release').at(-1)).toEqual({ again: true });
        expect(server.map((m) => m.text)).toEqual(['Hola']);
    });

    it('«Quitar» lo saca del chat y del hub', async () => {
        await mount();
        await write('Hola');
        const id = String(calls('held')[0]?.['client_id']);
        holds.set(id, { ...(holds.get(id) as HeldData), status: 'failed', problem: { status: 'denied', reason: null, until: null, message: 'No se pudo.' } });
        await pass(5_100);
        fireEvent.click(button('Quitar'));
        await pass(0);
        expect(bubbles()).toEqual([]);
        expect(box().value).toBe('');
        expect(holds.get(id)?.status).toBe('undone');
        await act(() => client.invalidateQueries({ queryKey: inboxKeys.detail('ws_1', c.id) }));
        expect(bubbles()).toEqual([]);
    });
});

describe('con otras cosas pasando a la vez', () => {
    it('con una nota a medias, lo deshecho se queda en el chat y no se mezcla con ella', async () => {
        await mount();
        await write('Hola');
        fireEvent.click(screen.getByRole('tab', { name: 'Nota interna' }));
        fireEvent.change(screen.getByRole('textbox', { name: 'Agregar nota' }), { target: { value: 'Ojo: pide descuento' } });
        fireEvent.click(button('Deshacer'));
        await pass(0);
        expect(screen.getByRole<HTMLTextAreaElement>('textbox', { name: 'Agregar nota' }).value).toBe('Ojo: pide descuento');
        expect(line()).toBe('No salió: lo deshiciste');
        fireEvent.click(button('Editar'));
        await pass(0);
        expect(useToasts.getState().toasts.map((x) => x.title)).toEqual(['Primero guarda o borra la nota que estás escribiendo']);
        expect(line()).toBe('No salió: lo deshiciste');
        // Se puede volver a enviar tal cual: es otro envío.
        fireEvent.click(button('Reintentar'));
        await pass(5_100);
        expect(server.map((m) => m.text)).toEqual(['Hola']);
        expect([...holds.values()].map((h) => h.status)).toEqual(['undone', 'sent']);
    });

    it('si se abre otro chat, sale igual; lo que no puede, se avisa', async () => {
        await mount();
        await write('Hola');
        const first = c.id;
        view.unmount();
        await pass(5_100);
        expect(server.map((m) => m.text)).toEqual(['Hola']);
        expect(useToasts.getState().toasts).toEqual([]);
        show();
        await screen.findByRole('log');
        await write('Otro');
        const id = String(calls('held').at(-1)?.['client_id']);
        view.unmount();
        holds.set(id, { ...(holds.get(id) as HeldData), status: 'failed', problem: { status: 'denied', reason: null, until: null, message: 'No se pudo.' } });
        await pass(5_100);
        expect(useToasts.getState().toasts).toEqual([expect.objectContaining({ title: 'No salió tu mensaje para Laura Gómez', description: 'No se pudo.' })]);
        expect(useHeldStore.getState().chats[first]).toEqual([expect.objectContaining({ state: 'failed' })]);
    });

    it('al recargar la página se sigue pudiendo deshacer, y sale a su hora', async () => {
        c = newChat();
        const item: HeldItem = { type: 'text', client_id: 'cid_1', text: 'Escrito antes de recargar', reply_to: null, location: null, upload: null };
        holds.set('cid_1', { client_id: 'cid_1', status: 'held', at: new Date().toISOString(), keep_ai: false, release_in: 3_000, items: [item], problem: null });
        holds.set('cid_2', { client_id: 'cid_2', status: 'held', at: new Date().toISOString(), keep_ai: false, release_in: 3_000, items: [{ ...item, client_id: 'cid_2', text: 'Y este también' }], problem: null });
        client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
        show();
        await screen.findByRole('log');
        await waitFor(() => expect(screen.getAllByRole('button', { name: 'Deshacer' })).toHaveLength(2));
        fireEvent.click(screen.getAllByRole('button', { name: 'Deshacer' })[1] as HTMLElement);
        await pass(0);
        expect(box().value).toBe('Y este también');
        await pass(3_200);
        expect(server.map((m) => m.text)).toEqual(['Escrito antes de recargar']);
    });

    it('con el chat cerrado, lo que quedó sin salir espera en su borrador al volver', async () => {
        await mount();
        await attach('foto.png', 'image/png');
        type('Mira');
        fireEvent.click(button('Enviar'));
        await pass(0);
        const answer = gate('undo');
        fireEvent.click(button('Deshacer'));
        view.unmount();
        await answer();
        expect(draftFor(c.id).text).toBe('Mira');
        show();
        await screen.findByRole('log');
        await waitFor(() => expect(screen.getByText('foto.png')).toBeVisible());
        expect(box().value).toBe('Mira');
        keepDraft(c.id, '', 'customer');
    });
});
