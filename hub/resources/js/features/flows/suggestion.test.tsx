import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Ability, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { FlowBuilderPage } from './builder/FlowBuilderPage';
import { FlowsPage } from './FlowsPage';
import type { FlowDetail, FlowOptions, FlowSuggestion, FlowSummary, Graph, SuggestionDetail, SuggestionNote, SuggestionOverview } from './types';

/*
 * La mejora de la semana (0.89.0, docs/diseno/se-mantiene-solo.md §4): se ve el antes y después con lo que cambia marcado, el mensaje nuevo como le
 * llega a la persona y lo que cuesta, y nada pasa hasta que alguien elige. Después dice cómo le fue.
 */

const OWNER: Ability[] = ['viewWorkspace', 'viewDashboards', 'manageMarketing', 'manageSites'];
const VIEWER: Ability[] = ['viewWorkspace', 'viewDashboards'];

const workspaceOf = (abilities: Ability[]) =>
    ({ id: 'ws_1', name: 'Tienda Café', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active', role: 'owner', abilities, onboarding: { business: 'store' } }) as unknown as Workspace;

const cart = { id: 'fl_1', name: 'Carrito abandonado' };
const trigger = { type: 'event' as const, event: 'cart.abandoned', filters: [] };
const step = (id: string, type: string, config: Record<string, unknown> = {}) => ({ id, type, config, position: { x: 0, y: 0 } });
const hours = (value: number) => ({ mode: 'duration', duration: { value, unit: 'hours' } });

const before: Graph = {
    nodes: [step('trigger', 'trigger'), step('w1', 'wait', hours(4)), step('m1', 'send_email', { template_id: 'tpl_1', kind: 'marketing' }), step('end', 'exit')],
    edges: [
        { from: 'trigger', to: 'w1' },
        { from: 'w1', to: 'm1' },
        { from: 'm1', to: 'end' },
    ],
};
const after: Graph = {
    nodes: [
        step('trigger', 'trigger'),
        step('w1', 'wait', hours(1)),
        step('wa', 'send_whatsapp', { template_key: 'abandoned_cart_wa', kind: 'marketing' }),
        step('m1', 'send_email', { template_id: 'tpl_1', kind: 'marketing' }),
        step('end', 'exit'),
    ],
    edges: [
        { from: 'trigger', to: 'w1' },
        { from: 'w1', to: 'wa' },
        { from: 'wa', to: 'end' },
        { from: 'wa', to: 'm1', branch: 'failed' },
        { from: 'm1', to: 'end' },
    ],
};

const weekly = (patch: Partial<FlowSuggestion> = {}): FlowSuggestion => ({
    id: 'fsg_1',
    rule: 'missing_channel',
    status: 'open',
    flow: cart,
    title: 'Escribe también por WhatsApp',
    why: 'En los últimos 30 días entraron 120 personas y 64 aceptaron que les escribas por WhatsApp. Hoy les llegan correos.',
    change: 'Con el cambio, el primer mensaje sale por WhatsApp. A quien no lo acepta le llega el correo de siempre: nadie recibe más mensajes que hoy.',
    ...patch,
});

const change = (patch: Partial<SuggestionDetail> = {}): SuggestionDetail => ({
    ...weekly(),
    note: null,
    graph: { before, after },
    marks: { added: ['wa'], changed: ['w1'], removed: [] },
    trigger,
    goal: null,
    templates: [{ id: 'lib:abandoned_cart_wa', name: 'Recordatorio del carrito', channel: 'whatsapp', category: 'marketing', library_key: 'abandoned_cart_wa', status: 'ready', preview: 'Hola, dejaste algo en tu carrito.' }],
    messages: { wa: { channel: 'whatsapp', subject: null, preheader: null, html: null, text: 'Hola Ana, dejaste algo en tu carrito.', footer: 'Tienda Café', buttons: [{ text: 'Terminar mi compra', url: true, call: false }] } },
    subjects: null,
    cost: { people: 64, unit: { usd: 0.0125, local: 50 }, month: { usd: 0.8, local: 3200 }, currency: 'COP', fx: { currency: 'COP', fx: { rate: 4000, date: '2026-11-25', source: null, manual: true, stale: false }, attribution_url: null } },
    approval: null,
    ...patch,
});

const note = (patch: Partial<SuggestionNote> = {}): SuggestionNote => ({
    id: 'fsg_9',
    status: 'applied',
    flow: { id: 'fl_2', name: 'Pago pendiente' },
    title: 'Escribe antes',
    verdict: 'better',
    text: 'Desde el cambio pagan 12 de cada 100 personas; antes, 8.',
    advice: 'Funcionó: déjala así.',
    span: 'Comparamos los 14 días de antes con los 14 de después.',
    actions: [],
    ...patch,
});

function flow(patch: Partial<FlowSummary> = {}): FlowSummary {
    return {
        ...cart,
        description: null,
        status: 'active',
        template_key: null,
        trigger,
        goal: null,
        holdout_pct: 0,
        has_published: true,
        activated_at: '2026-10-01T10:00:00Z',
        updated_at: null,
        stats: { entered: 0, live: 0, converted: 0 },
        month: null,
        health: { state: 'working', cause: null, message: '12 personas en los últimos 7 días', hint: null, action: null, since: null, failing: [], can_accept: false },
        ...patch,
    };
}

const detailOf = (graph: Graph, patch: Partial<FlowDetail> = {}): FlowDetail => ({
    ...flow(),
    reentry_policy: { mode: 'once' },
    exclusions: [],
    graph,
    has_draft: false,
    draft_version: null,
    current_version: { id: 'fv_1', version: 1, published_at: null },
    versions: [],
    issues: {},
    webhook: null,
    webhook_secret: null,
    pending: [],
    revision: 'r1',
    ...patch,
});

const options: FlowOptions = {
    nodes: [],
    events: ['cart.abandoned'],
    templates: [{ id: 'tpl_1', name: 'Correo del carrito', channel: 'email', category: 'marketing', library_key: null, status: 'ready', subject: 'Olvidaste algo' }],
    segments: [],
    flows: [],
    date_attributes: [],
    threshold_metrics: [],
};

let overview: SuggestionOverview;
let detail: SuggestionDetail;
let opened: FlowDetail;
let answer: ((decision: string) => unknown) | null;

function open(path: string, abilities: Ability[] = OWNER) {
    vi.spyOn(api, 'get').mockImplementation(((url: string) => {
        const at = url.replace('/api/w/ws_1/flows', '');
        if (at === '') return Promise.resolve({ data: [flow(), flow({ id: 'fl_2', name: 'Pago pendiente' })], archived_count: 0, meta: { month: { from: '', to: '' }, currency: 'COP', control_days: 90, min_group: 30, window_days: 5 } });
        if (at === '/options') return Promise.resolve(options);
        if (at === '/suggestion') return Promise.resolve(overview);
        if (at.startsWith('/suggestions/')) return Promise.resolve(detail);
        if (at === '/fl_1') return Promise.resolve(opened);
        return new Promise(() => undefined);
    }));
    vi.spyOn(api, 'post').mockImplementation(((url: string) => {
        const decision = /\/flows\/suggestions\/fsg_\d\/(\w+)$/.exec(url)?.[1];
        return decision === undefined || answer === null ? new Promise(() => undefined) : Promise.resolve().then(() => answer?.(decision));
    }));
    const workspace = workspaceOf(abilities);
    const router = createMemoryRouter(
        [
            { path: '/w/:ws/flujos', element: <FlowsPage /> },
            { path: '/w/:ws/flujos/:flowId', element: <FlowBuilderPage /> },
            { path: '*', element: <p>Otra pantalla</p> },
        ],
        { initialEntries: [`/w/ws_1/${path}`] },
    );
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}>
            <TooltipProvider>
                <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'usr_1' }, workspaces: [workspace] } } as never}>
                    <RouterProvider router={router} />
                </WorkspaceContext.Provider>
            </TooltipProvider>
        </QueryClientProvider>,
    );
    return router;
}

