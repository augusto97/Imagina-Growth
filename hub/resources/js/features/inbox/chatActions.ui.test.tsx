import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter, useLocation } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { useCommandContext } from '@/components/layout/commandContext';
import { TooltipProvider } from '@/components/ui/tooltip';
import type { BookingHold } from '@/features/agenda/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { useUi } from '@/stores/ui';
import type { ConversationListQuery } from './api';
import { ChatPane } from './ChatPane';
import { ChatPremiumBridge } from './ChatPremium';
import { Composer } from './Composer';
import { ConversationListPane, DEFAULT_FILTERS } from './ConversationListPane';
import { HoldCard } from './HoldCard';
import { TaskBar } from './TaskBar';
import type { ChatActions, ChatTask, ConversationDetail, ConversationSummary, QuickReply } from './types';

/* Las acciones del chat (0.79.0, acciones-chat-citas-pago.md §4 y §16): el menú, `/`, los diálogos, la barra, la hora
 * apartada, la lista y ⌘K, con las respuestas del hub simuladas según sus tipos. */

const workspace = {
    id: 'ws_1',
    name: 'Imagina La Web',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    role: 'owner',
    abilities: ['viewWorkspace', 'useInbox', 'manageInbox', 'useLeads'],
    capabilities: { store: false, services: true },
    connections: { payments: true },
    business_type: 'services',
} as unknown as Workspace;

const me = { user: { id: 'usr_1', name: 'Laura' }, workspaces: [], require_two_factor: false } as never;

let chat = 0;
function detail(patch: Partial<ConversationDetail> = {}): ConversationDetail {
    chat += 1; // Cada prueba en su chat: los borradores se guardan por chat.
    return {
        id: `cnv_a${chat}`,
        contact: { id: 'cnt_1', name: 'Carlos Pérez', relationship: null },
        channel: 'whatsapp',
        window_state: 'open',
        human_agent_until: null,
        status: 'open',
        assignee: null,
        labels: [],
        intent: null,
        ai_mode: 'off',
        ai_hold: null,
        handoff_reason: null,
        unread_count: 0,
        last_message_at: new Date().toISOString(),
        awaiting_since: null,
        window_expires_at: new Date(Date.now() + 20 * 3_600_000).toISOString(),
        window_open: true,
        first_response_seconds: null,
        preview: null,
        account: { name: 'WhatsApp', status: 'active', official: true, media_types: [], forms: true },
        messages: [],
        has_more: false,
        notes: [],
        ...patch,
    } as unknown as ConversationDetail;
}

const free = { allowed: true, reason: null, payment: 'free', amount: null, currency: null, hold_minutes: 30, because: 'Plan de soporte' } as const;
const service = (id: string, name: string, decision: object, preview: string | null) => ({ service: { id, name, duration_min: 60, location: 'online', color: null }, decision, preview });

function chatActions(patch: Partial<ChatActions> = {}): ChatActions {
    return {
        actions: [
            { key: 'booking', available: true, reason: null },
            { key: 'questions', available: true, reason: null },
            { key: 'charge', available: true, reason: null },
            { key: 'access_link', available: true, reason: null },
            { key: 'form', available: false, reason: 'unsupported' },
        ],
        ai: true,
        services: [
            service('bs_plan', 'Soporte de tu plan', free, 'Hola Carlos. Estos son los horarios de tu plan:'),
            service('bs_horas', 'Soporte por horas', { ...free, payment: 'before', amount: '80000.00', currency: 'COP', because: null }, 'Soporte por horas cuesta $80.000 y se paga antes.'),
            service('bs_web', 'Asesoría para tu página web', { ...free, allowed: false, reason: 'max_reached', payment: 'none', because: null }, null),
        ],
        pick_preview: 'Hola Carlos. ¿Qué quieres agendar?',
        question_sets: [
            {
                id: 'qs_1',
                name: 'Datos para soporte',
                shortcut: 'datos-soporte',
                intro: 'Te hago unas preguntas.',
                outro: null,
                active: true,
                questions: [
                    { id: 'q1', text: '¿Cuál es tu sitio web?', type: 'text', options: [], optional: false, field: 'sitio' },
                    { id: 'q2', text: '¿Qué necesitas?', type: 'text', options: [], optional: false, field: null },
                    { id: 'q3', text: '¿Desde cuándo pasa?', type: 'text', options: [], optional: true, field: null },
                ],
                known: { q1: 'mitienda.com' },
                preview: 'Te hago unas preguntas.\n\n¿Qué necesitas?',
            },
        ],
        ...patch,
    } as ChatActions;
}

const task = (patch: Partial<ChatTask> = {}): ChatTask => ({
    id: 'ctk_1',
    kind: 'booking',
    status: 'running',
    end_reason: null,
    name: 'Soporte de tu plan',
    offered: 9,
    question: null,
    questions: null,
    after: 'team',
    started_by: 'Laura',
    started_at: '2027-01-05T15:12:00Z',
    expires_at: '2027-01-05T17:12:00Z',
    ...patch,
});

