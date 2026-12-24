import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { InboxPage } from '../InboxPage';
import { NO_CLOSED_CHATS } from '../outcomes/outcomes.fixtures';
import { statusHub } from '../status.fixtures';
import type { ChatQualityNote, ConversationDetail } from '../types';
import type { ScoreRow, TeamQuality } from './quality';
import { personQuality, type QualityHub, qualityHub, scoreRow, teamQuality, topic } from './quality.fixtures';

/*
 * «Calidad» (0.88.0, docs/diseno/equipo-en-orden.md §7): qué le sale bien a cada persona y en qué ayudarle, sin puestos; las notas injustas se
 * quitan, los comentarios se contestan y desde cada frase se va a su mensaje. En la pantalla completa de la bandeja.
 */

const base = {
    id: 'ws_1', name: 'Pinturas Andinas', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active', role: 'owner',
    abilities: ['viewWorkspace', 'useInbox', 'viewAllContacts', 'manageInbox', 'manageWorkspace'], capabilities: { store: false, services: true },
} as unknown as Workspace;
const agent = { ...base, role: 'agent', abilities: ['viewWorkspace', 'useInbox'] } as Workspace;

const message = (id: string, text: string) => ({
    id, direction: 'out', kind: 'service', source: 'inbox', type: 'text', text, edited: false, template: null, status: 'sent', author: 'Laura', attachments: [], failed_reason: null, media_url: null,
    at: '2026-12-20T15:00:00Z', delivered_at: null, read_at: null,
});
const chat = (over: Partial<ConversationDetail> = {}) =>
    ({
        id: 'cnv_1', contact: { id: 'cnt_1', name: 'Camila Ortiz', relationship: null }, channel: 'whatsapp', window_state: 'open', status: 'open', assignee: null, labels: [], intent: null, ai_mode: 'off',
        ai_hold: null, unread_count: 0, last_message_at: '2026-12-20T15:00:00Z', awaiting_since: null, preview: null, human_agent_until: null, handoff_reason: null, window_expires_at: null, window_open: true,
        first_response_seconds: null, account: null, messages: [message('msg_1', 'Eso ya no se puede cambiar'), message('msg_2', 'Es la política')], events: [], has_more: false, notes: [], ...over,
    }) as unknown as ConversationDetail;
const chatNote = (over: Partial<ChatQualityNote> = {}): ChatQualityNote =>
    ({
        id: 'acs_1', score: 2, reason: 'Le dijo que no', resolution: 'unresolved', sentiment: 'negative', topic: { id: 'act_1', name: 'Garantías' }, low: true, counted: true, excluded_by: null, opens: true,
        person: { name: 'Laura Restrepo', me: false }, ...over,
    }) as unknown as ChatQualityNote;

let hub: QualityHub;
let detail: ConversationDetail;
let asked: string[];
let sent: [string, unknown][];
const user = userEvent.setup();
const scroll = vi.fn();
/** Hasta qué mensajes se desplazó el chat. */
const reached = () => scroll.mock.contexts.map((node) => (node as Element).id);

