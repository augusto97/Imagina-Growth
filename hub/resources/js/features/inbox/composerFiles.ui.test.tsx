import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { Composer } from './Composer';
import { editBody } from './later';
import { LaterBar } from './Later';
import type { ConversationAccount, ConversationDetail, QuickReply } from './types';

/* El editor (0.78.0): varios archivos a la vez, uno por mensaje; reenviar sin repetir; y todas las respuestas rápidas. */

const workspace = {
    id: 'ws_1',
    name: 'Óptica Ver',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    role: 'owner',
    abilities: ['viewWorkspace', 'useInbox', 'manageInbox'],
    capabilities: { store: false, services: true },
    business_type: 'services',
} as unknown as Workspace;

const me = { user: { id: 'usr_1', name: 'Dueño' }, workspaces: [], require_two_factor: false } as never;

const official = {
    name: 'WhatsApp',
    provider: 'meta_cloud',
    official: true,
    templates: true,
    buttons: true,
    media: true,
    media_types: ['image', 'video', 'document', 'audio'],
    options_as: 'buttons',
} as unknown as ConversationAccount;

let chat = 0;
function detail(more: Partial<ConversationDetail> = {}): ConversationDetail {
    chat += 1; // Cada prueba en su chat: los borradores y los intentos se guardan por chat.
    return {
        id: `cnv_${chat}`,
        contact: { id: 'cnt_1', name: 'Laura Gómez', relationship: null },
        channel: 'whatsapp',
        window_state: 'open',
        human_agent_until: null,
        status: 'open',
        assignee: null,
        labels: [],
        intent: null,
        ai_mode: 'off',
        handoff_reason: null,
        unread_count: 0,
        last_message_at: new Date().toISOString(),
        awaiting_since: null,
        window_expires_at: new Date(Date.now() + 20 * 3_600_000).toISOString(),
        window_open: true,
        first_response_seconds: null,
        preview: null,
        account: official,
        messages: [],
        has_more: false,
        notes: [],
        ...more,
    } as unknown as ConversationDetail;
}

let replies: QuickReply[] = [];
let posted: { path: string; body: Record<string, unknown> }[] = [];
let failSend: ((body: Record<string, unknown>, n: number) => Error | null) | null = null;

function mount(c = detail(), ws = workspace, node = <Composer c={c} />) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <TooltipProvider>
                <MemoryRouter>
                    <WorkspaceContext.Provider value={{ workspace: ws, me }}>
                        {node}
                    </WorkspaceContext.Provider>
                </MemoryRouter>
            </TooltipProvider>
        </QueryClientProvider>,
    );
}

