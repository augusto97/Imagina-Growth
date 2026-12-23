import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { type ReactNode, useState } from 'react';
import { MemoryRouter, useLocation } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { ChatMessages } from './ChatMessages';
import { Composer } from './Composer';
import type { ShipmentFacts } from './shipment';
import { ShipmentRow } from './ShipmentRow';
import type { AiSuggestion, ConversationDetail } from './types';
import { useUnsentStore } from './unsent';

/* Lo que no sale no se pierde (0.84.0): el texto se queda en su chat con el motivo y qué hacer, aunque ya se haya abierto
 * otro, y lo que llega a la caja de escribir nunca pisa lo que ya estaba escrito. */

const workspace = {
    id: 'ws_1', name: 'Negocio de prueba', slug: 'prueba', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active',
    role: 'owner', abilities: ['viewWorkspace', 'useInbox', 'manageInbox'], capabilities: { store: true, services: true }, requires_two_factor: false,
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueño' }, workspaces: [], require_two_factor: false } as never;

const network = () => new ApiError(0, 'network', '', {}, null);

let count = 0;
function detail(name: string, over: Partial<ConversationDetail> = {}): ConversationDetail {
    count += 1; // Cada prueba en su chat: los borradores y los intentos se guardan por chat.
    return {
        id: `cnv_s${count}`, contact: { id: `ct_${count}`, name, relationship: null }, channel: 'whatsapp', window_state: 'open', human_agent_until: null, status: 'open', assignee: null, labels: [],
        intent: null, ai_mode: 'off', ai_hold: null, handoff_reason: null, unread_count: 0, last_message_at: null, awaiting_since: null, window_expires_at: new Date(Date.now() + 72_000_000).toISOString(),
        window_open: true, first_response_seconds: null, preview: null, has_more: false, notes: [], events: [], messages: [],
        account: { name: 'WhatsApp', provider: 'meta_cloud', official: true, templates: true, buttons: true, media: true, media_types: ['image'], options_as: 'buttons' },
        ...over,
    } as unknown as ConversationDetail;
}

let posted: Record<string, unknown>[] = [];
let fail: (() => Error | null) | null = null;
/** El envío espera a que la prueba lo deje terminar. */
let hold: Promise<void> | null = null;

function Where() {
    return <p>Ruta {useLocation().pathname}</p>;
}

/** Un chat con su historia y su caja, y otro al que se puede pasar. */
function Host({ first, second }: { first: ConversationDetail; second?: ConversationDetail }) {
    const [at, setAt] = useState(first);
    return (
        <>
            {second ? (
                <button type="button" onClick={() => setAt((now) => (now === first ? second : first))}>
                    Cambiar de chat
                </button>
            ) : null}
            <div key={at.id}>
                <ChatMessages c={at} />
                <Composer c={at} />
            </div>
        </>
    );
}

function mount(node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return render(
        <QueryClientProvider client={client}>
            <TooltipProvider>
                <MemoryRouter>
                    <WorkspaceContext.Provider value={{ workspace, me }}>
                        {node}
                        <Where />
                    </WorkspaceContext.Provider>
                </MemoryRouter>
            </TooltipProvider>
        </QueryClientProvider>,
    );
}

const box = () => screen.getByRole<HTMLTextAreaElement>('textbox', { name: 'Mensaje' });
const log = () => screen.getByRole('log');
const press = (user: ReturnType<typeof userEvent.setup>, name: string) => user.click(screen.getByRole('button', { name }));
const toasts = () => useToasts.getState().toasts;
/** Deja terminar el envío y que la pantalla se ponga al día. */
const settle = (finish: () => void) =>
    act(() => {
        finish();
        return Promise.resolve();
    });

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    posted = [];
    fail = null;
    hold = null;
    useToasts.setState({ toasts: [] });
    useUnsentStore.setState({ chats: {} });
    Element.prototype.scrollIntoView = vi.fn();
    vi.spyOn(api, 'get').mockImplementation((path: string) =>
        Promise.resolve(path === '/api/me' ? me : path.endsWith('/later') ? { reminders: [], scheduled: [], presets: [] } : { data: [] }),
    );
    vi.spyOn(api, 'post').mockImplementation(async (path: string, body?: unknown) => {
        if (path.endsWith('/suggest')) return { suggestion: 'Hola, ¿en qué te ayudo?' };
        if (!path.endsWith('/messages')) return {};
        posted.push(body as Record<string, unknown>);
        if (hold) await hold;
        const error = fail?.();
        if (error) throw error;
        return { status: 'queued', message_id: 'msg_1', until: null, reason: null, text: null };
    });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('un texto que no salió', () => {
    it('se queda en el chat con su motivo y «Reintentar» lo manda sin repetirlo', async () => {
        const user = userEvent.setup();
        mount(<Host first={detail('Laura Gómez')} />);
        fail = network;
        await user.type(box(), 'Ya sale tu pedido');
        await press(user, 'Enviar');

        await waitFor(() => expect(within(log()).getByText(/No salió: Se cortó la conexión/)).toBeTruthy());
        expect(within(log()).getByText('Ya sale tu pedido')).toBeTruthy();
        expect(box().value).toBe('');
        // El motivo ya está en el chat: no hace falta además un aviso.
        expect(toasts()).toEqual([]);

        // Mientras sale otra vez, la burbuja sigue ahí y no se puede tocar dos veces.
        let finish = () => {};
        hold = new Promise<void>((resolve) => (finish = resolve));
        fail = null;
        await press(user, 'Reintentar');
        expect(within(log()).getByText('Ya sale tu pedido')).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'Reintentar' })).toBeNull();
        await settle(finish);
        await waitFor(() => expect(within(log()).queryByText('Ya sale tu pedido')).toBeNull());
        // Sin respuesta del servidor, el mismo identificador: el hub no lo manda dos veces.
        expect(posted.map((b) => b.client_id)).toEqual([posted[0]?.client_id, posted[0]?.client_id]);
    });

    it('si el hub lo rechaza dice por qué, y el reintento es un mensaje nuevo', async () => {
        const user = userEvent.setup();
        mount(<Host first={detail('Laura Gómez')} />);
        fail = () => new ApiError(422, 'denied', 'Esta persona pidió no recibir mensajes.', {}, null);
        await user.type(box(), 'Hola');
        await press(user, 'Enviar');
        await waitFor(() => expect(within(log()).getByText('No salió: Esta persona pidió no recibir mensajes.')).toBeTruthy());
        await press(user, 'Reintentar');
        await waitFor(() => expect(posted).toHaveLength(2));
        expect(posted[1]?.client_id).not.toBe(posted[0]?.client_id);
        // Sigue sin salir: vuelve a quedar en el chat, una sola vez.
        await waitFor(() => expect(screen.getAllByRole('button', { name: 'Reintentar' })).toHaveLength(1));
        expect(within(log()).getAllByText('Hola')).toHaveLength(1);
    });

    it('«Editar» lo devuelve a la caja sin pisar lo escrito, y «Quitar» lo borra', async () => {
        const user = userEvent.setup();
        mount(<Host first={detail('Laura Gómez')} />);
        fail = () => new ApiError(500, 'server', '', {}, null);
        await user.type(box(), 'Te confirmo el valor');
        await press(user, 'Enviar');
        await waitFor(() => expect(within(log()).getByText(/No salió: Tuvimos una falla/)).toBeTruthy());

        await user.type(box(), 'Buenas tardes');
        await press(user, 'Editar');
        expect(box().value).toBe('Buenas tardes\nTe confirmo el valor');
        expect(within(log()).queryByText('Te confirmo el valor')).toBeNull();

        await press(user, 'Enviar');
        await waitFor(() => expect(screen.getByRole('button', { name: 'Quitar' })).toBeTruthy());
        await press(user, 'Quitar');
        expect(within(log()).queryByText(/Te confirmo el valor/)).toBeNull();
        expect(posted).toHaveLength(2);
    });

    it('con una nota a medias, «Editar» no la mezcla con la respuesta', async () => {
        const user = userEvent.setup();
        mount(<Host first={detail('Laura Gómez')} />);
        fail = network;
        await user.type(box(), 'Hola');
        await press(user, 'Enviar');
        await waitFor(() => expect(screen.getByRole('button', { name: 'Editar' })).toBeTruthy());

        await user.click(screen.getByRole('tab', { name: 'Nota interna' }));
        await user.type(screen.getByRole('textbox', { name: 'Agregar nota' }), 'Pide descuento');
        await press(user, 'Editar');
        expect(screen.getByRole<HTMLTextAreaElement>('textbox', { name: 'Agregar nota' }).value).toBe('Pide descuento');
        expect(toasts().at(-1)?.title).toBe('Primero guarda o borra la nota que estás escribiendo');
        expect(within(log()).getByText('Hola')).toBeTruthy();
    });

    it('si ya se abrió otro chat, un aviso dice a quién no le llegó; al volver sigue ahí', async () => {
        const user = userEvent.setup();
        const laura = detail('Laura Gómez');
        mount(<Host first={laura} second={detail('Pedro Ruiz')} />);
        let finish = () => {};
        hold = new Promise<void>((resolve) => (finish = resolve));
        fail = network;
        await user.type(box(), 'Mañana a las 9');
        await press(user, 'Enviar');
        await press(user, 'Cambiar de chat');
        await settle(finish);

        await waitFor(() => expect(toasts()).toHaveLength(1));
        expect(toasts()[0]).toMatchObject({ title: 'No salió tu mensaje para Laura Gómez', tone: 'error', action: { label: 'Abrir chat' } });
        expect(within(log()).queryByText('Mañana a las 9')).toBeNull();
        act(() => toasts()[0]?.action?.onClick());
        expect(screen.getByText(`Ruta /w/ws_1/bandeja/${laura.id}`)).toBeTruthy();

        await press(user, 'Cambiar de chat');
        expect(within(log()).getByText('Mañana a las 9')).toBeTruthy();
        expect(screen.getByRole('button', { name: 'Reintentar' })).toBeTruthy();
    });

    it('con el chat cerrado para escribir se puede reintentar o quitar, no editar', () => {
        const c = detail('Laura Gómez', { window_open: false, window_state: 'closed' });
        useUnsentStore.setState({ chats: { [c.id]: [{ clientId: 'x', body: { type: 'text', text: 'Hola' }, keepAi: false, quote: null, reason: 'Motivo', at: new Date().toISOString() }] } });
        mount(<Host first={c} />);
        expect(screen.getByRole('button', { name: 'Reintentar' })).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'Editar' })).toBeNull();
    });
});