const hold = (patch: Partial<BookingHold> = {}): BookingHold =>
    ({
        id: 'hd_1',
        status: 'held',
        channel: 'chat',
        starts_at: '2027-01-07T20:00:00Z',
        ends_at: '2027-01-07T21:00:00Z',
        service: { id: 'bs_horas', name: 'Soporte por horas', location: 'online', color: null },
        staff_id: null,
        contact: null,
        price: '80000.00',
        currency: 'COP',
        pay_until: new Date(Date.now() + 60_000).toISOString(),
        processing: false,
        payment_url: 'https://pagos.test/1',
        conversation_id: 'cnv_1',
        ...patch,
    });

let actions: ChatActions | (() => Promise<ChatActions>) = chatActions();
let replies: QuickReply[] = [];
let posted: { path: string; body: unknown }[] = [];
let answer: (path: string) => unknown = () => ({});

function mount(node: ReactNode, ws = workspace) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    client.setQueryData(['me'], me);
    return render(
        <QueryClientProvider client={client}>
            <TooltipProvider>
                <MemoryRouter>
                    <WorkspaceContext.Provider value={{ workspace: ws, me }}>{node}</WorkspaceContext.Provider>
                </MemoryRouter>
            </TooltipProvider>
        </QueryClientProvider>,
    );
}