let phone = false;

beforeAll(() => {
    globalThis.ResizeObserver = class {
        observe() {}
        unobserve() {}
        disconnect() {}
    };
    Element.prototype.scrollIntoView = () => undefined;
    window.matchMedia = ((query: string) => ({ matches: phone && query.includes('max-width'), media: query, addEventListener: () => undefined, removeEventListener: () => undefined })) as never;
});

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
    phone = false;
    overview = { suggestion: weekly(), notes: [] };
    detail = change();
    opened = detailOf(before);
    answer = () => ({ status: 'applied', suggestion: null, notes: [] });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

const button = (name: string | RegExp, within_: HTMLElement = document.body) => within(within_).getByRole('button', { name });
const board = () => screen.findByRole('region', { name: 'Mejoras' });
const sheet = async () => {
    await userEvent.click(button('Ver el cambio', await board()));
    const dialog = await screen.findByRole('dialog');
    await within(dialog).findByText('El recorrido');
    return dialog;
};
const at = (root: HTMLElement, id: string) => root.querySelector(`[data-step="${id}"] > div`) as HTMLElement;
const toasts = () => useToasts.getState().toasts.map((x) => x.title);
const urls = (method: 'get' | 'post') => vi.mocked(api[method]).mock.calls.map(([url]) => url);
const decided = () => urls('post').filter((url) => url.includes('/suggestions/'));