describe('lo que llega a la caja de escribir', () => {
    const shipment: ShipmentFacts = {
        status: 'in_transit', status_label: 'En camino', carrier: 'Servientrega', tracking_number: '123', tracking_page: 'https://growth.test/e/1', carrier_url: null, detail: null, updated_at: null, delivered_at: null,
    };

    it('los datos de un envío se suman a lo escrito', async () => {
        const user = userEvent.setup();
        const c = detail('Laura Gómez');
        mount(
            <>
                <ShipmentRow conversationId={c.id} shipment={shipment} />
                <Host first={c} />
            </>,
        );
        await user.type(box(), 'Hola, Laura');
        await press(user, 'Poner en el mensaje');
        expect(box().value).toBe('Hola, Laura\nEstado de tu envío: En camino (Servientrega · 123). Síguelo aquí: https://growth.test/e/1');
    });

    it('con una nota a medias no la convierte en respuesta y dice por qué', async () => {
        const user = userEvent.setup();
        const c = detail('Laura Gómez');
        mount(
            <>
                <ShipmentRow conversationId={c.id} shipment={shipment} />
                <Host first={c} />
            </>,
        );
        await user.click(screen.getByRole('tab', { name: 'Nota interna' }));
        await user.type(screen.getByRole('textbox', { name: 'Agregar nota' }), 'Llamar mañana');
        await press(user, 'Poner en el mensaje');
        expect(screen.getByRole<HTMLTextAreaElement>('textbox', { name: 'Agregar nota' }).value).toBe('Llamar mañana');
        expect(toasts().at(-1)?.title).toMatch(/guarda la nota que estás escribiendo/);
    });

    it('una sugerencia encima de lo escrito se puede deshacer', async () => {
        const user = userEvent.setup();
        mount(<Host first={detail('Laura Gómez')} />);
        await user.type(box(), 'Lo que llevaba');
        await press(user, 'Sugerir con IA');
        await waitFor(() => expect(box().value).toBe('Hola, ¿en qué te ayudo?'));
        const undo = toasts().at(-1);
        expect(undo?.title).toBe('La sugerencia reemplazó lo que tenías escrito');
        act(() => undo?.action?.onClick());
        expect(box().value).toBe('Lo que llevaba');
    });

    it('una sugerencia de la IA que no sale también se queda en el chat', async () => {
        const user = userEvent.setup();
        const suggestion = { id: 'sug_1', text: 'Tenemos envío a todo el país', flagged: false } as unknown as AiSuggestion;
        mount(<Host first={detail('Laura Gómez', { ai_suggestion: suggestion })} />);
        fail = network;
        await user.click(within(screen.getByText('Sugerencia de la IA').closest('div') as HTMLElement).getByRole('button', { name: 'Enviar' }));
        await waitFor(() => expect(screen.getByRole('button', { name: 'Reintentar' })).toBeTruthy());
        expect(within(log()).getByText('Tenemos envío a todo el país')).toBeTruthy();
        expect(screen.queryByText('Sugerencia de la IA')).toBeNull();
    });
});

describe('la caja en el celular', () => {
    it('lo menos usado va en «Más», con su nombre', async () => {
        const user = userEvent.setup();
        mount(<Host first={detail('Laura Gómez')} />);
        await press(user, 'Más para enviar');
        expect(screen.getAllByRole('menuitem').map((i) => i.textContent)).toEqual(['Plantilla', 'Producto', 'Cupón', 'Enviar más tarde']);
        // Sin nada escrito no hay qué programar.
        expect(screen.getByRole('menuitem', { name: 'Enviar más tarde' }).getAttribute('aria-disabled')).toBe('true');
    });

    it('Escape sale de la caja', async () => {
        const user = userEvent.setup();
        mount(<Host first={detail('Laura Gómez')} />);
        await user.click(box());
        expect(document.activeElement).toBe(box());
        await user.keyboard('{Escape}');
        expect(document.activeElement).not.toBe(box());
    });
});
