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
import { ChatMessages } from './ChatMessages';
import { Composer } from './Composer';
import type { ChatMessage, ConversationAccount, ConversationDetail, DeliveryProblem } from './types';
import { useUnsentStore } from './unsent';

/* Lo que sí salió del panel pero la persona no recibió (0.84.0): WhatsApp o Meta lo rechazaron, o una regla lo detuvo. Se ve
 * como lo que no salió del navegador, con el motivo en palabras y la salida. Y el tope de letras del canal, antes de enviar. */

const workspace = {
    id: 'ws_1', name: 'Negocio de prueba', slug: 'prueba', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active',
    role: 'owner', abilities: ['viewWorkspace', 'useInbox', 'manageInbox', 'manageWorkspace'], capabilities: { store: true, services: true }, requires_two_factor: false,
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueño' }, workspaces: [], require_two_factor: false } as never;

let count = 0;
function detail(messages: ChatMessage[], account: Partial<ConversationAccount> = {}): ConversationDetail {
    count += 1;
    return {
        id: `cnv_u${count}`, contact: { id: `ct_${count}`, name: 'Laura Gómez', relationship: null }, channel: 'whatsapp', window_state: 'open', human_agent_until: null, status: 'open', assignee: null, labels: [],
        intent: null, ai_mode: 'off', ai_hold: null, handoff_reason: null, unread_count: 0, last_message_at: null, awaiting_since: null, window_expires_at: new Date(Date.now() + 72_000_000).toISOString(),
        window_open: true, first_response_seconds: null, preview: null, has_more: false, notes: [], events: [], messages,
        account: { name: 'WhatsApp', provider: 'meta_cloud', official: true, templates: true, buttons: true, media: true, media_types: ['image'], options_as: 'buttons', max_text: 4096, text_bytes: false, max_caption: 1024, ...account },
    } as unknown as ConversationDetail;
}

const RAW = '(#131026) Message undeliverable';
function sent(problem: DeliveryProblem | null, over: Partial<ChatMessage> = {}): ChatMessage {
    return {
        id: 'msg_1', direction: 'out', kind: 'service', type: 'text', text: 'Tu pedido sale mañana', template: null, status: 'failed', failed_reason: RAW, problem, media_url: null, attachments: [],
        author: { kind: 'user', name: 'Dueño' }, at: new Date().toISOString(), delivered_at: null, read_at: null, ...over,
    } as unknown as ChatMessage;
}
const problem = (over: Partial<DeliveryProblem> = {}): DeliveryProblem => ({ text: 'Ese número no tiene WhatsApp. Revísalo.', detail: RAW, retry: true, fix: null, ...over });

let posts: { path: string; body: unknown }[] = [];
let answer: () => Promise<unknown> = () => Promise.resolve({ status: 'queued', message_id: 'msg_1', until: null, reason: null });

function mount(node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return render(
        <QueryClientProvider client={client}>
            <TooltipProvider>
                <MemoryRouter>
                    <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
                </MemoryRouter>
            </TooltipProvider>
        </QueryClientProvider>,
    );
}
const chat = (c: ConversationDetail) => mount(<><ChatMessages c={c} /><Composer c={c} /></>);
const log = () => screen.getByRole('log');
const box = () => screen.getByRole<HTMLTextAreaElement>('textbox', { name: 'Mensaje' });

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    posts = [];
    answer = () => Promise.resolve({ status: 'queued', message_id: 'msg_1', until: null, reason: null });
    useToasts.setState({ toasts: [] });
    useUnsentStore.setState({ chats: {} });
    Element.prototype.scrollIntoView = vi.fn();
    vi.spyOn(api, 'get').mockImplementation((path: string) =>
        Promise.resolve(path === '/api/me' ? me : path.endsWith('/later') ? { reminders: [], scheduled: [], presets: [] } : { data: [] }),
    );
    vi.spyOn(api, 'post').mockImplementation((path: string, body?: unknown) => {
        posts.push({ path, body });
        return answer();
    });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('un mensaje que la persona no recibió', () => {
    it('dice por qué en palabras y «Volver a enviar» manda ese mismo mensaje, una vez', async () => {
        const user = userEvent.setup();
        const c = detail([sent(problem())]);
        chat(c);
        expect(within(log()).getByText('No salió: Ese número no tiene WhatsApp. Revísalo.')).toBeTruthy();
        // Lo que dijo Meta, en inglés, no es para quien atiende.
        expect(within(log()).queryByText(/131026/)).toBeNull();

        let finish: (v: unknown) => void = () => {};
        answer = () => new Promise((resolve) => (finish = resolve));
        await user.click(screen.getByRole('button', { name: 'Volver a enviar' }));
        // Mientras sale no se puede tocar otra vez.
        await user.click(screen.getByRole('button', { name: 'Volver a enviar' }));
        await act(async () => {
            finish({ status: 'queued', message_id: 'msg_1', until: null, reason: null });
            await Promise.resolve();
        });
        expect(posts.map((p) => p.path)).toEqual([`/api/w/ws_1/inbox/conversations/${c.id}/messages/msg_1/retry`]);
    });

    it('si tampoco sale, el aviso dice por qué', async () => {
        const user = userEvent.setup();
        chat(detail([sent(problem())]));
        answer = () => Promise.reject(new ApiError(422, 'denied', 'Esta persona pidió no recibir mensajes.', {}, null));
        await user.click(screen.getByRole('button', { name: 'Volver a enviar' }));
        await waitFor(() => expect(useToasts.getState().toasts.at(-1)?.title).toBe('Esta persona pidió no recibir mensajes.'));
    });

    it('si repetirlo daría lo mismo, no lo ofrece: se corrige en la caja', async () => {
        const user = userEvent.setup();
        chat(detail([sent(problem({ text: 'El texto es muy largo.', retry: false, fix: 'edit' }))]));
        expect(screen.queryByRole('button', { name: 'Volver a enviar' })).toBeNull();
        await user.type(box(), 'Hola');
        await user.click(screen.getByRole('button', { name: 'Editar' }));
        expect(box().value).toBe('Hola\nTu pedido sale mañana');
        // El que no salió sigue en la historia: es lo que pasó.
        expect(within(log()).getByText('Tu pedido sale mañana')).toBeTruthy();
    });

    it('si es de la conexión, lleva a Conexiones', () => {
        chat(detail([sent(problem({ text: 'Venció el permiso de este número.', retry: true, fix: 'connection' }))]));
        expect(screen.getByRole('link', { name: 'Revisar la conexión' }).getAttribute('href')).toBe('/w/ws_1/conexiones?tarjeta=whatsapp');
    });

    it('con el número en pausa no ofrece volver a enviarlo', () => {
        chat(detail([sent(problem())], { status: 'paused' }));
        expect(within(log()).getByText(/^No salió:/)).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'Volver a enviar' })).toBeNull();
    });

    it('lo que ya no debía salir se dice tranquilo, dentro de su burbuja', () => {
        chat(detail([sent(problem({ text: 'Alguien de tu equipo se encargó del chat antes de que saliera.', detail: null, retry: false }), { status: 'skipped', failed_reason: 'team_first', author: { kind: 'ai', name: 'IA' } })]));
        const line = within(log()).getByText(/Alguien de tu equipo se encargó/);
        expect(line.closest('[data-message]')).not.toBeNull();
        expect(within(log()).queryByRole('status')).toBeNull();
        expect(within(log()).queryByRole('button', { name: 'Editar' })).toBeNull();
    });
});

