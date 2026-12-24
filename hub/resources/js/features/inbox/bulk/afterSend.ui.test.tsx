import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, useLocation } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { ChatMessages } from '../ChatMessages';
import { Composer } from '../Composer';
import { useChatPrefs } from '../prefs';
import type { ConversationDetail, QuickReply, StepsResult } from '../types';
import { useUnsentStore } from '../unsent';

/* Una respuesta rápida que además hace algo con el chat (0.88.0): se dice antes de enviar, corre solo si el mensaje salió y el resultado
 * queda a la vista, con «Deshacer». Una sin mensaje se hace de una vez. */

const workspace = {
    id: 'ws_1', name: 'Óptica Ver', slug: 'optica', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active',
    role: 'owner', abilities: ['viewWorkspace', 'useInbox', 'manageInbox'], capabilities: { store: false, services: true }, requires_two_factor: false,
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueño' }, workspaces: [], require_two_factor: false } as never;

const delayed: QuickReply = {
    id: 'qr_1', shortcut: 'demora', title: 'Se demora', body: 'Tus lentes llegan mañana.', attachment: null, location: null,
    steps: [{ type: 'labels', add: ['Demorado'], remove: [] }, { type: 'assign', user: 'usr_2' }],
    does: [{ type: 'labels', text: 'etiqueta Demorado', problem: null }, { type: 'assign', text: 'pasa a Laura Restrepo', problem: null }],
};
const logistics: QuickReply = {
    id: 'qr_2', shortcut: 'logistica', title: 'Pasar a Logística', body: '', attachment: null, location: null,
    steps: [{ type: 'assign', team: 'itm_1' }], does: [{ type: 'assign', text: 'pasa a Logística', problem: null }],
};
const stale: QuickReply = {
    id: 'qr_3', shortcut: 'mayorista', title: 'Mayorista', body: 'Te paso con ventas.', attachment: null, location: null,
    steps: [{ type: 'assign', user: 'usr_9' }], does: [{ type: 'assign', text: 'pasa a Carolina', problem: 'Carolina ya no está en el equipo' }],
};
const catalogue: QuickReply = {
    id: 'qr_4', shortcut: 'catalogo', title: 'Catálogo y local', body: '', attachment: { name: 'catalogo.jpg', kind: 'image', size: 10 }, location: { lat: 4.6, lng: -74.1 },
    steps: [{ type: 'labels', add: ['Interesado'], remove: [] }], does: [{ type: 'labels', text: 'etiqueta Interesado', problem: null }],
} as unknown as QuickReply;
const done = (over: Partial<StepsResult> = {}): StepsResult => ({ done: ['etiqueta Demorado', 'pasa a Laura Restrepo'], missing: [], undo: 'tok_1', gone: false, ...over });

let count = 0;
function detail(over: Partial<ConversationDetail> = {}): ConversationDetail {
    count += 1; // Cada prueba en su chat: los borradores y los intentos se guardan por chat.
    return {
        id: `cnv_a${count}`, contact: { id: `ct_${count}`, name: 'Ana Gómez', relationship: null }, channel: 'whatsapp', window_state: 'open', human_agent_until: null, status: 'open', assignee: null, labels: [],
        intent: null, ai_mode: 'off', ai_hold: null, handoff_reason: null, unread_count: 0, last_message_at: null, awaiting_since: null, window_expires_at: new Date(Date.now() + 72_000_000).toISOString(),
        window_open: true, first_response_seconds: null, preview: null, has_more: false, notes: [], events: [], messages: [],
        account: { name: 'WhatsApp', provider: 'meta_cloud', official: true, templates: true, buttons: true, media: true, media_types: ['image', 'audio'], options_as: 'buttons' },
        ...over,
    } as unknown as ConversationDetail;
}

let posted: { path: string; body: Record<string, unknown> }[] = [];
let failSend: ((body: Record<string, unknown>) => Error | null) | null = null;
let steps: StepsResult | undefined;
let online = true;

function Where() {
    return <p>Ruta {useLocation().pathname}</p>;
}

function mount(c = detail()) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    const view = render(
        <QueryClientProvider client={client}>
            <TooltipProvider>
                <MemoryRouter initialEntries={[`/w/ws_1/bandeja/${c.id}`]}>
                    <WorkspaceContext.Provider value={{ workspace, me }}>
                        <ChatMessages c={c} />
                        <Composer c={c} />
                        <Where />
                    </WorkspaceContext.Provider>
                </MemoryRouter>
            </TooltipProvider>
        </QueryClientProvider>,
    );
    return { c, user: userEvent.setup(), ...view };
}