describe('la mejora de la semana, arriba de la lista', () => {
    it('dice de cuál automatización es, qué pasa hoy y qué cambia', async () => {
        open('flujos');
        const card = await board();
        expect(within(card).getByRole('heading', { name: 'Escribe también por WhatsApp' })).toBeInTheDocument();
        expect(within(card).getByRole('link', { name: 'Carrito abandonado' })).toHaveAttribute('href', '/w/ws_1/flujos/fl_1');
        expect(card).toHaveTextContent('En los últimos 30 días entraron 120 personas y 64 aceptaron que les escribas por WhatsApp.');
        expect(card).toHaveTextContent('nadie recibe más mensajes que hoy');
    });

    it('muestra el recorrido con lo que cambia marcado y el mensaje nuevo como le llega a la persona', async () => {
        open('flujos');
        const dialog = await sheet();
        const added = at(dialog, 'wa');
        expect(added).toHaveTextContent('Nuevo');
        expect(added).toHaveTextContent('Hola Ana, dejaste algo en tu carrito.');
        expect(added).toHaveTextContent('Terminar mi compra');
        // El comienzo del mensaje no se repite encima del mensaje completo.
        expect(added.querySelector('[data-step-message]')).toBeNull();
        const changed = at(dialog, 'w1');
        expect(changed).toHaveTextContent('Cambia');
        expect(changed).toHaveTextContent('1 hora');
        expect(changed).toHaveTextContent(/Hoy: .*4 horas/);
        expect(at(dialog, 'm1')).not.toHaveTextContent(/Nuevo|Cambia/);

        await userEvent.click(within(dialog).getByRole('radio', { name: 'Hoy' }));
        expect(dialog.querySelector('[data-step="wa"]')).toBeNull();
        expect(at(dialog, 'w1')).toHaveTextContent('4 horas');
    });

    it('dice cuánto cuesta el WhatsApp que agrega, por mensaje y como mucho al mes', async () => {
        open('flujos');
        const dialog = await sheet();
        expect(dialog).toHaveTextContent('Cada WhatsApp cuesta cerca de $50 y se lo pagas a Meta.');
        expect(dialog).toHaveTextContent('En los últimos 30 días lo habrían recibido hasta 64 personas: $3.200.');
        expect(dialog).toHaveTextContent('1 USD = 4.000 COP');
    });

    it('un valor chico en dólares no se redondea a cero', async () => {
        detail = change({ cost: { people: 64, unit: { usd: 0.0125, local: 0.0125 }, month: { usd: 0.8, local: 0.8 }, currency: 'USD', fx: null } });
        open('flujos');
        const dialog = await sheet();
        expect(dialog).toHaveTextContent('Cada WhatsApp cuesta cerca de US$0,0125 y se lo pagas a Meta.');
        expect(dialog).toHaveTextContent('hasta 64 personas: US$0,80.');
    });

    it('si solo quita pasos, empieza por lo de hoy con lo que se va marcado', async () => {
        const longer: Graph = { nodes: [...before.nodes.slice(0, 3), step('w2', 'wait', hours(24)), step('m2', 'send_email', { template_id: 'tpl_1', kind: 'marketing' })], edges: [...before.edges.slice(0, 2), { from: 'm1', to: 'w2' }, { from: 'w2', to: 'm2' }] };
        detail = change({ rule: 'idle_last', graph: { before: longer, after: before }, marks: { added: [], changed: [], removed: ['w2', 'm2'] }, templates: [], messages: {}, cost: null });
        open('flujos');
        const dialog = await sheet();
        expect(within(dialog).getByRole('radio', { name: 'Hoy' })).toBeChecked();
        expect(at(dialog, 'm2')).toHaveTextContent('Se quita');
        expect(at(dialog, 'm1')).not.toHaveTextContent('Se quita');
        expect(dialog).not.toHaveTextContent('Cuánto cuesta');
        await userEvent.click(within(dialog).getByRole('radio', { name: 'Con el cambio' }));
        expect(dialog.querySelector('[data-step="m2"]')).toBeNull();
        expect(dialog).toHaveTextContent('Se quitan 2 pasos.');
    });

    it('un paso que solo cambia de lugar lo dice así', async () => {
        const moved: Graph = { ...before, edges: [{ from: 'trigger', to: 'm1' }, { from: 'm1', to: 'w1' }] };
        detail = change({ graph: { before, after: moved }, marks: { added: [], changed: ['w1'], removed: [] }, templates: [], messages: {} });
        open('flujos');
        const place = at(await sheet(), 'w1');
        expect(place).toHaveTextContent('Cambia de lugar');
        expect(place).not.toHaveTextContent('Hoy:');
    });

    it('una prueba de asunto muestra el de siempre y el nuevo', async () => {
        detail = change({ rule: 'no_opens', subjects: { before: "{{ contacto.nombre | default: 'Hola' }}, olvidaste algo", after: '¿Todavía lo quieres?' }, messages: {}, cost: null });
        open('flujos');
        const dialog = await sheet();
        expect(dialog).toHaveTextContent('El de siempre[nombre], olvidaste algo');
        expect(dialog).toHaveTextContent('El nuevo¿Todavía lo quieres?');
    });

    it('quien no administra el marketing no la ve ni se pide', async () => {
        open('flujos', VIEWER);
        await screen.findByRole('link', { name: 'Carrito abandonado' });
        expect(screen.queryByRole('region', { name: 'Mejoras' })).not.toBeInTheDocument();
        expect(urls('get')).not.toContain('/api/w/ws_1/flows/suggestion');
    });
});