const file = (name: string, type = 'image/jpeg') => new File(['x'], name, { type });
const sent = () => posted.filter((p) => p.path.endsWith('/messages')).map((p) => p.body);
const box = () => screen.getByRole('textbox', { name: /mensaje|Escribe/i });
const sendButton = () => screen.getByRole('button', { name: 'Enviar' });
const choose = async (files: File[]) => {
    fireEvent.change(document.querySelector('input[type="file"]') as HTMLInputElement, { target: { files } });
    await waitFor(() => expect(sendButton()).toHaveProperty('disabled', false));
};

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    posted = [];
    replies = [];
    failSend = null;
    useToasts.setState({ toasts: [] });
    vi.stubGlobal('URL', Object.assign(URL, { createObjectURL: vi.fn(() => 'blob:x'), revokeObjectURL: vi.fn() }));
    vi.spyOn(api, 'get').mockImplementation((path: string) =>
        Promise.resolve(path === '/api/me' ? me : path.endsWith('/inbox/quick-replies') ? { data: replies } : path.endsWith('/later') ? { reminders: [], scheduled: [], presets: [] } : {}),
    );
    vi.spyOn(api, 'post').mockImplementation((path: string, body?: unknown) => {
        posted.push({ path, body: body as Record<string, unknown> });
        if (path.endsWith('/attachments')) {
            const f = (body as FormData).get('file') as File;
            const kind = f.type.startsWith('image/') ? 'image' : f.type.startsWith('audio/') ? 'audio' : 'document';
            return Promise.resolve({ id: `up_${f.name}`, name: f.name, kind, mime: f.type, size: 1 });
        }
        if (path.endsWith('/messages')) {
            const error = failSend?.(body as Record<string, unknown>, sent().length);
            return error ? Promise.reject(error) : Promise.resolve({ status: 'queued', message_id: `msg_${sent().length}`, until: null, reason: null, text: null });
        }
        return Promise.resolve({});
    });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('varios archivos a la vez', () => {
    it('salen uno por mensaje, en orden, con lo escrito en el primero', async () => {
        const user = userEvent.setup();
        mount();
        await choose([file('uno.jpg'), file('dos.jpg'), file('tres.pdf', 'application/pdf')]);
        const list = screen.getByRole('list', { name: '3 archivos por enviar' });
        expect(within(list).getAllByRole('listitem').map((li) => li.textContent)).toEqual(['uno.jpg', 'dos.jpg', 'tres.pdf']);

        await user.type(box(), 'Las fotos de hoy');
        await user.click(sendButton());
        await waitFor(() => expect(sent()).toHaveLength(3));
        expect(sent().map((b) => [b.upload_id, b.text])).toEqual([
            ['up_uno.jpg', 'Las fotos de hoy'],
            ['up_dos.jpg', undefined],
            ['up_tres.pdf', undefined],
        ]);
        await waitFor(() => expect(screen.queryByRole('list', { name: /por enviar/ })).toBeNull());
        expect(box()).toHaveProperty('value', '');
    });

    it('si uno no sale, se queda a la vista con los que faltan y «Enviar» sigue desde ahí', async () => {
        const user = userEvent.setup();
        mount();
        await choose([file('uno.jpg'), file('dos.jpg'), file('tres.jpg')]);
        failSend = (_b, n) => (n === 2 ? new ApiError(0, 'network', '', {}, null) : null);
        await user.click(sendButton());
        await waitFor(() => expect(screen.getByText('No salió')).toBeTruthy());
        expect(sent()).toHaveLength(2); // el tercero no se adelanta
        expect(within(screen.getByRole('list', { name: '2 archivos por enviar' })).getAllByRole('listitem')).toHaveLength(2);

        failSend = null;
        await user.click(sendButton());
        await waitFor(() => expect(sent()).toHaveLength(4));
        expect(sent().map((b) => b.upload_id)).toEqual(['up_uno.jpg', 'up_dos.jpg', 'up_dos.jpg', 'up_tres.jpg']);
        // Sin respuesta del servidor, el reintento lleva el mismo identificador: el hub no manda la foto dos veces.
        expect(sent()[2]?.client_id).toBe(sent()[1]?.client_id);
        expect(sent()[3]?.client_id).not.toBe(sent()[2]?.client_id);
    });

    it('en Messenger e Instagram, después de 24 horas, una persona también manda archivos; en una nota, no', async () => {
        const user = userEvent.setup();
        const account = { ...official, name: 'Óptica Ver', provider: 'meta_messenger', templates: false, media_types: ['image', 'video', 'document', 'audio'] } as unknown as ConversationAccount;
        const until = new Date(Date.now() + 5 * 86_400_000).toISOString();
        mount(detail({ channel: 'messenger', window_state: 'human_agent', window_open: false, human_agent_until: until, account }));
        expect(screen.getByText(/solo una persona del equipo puede responder/)).toBeTruthy();
        expect(screen.getByRole('button', { name: 'Adjuntar' })).toHaveProperty('disabled', false);
        await choose([file('recibo.jpg')]);
        await user.click(sendButton());
        await waitFor(() => expect(sent().map((b) => b.upload_id)).toEqual(['up_recibo.jpg']));

        cleanup();
        mount(detail({ channel: 'instagram', window_state: 'closed', window_open: false, account }));
        expect(screen.queryByRole('button', { name: 'Enviar' })).toHaveProperty('disabled', true);
        expect(screen.getByRole('button', { name: 'Adjuntar' })).toHaveProperty('disabled', true);
    });

    it('lo que el canal no acepta se dice por su nombre y lo demás sigue; se puede quitar uno', async () => {
        const user = userEvent.setup();
        mount();
        await choose([file('uno.jpg'), file('hoja.xlsx', 'application/vnd.ms-excel'), file('dos.jpg')]);
        expect(useToasts.getState().toasts.some((t) => t.description?.includes('hoja.xlsx'))).toBe(true);
        await user.click(screen.getByRole('button', { name: 'Quitar uno.jpg' }));
        await user.click(sendButton());
        await waitFor(() => expect(sent().map((b) => b.upload_id)).toEqual(['up_dos.jpg']));
    });

    it('pegar varias imágenes las adjunta todas', async () => {
        mount();
        fireEvent.paste(box(), { clipboardData: { files: [file('a.png', 'image/png'), file('b.png', 'image/png')] } });
        await waitFor(() => expect(screen.getByRole('list', { name: '2 archivos por enviar' })).toBeTruthy());
    });
});

describe('reenviar con mala señal', () => {
    it('el mismo texto usa el mismo identificador; otro texto, o un rechazo del servidor, uno nuevo', async () => {
        const user = userEvent.setup();
        mount();
        // Lo que no sale se queda en el chat (`unsent.ts`) y la caja queda libre: aquí se escribe lo mismo otra vez.
        const sendAgain = async (n: number) => {
            await user.type(box(), 'Hola, Laura');
            await user.click(sendButton());
            await waitFor(() => expect(sent()).toHaveLength(n));
            await waitFor(() => expect(box()).toHaveProperty('value', ''));
        };
        failSend = () => new ApiError(0, 'network', '', {}, null);
        await sendAgain(1);

        failSend = () => new ApiError(422, 'denied', 'No se puede', {}, null);
        await sendAgain(2);
        expect(sent()[1]?.client_id).toBe(sent()[0]?.client_id);

        failSend = null;
        await sendAgain(3);
        expect(sent()[2]?.client_id).not.toBe(sent()[1]?.client_id);

        await sendAgain(4);
        // Ya había salido: escribir lo mismo otra vez es otro mensaje.
        expect(sent()[3]?.client_id).not.toBe(sent()[2]?.client_id);
    });
});