const box = () => screen.getByRole<HTMLTextAreaElement>('textbox', { name: 'Mensaje' });
const sent = () => posted.filter((p) => p.path.endsWith('/messages')).map((p) => p.body);
const to = (end: string) => posted.filter((p) => p.path.endsWith(end));
const toasts = () => useToasts.getState().toasts;
const LINE = 'Al enviar: etiqueta Demorado · pasa a Laura Restrepo';
/** Los segundos que espera un envío por si se deshace (parte D, §8): la preferencia llega con esa parte. */
const waitToSend = (seconds: number) => { useChatPrefs.setState({ undoSeconds: seconds } as never); };
/** Escribe el atajo y lo elige con Enter. */
const use = async (user: ReturnType<typeof userEvent.setup>, shortcut: string) => {
    await user.type(box(), `/${shortcut}`);
    await screen.findByRole('option', { name: new RegExp(`/${shortcut}`) });
    await user.keyboard('{Enter}');
};

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    posted = [];
    failSend = null;
    steps = done();
    online = true;
    waitToSend(0);
    useToasts.setState({ toasts: [] });
    useUnsentStore.setState({ chats: {} });
    window.sessionStorage.clear();
    Element.prototype.scrollIntoView = vi.fn();
    vi.stubGlobal('URL', Object.assign(URL, { createObjectURL: vi.fn(() => 'blob:x'), revokeObjectURL: vi.fn() }));
    vi.spyOn(api, 'get').mockImplementation((path: string) => {
        if (path === '/api/me') return Promise.resolve(me);
        if (path.endsWith('/inbox/quick-replies')) return Promise.resolve({ data: [delayed, logistics, stale, catalogue] });
        if (path.endsWith('/inbox/agents')) return Promise.resolve({ data: [{ id: 'usr_2', name: 'Laura Restrepo', online, status: online ? 'available' : 'lunch', back_at: null, version: 'v1' }] });
        if (path.endsWith('/later')) return Promise.resolve({ reminders: [], scheduled: [], presets: [] });
        return Promise.resolve({ data: [] });
    });
    vi.spyOn(api, 'post').mockImplementation((path: string, body?: unknown) => {
        posted.push({ path, body: body as Record<string, unknown> });
        if (path.endsWith('/attachments')) {
            const f = (body as FormData).get('file') as File;
            return Promise.resolve({ id: `up_${f.name}`, name: f.name, kind: f.type.startsWith('image/') ? 'image' : 'audio', mime: f.type, size: 1 });
        }
        if (path.endsWith('/messages')) {
            const error = failSend?.(body as Record<string, unknown>);
            if (error) return Promise.reject(error);
            return Promise.resolve({ status: 'queued', message_id: 'msg_1', until: null, reason: null, text: null, ...((body as { quick_reply_id?: string }).quick_reply_id && steps ? { steps } : {}) });
        }
        if (path.endsWith('/use')) return Promise.resolve({ data: { text: '', upload: { id: 'up_cat', name: 'catalogo.jpg', kind: 'image', mime: 'image/jpeg', size: 10 }, location: { lat: 4.6, lng: -74.1 }, does: catalogue.does } });
        if (path.endsWith('/run')) return Promise.resolve({ steps });
        if (path.endsWith('/bulk/undo')) return Promise.resolve({ undone: 1, kept: 0 });
        if (path.endsWith('/scheduled')) return Promise.resolve({ data: { id: 'sch_1', at: '2026-12-22T14:00:00Z', local: '2026-12-22T09:00', message: 'Sale mañana a las 9:00 a. m.' } });
        return Promise.resolve({});
    });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('una respuesta que además hace algo con el chat', () => {
    it('dice qué va a pasar, va con el mensaje y el resultado se puede deshacer', async () => {
        const { user } = mount();
        await use(user, 'demora');
        expect(box().value).toBe('Tus lentes llegan mañana.');
        expect(screen.getByText(LINE)).toBeInTheDocument();
        expect(box().getAttribute('aria-describedby')).toContain(screen.getByText(LINE).closest('[id]')?.id ?? 'sin id');

        await user.click(screen.getByRole('button', { name: 'Enviar' }));
        await waitFor(() => expect(sent()).toMatchObject([{ type: 'text', text: 'Tus lentes llegan mañana.', quick_reply_id: 'qr_1' }]));
        await waitFor(() => expect(toasts()).toMatchObject([{ title: 'Listo', description: 'Etiqueta Demorado · pasa a Laura Restrepo', tone: 'success' }]));
        expect(screen.queryByText(LINE)).toBeNull();

        toasts()[0]?.action?.onClick();
        await waitFor(() => expect(to('/bulk/undo')).toMatchObject([{ body: { token: 'tok_1' } }]));
        await waitFor(() => expect(toasts().at(-1)).toMatchObject({ title: 'El chat volvió a como estaba', description: 'El mensaje ya salió.' }));
    });

    it('esperando unos segundos por si se deshace el envío (§8), también va con el mensaje', async () => {
        // Las demás pruebas de la bandeja mandan de una vez. Salga por donde salga lo escrito, la respuesta va con él: si no, los pasos no corren.
        waitToSend(5);
        const { user } = mount();
        await use(user, 'demora');
        await user.click(screen.getByRole('button', { name: 'Enviar' }));
        const bodies = () => posted.map((p) => JSON.stringify({ body: p.body })).filter((body) => body.includes('Tus lentes llegan mañana.'));
        await waitFor(() => expect(bodies()).toHaveLength(1));
        expect(bodies()[0]).toContain('"quick_reply_id":"qr_1"');
    });

    it('con la ✕ el mensaje va sin eso, y borrar lo escrito también lo quita', async () => {
        const { user } = mount();
        await use(user, 'demora');
        await user.click(screen.getByRole('button', { name: 'Esta vez no' }));
        expect(screen.queryByText(LINE)).toBeNull();
        await waitFor(() => expect(box()).toHaveFocus());
        await user.keyboard('{Enter}');
        await waitFor(() => expect(sent()).toHaveLength(1));
        expect(sent()[0]).not.toHaveProperty('quick_reply_id');

        await use(user, 'demora');
        await user.clear(box());
        await user.type(box(), 'Mejor te llamo');
        expect(screen.queryByText(LINE)).toBeNull();
        await user.keyboard('{Enter}');
        await waitFor(() => expect(sent()).toHaveLength(2));
        expect(sent()[1]).not.toHaveProperty('quick_reply_id');
        expect(toasts()).toHaveLength(0);
    });

    it('si el mensaje no sale no se hace nada más, y «Reintentar» y «Editar» lo conservan', async () => {
        const { user } = mount();
        failSend = () => new ApiError(0, 'network', '', {}, null);
        await use(user, 'demora');
        await user.keyboard('{Enter}');
        const log = screen.getByRole('log');
        await waitFor(() => expect(within(log).getByText(/Lo demás se hará cuando salga: etiqueta Demorado · pasa a Laura Restrepo/)).toBeInTheDocument());
        expect(toasts()).toHaveLength(0);

        await user.click(within(log).getByRole('button', { name: 'Editar' }));
        expect(box().value).toBe('Tus lentes llegan mañana.');
        expect(screen.getByText(LINE)).toBeInTheDocument();

        await user.keyboard('{Enter}');
        await waitFor(() => expect(within(log).getByRole('button', { name: 'Reintentar' })).toBeInTheDocument());
        failSend = null;
        await user.click(within(log).getByRole('button', { name: 'Reintentar' }));
        await waitFor(() => expect(sent()).toHaveLength(3));
        expect(sent()[2]).toMatchObject({ quick_reply_id: 'qr_1', client_id: sent()[1]?.client_id });
        await waitFor(() => expect(toasts()).toMatchObject([{ title: 'Listo', description: 'Etiqueta Demorado · pasa a Laura Restrepo' }]));
    });

    it('con varios archivos, va en lo último que sale; si uno falla, espera', async () => {
        const { user } = mount();
        await use(user, 'demora');
        fireEvent.change(document.querySelector('input[type="file"]') as HTMLInputElement, { target: { files: ['uno', 'dos'].map((n) => new File(['x'], `${n}.jpg`, { type: 'image/jpeg' })) } });
        await waitFor(() => expect(screen.getByRole('button', { name: 'Enviar' })).toBeEnabled());
        failSend = (body) => (body.upload_id === 'up_dos.jpg' ? new ApiError(422, 'validation', 'No salió', {}, null) : null);
        await user.click(screen.getByRole('button', { name: 'Enviar' }));
        await waitFor(() => expect(sent()).toHaveLength(2));
        expect(sent()[0]).not.toHaveProperty('quick_reply_id'); // todavía falta el otro
        expect(sent()[1]).toMatchObject({ upload_id: 'up_dos.jpg', quick_reply_id: 'qr_1' });
        await waitFor(() => expect(screen.getByText('No salió')).toBeInTheDocument());
        expect(screen.getByText(LINE)).toBeInTheDocument();

        failSend = null;
        await user.click(screen.getByRole('button', { name: 'Enviar' }));
        await waitFor(() => expect(sent()).toHaveLength(3));
        expect(sent()[2]).toMatchObject({ upload_id: 'up_dos.jpg', quick_reply_id: 'qr_1' });
        await waitFor(() => expect(screen.queryByText(LINE)).toBeNull());
    });

    it('el archivo y la ubicación de la misma respuesta: va con lo último, y si lo quitan mientras tanto no se hace', async () => {
        const { user } = mount();
        await use(user, 'catalogo');
        await waitFor(() => expect(screen.getByText('Al enviar: etiqueta Interesado')).toBeInTheDocument());
        await user.click(screen.getByRole('button', { name: 'Enviar' }));
        await waitFor(() => expect(sent()).toHaveLength(2));
        expect(sent().map((b) => [b.type, b.quick_reply_id])).toEqual([['media', undefined], ['location', 'qr_4']]);

        await use(user, 'catalogo');
        const line = await screen.findByText('Al enviar: etiqueta Interesado');
        failSend = (body) => {
            if (body.type === 'media') screen.getByRole('button', { name: 'Esta vez no' }).click();
            return null;
        };
        await user.click(screen.getByRole('button', { name: 'Enviar' }));
        await waitFor(() => expect(sent()).toHaveLength(4));
        expect(line).not.toBeInTheDocument();
        expect(sent().slice(2).map((b) => [b.type, b.quick_reply_id])).toEqual([['media', undefined], ['location', undefined]]);
    });

    it('quitarla después de un envío que no se supo si llegó no manda el mensaje dos veces', async () => {
        const { user } = mount();
        failSend = () => new ApiError(0, 'network', '', {}, null);
        await use(user, 'demora');
        await user.keyboard('{Enter}');
        await user.click(await within(screen.getByRole('log')).findByRole('button', { name: 'Editar' }));
        await user.click(screen.getByRole('button', { name: 'Esta vez no' }));
        failSend = null;
        await user.click(screen.getByRole('button', { name: 'Enviar' }));
        await waitFor(() => expect(sent()).toHaveLength(2));
        expect(sent()[1]).toMatchObject({ client_id: sent()[0]?.client_id });
        expect(sent()[1]).not.toHaveProperty('quick_reply_id');
    });

    it('sigue ahí al volver al chat, con lo escrito', async () => {
        const { user, c, unmount } = mount();
        await use(user, 'demora');
        unmount();
        mount(c);
        expect(box().value).toBe('Tus lentes llegan mañana.');
        expect(screen.getByText(LINE)).toBeInTheDocument();
    });

    it('dice si la persona no está, y lo que ya no se puede', async () => {
        online = false;
        const { user } = mount();
        await use(user, 'demora');
        expect(await screen.findByText(/Laura Restrepo: Almuerzo/)).toBeInTheDocument();
        await user.clear(box());
        await use(user, 'mayorista');
        expect(screen.getByText('No se hará: Carolina ya no está en el equipo')).toBeInTheDocument();

        steps = done({ done: [], missing: ['Carolina ya no está en el equipo'], undo: null });
        await user.keyboard('{Enter}');
        await waitFor(() => expect(toasts()[0]).toMatchObject({ title: 'El mensaje salió, pero lo demás no se hizo', description: 'Carolina ya no está en el equipo.' }));
        expect(toasts()[0]?.action).toBeUndefined();
    });

    it('programada para más tarde, se dice en el cuadro y va con el mensaje', async () => {
        const { user } = mount();
        await use(user, 'demora');
        await user.click(screen.getByRole('button', { name: 'Enviar más tarde' }));
        const dialog = await screen.findByRole('dialog', { name: 'Enviar más tarde' });
        expect(within(dialog).getByText('Al enviarlo: etiqueta Demorado · pasa a Laura Restrepo')).toBeInTheDocument();
        await user.click(within(dialog).getByRole('button', { name: 'Programar' }));
        await waitFor(() => expect(to('/scheduled')).toMatchObject([{ body: { type: 'text', quick_reply_id: 'qr_1' } }]));
        await waitFor(() => expect(screen.queryByText(LINE)).toBeNull());
    });
});