describe('decidir', () => {
    it('«Aplicar» la publica, lo dice y la quita de la lista', async () => {
        open('flujos');
        const dialog = await sheet();
        expect(dialog).toHaveTextContent('Quien ya va por la mitad termina con la versión que tenía.');
        await userEvent.click(button('Aplicar', dialog));
        await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
        expect(decided()).toEqual(['/api/w/ws_1/flows/suggestions/fsg_1/apply']);
        expect(toasts()).toEqual(['El cambio ya está funcionando']);
        expect(screen.queryByRole('region', { name: 'Mejoras' })).not.toBeInTheDocument();
    });

    it('si Meta tiene que aprobar el mensaje, lo dice antes y después, y se puede cancelar', async () => {
        detail = change({ approval: 'Meta tiene que aprobar este WhatsApp antes de que salga.' });
        answer = (decision) => ({
            status: decision === 'apply' ? 'waiting' : 'dismissed',
            suggestion: null,
            notes: decision === 'apply' ? [note({ id: 'fsg_1', status: 'waiting', flow: cart, verdict: null, title: 'Escribe también por WhatsApp', text: 'Meta está revisando el mensaje de WhatsApp.', advice: null, span: null, actions: ['dismiss'] })] : [],
        });
        open('flujos');
        const dialog = await sheet();
        expect(dialog).toHaveTextContent('Meta tiene que aprobar este WhatsApp antes de que salga.');
        await userEvent.click(button('Aplicar', dialog));
        await waitFor(() => expect(toasts()).toEqual(['Quedó esperando a Meta']));
        const card = await board();
        expect(card).toHaveTextContent('Meta está revisando el mensaje de WhatsApp.');
        await userEvent.click(button('No aplicarla', card));
        await waitFor(() => expect(screen.queryByRole('region', { name: 'Mejoras' })).not.toBeInTheDocument());
        expect(decided().at(-1)).toBe('/api/w/ws_1/flows/suggestions/fsg_1/dismiss');
    });

    it('«Ver y ajustar» la deja en el borrador y abre la automatización en el mensaje nuevo', async () => {
        answer = () => {
            opened = detailOf(after, { has_draft: true, revision: 'r2' });
            return { status: 'drafted', suggestion: null, notes: [] };
        };
        const router = open('flujos');
        await userEvent.click(button('Ver y ajustar', await sheet()));
        await waitFor(() => expect(router.state.location.pathname).toBe('/w/ws_1/flujos/fl_1'));
        expect(await screen.findByRole('complementary', { name: 'Configura este paso' })).toHaveTextContent('Enviar WhatsApp');
        expect(decided()).toEqual(['/api/w/ws_1/flows/suggestions/fsg_1/draft']);
        expect(toasts()).toEqual(['El cambio está en el borrador']);
    });

    it('«No, gracias» no pide nada más', async () => {
        answer = () => ({ status: 'dismissed', suggestion: null, notes: [] });
        open('flujos');
        await userEvent.click(button('No, gracias', await board()));
        await waitFor(() => expect(toasts()).toEqual(['No te la volvemos a proponer']));
        expect(decided()).toEqual(['/api/w/ws_1/flows/suggestions/fsg_1/dismiss']);
        expect(screen.queryByRole('region', { name: 'Mejoras' })).not.toBeInTheDocument();
    });

    it('si ya no se puede aplicar, dice por qué y no ofrece aplicarla', async () => {
        open('flujos');
        const dialog = await sheet();
        answer = () => {
            detail = { ...weekly(), note: 'Alguien cambió esta automatización.', graph: null };
            throw new ApiError(422, 'validation', 'Alguien cambió esta automatización.', { suggestion: 'Alguien cambió esta automatización.' });
        };
        await userEvent.click(button('Aplicar', dialog));
        await waitFor(() => expect(within(dialog).queryByRole('button', { name: 'Aplicar' })).not.toBeInTheDocument());
        expect(dialog).toHaveTextContent('Alguien cambió esta automatización.');
        expect(useToasts.getState().toasts[0]).toMatchObject({ title: 'No se pudo hacer', description: 'Alguien cambió esta automatización.' });
        expect(button('Entendido', dialog)).toBeInTheDocument();
    });
});

