import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import '@/lib/i18n';
import { ChatMessages } from '../ChatMessages';
import { Composer } from '../Composer';
import { useHeldStore } from '../held';
import { keepDraft } from '../lib';
import { useChatPrefs } from '../prefs';
import { useSendingStore } from '../sending';
import type { ConversationDetail, MailReplyInfo } from '../types';
import { useUnsentStore } from '../unsent';
import { useMailDraftStore } from './mailDraft';

/* Responder un correo desde el chat (0.96.0): copia, formato, firma, archivos juntos y desde dónde sale. */

const workspace = (abilities = ['useInbox', 'manageInbox', 'manageWorkspace']) =>
    ({ id: 'ws_1', name: 'Pinturas Sol', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, role: 'agent', abilities, capabilities: { store: false, services: true } }) as unknown as Workspace;
const reply = (over: Partial<MailReplyInfo> = {}): MailReplyInfo => ({
    to: 'luisa@cliente.example', subject: 'Re: Pintura para la sala', ready: true, from: 'ventas@tienda.co', own: true, public: 'ventas@tienda.co', others: [], signature: 'Paola Ríos\nVentas · Pinturas Sol', ...over,
});
const get = vi.fn();
const post = vi.fn();
const OTHERS = [{ email: 'ana@cliente.example', name: 'Ana Ruiz' }, { email: 'juan@cliente.example' }];

function show(info: Partial<MailReplyInfo> = {}, { undo = 0, abilities }: { undo?: 0 | 5 | 10; abilities?: string[] } = {}) {
    useChatPrefs.setState({ undoSeconds: undo, enterSends: true });
    const chat = {
        id: 'cnv_1', contact: { id: 'ct_1', name: 'Luisa Gómez', relationship: null }, channel: 'email', window_state: 'open', status: 'open', assignee: null, labels: [], ai_mode: 'off', unread_count: 0, window_open: true, has_more: false, notes: [], events: [], messages: [],
        account: { name: 'Ventas', provider: 'mailbox', official: true, templates: false, buttons: false, media: true, media_types: ['image', 'document', 'video', 'audio'], max_text: 20000, max_caption: null, mail: reply(info) },
    } as unknown as ConversationDetail;
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <TooltipProvider>
                <MemoryRouter>
                    <WorkspaceContext.Provider value={{ workspace: workspace(abilities), me: { user: { id: 'usr_1', name: 'Paola' }, workspaces: [] } as never }}>
                        <ChatMessages c={chat} />
                        <Composer c={chat} />
                    </WorkspaceContext.Provider>
                </MemoryRouter>
            </TooltipProvider>
        </QueryClientProvider>,
    );
    return userEvent.setup();
}
const box = () => screen.getByRole<HTMLTextAreaElement>('textbox', { name: 'Mensaje' });
const send = () => screen.getByRole('button', { name: 'Enviar' });
const sent = () => post.mock.calls.filter(([path]) => /\/messages$/u.test(String(path))).map(([, body]) => body as Record<string, unknown>);