describe('una respuesta sin mensaje', () => {
    it('se hace de una vez, sin mandar nada, y deja lo demás que estaba escrito', async () => {
        const { user, c } = mount();
        steps = done({ done: ['pasa a Logística'] });
        await user.type(box(), 'Hola Ana, ');
        await use(user, 'logistica');
        await waitFor(() => expect(to('/run')).toHaveLength(1));
        expect(to('/run')[0]?.path).toBe(`/api/w/ws_1/inbox/conversations/${c.id}/quick-replies/qr_2/run`);
        expect(to('/run')[0]?.body.client_id).toMatch(/^[0-9a-f-]{36}$/);
        expect(sent()).toHaveLength(0);
        expect(box().value.trim()).toBe('Hola Ana,');
        await waitFor(() => expect(toasts()).toMatchObject([{ title: 'Listo', description: 'Pasa a Logística' }]));
        expect(screen.getByText(`Ruta /w/ws_1/bandeja/${c.id}`)).toBeInTheDocument();

        toasts()[0]?.action?.onClick();
        await waitFor(() => expect(toasts().at(-1)).toMatchObject({ title: 'El chat volvió a como estaba', description: undefined }));
    });

    it('si el chat ya no le aparece, vuelve a la lista y lo dice', async () => {
        const { user } = mount();
        steps = done({ done: ['pasa a Logística'], gone: true });
        await use(user, 'logistica');
        await waitFor(() => expect(screen.getByText('Ruta /w/ws_1/bandeja')).toBeInTheDocument());
        expect(toasts()[0]).toMatchObject({ title: 'Listo', description: 'Pasa a Logística. El chat ya no está en tu lista.' });
    });

    it('también sirve con la ventana de WhatsApp cerrada, donde no se puede escribir', async () => {
        const { user } = mount(detail({ window_state: 'closed', window_open: false }));
        await user.click(await screen.findByRole('button', { name: 'Respuestas rápidas' }));
        // Las que llevan mensaje no: no saldría. Y dice por qué salen esas.
        expect(screen.getByText('Estas no le escriben al cliente: sirven aunque pasaron las 24 horas')).toBeInTheDocument();
        expect(screen.getAllByRole('menuitem').map((m) => m.textContent)).toEqual([expect.stringContaining('/logistica'), expect.any(String)]);
        await user.click(screen.getByRole('menuitem', { name: /logistica/ }));
        await waitFor(() => expect(to('/run')).toHaveLength(1));
    });
});