describe('después, cómo le fue', () => {
    it('si sirvió lo dice y se cierra con «Entendido»', async () => {
        overview = { suggestion: null, notes: [note()] };
        answer = () => ({ status: 'applied', suggestion: null, notes: [] });
        open('flujos');
        const card = await board();
        expect(card).toHaveTextContent('Desde el cambio pagan 12 de cada 100 personas; antes, 8. Funcionó: déjala así.');
        expect(card).toHaveTextContent('Comparamos los 14 días de antes con los 14 de después.');
        expect(within(card).getByRole('link', { name: 'Pago pendiente' })).toHaveAttribute('href', '/w/ws_1/flujos/fl_2');
        expect(within(card).queryByRole('button', { name: 'Volver a como estaba' })).not.toBeInTheDocument();
        await userEvent.click(button('Entendido', card));
        await waitFor(() => expect(screen.queryByRole('region', { name: 'Mejoras' })).not.toBeInTheDocument());
        expect(decided()).toEqual(['/api/w/ws_1/flows/suggestions/fsg_9/close']);
    });

    it('si empeoró ofrece volver a como estaba', async () => {
        overview = { suggestion: null, notes: [note({ verdict: 'worse', text: 'Desde el cambio pagan 5 de cada 100 personas; antes, 8.', advice: 'Te conviene volver a como estaba.', actions: ['revert'] })] };
        answer = () => ({ status: 'reverted', suggestion: null, notes: [] });
        open('flujos');
        await userEvent.click(button('Volver a como estaba', await board()));
        await waitFor(() => expect(toasts()).toEqual(['Volvió a como estaba']));
        expect(decided()).toEqual(['/api/w/ws_1/flows/suggestions/fsg_9/revert']);
    });

    it('lo que está en el borrador se abre o se descarta, y descartar pregunta porque borra el borrador', async () => {
        overview = { suggestion: null, notes: [note({ status: 'drafted', verdict: null, text: 'El cambio está en el borrador.', advice: null, span: null, actions: ['dismiss'] })] };
        answer = () => ({ status: 'dismissed', suggestion: null, notes: [] });
        open('flujos');
        const card = await board();
        expect(within(card).getByRole('link', { name: 'Abrir el borrador' })).toHaveAttribute('href', '/w/ws_1/flujos/fl_2');
        await userEvent.click(button('Descartar', card));
        const confirm = await screen.findByRole('alertdialog');
        expect(confirm).toHaveTextContent('Se borra el borrador');
        expect(decided()).toEqual([]);
        await userEvent.click(button('Descartar', confirm));
        await waitFor(() => expect(decided()).toEqual(['/api/w/ws_1/flows/suggestions/fsg_9/dismiss']));
        await waitFor(() => expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument());
    });

    it('con varias muestra dos y deja ver las demás', async () => {
        overview = { suggestion: weekly(), notes: ['Uno', 'Dos', 'Tres', 'Cuatro'].map((name, i) => note({ id: `fsg_${i + 2}`, flow: { id: `fl_${i}`, name } })) };
        open('flujos');
        const card = await board();
        expect(within(card).getAllByRole('listitem')).toHaveLength(2);
        await userEvent.click(button('Ver 2 más', card));
        expect(within(card).getAllByRole('listitem')).toHaveLength(4);
        expect(within(card).queryByRole('button', { name: /Ver \d/ })).not.toBeInTheDocument();
    });
});