describe('respuestas rápidas', () => {
    const many = (n: number) =>
        Array.from({ length: n }, (_, i) => ({ id: `qr_${i}`, shortcut: `r${i}`, title: `Respuesta ${i}`, body: i === 18 ? 'Garantía de un año' : `Texto ${i}` }));

    it('el rayo muestra todas y tiene buscador', async () => {
        const user = userEvent.setup();
        replies = many(20);
        mount();
        await waitFor(() => expect(api.get).toHaveBeenCalledWith(expect.stringContaining('quick-replies'), expect.anything()));
        await user.click(screen.getByRole('button', { name: 'Respuestas rápidas' }));
        await waitFor(() => expect(screen.getAllByText(/· Respuesta/)).toHaveLength(20));
        await user.type(screen.getByRole('searchbox', { name: 'Buscar una respuesta' }), 'garantia');
        expect(screen.getAllByText(/· Respuesta/).map((e) => e.textContent)).toEqual(['/r18 · Respuesta 18']);
        await user.keyboard('{Enter}');
        await waitFor(() => expect(box()).toHaveProperty('value', 'Garantía de un año'));

        // Con «/» también salen todas las que coinciden, no solo las primeras.
        await user.clear(box());
        await user.type(box(), '/r1');
        expect(within(screen.getByRole('listbox')).getAllByRole('option')).toHaveLength(11);
    });
});

describe('lo que ya quedó creado en la tienda', () => {
    it('si el cupón se creó pero el mensaje no salió, su código queda en el editor', async () => {
        const user = userEvent.setup();
        mount(detail(), { ...workspace, capabilities: { store: true, services: false }, business_type: 'store' } as unknown as Workspace);
        failSend = () => new ApiError(422, 'denied', 'No salió', {}, { status: 'denied', message_id: null, until: null, reason: 'template_error', message: 'No salió', text: 'Tu cupón: CHAT-AB12' });
        await user.click(await screen.findByRole('button', { name: i18n.t('inbox.composer.coupon') }));
        await user.click(await screen.findByRole('button', { name: i18n.t('inbox.coupon.send') }));
        await waitFor(() => expect(box()).toHaveProperty('value', 'Tu cupón: CHAT-AB12'));
        expect(screen.queryByRole('dialog')).toBeNull();
        expect(useToasts.getState().toasts.map((x) => x.title)).toContain(i18n.t('inbox.composer.kept.coupon'));
    });
});

describe('editar un mensaje programado', () => {
    it('cambia el texto sin tocar la hora, o la hora sin tocar el texto', async () => {
        const user = userEvent.setup();
        const scheduled = {
            id: 'ism_1', type: 'text', at: '2026-12-30T20:00:00Z', local: '2026-12-30T15:00', status: 'scheduled', waiting: null, text: 'Te escribo a las 3', file: null, template: null,
            keep_ai: false, cancel_on_reply: true, by: { id: 'usr_1', name: 'Dueño' }, mine: true,
        } as const;
        const get = vi.mocked(api.get).getMockImplementation();
        vi.mocked(api.get).mockImplementation((path: string) =>
            path.endsWith('/later') ? Promise.resolve({ data: { presets: [], max_days: 30, timezone: 'America/Bogota', reminders: [], scheduled: [scheduled] } }) : (get?.(path) as Promise<never>),
        );
        const patch = vi.spyOn(api, 'patch').mockResolvedValue({ data: { id: 'ism_1', at: scheduled.at, local: scheduled.local, message: 'Sale hoy' } });
        const c = detail();
        mount(c, workspace, <LaterBar c={c} />);
        await user.click(await screen.findByRole('button', { name: 'Editar el mensaje programado' }));
        const dialog = await screen.findByRole('dialog', { name: 'Editar el mensaje programado' });
        expect(screen.getByText(/no sale si escribe antes/)).toBeTruthy();
        expect(within(dialog).getByRole('checkbox', { name: 'No enviarlo si el cliente escribe antes' })).toBeChecked();
        const save = within(dialog).getByRole('button', { name: 'Guardar cambios' });
        expect(save).toBeDisabled(); // nada cambió
        await user.type(within(dialog).getByLabelText('Mensaje'), ' en punto');
        await user.click(save);
        await waitFor(() => expect(patch).toHaveBeenCalledWith(`/api/w/ws_1/inbox/conversations/${c.id}/scheduled/ism_1`, { text: 'Te escribo a las 3 en punto' }));

        expect(editBody(scheduled, scheduled.text, { at: '2026-12-30T16:00', cancel_on_reply: true })).toEqual({ at: '2026-12-30T16:00' });
        expect(editBody(scheduled, '  ', { at: '2026-12-30T16:00' })).toBeNull();
    });
});
