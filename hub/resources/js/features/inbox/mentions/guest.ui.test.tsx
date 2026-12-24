import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { useCommandContext } from '@/components/layout/commandContext';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { ChatPane } from '../ChatPane';
import { ContactPanel } from '../ContactPanel';
import { keepDraft } from '../lib';
import type { ConversationDetail } from '../types';
import { AGENTS, chat, GUEST, TEAMS } from './mentions.fixtures';
import type { ChatMention, GuestPanel } from './types';

/* A quien solo nombraron en un chat que lleva otra persona (0.88.0, docs/diseno/equipo-en-orden.md §3): lo lee, deja notas y responde. Lo que el
 * hub le niega (403) ni se le ofrece ni se pide. */

const workspace = {
    id: 'ws_1', name: 'Envíos La 14', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, role: 'agent',
    abilities: ['viewWorkspace', 'useInbox', 'answerCalls', 'useLeads'], capabilities: { store: true, services: true }, calls: { enabled: true },
} as unknown as Workspace;
const me = { user: { id: 'usr_ana', name: 'Ana Ruiz', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;

/** Lo que el hub le contesta 403 a quien solo nombraron (`InboxAccess::find`). */
const NOT_THEIRS = /\/conversations\/cnv_1\/(assign|take|team|contact|unread|block|undo|reminders|highlights|contact-suggestions|contact-recap|follow-up|boards|actions|tasks|lead|calling|calls|whatsapp-optin|payment-links|confirm-payment|order-actions|in-store-purchases|ai-agent|outcome|ai-memory)\b/;

const LAURA = { id: 'usr_laura', name: 'Laura Gómez' };
/** Un chat al que no le falta nada: con dueña, relación, etiquetas, acción de la IA pendiente, hora apartada e instrucción. */
const full: Partial<ConversationDetail> = {
    assignee: LAURA,
    contact: { id: 'cnt_1', name: 'Carlos Pérez', relationship: null },
    labels: ['mayorista', 'posible_personal'],
    ai_mode: 'auto',
    ai_hold: 'handoff',
    handoff_reason: 'other',
    ai_status: { no_reply: { reason: 'error', since: '2026-12-24T14:50:00Z' } } as never,
    ai_instructions: [{ id: 'cnn_9', body: 'Ofrécele el envío gratis', author: 'Laura Gómez', at: '2026-12-24T14:00:00Z' }],
    account: { ...(chat().account as NonNullable<ConversationDetail['account']>), calls: true },
    notes: [{ id: 'cnn_1', body: '@Ana Ruiz ¿le damos el 10 %?', author: 'Carlos Vélez', at: '2026-12-24T15:00:00Z', mentions: [{ label: 'Ana Ruiz', me: true }] }],
    events: [],
};

const PANEL: GuestPanel = {
    guest: true,
    contact: { name: 'Carlos Pérez', phone: '+57 300 123 4567', city: 'Bogotá', orders_count: 3 },
    orders: [{ id: 'ord_1', number: '1042', status: 'processing', total: '120000.00', currency: 'COP', created_at: '2026-12-20T15:00:00Z' }],
    cart: { status: 'abandoned', items_count: 2, subtotal: '80000.00', currency: 'COP', items: [{ name: 'Camisa azul', qty: 2 }] },
};

let current: ConversationDetail;
let panel: object;
let agentOn: boolean;
let calls: string[];
const jumps: string[] = [];

function mount(node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    const router = createMemoryRouter([{ path: '/w/:workspace/bandeja/:conversation?', element: <TooltipProvider>{node}</TooltipProvider> }], { initialEntries: ['/w/ws_1/bandeja/cnv_1'] });
    render(
        <QueryClientProvider client={client}>
            <WorkspaceContext.Provider value={{ workspace, me }}>
                <RouterProvider router={router} />
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
    return client;
}
async function open(mention: ChatMention | null, patch: Partial<ConversationDetail> = {}) {
    current = chat({ ...full, mention, ...patch });
    const client = mount(<ChatPane id="cnv_1" onBack={vi.fn()} onTogglePanel={vi.fn()} />);
    await screen.findByRole('log');
    await waitFor(() => expect(client.isFetching()).toBe(0));
    return client;
}
const button = (name: string | RegExp) => screen.queryByRole('button', { name });

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    localStorage.clear();
    keepDraft('cnv_1', '', 'customer');
    calls = [];
    jumps.length = 0;
    agentOn = true;
    panel = PANEL;
    Element.prototype.scrollIntoView = vi.fn(function (this: Element, opts?: ScrollIntoViewOptions | boolean) {
        if (this.id !== '') jumps.push(`${this.id} ${typeof opts === 'object' ? (opts.behavior ?? 'auto') : 'auto'}`);
    });
    vi.spyOn(api, 'get').mockImplementation((path: string) => {
        calls.push(`GET ${path}`);
        if (path === '/api/me') return Promise.resolve(me);
        if (path.endsWith('/conversations/cnv_1')) return Promise.resolve(current);
        if (path.endsWith('/conversations/cnv_1/panel')) return Promise.resolve(panel);
        if (path.endsWith('/agent/settings')) return Promise.resolve({ settings: { enabled: agentOn, default_mode: agentOn ? 'auto' : 'off' } });
        if (path.endsWith('/inbox/agents')) return Promise.resolve({ data: AGENTS });
        if (path.endsWith('/inbox/teams')) return Promise.resolve({ data: TEAMS });
        if (path.endsWith('/later')) return Promise.resolve({ data: { reminders: [], scheduled: [], presets: [] } });
        if (path.endsWith('/recap')) return Promise.resolve({ eligible: false });
        return Promise.resolve({ data: [] });
    });
    for (const verb of ['post', 'patch', 'put', 'delete'] as const) {
        vi.spyOn(api, verb).mockImplementation((path: string) => {
            calls.push(`${verb.toUpperCase()} ${path}`);
            return Promise.resolve({ ok: true });
        });
    }
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('el chat que lleva otra persona', () => {
    it('dice quién lo nombró, quién lo lleva y hasta cuándo puede abrirlo, y lleva a la nota', async () => {
        await open(GUEST);
        const bar = screen.getByRole('note', { name: 'Te nombraron en este chat' });
        expect(bar).toHaveTextContent(/Carlos Vélez te nombró.*Lo lleva Laura Gómez/);
        expect(within(bar).getByRole('button', { name: 'Qué puedes hacer en este chat' })).toHaveAccessibleDescription(/^Hasta el 23 de ene.* puedes leerlo, dejar notas y responder\./);
        // La nota está cerca: se ve el recorrido (en estas pruebas nada mide, así que se dice cuánto mide el chat).
        vi.spyOn(Element.prototype, 'clientHeight', 'get').mockReturnValue(600);
        await userEvent.click(within(bar).getByRole('button', { name: 'Ver la nota' }));
        await waitFor(() => expect(jumps).toEqual(['msg-cnn_1 smooth']));
    });

    it('abrirlo no lo deja leído: eso es de quien lo lleva', async () => {
        await open(null, { unread_count: 2 });
        expect(calls).toContain('POST /api/w/ws_1/inbox/conversations/cnv_1/read');
        cleanup();
        calls = [];
        await open(GUEST, { unread_count: 2 });
        expect(calls.filter((x) => x.endsWith('/read'))).toEqual([]);
    });

    it('sin dueño también lo dice', async () => {
        await open(GUEST, { assignee: null, team: { id: 'itm_ventas', name: 'Ventas' } });
        expect(screen.getByRole('note', { name: 'Te nombraron en este chat' })).toHaveTextContent('Está en la cola de Ventas');
        cleanup();
        await open({ ...GUEST, by: null }, { assignee: null, team: null });
        expect(screen.getByRole('note', { name: 'Te nombraron en este chat' })).toHaveTextContent(/Te nombraron en este chat.*Todavía no lo lleva nadie/);
    });

    /** Los botones que solo sirven a quien lleva el chat. */
    const OWNERS = [/^Asignada a/, /^Estado de la conversación/, 'Cambiar el nombre', /^Relación/, /^Etiquetas/, 'Llamar por WhatsApp', 'Tomar el chat', 'Devolver a la IA', 'Más opciones de la IA en este chat', 'Quitar', /^Sí, es/, 'Cerrar'];

    it('no le ofrece lo que le toca a quien lo lleva, ni se lo pide al hub', async () => {
        await open(null);
        const shown = OWNERS.filter((name) => button(name) !== null);
        // Los mismos botones, cuando el chat es suyo (así esta prueba no se queda vieja si cambian de nombre).
        expect(shown.length).toBeGreaterThan(8);
        cleanup();
        calls = [];
        await open(GUEST);
        expect(OWNERS.filter((name) => button(name) !== null)).toEqual([]);
        expect(calls.filter((x) => NOT_THEIRS.test(x))).toEqual([]);
        // Lo que sí: el perfil al lado y responder.
        expect(screen.getAllByRole('button', { name: 'Ver perfil' }).length).toBeGreaterThan(0);
        expect(screen.getByRole('textbox', { name: /mensaje/i })).toBeInTheDocument();
    });

    it('en «Más» le queda buscar y cómo se ve el chat: recordar, marcar no leído y bloquear son de quien lo lleva', async () => {
        await open(null);
        await userEvent.click(screen.getByRole('button', { name: 'Más opciones de este chat' }));
        const all = (await screen.findAllByRole('menuitem')).map((x) => x.textContent);
        expect(all).toEqual(expect.arrayContaining([expect.stringMatching(/^Buscar en este chat/), 'Recuérdame', 'Marcar como no leído', 'Bloquear', 'Apariencia del chat']));
        cleanup();
        await open(GUEST);
        await userEvent.click(screen.getByRole('button', { name: 'Más opciones de este chat' }));
        expect((await screen.findAllByRole('menuitem')).map((x) => x.textContent)).toEqual([expect.stringMatching(/^Buscar en este chat/), 'Apariencia del chat']);
    });

    it('de las respuestas rápidas usa las que llevan un mensaje, y solo el mensaje: lo que le hacen al chat es de quien lo lleva', async () => {
        const get = vi.mocked(api.get).getMockImplementation();
        const delayed = { id: 'qr_1', shortcut: 'demora', title: 'Se demora', body: 'Tu pedido llega mañana.', attachment: null, location: null, steps: [{ type: 'labels', add: ['Demorado'], remove: [] }], does: [{ type: 'labels', text: 'etiqueta Demorado', problem: null }] };
        const logistics = { id: 'qr_2', shortcut: 'logistica', title: 'Pasar a Logística', body: '', attachment: null, location: null, steps: [{ type: 'assign', team: 'itm_1' }], does: [{ type: 'assign', text: 'pasa a Logística', problem: null }] };
        vi.mocked(api.get).mockImplementation((path: string) => (path.endsWith('/inbox/quick-replies') ? Promise.resolve({ data: [delayed, logistics] }) : (get?.(path) ?? Promise.resolve({}))));
        const replies = async () => {
            await userEvent.click(screen.getByRole('button', { name: 'Respuestas rápidas' }));
            return (await screen.findAllByRole('menuitem')).map((x) => x.textContent);
        };
        await open(null);
        expect(await replies()).toEqual([expect.stringMatching(/Se demora.*etiqueta Demorado/), expect.stringMatching(/Pasar a Logística.*pasa a Logística/)]);
        cleanup();
        calls = [];
        await open(GUEST);
        const mine = await replies();
        expect(mine).toHaveLength(1);
        expect(mine[0]).toContain('Se demora');
        expect(mine[0]).not.toContain('Demorado');
        await userEvent.click(screen.getByRole('menuitem', { name: /Se demora/ }));
        expect(screen.getByRole('textbox', { name: /mensaje/i })).toHaveValue('Tu pedido llega mañana.');
        expect(screen.queryByText(/^Al enviar:/)).toBeNull();
        expect(calls.filter((x) => !x.startsWith('GET'))).toEqual([]);
    });

    it('las teclas de quien lo lleva no hacen nada, y no salen en ⌘K', async () => {
        await open(GUEST);
        await userEvent.keyboard('eatsi');
        expect(calls.filter((x) => !x.startsWith('GET'))).toEqual([]);
        expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
        expect(useCommandContext.getState().group?.commands.map((x) => x.id)).toEqual(['reply', 'note', 'suggest', 'search']);
    });

    it('lo que hace la IA se lo dice, sin sus botones', async () => {
        await open(GUEST, { ai_hold: null, handoff_reason: null, ai_status: undefined });
        const attends = screen.getByText('La IA atiende este chat');
        await userEvent.click(attends);
        expect(document.getElementById('ai-bar-cnv_1')).toHaveTextContent(/te pasa el chat cuando haga falta/);
        expect(screen.getByText('Ofrécele el envío gratis')).toBeInTheDocument();
        cleanup();
        // Con el agente apagado no hay nada que decirle, y prenderlo no le toca.
        agentOn = false;
        await open(GUEST, { ai_mode: 'off', ai_hold: null });
        expect(screen.queryByText(/agente con IA está apagado/)).not.toBeInTheDocument();
    });

    it('un chat cerrado o de alguien bloqueado se lo dice, sin poder abrirlo ni desbloquear', async () => {
        await open(GUEST, { status: 'closed', ai_hold: null, handoff_reason: null });
        expect(screen.getByText('Chat cerrado')).toBeInTheDocument();
        expect(button('Abrir')).toBeNull();
        cleanup();
        await open(GUEST, { blocked: { at: '2026-12-24T14:00:00Z', scope: 'provider' } });
        expect(screen.getByText('Bloqueaste a esta persona')).toBeInTheDocument();
        expect(button('Desbloquear')).toBeNull();
    });

    it('con una acción en curso la ve avanzar, sin «Detener»', async () => {
        const task = { id: 'ctk_1', kind: 'booking', status: 'running', offered: 3, question: null, questions: null, started_by: 'Laura Gómez', started_at: '2026-12-24T14:00:00Z', expires_at: null, after: null, name: null };
        await open(GUEST, { ai_hold: 'task', task: task as never });
        expect(screen.getByTestId('task-bar')).toHaveTextContent('Carlos');
        expect(button('Detener')).toBeNull();
    });

    it('de lo programado, solo maneja lo suyo', async () => {
        const later = { text: 'Hola', type: 'text', status: 'scheduled', at: '2026-12-26T15:00:00Z', local: '2026-12-26T10:00', waiting: null, file: null, template: null, keep_ai: false, cancel_on_reply: false };
        const get = vi.mocked(api.get).getMockImplementation();
        vi.mocked(api.get).mockImplementation((path: string) =>
            path.endsWith('/later')
                ? Promise.resolve({ data: { reminders: [], presets: [], scheduled: [{ ...later, id: 'ims_1', mine: false, by: LAURA }, { ...later, id: 'ims_2', text: 'Sí, el 10 %', mine: true, by: { id: 'usr_ana', name: 'Ana Ruiz' } }] } })
                : (get?.(path) ?? Promise.resolve({})),
        );
        await open(GUEST);
        const bar = await screen.findByRole('group', { name: 'Programado en este chat' });
        expect(bar).toHaveTextContent('Laura Gómez');
        expect(within(bar).getAllByRole('button', { name: 'Enviar ahora' })).toHaveLength(1);
    });

    it('le contesta a la IA lo que pregunta, sin tomar el chat', async () => {
        const q = { id: 'atq_1', state: 'asks', question: '¿Hacen domicilios a Chía?', context: null, options: [], remember: true, asked_at: '2026-12-24T14:00:00Z', due_at: null, answer: null, answered_by: null, reason: null };
        await open(GUEST, { ai_hold: null, handoff_reason: null, ai_status: undefined, ai_instructions: [], ai_questions: [q as never] });
        const card = screen.getByRole('region', { name: 'Lo que la IA le pregunta a tu equipo' });
        expect(within(card).getByText('¿Hacen domicilios a Chía?')).toBeInTheDocument();
        expect(within(card).queryByRole('button', { name: 'Tomar el chat' })).toBeNull();
    });
});

describe('su panel al lado', () => {
    it('trae lo que sirve para responder: quién es, su carrito y sus pedidos', async () => {
        current = chat({ ...full, mention: GUEST });
        const client = mount(<ContactPanel id="cnv_1" />);
        expect(await screen.findByText('+57 300 123 4567 · Bogotá')).toBeInTheDocument();
        expect(screen.getByText('2 × Camisa azul')).toBeInTheDocument();
        expect(screen.getByText('#1042')).toBeInTheDocument();
        expect(screen.getByText(/El perfil completo lo ve quien lleva el chat/)).toBeInTheDocument();
        expect(screen.queryByRole('link', { name: 'Ver perfil completo' })).toBeNull();
        expect(button('Cambiar el nombre')).toBeNull();
        await waitFor(() => expect(client.isFetching()).toBe(0));
        expect(calls.filter((x) => NOT_THEIRS.test(x))).toEqual([]);
    });

    it('no ofrece el otro chat del visitante de la web: ese no lo puede abrir', async () => {
        const visitor = { online: true, seen_at: null, page: { url: 'https://tienda.co/camisa', title: 'Camisa azul' }, source: null, whatsapp_conversation_id: 'cnv_9' };
        panel = { ...PANEL, orders: [], cart: null };
        current = chat({ ...full, channel: 'web', visitor: visitor as never, mention: GUEST });
        mount(<ContactPanel id="cnv_1" />);
        expect(await screen.findByText('Todavía no ha comprado.')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Camisa azul' })).toBeInTheDocument();
        expect(screen.queryByRole('link', { name: 'Seguir por WhatsApp' })).toBeNull();
    });

    it('si el chat pasa a ser suyo, pide el perfil completo', async () => {
        current = chat({ ...full, mention: GUEST });
        const client = mount(<ContactPanel id="cnv_1" />);
        await screen.findByText(/El perfil completo lo ve quien lleva el chat/);
        panel = { contact: { id: 'cnt_1', name: 'Carlos Pérez', phone: '+57 300 123 4567', city: 'Bogotá', orders_count: 3, revenue_total: '0', points: 0, wallet: '0', tier: null, lifecycle_stage: null, rfm_segment: null }, orders: [], cart: null, segments: [], origin: { ad: null, ad_window: null }, form_answers: [], last_product_viewed: null };
        current = { ...current, assignee: { id: 'usr_ana', name: 'Ana Ruiz' }, mention: { ...GUEST, guest: false } };
        await client.invalidateQueries({ queryKey: ['ws', 'ws_1', 'inbox', 'conversation', 'cnv_1'] });
        await client.invalidateQueries({ predicate: (x) => JSON.stringify(x.queryKey).includes('cnv_1') && !JSON.stringify(x.queryKey).includes('panel') });
        expect(await screen.findByRole('link', { name: 'Ver perfil completo' })).toBeInTheDocument();
    });
});