beforeEach(() => {
    keepDraft('cnv_1', '', 'customer');
    Element.prototype.scrollIntoView = vi.fn();
    useHeldStore.setState({ chats: {} });
    useSendingStore.setState({ chats: {} });
    useUnsentStore.setState({ chats: {} });
    useMailDraftStore.setState({ chats: {} });
    get.mockReset().mockResolvedValue({ data: [] });
    post.mockReset().mockResolvedValue({ status: 'queued', message_id: 'msg_9', until: null, reason: null, text: 'ok' });
    vi.spyOn(api, 'get').mockImplementation(get);
    vi.spyOn(api, 'post').mockImplementation(post);
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('responder un correo', () => {
    it('Enter es un renglón nuevo, con negrita, y sale con Ctrl y Enter en un solo mensaje', async () => {
        const user = show();
        expect(screen.getByText('luisa@cliente.example')).toBeVisible();
        expect(screen.getByText(/Firma: Paola Ríos · Ventas · Pinturas Sol/)).toBeVisible();
        expect(screen.queryByRole('button', { name: /plantilla|nota de voz/iu })).toBeNull();

        await user.type(box(), 'Hola{Enter}');
        await user.click(screen.getAllByRole('button', { name: /^Negrita/u })[0] ?? document.body);
        await user.keyboard('Luisa');
        expect(box().value).toBe('Hola\n*Luisa*');
        expect(sent()).toHaveLength(0);
        await user.keyboard('{Control>}{Enter}{/Control}');
        await waitFor(() => expect(sent()).toHaveLength(1));
        expect(sent()[0]).toMatchObject({ type: 'text', text: 'Hola\n*Luisa*' });
        expect(sent()[0]).not.toHaveProperty('cc');
        expect(box().value).toBe('');
    });

    it('«Responder a todos» copia a quienes ya estaban, y se quita o se agrega a alguien más', async () => {
        const user = show({ others: OTHERS });
        await user.click(screen.getByRole('button', { name: 'Responder a todos (2 más)' }));
        await user.click(screen.getByRole('button', { name: 'Quitar a juan@cliente.example de la copia' }));
        const cc = screen.getByRole('textbox', { name: 'Copia a' });
        await user.type(cc, 'no es un correo{Enter}');
        expect(screen.getByRole('alert')).toHaveTextContent('«no es un correo» no parece un correo');
        await user.type(box(), 'Hola');
        expect(send()).toBeDisabled();
        await user.clear(cc);
        await user.type(cc, 'compa@tienda.co');
        await user.click(send()); // lo que quedó escrito entra al salir de la caja
        await waitFor(() => expect(sent()).toHaveLength(1));
        expect(sent()[0]).toMatchObject({ type: 'text', text: 'Hola', cc: [OTHERS[0], { email: 'compa@tienda.co' }] });
        // El siguiente correo empieza sin copia.
        expect(screen.queryByText('compa@tienda.co')).toBeNull();
    });

    it('con el teclado, quien copia o quita a alguien sigue en «Copia a»', async () => {
        const user = show({ others: OTHERS });
        screen.getByRole('button', { name: 'Responder a todos (2 más)' }).focus();
        await user.keyboard('{Enter}');
        const cc = screen.getByRole('textbox', { name: 'Copia a' });
        await waitFor(() => expect(cc).toHaveFocus());
        screen.getByRole('button', { name: 'Quitar a juan@cliente.example de la copia' }).focus();
        await user.keyboard('{Enter}');
        await waitFor(() => expect(cc).toHaveFocus());
        screen.getByTitle('juan@cliente.example').focus();
        await user.keyboard('{Enter}');
        await waitFor(() => expect(cc).toHaveFocus());
    });

    it('si el hub lo rechaza, lo escrito queda en el chat y al corregirlo vuelve con su copia', async () => {
        post.mockRejectedValue(new ApiError(422, 'unprocessable', 'A ana@cliente.example no se le puede copiar: pidió no recibir correos.', { message: 'A ana@cliente.example no se le puede copiar: pidió no recibir correos.' }));
        const user = show({ others: OTHERS });
        await user.click(screen.getByRole('button', { name: 'Copia a' }));
        await user.click(within(screen.getByRole('group', { name: 'También estaban:' })).getByRole('button', { name: 'Ana Ruiz' }));
        await user.type(box(), 'Hola');
        await user.click(send());
        expect(await screen.findByText(/no se le puede copiar/)).toBeVisible();
        await user.click(screen.getByRole('button', { name: 'Editar' }));
        expect(box().value).toBe('Hola');
        expect(screen.getByRole('button', { name: 'Quitar a Ana Ruiz de la copia' })).toBeVisible();
    });

    it('varios archivos van en el mismo correo, también los de una oficina', async () => {
        const user = show();
        const stored = (id: string, name: string) => ({ id, name, kind: 'document', mime: 'application/pdf', size: 1000 });
        post.mockImplementation((_path: string, body: unknown) => {
            if (!(body instanceof FormData)) return Promise.resolve({ status: 'queued', message_id: 'msg_9', until: null, reason: null, text: '' });
            const file = body.get('file') as File;
            return Promise.resolve(stored(`up_${file.name}`, file.name));
        });
        const input = document.querySelector<HTMLInputElement>('input[type=file]');
        expect(input?.accept ?? '').toContain('.xlsx');
        await user.upload(input ?? document.body, [new File(['a'], 'lista.xlsx', { type: '' }), new File(['b'], 'cotizacion.pdf', { type: 'application/pdf' })]);
        await screen.findByRole('list', { name: /archivos/u });
        await user.type(box(), 'Va adjunto');
        await waitFor(() => expect(send()).toBeEnabled());
        await user.click(send());
        await waitFor(() => expect(sent()).toHaveLength(1));
        expect(sent()[0]).toMatchObject({ type: 'media', text: 'Va adjunto', upload_id: 'up_lista.xlsx', files: ['up_cotizacion.pdf'] });
    });

    it('con la espera, deshacer devuelve el texto y la copia', async () => {
        const user = show({ others: OTHERS }, { undo: 10 });
        post.mockImplementation((path: string, body: Record<string, unknown>) =>
            Promise.resolve({ data: { client_id: (body.client_id as string | undefined) ?? 'x', status: path.endsWith('/undo') ? 'undone' : 'held', at: '', keep_ai: false, release_in: 10000, items: [], problem: null } }));
        await user.click(screen.getByRole('button', { name: 'Responder a todos (2 más)' }));
        await user.type(box(), 'Hola a todos');
        await user.click(send());
        await waitFor(() => expect(post).toHaveBeenCalled());
        expect(post.mock.calls[0]?.[1]).toMatchObject({ items: [{ type: 'text', text: 'Hola a todos', cc: OTHERS }] });
        expect(screen.getByRole('button', { name: 'Con Ana Ruiz y 1 más' })).toBeVisible();
        await act(async () => {
            screen.getByRole('button', { name: /Deshacer/u }).click();
            await Promise.resolve();
        });
        await waitFor(() => expect(box().value).toBe('Hola a todos'));
        expect(screen.getByRole('button', { name: 'Quitar a Ana Ruiz de la copia' })).toBeVisible();
    });

    it('dice desde dónde sale si no es la dirección del negocio, y sin con qué enviar no deja', async () => {
        show({ own: false, from: 'notificaciones@tienda.example' });
        expect(screen.getByText(/Le llegará desde notificaciones@tienda.example, no desde ventas@tienda.co/)).toBeVisible();
        expect(screen.getByRole('link', { name: 'Enviar con mi dirección' })).toBeVisible();
        cleanup();
        const user = show({ ready: false, from: null, own: false }, { abilities: ['useInbox'] });
        expect(screen.getByText(/Todavía no hay con qué enviar correos/)).toBeVisible();
        expect(screen.queryByRole('link', { name: 'Conectar el correo' })).toBeNull();
        await user.type(box(), 'Hola');
        expect(send()).toBeDisabled();
    });

    it('«Ver cómo llega» muestra el correo que arma el hub, encerrado', async () => {
        post.mockImplementation((path: string) => Promise.resolve(path.endsWith('/mail-preview') ? { data: { subject: 'Re: Pintura para la sala', html: '<p>Hola</p>' } } : {}));
        const user = show();
        await user.type(box(), 'Hola');
        await user.click(screen.getByRole('button', { name: 'Ver cómo llega' }));
        const frame = await screen.findByTitle('Cómo le llega: Re: Pintura para la sala');
        expect(frame).toHaveAttribute('sandbox', 'allow-popups allow-popups-to-escape-sandbox');
        expect(post).toHaveBeenCalledWith(expect.stringMatching(/\/inbox\/conversations\/cnv_1\/mail-preview$/u), { text: 'Hola' }, expect.anything());
        expect(sent()).toHaveLength(0);
    });
});