describe('dentro de la automatización', () => {
    it('?mejora= abre el antes y después y se quita de la dirección; al dejarla en el borrador se ve en el lienzo', async () => {
        const router = open('flujos/fl_1?mejora=fsg_1');
        const dialog = await screen.findByRole('dialog');
        await within(dialog).findByText('El recorrido');
        expect(router.state.location.search).toBe('');
        answer = () => {
            opened = detailOf(after, { has_draft: true, revision: 'r2' });
            return { status: 'drafted', suggestion: null, notes: [note({ id: 'fsg_1', status: 'drafted', flow: cart, verdict: null, text: 'El cambio está en el borrador.', advice: null, span: null, actions: ['dismiss'] })] };
        };
        await userEvent.click(button('Ver y ajustar', dialog));
        await waitFor(() => expect(document.querySelector('.react-flow__node[data-id="wa"]')).not.toBeNull());
        expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
        expect(router.state.location.pathname).toBe('/w/ws_1/flujos/fl_1');
        expect(screen.getByRole('region', { name: 'Mejoras' })).toHaveTextContent('El cambio está en el borrador.');
        expect(screen.getByRole('complementary', { name: 'Configura este paso' })).toHaveTextContent('Enviar WhatsApp');
        // Ya está abierto: no se ofrece abrirlo.
        expect(screen.queryByRole('link', { name: 'Abrir el borrador' })).not.toBeInTheDocument();
    });

    it('en la franja sale la de esta automatización, no la de otra', async () => {
        overview = { suggestion: weekly(), notes: [note()] };
        open('flujos/fl_1');
        const strip = await screen.findByRole('region', { name: 'Mejoras' });
        expect(strip).toHaveTextContent('Mejora de la semana: Escribe también por WhatsApp');
        expect(strip).not.toHaveTextContent('Desde el cambio pagan');
        await userEvent.click(button('Ver el cambio', strip));
        expect(await screen.findByRole('dialog')).toBeInTheDocument();
    });

    const rename = async () => {
        await userEvent.click(button('Carrito abandonado'));
        fireEvent.change(screen.getByLabelText('Nombre'), { target: { value: 'Otro nombre' } });
    };

    it('mientras alguien la está cambiando no se puede ver ni volver a como estaba: pisaría ese trabajo', async () => {
        overview = { suggestion: weekly(), notes: [note({ flow: cart, verdict: 'worse', actions: ['revert'] })] };
        open('flujos/fl_1');
        const strip = await screen.findByRole('region', { name: 'Mejoras' });
        expect(button('Volver a como estaba', strip)).toBeInTheDocument();
        await rename();
        await waitFor(() => expect(strip).toHaveTextContent('Tienes cambios sin guardar'));
        expect(within(strip).queryByRole('button', { name: 'Ver el cambio' })).not.toBeInTheDocument();
        expect(within(strip).queryByRole('button', { name: 'Volver a como estaba' })).not.toBeInTheDocument();
        expect(button('Entendido', strip)).toBeInTheDocument();
    });

    it('descartar el borrador también quita lo que le estabas cambiando', async () => {
        opened = detailOf(after, { has_draft: true, revision: 'r2' });
        overview = { suggestion: null, notes: [note({ id: 'fsg_1', status: 'drafted', flow: cart, verdict: null, text: 'El cambio está en el borrador.', advice: null, span: null, actions: ['dismiss'] })] };
        answer = () => {
            opened = detailOf(before, { revision: 'r3' });
            return { status: 'dismissed', suggestion: null, notes: [] };
        };
        open('flujos/fl_1');
        const strip = await screen.findByRole('region', { name: 'Mejoras' });
        await rename();
        await userEvent.click(button('Descartar', strip));
        await userEvent.click(button('Descartar', await screen.findByRole('alertdialog')));
        await waitFor(() => expect(document.querySelector('.react-flow__node[data-id="wa"]')).toBeNull());
        expect(button('Carrito abandonado')).toBeInTheDocument();
        expect(screen.queryByText('Cambios sin guardar')).not.toBeInTheDocument();
    });

    it('en el celular se aplica desde aquí, sin «Ver y ajustar»: los pasos se cambian en una computadora', async () => {
        phone = true;
        open('flujos/fl_1?mejora=fsg_1');
        const dialog = await screen.findByRole('dialog');
        await within(dialog).findByText('El recorrido');
        expect(within(dialog).queryByRole('button', { name: 'Ver y ajustar' })).not.toBeInTheDocument();
        expect(button('Aplicar', dialog)).toBeInTheDocument();
        expect(button('No, gracias', dialog)).toBeInTheDocument();
    });

    it('quien no administra el marketing entra con el enlace y no le sale nada', async () => {
        const router = open('flujos/fl_1?mejora=fsg_1', VIEWER);
        await waitFor(() => expect(router.state.location.search).toBe(''));
        expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
        expect(urls('get').filter((url) => url.includes('/suggestion'))).toEqual([]);
    });
});