const box = () => screen.getByRole('textbox', { name: /mensaje|Escribe/i });
const options = () => screen.getAllByRole('option').map((o) => o.textContent);
const picked = () => screen.getAllByRole('option').find((o) => o.getAttribute('aria-selected') === 'true')?.textContent ?? null;
const toasts = () => useToasts.getState().toasts.map((x) => x.title);
const body = (end: string) => posted.find((p) => p.path.endsWith(end))?.body;

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    actions = chatActions();
    posted = [];
    answer = () => ({});
    replies = [
        { id: 'qr_1', shortcut: 'agenda', title: 'Cómo agendar', body: 'Agenda en nuestra página' },
        { id: 'qr_2', shortcut: 'hola', title: 'Saludo', body: 'Hola, ¿cómo te ayudo?' },
    ] as QuickReply[];
    useToasts.setState({ toasts: [] });
    useUi.setState({ commandOpen: false });
    Element.prototype.scrollIntoView = vi.fn();
    vi.spyOn(api, 'get').mockImplementation((path: string) => {
        if (path === '/api/me') return Promise.resolve(me);
        if (path.endsWith('/actions')) return typeof actions === 'function' ? actions() : Promise.resolve(actions);
        if (path.endsWith('/inbox/quick-replies')) return Promise.resolve({ data: replies });
        if (path.endsWith('/later')) return Promise.resolve({ reminders: [], scheduled: [], presets: [] });
        return Promise.resolve({});
    });
    vi.spyOn(api, 'post').mockImplementation((path: string, sent?: unknown) => {
        posted.push({ path, body: sent });
        const result = answer(path);
        return result instanceof Error ? Promise.reject(result) : Promise.resolve(result);
    });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('«/» en el editor', () => {
    it('al principio muestra los dos grupos; en medio de una frase, solo respuestas rápidas', async () => {
        const user = userEvent.setup();
        mount(<Composer c={detail()} />);
        await user.type(box(), '/');
        await waitFor(() => expect(options()).toHaveLength(7));
        const groups = within(screen.getByRole('listbox', { name: 'Acciones y respuestas rápidas' })).getAllByRole('group');
        expect(groups.map((g) => within(g).getAllByRole('option').length)).toEqual([5, 2]);
        expect(screen.getByRole('group', { name: 'Acciones' })).toBe(groups[0]);
        expect(screen.getByRole('group', { name: 'Respuestas rápidas' })).toBe(groups[1]);

        await user.clear(box());
        await user.type(box(), 'Te cuento: /');
        await waitFor(() => expect(options()).toHaveLength(2));
        expect(screen.getByRole('listbox', { name: 'Respuestas rápidas' })).toBeTruthy();
        expect(screen.queryByText('Agendar una cita')).toBeNull();
    });

    it('el atajo exacto del negocio gana: Enter pone su texto, como siempre', async () => {
        const user = userEvent.setup();
        mount(<Composer c={detail()} />);
        await user.type(box(), '/agenda');
        await waitFor(() => expect(options().length).toBeGreaterThan(1));
        expect(picked()).toContain('Cómo agendar');
        await user.keyboard('{Enter}');
        await waitFor(() => expect(box()).toHaveProperty('value', 'Agenda en nuestra página'));
        expect(posted).toEqual([]);
    });

    it('todo con el teclado: las flechas saltan lo que está en gris, Enter abre la acción y Escape cierra la lista', async () => {
        const user = userEvent.setup();
        actions = chatActions({ actions: chatActions().actions.map((a) => (a.key === 'questions' ? { ...a, available: false, reason: 'running', by: 'Mario' } : a)) });
        mount(<Composer c={detail()} />);
        await user.type(box(), '/');
        await waitFor(() => expect(screen.getByText('Ya hay una acción en curso en este chat. La inició Mario.')).toBeTruthy());
        expect(picked()).toContain('Agendar una cita');
        await user.keyboard('{ArrowDown}');
        expect(picked()).toContain('Cobrar');
        await user.keyboard('{ArrowUp}{ArrowUp}');
        expect(picked()).toContain('Saludo');
        // El lector de pantalla sigue la opción aunque el foco siga en el editor.
        expect(box().getAttribute('aria-activedescendant')).toBe(screen.getAllByRole('option').at(-1)?.id);
        await user.keyboard('{Escape}');
        expect(screen.queryByRole('listbox')).toBeNull();
        expect(box()).toHaveProperty('value', '/');

        // Si lo borran y vuelven a escribir «/», la lista se abre otra vez.
        await user.clear(box());
        await user.type(box(), '/');
        expect(await screen.findByRole('listbox')).toBeTruthy();

        await user.type(box(), 'agendar{Enter}');
        expect(await screen.findByRole('dialog', { name: 'Agendar una cita' })).toBeTruthy();
        expect(document.querySelector('textarea')).toHaveProperty('value', '');
        expect(posted).toEqual([]);
    });

    it('el atajo de un juego de preguntas lo abre ya elegido', async () => {
        const user = userEvent.setup();
        const [first] = chatActions().question_sets;
        actions = chatActions({ question_sets: [{ ...(first as NonNullable<typeof first>), id: 'qs_0', name: 'Datos para cotizar', shortcut: 'datos-cotizar' }, ...chatActions().question_sets] });
        mount(<Composer c={detail()} />);
        await user.type(box(), '/datos-soporte');
        await waitFor(() => expect(options()).toHaveLength(1));
        await user.keyboard('{Tab}');
        const dialog = await screen.findByRole('dialog', { name: 'Pedir datos' });
        await waitFor(() => expect(within(dialog).getByRole('combobox', { name: '¿Qué le vas a preguntar?' })).toHaveProperty('value', 'qs_1'));
    });

    it('mientras llegan los atajos del equipo, Enter no le manda «/datos-soporte» al cliente', async () => {
        const user = userEvent.setup();
        let arrive: (value: ChatActions) => void = () => undefined;
        actions = () => new Promise<ChatActions>((resolve) => (arrive = resolve));
        mount(<Composer c={detail()} />);
        await user.type(box(), '/datos-soporte{Enter}');
        expect(posted).toEqual([]);
        expect(box()).toHaveProperty('value', '/datos-soporte');
        arrive(chatActions());
        await waitFor(() => expect(options()).toHaveLength(1));
    });

    it('`/cotizar` y el menú abren la cotización de este chat, sin un diálogo en medio (0.92.0)', async () => {
        const user = userEvent.setup();
        actions = chatActions({ actions: [...chatActions().actions, { key: 'quote', available: true, reason: null }] });
        const c = detail();
        const Where = () => <output data-testid="where">{useLocation().search}</output>;
        const view = mount(
            <>
                <Composer c={c} />
                <Where />
            </>,
        );
        await user.type(box(), '/cotizar{Enter}');
        await waitFor(() => expect(screen.getByTestId('where').textContent).toBe(`?cotizar=${c.id}`));
        expect(box()).toHaveProperty('value', '');
        expect(screen.queryByRole('dialog')).toBeNull();
        view.unmount();

        mount(
            <>
                <Composer c={c} />
                <Where />
            </>,
        );
        await user.click(screen.getByRole('button', { name: 'Acciones' }));
        await user.click(await screen.findByRole('menuitem', { name: /Cotizar/ }));
        expect(screen.getByTestId('where').textContent).toBe(`?cotizar=${c.id}`);
    });

    it('«/caso» abre «Abrir un caso» sobre el chat: nada le llega al cliente hasta confirmarlo (0.91.0)', async () => {
        const user = userEvent.setup();
        actions = chatActions({ actions: [...chatActions().actions, { key: 'case', available: true, reason: null }] });
        mount(<Composer c={detail()} />);
        await user.type(box(), '/caso{Enter}');
        expect(await screen.findByRole('dialog', { name: 'Abrir un caso' })).toBeTruthy();
        expect(document.querySelector('textarea')).toHaveProperty('value', '');
        expect(posted).toEqual([]);
    });

    it('una nota interna no abre acciones', async () => {
        const user = userEvent.setup();
        mount(<Composer c={detail()} />);
        await user.click(screen.getByRole('tab', { name: 'Nota interna' }));
        await user.type(screen.getByRole('textbox'), '/');
        expect(screen.queryByRole('listbox')).toBeNull();
        expect(screen.queryByRole('button', { name: 'Acciones' })).toBeNull();
    });
});