function mount(at: string, workspace = base, id = 'usr_ana') {
    const me = { user: { id, name: 'Ana', locale: 'es-CO', is_platform_admin: false }, workspaces: [workspace], require_two_factor: false } as never;
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    vi.spyOn(api, 'get').mockImplementation((path: string) => {
        asked.push(path);
        const quality = /\/inbox\/quality\/?(.*)$/.exec(path)?.[1];
        if (path === '/api/me') return Promise.resolve(me);
        if (quality !== undefined) return Promise.resolve().then(() => hub.get(quality) as never);
        if (path.endsWith('/inbox/status')) return Promise.resolve({ data: statusHub({ status: 'available' }).show() });
        if (/conversations\/cnv_1(\?|$)/.test(path)) return Promise.resolve(detail);
        if (/inbox\/conversations(\?|$)/.test(path)) return Promise.resolve({ data: [], next_before: null, next_waiting: null, counts: { mine: 0, unassigned: 0, unread: 0 }, accounts: [], ai_agents: [] });
        if (path.includes('/inbox/metrics')) return Promise.reject(new ApiError(500, 'server', 'El resumen'));
        if (path.includes('/inbox/outcomes/stats')) return Promise.resolve(NO_CLOSED_CHATS);
        if (path.endsWith('/later')) return Promise.resolve({ reminders: [], scheduled: [], presets: [], window: null });
        return Promise.resolve({ data: [] });
    });
    const send = (method: 'post' | 'put' | 'delete') => (path: string, body?: unknown) => {
        const quality = /\/inbox\/quality\/(.*)$/.exec(path)?.[1];
        if (quality === undefined) return Promise.resolve({ data: {} } as never);
        sent.push([`${method} ${quality}`, body]);
        return Promise.resolve().then(() => hub.send(method, quality, (body ?? {}) as never) as never);
    };
    vi.spyOn(api, 'post').mockImplementation(send('post'));
    vi.spyOn(api, 'put').mockImplementation(send('put'));
    vi.spyOn(api, 'delete').mockImplementation(send('delete'));
    const page = (
        <TooltipProvider>
            <InboxPage />
        </TooltipProvider>
    );
    const router = createMemoryRouter(
        [
            { path: '/w/:workspace/bandeja', element: page },
            { path: '/w/:workspace/bandeja/:conversation', element: page },
            { path: '*', element: <p>otra pantalla</p> },
        ],
        { initialEntries: [at] },
    );
    render(
        <QueryClientProvider client={client}>
            <WorkspaceContext.Provider value={{ workspace, me }}>
                <RouterProvider router={router} />
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
    return router;
}

const QUALITY = '/w/ws_1/bandeja?tab=metricas&ver=calidad';
const start = (team: Partial<TeamQuality> = {}, rows: ScoreRow[] = [], me = 'usr_ana') => (hub = qualityHub(me, teamQuality(team), rows));
const toasts = () => useToasts.getState().toasts;
const calls = (path: RegExp) => asked.filter((p) => path.test(p)).map((p) => p.replace(/^.*\/inbox\//, ''));
const item = async (text: string | RegExp) => {
    const box = (await screen.findByText(text)).closest('article');
    if (box === null) throw new Error('sin nota');
    return within(box);
};
const can = { comment: true, count: true };

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    localStorage.clear();
    useToasts.setState({ toasts: [] });
    asked = [];
    sent = [];
    detail = chat();
    start();
    scroll.mockClear();
    Element.prototype.scrollIntoView = scroll;
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

const laura = personQuality('usr_laura', 'Laura Restrepo', { average: 3.88, low: 2, good: [topic('Envíos', { chats: 4 })], help: [topic('Garantías', { chats: 2, average: 1.5, low: 2 })] });

describe('todo el equipo', () => {
    it('una tarjeta por persona en el orden del hub, sin puestos; con pocos chats no hay promedio y se dice por qué', async () => {
        start({
            people: [laura, personQuality('usr_sofia', 'Sofía Martínez', { chats: 2, average: null, excluded: 1 }), personQuality('usr_ana', 'Zoe Cruz', { me: true, average: 5 })],
            without: [{ id: 'usr_1', name: 'Camilo Ríos' }, { id: 'usr_2', name: 'Nora Peña' }],
        });
        mount(QUALITY);
        await screen.findByText('Laura Restrepo');
        // El de cinco no va primero ni tiene otra marca.
        expect(screen.getAllByRole('heading', { level: 3 }).map((h) => h.textContent)).toEqual(['Laura Restrepo', 'Sofía Martínez', 'Zoe Cruz (tú)']);
        expect(screen.getByText('Promedio 3,9 de 5')).toBeInTheDocument();
        expect(screen.getByText(/El promedio sale desde 5 chats/)).toBeInTheDocument();
        expect(screen.getByText('1 nota no cuenta')).toBeInTheDocument();
        expect(screen.getByText('Sin chats calificados en estos días: Camilo Ríos y Nora Peña.')).toBeInTheDocument();
        expect(screen.getByText(/Sirve para ayudar, no para comparar: la IA se puede equivocar/)).toBeInTheDocument();
        expect(screen.queryByText(/puesto|mejor|peor|ranking/i)).toBeNull();
    });

    it('va junto al resumen, con el mismo periodo, y al pasar a los chats la dirección queda limpia', async () => {
        const router = mount('/w/ws_1/bandeja?tab=metricas&dias=7');
        const views = await screen.findByRole('radiogroup', { name: 'Qué ver en Métricas' });
        await user.click(within(views).getByRole('radio', { name: 'Calidad' }));
        await waitFor(() => expect(calls(/quality\?/)).toEqual(['quality?days=7']));
        expect(router.state.location.search).toBe('?tab=metricas&dias=7&ver=calidad');
        await user.selectOptions(screen.getByRole('combobox', { name: 'Periodo' }), '90');
        await waitFor(() => expect(calls(/quality\?/)).toContain('quality?days=90'));
        await user.click(within(views).getByRole('radio', { name: 'Resumen' }));
        await waitFor(() => expect(calls(/metrics\?/)).toContain('metrics?days=90'));
        await user.click(screen.getByRole('tab', { name: 'Conversaciones' }));
        expect(router.state.location.search).toBe('');
    });

    it('tocar un tema muestra los chats que lo explican; al volver, el foco sigue en esa persona', async () => {
        start({ people: [laura] }, [scoreRow('acs_1'), scoreRow('acs_2', { topic: 'Envíos', score: 5, low: false, quote: null, reason: 'Le dio la guía' })]);
        const router = mount(QUALITY);
        await user.click(await screen.findByRole('button', { name: /Garantías 2 notas bajas/ }));
        expect(await screen.findByRole('heading', { level: 2, name: 'Laura Restrepo' })).toHaveFocus();
        expect(await screen.findByText('«Eso ya no se puede cambiar»')).toBeInTheDocument();
        expect(screen.queryByText('Le dio la guía')).toBeNull();
        expect(router.state.location.search).toContain('persona=usr_laura&sobre=act_garantias');
        // Tocarlo otra vez quita el filtro.
        await user.click(screen.getByRole('button', { name: /Garantías 2 notas bajas/ }));
        expect(await screen.findByText('Le dio la guía')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: /^Notas bajas/ }));
        await waitFor(() => expect(screen.queryByText('Le dio la guía')).toBeNull());
        await user.click(screen.getByRole('link', { name: 'Todo el equipo' }));
        expect(await screen.findByRole('heading', { level: 2, name: 'Calidad' })).toBeInTheDocument();
        await waitFor(() => expect(document.activeElement).toBe(document.getElementById('igr-quality-usr_laura')));
        expect(router.state.location.search).toBe('?tab=metricas&ver=calidad');
        // «Atrás» otra vez a la persona: el foco va a su título, no al comienzo de la página.
        await act(() => router.navigate(-1));
        await waitFor(() => expect(screen.getByRole('heading', { level: 2, name: 'Laura Restrepo' })).toHaveFocus());
        // Al irse a otra parte y volver, no salta a donde estaba.
        await user.click(screen.getByRole('tab', { name: 'Conversaciones' }));
        await user.click(screen.getByRole('tab', { name: 'Métricas' }));
        await user.click(await screen.findByRole('radio', { name: 'Calidad' }));
        await screen.findByRole('heading', { level: 2, name: 'Calidad' });
        expect(screen.getByRole('radio', { name: 'Calidad' })).toHaveFocus();
    });

    it('«Ver en el chat» lleva a ese mensaje y «Atrás» vuelve a la misma nota', async () => {
        start({ people: [laura] }, [scoreRow('acs_1')]);
        const router = mount(`${QUALITY}&persona=usr_laura&dias=7`);
        await user.click(await screen.findByRole('link', { name: 'Ver en el chat' }));
        await screen.findByRole('log');
        await waitFor(() => expect(reached()).toContain('msg-msg_1'));
        expect(router.state.location.pathname + router.state.location.search).toBe('/w/ws_1/bandeja/cnv_1');
        await act(() => router.navigate(-1));
        await screen.findByText('«Eso ya no se puede cambiar»');
        await waitFor(() => expect(document.activeElement).toBe(document.getElementById('igr-quality-acs_1')));
        expect(router.state.location.search).toContain('persona=usr_laura');
        expect(calls(/quality\?/).every((q) => q === 'quality?days=7')).toBe(true);
    });

    it('quien no tuvo chats en esos días conserva su nombre, y se dice qué hacer', async () => {
        start({ people: [], without: [{ id: 'usr_laura', name: 'Laura Restrepo' }] });
        mount(`${QUALITY}&persona=usr_laura`);
        expect(await screen.findByRole('heading', { level: 2, name: 'Laura Restrepo' })).toBeInTheDocument();
        expect(await screen.findByText('No hay chats calificados en estos días')).toBeInTheDocument();
    });

    it('con la calificación apagada dice para qué sirve y lleva a prenderla', async () => {
        start({ scoring: false });
        mount(QUALITY);
        expect(await screen.findByText('Califica los chats para saber en qué ayudar')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Ir a prenderla' })).toHaveAttribute('href', '/w/ws_1/bandeja/agente?seccion=calidad');
    });
});

describe('una nota', () => {
    it('un comentario pide decir algo, se envía, se corrige y se quita', async () => {
        start({ people: [laura] }, [scoreRow('acs_1', { can })]);
        mount(`${QUALITY}&persona=usr_laura`);
        const row = await item('«Eso ya no se puede cambiar»');
        await user.click(row.getByRole('button', { name: 'Dejar un comentario' }));
        const field = row.getByRole('textbox', { name: 'Comentario para Laura Restrepo' });
        expect(field).toHaveFocus();
        await user.click(row.getByRole('button', { name: 'Enviar' }));
        expect(row.getByText('Escribe algo primero.')).toBeInTheDocument();
        expect(sent).toEqual([]);
        await user.type(field, '  Pregúntale cuándo la compró  ');
        await user.click(row.getByRole('button', { name: 'Enviar' }));
        expect(await row.findByText('Pregúntale cuándo la compró')).toBeInTheDocument();
        expect(sent).toEqual([['put scores/acs_1/comment', { text: 'Pregúntale cuándo la compró' }]]);
        expect(toasts().map((x) => [x.title, x.description])).toEqual([['Comentario enviado', 'A Laura Restrepo le llega un aviso.']]);

        await user.click(row.getByRole('button', { name: 'Corregir' }));
        // Guardar sin cambiar nada no envía nada.
        await user.click(row.getByRole('button', { name: 'Guardar cambios' }));
        expect(sent).toHaveLength(1);
        await user.click(row.getByRole('button', { name: 'Quitar' }));
        await user.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Quitar' }));
        await waitFor(() => expect(row.queryByText('Pregúntale cuándo la compró')).toBeNull());
        expect(sent.at(-1)?.[0]).toBe('delete scores/acs_1/comment');
        expect(row.getByRole('button', { name: 'Dejar un comentario' })).toBeInTheDocument();
    });

    it('«Esta nota no cuenta» se puede deshacer y vuelve a pedir los promedios', async () => {
        start({ people: [laura] }, [scoreRow('acs_1', { can })]);
        mount(`${QUALITY}&persona=usr_laura`);
        const row = await item('«Eso ya no se puede cambiar»');
        const before = calls(/quality\?/).length;
        await user.click(row.getByRole('button', { name: 'Esta nota no cuenta' }));
        expect(await row.findByText('No cuenta: la quitaste tú')).toBeInTheDocument();
        await waitFor(() => expect(calls(/quality\?/).length).toBeGreaterThan(before));
        const undo = toasts().at(-1);
        expect([undo?.title, undo?.action?.label]).toEqual(['Esta nota ya no cuenta', 'Deshacer']);
        act(() => undo?.action?.onClick());
        await waitFor(() => expect(row.queryByText('No cuenta: la quitaste tú')).toBeNull());
        expect(sent).toEqual([['put scores/acs_1/counted', { counted: false }], ['put scores/acs_1/counted', { counted: true }]]);
    });

    it('lo que piden revisar va arriba, con quién lo pide y por qué; al decidir, sale', async () => {
        const recheck = { status: 'asked', note: 'Se cayó el internet', at: null, by: null } as const;
        start({ people: [laura], rechecks: [scoreRow('acs_1', { can, recheck }), scoreRow('acs_2', { can, recheck, conversation: { id: 'cnv_2', open: false, contact: null }, quote: null, reason: 'Otra' })] });
        mount(QUALITY);
        expect(await screen.findByText('Te piden revisar estas notas')).toBeInTheDocument();
        const first = await item('«Eso ya no se puede cambiar»');
        expect(first.getByText('Laura Restrepo pide que la revises.')).toBeInTheDocument();
        expect(first.getByText('«Se cayó el internet»')).toBeInTheDocument();
        await user.click(first.getByRole('button', { name: 'Que no cuente' }));
        await waitFor(() => expect(screen.queryByText('«Eso ya no se puede cambiar»')).toBeNull());
        // De un chat que ya no se puede abrir no se ofrece ir.
        const second = await item('Otra');
        expect(second.queryByRole('link', { name: 'Ver en el chat' })).toBeNull();
        expect(second.getByText(/Un chat que ya no tienes/)).toBeInTheDocument();
        await user.click(second.getByRole('button', { name: 'Dejarla como está' }));
        await waitFor(() => expect(screen.queryByText('Te piden revisar estas notas')).toBeNull());
        expect(sent).toEqual([['put scores/acs_1/counted', { counted: false }], ['post scores/acs_2/recheck/keep', undefined]]);
    });

    it('si otra persona la cambió entre tanto, lo dice y muestra cómo quedó; lo escrito no se pierde', async () => {
        start({ people: [laura] }, [scoreRow('acs_1', { can })]);
        mount(`${QUALITY}&persona=usr_laura`);
        const row = await item('«Eso ya no se puede cambiar»');
        await user.click(row.getByRole('button', { name: 'Dejar un comentario' }));
        await user.type(row.getByRole('textbox'), 'Mi comentario');
        hub.fails = new ApiError(409, 'conflict', 'Marta ya dejó un comentario en esta nota.');
        hub.put('acs_1', { comment: { text: 'El de Marta', by: 'Marta', me: false, at: null, reply: null }, can: { comment: false, remove: true } });
        await user.click(row.getByRole('button', { name: 'Enviar' }));
        expect(await screen.findByText('El de Marta')).toBeInTheDocument();
        expect(toasts().at(-1)).toMatchObject({ title: 'No se pudo guardar', description: 'Marta ya dejó un comentario en esta nota.', tone: 'error' });
        expect(row.getByRole('textbox')).toHaveValue('Mi comentario');
    });
});

describe('«Que cada persona vea su calidad»', () => {
    it('lo prende quien es dueño; si falla, vuelve a como estaba', async () => {
        start({ people: [laura] });
        mount(QUALITY);
        const see = await screen.findByRole('switch', { name: 'Que cada persona vea su calidad' });
        expect(see).not.toBeChecked();
        await user.click(see);
        await waitFor(() => expect(see).toBeChecked());
        expect(sent).toEqual([['put settings', { people_see: true }]]);
        hub.fails = new ApiError(500, 'server', 'Algo falló');
        await user.click(see);
        await waitFor(() => expect(toasts().at(-1)?.title).toBe('No se pudo cambiar'));
        expect(see).toBeChecked();
    });

    it('quien administra sin ser dueño ve cómo está y quién lo cambia', async () => {
        start({ people: [laura], can_change: false });
        mount(QUALITY);
        expect(await screen.findByRole('switch', { name: 'Que cada persona vea su calidad' })).toBeDisabled();
        expect(screen.getByText(/Lo cambia quien es dueño del negocio/)).toBeInTheDocument();
    });
});

describe('lo de cada quien', () => {
    const mine = { person: { id: 'usr_laura', name: 'Laura Restrepo', me: true, member: true } };
    const comment = { text: 'Pregúntale cuándo la compró', by: 'Ana', me: false, at: null, reply: null };

    it('con el ajuste apagado y sin comentarios, nada le habla de notas', async () => {
        start({ manages: false, can_change: false });
        mount('/w/ws_1/bandeja?tab=metricas', agent, 'usr_laura');
        await waitFor(() => expect(calls(/quality\?/)).toHaveLength(1));
        await screen.findByText('El resumen');
        expect(screen.queryByRole('radio', { name: 'Calidad' })).toBeNull();
    });

    it('un comentario le llega siempre: lo lee sin la nota y contesta', async () => {
        start({ manages: false, can_change: false, comments: { total: 1, open: 1 } }, [scoreRow('acs_1', { ...mine, score: null, low: false, reason: null, resolution: null, comment, can: { reply: true } })], 'usr_laura');
        mount('/w/ws_1/bandeja?tab=metricas', agent, 'usr_laura');
        await user.click(await screen.findByRole('radio', { name: 'Calidad' }));
        expect(await screen.findByRole('heading', { level: 2, name: 'Comentarios para ti' })).toBeInTheDocument();
        const row = await item('Pregúntale cuándo la compró');
        expect(row.queryByRole('img')).toBeNull();
        expect(screen.queryByRole('switch')).toBeNull();
        expect(calls(/people\//)).toEqual([]);
        await user.click(row.getByRole('button', { name: 'Contestar' }));
        await user.type(row.getByRole('textbox', { name: 'Tu respuesta' }), 'Listo, gracias');
        await user.click(row.getByRole('button', { name: 'Enviar' }));
        expect(await row.findByText('Listo, gracias')).toBeInTheDocument();
        expect(sent).toEqual([['put scores/acs_1/reply', { text: 'Listo, gracias' }]]);
        expect(row.queryByRole('button', { name: 'Contestar' })).toBeNull();
    });

    it('con el ajuste prendido ve lo suyo, primero lo que espera respuesta, y puede pedir que revisen una nota', async () => {
        const rows = [scoreRow('acs_1', { ...mine, comment, can: { reply: true } }), scoreRow('acs_2', { ...mine, quote: null, reason: 'Se demoró', can: { recheck: true } })];
        start({ manages: false, can_change: false, people_see: true, people: [personQuality('usr_laura', 'Laura Restrepo', { me: true, help: [topic('Garantías', { low: 1 })] })], comments: { total: 1, open: 1 } }, rows, 'usr_laura');
        mount(QUALITY, agent, 'usr_laura');
        expect(await screen.findByRole('radio', { name: 'Comentarios (1)', checked: true })).toBeInTheDocument();
        await user.click(screen.getByRole('radio', { name: 'Mis chats' }));
        expect(await screen.findByText('En qué mejorar')).toBeInTheDocument();
        const row = await item('Se demoró');
        await user.click(row.getByRole('button', { name: 'Pedir que la revisen' }));
        await user.type(row.getByRole('textbox', { name: /¿Por qué no te parece justa\?/ }), 'Se cayó el internet');
        await user.click(row.getByRole('button', { name: 'Pedir que la revisen' }));
        expect(await row.findByText('Pediste que la revisen. Te avisamos en qué queda.')).toBeInTheDocument();
        expect(sent).toEqual([['post scores/acs_2/recheck', { note: 'Se cayó el internet' }]]);
        expect(row.queryByRole('button', { name: 'Pedir que la revisen' })).toBeNull();
    });
});

describe('en el chat', () => {
    const quality_comment = { id: 'acs_1', text: 'Pregúntale cuándo la compró', by: 'Ana Pérez', at: '2026-12-21T15:00:00Z' };
    const theirs = scoreRow('acs_1', { comment: { text: quality_comment.text, by: 'Ana Pérez', me: false, at: null, reply: null }, person: { id: 'usr_laura', name: 'Laura Restrepo', me: true, member: true }, can: { reply: true } });

    it('el aviso lleva al comentario, que espera arriba de los mensajes; «Entendido» lo cierra y el foco sigue en el chat', async () => {
        detail = chat({ quality_comment });
        start({ manages: false }, [theirs], 'usr_laura');
        const router = mount('/w/ws_1/bandeja/cnv_1?nota=acs_1', agent, 'usr_laura');
        const card = await screen.findByRole('region', { name: 'Comentario para ti' });
        await waitFor(() => expect(card).toHaveFocus());
        expect(router.state.location.search).toBe('');
        expect(within(card).getByText('Ana Pérez te dejó un comentario')).toBeInTheDocument();
        expect(screen.queryByRole('dialog')).toBeNull();
        detail = chat();
        await user.click(within(card).getByRole('button', { name: 'Entendido' }));
        await waitFor(() => expect(screen.queryByRole('region', { name: 'Comentario para ti' })).toBeNull());
        expect(sent).toEqual([['put scores/acs_1/reply', { text: 'Entendido' }]]);
        await waitFor(() => expect(screen.getByRole('region', { name: 'Conversación' })).toHaveFocus());
    });

    it('la nota del encabezado abre su detalle, y desde ahí se va al mensaje', async () => {
        detail = chat({ quality: chatNote() });
        start({}, [scoreRow('acs_1', { can })]);
        mount('/w/ws_1/bandeja/cnv_1');
        await user.click(await screen.findByRole('button', { name: /Ver el detalle de la nota/ }));
        const dialog = await screen.findByRole('dialog', { name: 'La nota de este chat' });
        expect(await within(dialog).findByText('«Eso ya no se puede cambiar»')).toBeInTheDocument();
        expect(within(dialog).queryByRole('link', { name: 'Ver en el chat' })).toBeNull();
        scroll.mockClear();
        await user.click(within(dialog).getByRole('button', { name: 'Ir al mensaje' }));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(reached()).toContain('msg-msg_1');
    });

    it('en el celular la nota va con la relación y las etiquetas, plegada en «Más»', async () => {
        vi.stubGlobal('matchMedia', (q: string) => ({ matches: q.includes('max-width: 767px'), media: q, addEventListener: () => undefined, removeEventListener: () => undefined }));
        detail = chat({ quality: chatNote() });
        mount('/w/ws_1/bandeja/cnv_1');
        const badge = await screen.findByRole('button', { name: /Ver el detalle de la nota/ });
        expect(badge.closest('#chat-tools-cnv_1')).not.toBeNull();
    });

    it('un aviso de otra nota la abre sobre el chat', async () => {
        const answered = { text: 'Ofrécele un cambio', by: 'Ana', me: true, at: null, reply: { text: 'Hecho', at: null } };
        start({}, [scoreRow('acs_7', { comment: answered, can: { count: true, remove: true } })]);
        const router = mount('/w/ws_1/bandeja/cnv_1?nota=acs_7');
        const dialog = await screen.findByRole('dialog', { name: 'La nota de este chat' });
        expect(await within(dialog).findByText('Hecho')).toBeInTheDocument();
        expect(router.state.location.search).toBe('');
    });

    it('quien no puede ver la nota ve de qué fue el chat; una que no cuenta lo dice', async () => {
        detail = chat({ quality: chatNote({ score: null, reason: null, person: null, opens: false }) });
        mount('/w/ws_1/bandeja/cnv_1', agent, 'usr_mateo');
        expect(await screen.findByText('Garantías')).toBeInTheDocument();
        expect(screen.queryByRole('img', { name: /^Nota/ })).toBeNull();
        expect(screen.queryByRole('button', { name: /Ver el detalle de la nota/ })).toBeNull();
        cleanup();
        detail = chat({ quality: chatNote({ counted: false }) });
        mount('/w/ws_1/bandeja/cnv_1');
        expect(await screen.findByText('No cuenta en los promedios')).toBeInTheDocument();
    });
});