describe('cuánto cabe en un mensaje', () => {
    const type = (value: string) => fireEvent.change(box(), { target: { value } });
    const send = () => screen.getByRole('button', { name: 'Enviar' });

    it('avisa solo cuando falta poco y, si se pasa, no deja enviar y dice cuánto sobra', async () => {
        chat(detail([], { max_text: 100 }));
        type('a'.repeat(79));
        expect(screen.queryByText(/letras?\b/)).toBeNull();
        type('a'.repeat(85));
        expect(screen.getByText('Quedan 15 letras')).toBeTruthy();
        expect(box()).toHaveAccessibleDescription('Quedan 15 letras');
        expect(send()).toBeEnabled();

        type('a'.repeat(101));
        expect(screen.getByText('Sobra 1 letra: acórtalo o mándalo en dos mensajes')).toBeTruthy();
        expect(box()).toHaveAttribute('aria-invalid', 'true');
        expect(send()).toBeDisabled();
        expect(screen.getByRole('button', { name: 'Enviar más tarde' })).toBeDisabled();
        fireEvent.keyDown(box(), { key: 'Enter' });
        expect(box().value).toHaveLength(101);
        await Promise.resolve();
        expect(posts).toEqual([]);
    });

    it('en una nota interna no hay tope del canal', async () => {
        const user = userEvent.setup();
        chat(detail([], { max_text: 20 }));
        await user.click(screen.getByRole('tab', { name: 'Nota interna' }));
        fireEvent.change(screen.getByRole('textbox', { name: 'Agregar nota' }), { target: { value: 'a'.repeat(30) } });
        expect(screen.queryByText(/letras?\b/)).toBeNull();
        expect(screen.getByRole('button', { name: 'Agregar nota' })).toBeEnabled();
    });
});