describe('el botón «Acciones»', () => {
    it('va primero, dice qué hace cada una y deja en gris, con el porqué, lo que no se puede', async () => {
        const user = userEvent.setup();
        actions = chatActions({
            actions: [
                { key: 'booking', available: false, reason: 'no_services' },
                { key: 'questions', available: true, reason: null },
                { key: 'charge', available: false, reason: 'no_payments' },
                { key: 'access_link', available: false, reason: 'plan' },
            ],
        });
        mount(<Composer c={detail()} />);
        const button = screen.getByRole('button', { name: 'Acciones' });
        expect(button.compareDocumentPosition(screen.getByRole('button', { name: i18n.t('inbox.composer.emoji') })) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
        await user.click(button);
        await screen.findByText('Crea un servicio en la Agenda para usar esta acción.');
        expect(screen.getByText('Conecta Mercado Pago o Wompi en Conexiones → Cobros.')).toBeTruthy();
        expect(screen.getByText('Tu plan no incluye la agenda.')).toBeTruthy();
        const blocked = screen.getByRole('menuitem', { name: /Agendar una cita/ });
        expect(blocked.getAttribute('aria-disabled')).toBe('true');
        // El teclado también llega a lo que está en gris, para leer el porqué; elegirlo no hace nada.
        await user.keyboard('{ArrowDown}');
        expect(document.activeElement).toBe(blocked);
        await user.keyboard('{Enter}');
        expect(screen.queryByRole('dialog')).toBeNull();
        await user.click(screen.getByRole('menuitem', { name: /Pedir datos/ }));
        expect(await screen.findByRole('dialog', { name: 'Pedir datos' })).toBeTruthy();
    });

    it('sin una pasarela, quien administra va directo a conectarla, con el mouse o con `/` (0.84.0)', async () => {
        const user = userEvent.setup();
        actions = chatActions({ actions: [{ key: 'charge', available: false, reason: 'no_payments' }] });
        const Where = () => <p data-testid="donde">{useLocation().pathname + useLocation().search}</p>;
        const admin = { ...workspace, abilities: [...workspace.abilities, 'manageWorkspace' as const] };
        const chat = (
            <>
                <Composer c={detail()} />
                <Where />
            </>
        );
        mount(chat, admin);
        await user.click(screen.getByRole('button', { name: 'Acciones' }));
        const item = await screen.findByRole('menuitem', { name: /Cobrar.*Conectar cobros/ });
        expect(item.getAttribute('aria-disabled')).toBeNull();
        await user.click(item);
        expect(screen.getByTestId('donde').textContent).toBe('/w/ws_1/conexiones?tarjeta=cobros');
        cleanup();
        mount(chat, admin);
        await user.type(box(), '/cobrar');
        await screen.findByRole('option', { name: /Conectar cobros/, selected: true });
        await user.keyboard('{Enter}');
        expect(screen.getByTestId('donde').textContent).toBe('/w/ws_1/conexiones?tarjeta=cobros');
        cleanup();
        // Quien no puede conectarla lee qué falta y no se le ofrece nada que no puede hacer.
        mount(chat);
        await user.clear(box());
        await user.click(screen.getByRole('button', { name: 'Acciones' }));
        await screen.findByText('Conecta Mercado Pago o Wompi en Conexiones → Cobros.');
        expect(screen.queryByText('Conectar cobros')).toBeNull();
    });

    it('«Vender un paquete» deja elegir los que se venden por el chat y lo manda por este', async () => {
        const user = userEvent.setup();
        actions = chatActions({ actions: [{ key: 'charge', available: true, reason: null }, { key: 'package', available: true, reason: null }] });
        const pack = (id: string, name: string, patch: object = {}) => ({ id, name, services: [], sessions: 10, price: '450000.00', currency: 'COP', per_session: '45000.00', savings: null, state: 'on_sale', issue: null, on_page: true, on_chat: true, ...patch });
        const list = [pack('pkg_a', 'Solo en la página', { on_chat: false }), pack('pkg_b', '10 clases de yoga'), pack('pkg_c', 'En pausa', { state: 'paused' })];
        const get = vi.mocked(api.get).getMockImplementation();
        vi.mocked(api.get).mockImplementation((path: string, ...rest) => (path.endsWith('/bookings/packages') ? Promise.resolve({ data: list, currency: 'COP', can_manage: false }) : (get?.(path, ...rest) ?? Promise.resolve({}))));
        const c = detail();
        mount(<Composer c={c} />);
        await user.click(screen.getByRole('button', { name: 'Acciones' }));
        await user.click(await screen.findByRole('menuitem', { name: /Vender un paquete/ }));
        const dialog = await screen.findByRole('dialog', { name: 'Vender un paquete' });
        expect((await within(dialog).findAllByRole('option')).map((o) => o.textContent)).toEqual(['10 clases de yoga']);
        expect(within(dialog).getByText(/450\.000/)).toBeTruthy();
        await user.click(within(dialog).getByRole('button', { name: 'Mandar por el chat' }));
        await waitFor(() => expect(toasts()).toContain('Listo: le mandamos el enlace por el chat.'));
        expect(posted.find((p) => p.path.endsWith('/bookings/packages/pkg_b/sell'))?.body).toMatchObject({ contact: 'cnt_1', send: true, conversation: c.id, client_id: expect.any(String) as string });
    });

    it('cada motivo tiene su texto', () => {
        for (const reason of ['window_closed', 'human_agent', 'plan', 'no_services', 'no_payments', 'channel_down', 'other_assistant', 'running', 'runningBy', 'unsupported']) {
            expect(i18n.exists(`chatActions.reasons.${reason}`), reason).toBe(true);
        }
    });

    it('con la ventana cerrada también está, y dice que primero va una plantilla', async () => {
        const user = userEvent.setup();
        actions = chatActions({ actions: chatActions().actions.map((a) => (a.key === 'booking' ? { ...a, available: false, reason: 'window_closed' } : a)) });
        mount(<Composer c={detail({ window_state: 'closed', window_expires_at: null })} />);
        await user.click(screen.getByRole('button', { name: 'Acciones' }));
        expect(await screen.findByText(/Envía una plantilla y, cuando responda, inicia la acción/)).toBeTruthy();
    });

    it('si no cargan, se pueden volver a pedir', async () => {
        const user = userEvent.setup();
        actions = () => Promise.reject(new ApiError(500, 'server_error', 'Falló', {}, null));
        mount(<Composer c={detail()} />);
        await user.click(screen.getByRole('button', { name: 'Acciones' }));
        const retry = await screen.findByRole('menuitem', { name: /No pudimos cargar las acciones/ });
        actions = chatActions();
        await user.click(retry);
        await waitFor(() => expect(screen.queryByRole('menuitem', { name: /No pudimos cargar/ })).toBeNull());
    });
});

describe('«Agendar una cita»', () => {
    const open = async (c = detail()) => {
        const user = userEvent.setup();
        mount(<Composer c={c} />);
        await user.type(box(), '/agendar{Enter}');
        const dialog = await screen.findByRole('dialog', { name: 'Agendar una cita' });
        await within(dialog).findByRole('radio', { name: /Que elija Carlos/ });
        return { user, dialog };
    };

    it('dice qué pasa con esta persona en cada servicio, muestra lo que le va a llegar y la inicia', async () => {
        const c = detail();
        const { user, dialog } = await open(c);
        expect(within(dialog).getByText(/Gratis: tiene «Plan de soporte»/)).toBeTruthy();
        expect(within(dialog).getByText(/Paga \$\s?80\.000 antes/)).toBeTruthy();
        expect(within(dialog).getByRole('radio', { name: /Asesoría para tu página web/ })).toHaveProperty('disabled', true);
        expect(within(dialog).getByText(/Ya usó las citas que le tocan/)).toBeTruthy();
        expect(within(dialog).getByTestId('first-message').textContent).toContain('¿Qué quieres agendar?');

        await user.click(within(dialog).getByRole('radio', { name: /Soporte de tu plan/ }));
        expect(within(dialog).getByTestId('first-message').textContent).toContain('los horarios de tu plan');
        await user.click(within(dialog).getByRole('radio', { name: 'Esta semana' }));
        await user.click(within(dialog).getByRole('radio', { name: 'Tarde' }));
        await user.click(within(dialog).getByRole('radio', { name: 'Sigue la IA' }));
        await user.click(within(dialog).getByRole('button', { name: 'Iniciar' }));
        await waitFor(() => expect(toasts()).toContain('Listo: le estamos ofreciendo horarios a Carlos.'));
        expect(posted[0]?.path).toBe(`/api/w/ws_1/inbox/conversations/${c.id}/tasks`);
        expect(posted[0]?.body).toEqual({ kind: 'booking', service: 'bs_plan', date: 'week', part: 'afternoon', after: 'ai' });
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    });

    it('de fábrica: que elija la persona, lo más pronto, a cualquier hora y vuelve a quien la inicia', async () => {
        const { user, dialog } = await open();
        await user.click(within(dialog).getByRole('button', { name: 'Iniciar' }));
        await waitFor(() => expect(body('/tasks')).toEqual({ kind: 'booking', service: null, date: 'soon', part: null, after: 'team' }));
    });

    it('«Otro día…» pide el día antes de iniciar', async () => {
        const { user, dialog } = await open();
        await user.click(within(dialog).getByRole('radio', { name: 'Otro día…' }));
        expect(within(dialog).getByRole('button', { name: 'Iniciar' })).toHaveProperty('disabled', true);
        await user.type(within(dialog).getByLabelText('Qué día'), '2099-01-05');
        await user.click(within(dialog).getByRole('button', { name: 'Iniciar' }));
        await waitFor(() => expect(body('/tasks')).toMatchObject({ date: '2099-01-05' }));
    });

    it('con el agente apagado no pregunta quién sigue, y con un solo servicio ya queda puesto', async () => {
        const user = userEvent.setup();
        actions = chatActions({ ai: false, services: chatActions().services.slice(1) });
        mount(<Composer c={detail()} />);
        await user.type(box(), '/agendar{Enter}');
        const dialog = await screen.findByRole('dialog', { name: 'Agendar una cita' });
        expect(await within(dialog).findByRole('radio', { name: /Soporte por horas/ })).toHaveProperty('checked', true);
        expect(within(dialog).queryByRole('radio', { name: /Que elija/ })).toBeNull();
        expect(within(dialog).queryByText('Al terminar')).toBeNull();
    });

    it('si alguien se adelantó, dice quién y no la inicia', async () => {
        const { user, dialog } = await open();
        const message = 'Ya hay una acción en curso en este chat. La inició Mario.';
        answer = () => new ApiError(409, 'chat_task_running', message, {}, null);
        actions = chatActions({ actions: [{ key: 'booking', available: false, reason: 'running', by: 'Mario' }] });
        await user.click(within(dialog).getByRole('button', { name: 'Iniciar' }));
        expect(await within(dialog).findByText(message)).toBeTruthy();
        expect(toasts()).toEqual([]);
        expect(screen.getByRole('dialog')).toBeTruthy();
    });

    it('«Agendar yo» abre el diálogo de siempre con la persona y «Enviar su enlace» se lo manda por el chat', async () => {
        const c = detail();
        const { user, dialog } = await open(c);
        expect(within(dialog).getByRole('link', { name: 'Agendar yo' }).getAttribute('href')).toBe('/w/ws_1/agenda?nueva=cnt_1');
        await user.click(within(dialog).getByRole('button', { name: 'Enviar su enlace' }));
        const link = await screen.findByRole('dialog', { name: 'Enviar su enlace para agendar' });
        answer = () => ({ id: 'bal_1', url: 'https://x.test/mi/abc', expires_at: '2027-02-04T00:00:00Z', sent_via: 'chat' });
        await user.click(within(link).getByRole('button', { name: 'Enviar enlace' }));
        await waitFor(() => expect(toasts()).toContain('Listo: le enviamos su enlace por este chat.'));
        expect(posted[0]).toEqual({ path: '/api/w/ws_1/bookings/access-links', body: { contact: 'cnt_1', via: 'chat', conversation: c.id } });
    });

    it('si el enlace no pudo salir, queda a la vista para copiarlo', async () => {
        const user = userEvent.setup();
        mount(<Composer c={detail()} />);
        await user.type(box(), '/enlace-agenda{Enter}');
        const dialog = await screen.findByRole('dialog', { name: 'Enviar su enlace para agendar' });
        answer = () => ({ id: 'bal_1', url: 'https://x.test/mi/abc', expires_at: '2027-02-04T00:00:00Z', sent_via: null });
        await user.click(within(dialog).getByRole('button', { name: 'Enviar enlace' }));
        expect(await within(dialog).findByRole('textbox', { name: 'Enlace para agendar' })).toHaveProperty('value', 'https://x.test/mi/abc');
        expect(toasts()).toEqual([]);
    });
});

describe('«Pedir datos»', () => {
    const open = async () => {
        const user = userEvent.setup();
        mount(<Composer c={detail()} />);
        await user.type(box(), '/pedir-datos{Enter}');
        const dialog = await screen.findByRole('dialog', { name: 'Pedir datos' });
        return { user, dialog };
    };

    it('lo que ya se sabe sale apagado con su valor, y no se vuelve a preguntar', async () => {
        const { user, dialog } = await open();
        const known = await within(dialog).findByRole('checkbox', { name: /¿Cuál es tu sitio web\?/ });
        expect(known).toHaveProperty('checked', false);
        expect(within(dialog).getByText('Ya lo tenemos: mitienda.com')).toBeTruthy();
        await user.click(within(dialog).getByRole('checkbox', { name: /¿Desde cuándo pasa\?/ }));
        expect(within(dialog).getByTestId('first-message').textContent).toContain('¿Qué necesitas?');
        await user.click(within(dialog).getByRole('button', { name: 'Iniciar' }));
        await waitFor(() => expect(toasts()).toContain('Listo: le estamos pidiendo los datos a Carlos.'));
        expect(body('/tasks')).toEqual({ kind: 'questions', question_set: 'qs_1', skip: ['q1', 'q3'], after: 'team' });
    });

    it('la vista previa sigue a la primera pregunta prendida, y sin ninguna no se inicia', async () => {
        const { user, dialog } = await open();
        await user.click(await within(dialog).findByRole('checkbox', { name: /¿Cuál es tu sitio web\?/ }));
        expect(within(dialog).getByTestId('first-message').textContent).toContain('¿Cuál es tu sitio web?');
        for (const box of within(dialog).getAllByRole('checkbox')) await user.click(box);
        expect(within(dialog).getByText('Deja al menos una pregunta.')).toBeTruthy();
        expect(within(dialog).getByRole('button', { name: 'Iniciar' })).toHaveProperty('disabled', true);
    });

    it('sin preguntas armadas dice dónde armarlas', async () => {
        actions = chatActions({ question_sets: [] });
        const { dialog } = await open();
        expect((await within(dialog).findByRole('link', { name: 'Armar preguntas' })).getAttribute('href')).toBe('/w/ws_1/bandeja?tab=ajustes');
    });
});

describe('mientras corre', () => {
    it('la barra dice cómo va, quién la inició y la detiene', async () => {
        const user = userEvent.setup();
        const c = detail({ task: task() });
        mount(<TaskBar c={c} task={task()} />);
        expect(screen.getByRole('status').textContent).toContain('Agendando con Carlos· le ofrecimos 9 horarios');
        await user.click(screen.getByRole('button', { name: /Agendando con Carlos/ }));
        for (const line of [/^La inició Laura a las 10:12\sa\.\sm\.$/, 'Si escribes en el chat, se detiene', /^Se cierra sola si no responde antes de las 12:12\sp\.\sm\.$/]) expect(screen.getByText(line)).toBeTruthy();
        await user.click(screen.getByRole('button', { name: 'Detener' }));
        await waitFor(() => expect(toasts()).toContain('Detuvimos la acción. Sigues tú.'));
        expect(posted[0]?.path).toBe(`/api/w/ws_1/inbox/conversations/${c.id}/tasks/ctk_1/stop`);
    });

    it('al pedir datos dice en qué pregunta va; un nombre muy largo no la corta', () => {
        mount(<TaskBar c={detail({ contact: { id: 'cnt_1', name: 'Maximilianodelosángelesyfernández Pérez', relationship: null } })} task={task({ kind: 'questions', offered: null, question: 2, questions: 4 })} />);
        const line = screen.getByText('Pidiendo datos a Maximilianodelosángelesyfernández');
        expect(screen.getByText('pregunta 2 de 4')).toBeTruthy();
        expect(line.className).toContain('igr:break-words');
        expect(line.parentElement?.className).toContain('igr:flex-wrap');
        expect(screen.getByRole('status').innerHTML).not.toContain('igr:truncate');
    });

    it('el editor avisa que escribir la detiene; una nota interna, no', async () => {
        const user = userEvent.setup();
        mount(<Composer c={detail({ task: task(), ai_hold: 'task' })} />);
        expect(screen.getByText('Si escribes, la acción se detiene.')).toBeTruthy();
        await user.click(screen.getByRole('tab', { name: 'Nota interna' }));
        expect(screen.queryByText('Si escribes, la acción se detiene.')).toBeNull();
    });

    it('en el chat, la barra de la acción reemplaza a la de la IA y la hora apartada va debajo', async () => {
        const c = detail({ task: task(), ai_hold: 'task', hold: hold() });
        const get = vi.mocked(api.get).getMockImplementation();
        vi.mocked(api.get).mockImplementation((path: string) => (path.endsWith(`/conversations/${c.id}`) ? Promise.resolve(c) : (get?.(path) ?? Promise.resolve({}))));
        mount(<ChatPane id={c.id} onBack={() => undefined} onTogglePanel={() => undefined} />);
        const bar = await screen.findByTestId('task-bar');
        expect(bar.compareDocumentPosition(screen.getByTestId('hold-card')) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
        expect(screen.queryByText(i18n.t('inbox.aiBar.agentOff'))).toBeNull();
    });

    it('la lista de chats lo marca', () => {
        const rows = [detail({ task_kind: 'booking' }), detail({ task_kind: 'questions' }), detail()] as unknown as ConversationSummary[];
        const list = { data: { data: rows, next_before: null, counts: { mine: 0, unassigned: 0, unread: 0 } }, isPending: false, isError: false, error: null, refetch: () => undefined } as ConversationListQuery;
        mount(<ConversationListPane selected={undefined} onSelect={() => undefined} list={list} filters={DEFAULT_FILTERS} onFiltersChange={() => undefined} />);
        expect(screen.getAllByText('Agendando')).toHaveLength(1);
        expect(screen.getAllByText('Pidiendo datos')).toHaveLength(1);
    });
});

describe('la hora apartada', () => {
    it('dice qué hora es, cuánto falta por pagar y hasta cuándo; reenvía el enlace y la suelta con confirmación', async () => {
        const user = userEvent.setup();
        mount(<HoldCard c={detail()} hold={hold()} />);
        expect(screen.getByTestId('hold-card').textContent).toMatch(/Hora apartada: jueves 7 de enero, 3:00\s?p\.\s?m\. · espera el pago de \$\s?80\.000 hasta/);
        await user.click(screen.getByRole('button', { name: 'Reenviar enlace' }));
        await waitFor(() => expect(posted.map((p) => p.path)).toEqual(['/api/w/ws_1/bookings/holds/hd_1/resend']));
        await user.click(screen.getByRole('button', { name: 'Soltar la hora' }));
        const confirm = await screen.findByRole('alertdialog', { name: '¿Soltar la hora de Carlos?' });
        expect(posted).toHaveLength(1);
        await user.click(within(confirm).getByRole('button', { name: 'Soltar la hora' }));
        await waitFor(() => expect(posted.at(-1)?.path).toBe('/api/w/ws_1/bookings/holds/hd_1/release'));
        await waitFor(() => expect(toasts()).toContain('Soltamos la hora.'));
    });

    it('dice si salió por correo y, si no pudo salir, deja copiar el enlace', async () => {
        const user = userEvent.setup();
        mount(<HoldCard c={detail()} hold={hold()} />);
        answer = () => ({ sent_via: 'email' });
        await user.click(screen.getByRole('button', { name: 'Reenviar enlace' }));
        await waitFor(() => expect(toasts()).toContain('Listo: le enviamos el enlace de pago a su correo.'));
        expect(screen.queryByRole('button', { name: 'Copiar enlace' })).toBeNull();
        const message = 'No pudimos mandárselo por el chat ni por correo. Copia el enlace y envíaselo tú.';
        answer = () => new ApiError(422, 'validation', message, { status: message });
        await user.click(screen.getByRole('button', { name: 'Reenviar enlace' }));
        expect(await screen.findByRole('button', { name: 'Copiar enlace' })).toBeTruthy();
        expect(toasts()).toContain(message);
    });

    it('con el pago en proceso no reenvía otro enlace', () => {
        mount(<HoldCard c={detail()} hold={hold({ processing: true })} />);
        expect(screen.getByTestId('hold-card').textContent).toMatch(/el pago de \$\s?80\.000 está en proceso/);
        expect(screen.queryByRole('button', { name: 'Reenviar enlace' })).toBeNull();
    });

    it('la que se reserva con un anticipo dice de cuánto es', () => {
        mount(<HoldCard c={detail()} hold={hold({ price: '24000.00', total: '80000.00' })} />);
        expect(screen.getByTestId('hold-card').textContent).toMatch(/espera el pago de \$\s?24\.000 \(de \$\s?80\.000\) hasta/);
    });

    it('si pagó y le falta hora, se le ofrecen horarios o la elige el asesor', async () => {
        const user = userEvent.setup();
        const get = vi.mocked(api.get).getMockImplementation();
        const start = new Date(Date.now() + 26 * 3_600_000).toISOString();
        vi.mocked(api.get).mockImplementation((path: string) => (path.includes('/bookings/slots') ? Promise.resolve({ data: [{ start, end: start, staff_id: 'st_1' }] }) : (get?.(path) ?? Promise.resolve({}))));
        const c = detail();
        mount(<HoldCard c={c} hold={hold({ status: 'unplaced' })} />);
        expect(screen.getByTestId('hold-card').textContent).toMatch(/Pagó \$\s?80\.000 y le falta elegir hora/);
        await user.click(screen.getByRole('button', { name: 'Ofrecerle horarios' }));
        await waitFor(() => expect(posted[0]).toEqual({ path: `/api/w/ws_1/inbox/conversations/${c.id}/tasks`, body: { kind: 'booking', service: 'bs_horas', date: 'soon', part: null, after: 'team' } }));

        await user.click(screen.getByRole('button', { name: 'Elegir yo' }));
        const dialog = await screen.findByRole('dialog', { name: 'Elegir la hora' });
        const slot = await waitFor(() => {
            const found = within(dialog).getAllByRole('button').find((b) => /^\d{1,2}:\d{2}/.test(b.textContent));
            expect(found).toBeTruthy();
            return found as HTMLElement;
        });
        await user.click(slot);
        await user.click(within(dialog).getByRole('button', { name: 'Agendar cita' }));
        await waitFor(() => expect(posted.at(-1)).toEqual({ path: '/api/w/ws_1/bookings/holds/hd_1/place', body: { start, staff_id: 'st_1' } }));
    });

    it('sin permiso de agenda se ve, pero no se toca; ya resuelta, no sale', () => {
        const { unmount } = mount(<HoldCard c={detail()} hold={hold()} />, { ...workspace, abilities: ['useInbox'] });
        expect(screen.getByTestId('hold-card')).toBeTruthy();
        expect(screen.queryByRole('button')).toBeNull();
        unmount();
        mount(<HoldCard c={detail()} hold={hold({ status: 'booked' })} />);
        expect(screen.queryByTestId('hold-card')).toBeNull();
    });
});

describe('⌘K', () => {
    it('suma las acciones del chat abierto: abren el mismo diálogo o dicen por qué no', async () => {
        useUi.setState({ commandOpen: true });
        actions = chatActions({ actions: chatActions().actions.map((a) => (a.key === 'charge' ? { ...a, available: false, reason: 'no_payments' } : a)) });
        const c = detail();
        mount(
            <>
                <Composer c={c} />
                <ChatPremiumBridge c={c} agentOn canSuggest />
            </>,
        );
        const command = (label: string) => useCommandContext.getState().group?.commands.find((x) => x.label === label);
        await waitFor(() => expect(command('Formulario de WhatsApp')).toBeTruthy());
        await waitFor(() => {
            useToasts.setState({ toasts: [] });
            command('Cobrar')?.run();
            expect(toasts()).toEqual(['Conecta Mercado Pago o Wompi en Conexiones → Cobros.']);
        });
        command('Agendar una cita')?.run();
        expect(await screen.findByRole('dialog', { name: 'Agendar una cita' })).toBeTruthy();
    });
});
