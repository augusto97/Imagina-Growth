import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { useState } from 'react';
import { createMemoryRouter, Link, Outlet, RouterProvider } from 'react-router';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { UnsavedHost } from '@/components/layout/UnsavedHost';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import type { FlowDetail, FlowEntry, FlowOptions, GraphNode } from '../types';
import { FlowBuilderPage } from './FlowBuilderPage';
import { FilterRows } from './FilterRows';
import { NodePanel } from './NodePanel';
import { type FlowSettings, SettingsPanel } from './SettingsPanel';

/*
 * El borrador de una automatización (0.78.0): salir con cambios pregunta, dos pestañas no se pisan, activar dice a quién le
 * va a escribir y las listas con comas se pueden escribir.
 */

const workspace = { id: 'ws_1', name: 'Tienda', locale: 'es-CO', currency: 'COP', timezone: 'America/Bogota', abilities: ['manageMarketing'], onboarding: { business: 'store' } } as unknown as Workspace;
const options: FlowOptions = { nodes: [], events: ['order.paid'], templates: [], segments: [], flows: [], date_attributes: [], threshold_metrics: ['orders_count', 'churn_risk'] };
const detail = (patch: Partial<FlowDetail> = {}): FlowDetail => ({
    id: 'fl_1',
    name: 'Carrito',
    description: null,
    status: 'paused',
    template_key: null,
    trigger: { type: 'event', event: 'order.paid', filters: [] },
    goal: null,
    holdout_pct: 0,
    has_published: true,
    activated_at: null,
    updated_at: null,
    stats: { entered: 0, live: 0, converted: 0 },
    reentry_policy: { mode: 'once' },
    exclusions: [],
    graph: { nodes: [{ id: 'trigger', type: 'trigger', config: {} }], edges: [] },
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

let server: FlowDetail;
let entry: FlowEntry;

function wrap(children: React.ReactNode) {
    return (
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <TooltipProvider>
                <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'u' }, workspaces: [workspace] } } as never}>{children}</WorkspaceContext.Provider>
            </TooltipProvider>
        </QueryClientProvider>
    );
}

async function openBuilder() {
    vi.spyOn(api, 'get').mockImplementation(((path: string) => {
        if (path.endsWith('/options')) return Promise.resolve(options);
        if (path.endsWith('/entry')) return Promise.resolve(entry);
        if (path.endsWith('/suggestion')) return Promise.resolve({ suggestion: null, notes: [] });
        return Promise.resolve(server);
    }));
    const router = createMemoryRouter(
        [
            {
                path: '/w/:ws',
                element: (
                    <>
                        <Link to="/w/ws_1/clientes">Clientes</Link>
                        <Outlet />
                        <UnsavedHost />
                    </>
                ),
                children: [
                    { path: 'clientes', element: <p>Lista de clientes</p> },
                    { path: 'flujos', element: <p>Lista de automatizaciones</p> },
                    { path: 'flujos/:flowId', element: <FlowBuilderPage /> },
                ],
            },
        ],
        { initialEntries: ['/w/ws_1/flujos/fl_1'] },
    );
    render(wrap(<RouterProvider router={router} />));
    await screen.findByRole('button', { name: 'Carrito' });
}

/** Cambia el nombre en los ajustes: queda sin guardar. */
function rename(name: string) {
    if (!screen.queryByLabelText('Nombre')) fireEvent.click(screen.getByRole('button', { name: 'Carrito' }));
    fireEvent.change(screen.getByLabelText('Nombre'), { target: { value: name } });
}

/** El botón «Guardar» de la barra (con cambios lleva su aviso escondido). */
const save = () => screen.getAllByRole('button', { name: /^Guardar/ })[0] as HTMLElement;

const conflictError = () => new ApiError(422, 'validation', 'Alguien guardó otros cambios', { revision: 'Alguien guardó otros cambios' }, null);

beforeAll(() => {
    globalThis.ResizeObserver = class {
        observe() {}
        unobserve() {}
        disconnect() {}
    };
    // Sin tamaños (jsdom), el minimapa no se puede dibujar: pantalla de computador angosta, que no lo muestra.
    window.matchMedia = ((query: string) => ({ matches: false, media: query, addEventListener: () => undefined, removeEventListener: () => undefined })) as never;
});

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    server = detail();
    entry = { waiting: null, threshold: null };
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('salir del constructor con cambios sin guardar', () => {
    it('pregunta; «Seguir editando» se queda, «Guardar y salir» guarda primero', async () => {
        const patch = vi.spyOn(api, 'patch').mockImplementation((() => Promise.resolve(detail({ name: 'Carritos', revision: 'r2', has_draft: true }))));
        await openBuilder();
        rename('Carritos');
        fireEvent.click(screen.getByRole('link', { name: 'Clientes' }));
        const dialog = await screen.findByRole('alertdialog');
        expect(dialog.textContent).toContain('Tienes cambios sin guardar');
        fireEvent.click(within(dialog).getByRole('button', { name: 'Seguir editando' }));
        await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());
        expect(screen.getByLabelText<HTMLInputElement>('Nombre').value).toBe('Carritos');

        fireEvent.click(screen.getByRole('link', { name: 'Clientes' }));
        fireEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Guardar y salir' }));
        await screen.findByText('Lista de clientes');
        expect(patch.mock.calls[0]?.[1]).toMatchObject({ name: 'Carritos', base_revision: 'r1' });
    });

    it('«Salir sin guardar» sale, y sin cambios no pregunta', async () => {
        const patch = vi.spyOn(api, 'patch');
        await openBuilder();
        rename('Otra');
        fireEvent.click(screen.getByRole('link', { name: 'Clientes' }));
        fireEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Salir sin guardar' }));
        await screen.findByText('Lista de clientes');
        expect(patch).not.toHaveBeenCalled();
        cleanup();

        await openBuilder();
        fireEvent.click(screen.getByRole('link', { name: 'Clientes' }));
        await screen.findByText('Lista de clientes');
    });
});

describe('dos pestañas con la misma automatización', () => {
    it('no guarda encima en silencio: muestra lo que hay ahora o guarda lo suyo a propósito', async () => {
        const patch = vi.spyOn(api, 'patch').mockRejectedValueOnce(conflictError()).mockRejectedValueOnce(conflictError());
        await openBuilder();
        rename('Lo mío');
        fireEvent.click(save());
        const dialog = await screen.findByRole('alertdialog');
        expect(dialog.textContent).toContain('Alguien guardó otros cambios aquí');

        server = detail({ name: 'Lo de la otra', revision: 'r2' });
        fireEvent.click(within(dialog).getByRole('button', { name: 'Ver lo que hay ahora' }));
        await waitFor(() => expect(screen.getByLabelText<HTMLInputElement>('Nombre').value).toBe('Lo de la otra'));
        expect(screen.queryByRole('alertdialog')).toBeNull();

        fireEvent.change(screen.getByLabelText('Nombre'), { target: { value: 'Lo mío' } });
        fireEvent.click(save());
        const again = await screen.findByRole('alertdialog');
        expect(patch.mock.calls[1]?.[1]).toMatchObject({ base_revision: 'r2' });
        patch.mockResolvedValueOnce(detail({ name: 'Lo mío', revision: 'r3' }));
        fireEvent.click(within(again).getByRole('button', { name: 'Guardar lo mío encima' }));
        await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());
        expect(patch.mock.calls[2]?.[1]).toMatchObject({ name: 'Lo mío' });
        expect(patch.mock.calls[2]?.[1]).not.toHaveProperty('base_revision');
    });
});

describe('activar', () => {
    it('sin nadie esperando ni cumpliendo la cifra, activa de una', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue(detail({ status: 'active' }));
        await openBuilder();
        fireEvent.click(screen.getByRole('button', { name: 'Activar' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/flows/fl_1/activate'));
    });

    it('dice cuántas quedaron a medias y cuántas entrarían, con su costo, y propone no escribirles', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue(detail({ status: 'active' }));
        entry = {
            waiting: { people: 14, since: '2026-11-18T16:00:00+00:00' },
            threshold: { people: 312, whatsapp: 280, whatsapp_cost: { usd: 3.5, local: 14000, currency: 'COP', fx: null } },
        };
        await openBuilder();
        fireEvent.click(screen.getByRole('button', { name: 'Activar' }));
        const dialog = await screen.findByRole('dialog');
        const text = dialog.textContent;
        expect(text).toContain('14 personas quedaron a medias');
        expect(text).toContain('312 personas ya cumplen esta cifra hoy');
        expect(text).toContain('a las 280 que lo aceptaron cuesta unos $14.000');
        expect(within(dialog).getByRole<HTMLInputElement>('radio', { name: /Terminar con ellas/ }).checked).toBe(true);
        expect(within(dialog).getByRole<HTMLInputElement>('radio', { name: /Solo quienes la cumplan desde ahora/ }).checked).toBe(true);
        expect(post).not.toHaveBeenCalled();
        fireEvent.click(within(dialog).getByRole('button', { name: 'Activar' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/flows/fl_1/activate', { waiting: 'finish', only_new: true }));
    });
});

describe('publicar una activa', () => {
    it('con una cifra nueva en el disparador, dice a cuántas metería antes de publicar', async () => {
        server = detail({ status: 'active', has_draft: true, draft_version: 2, pending: ['trigger'], trigger: { type: 'threshold', metric: 'orders_count', operator: 'gte', value: 1 } });
        entry = { waiting: null, threshold: { people: 900, whatsapp: 0, whatsapp_cost: null } };
        const post = vi.spyOn(api, 'post').mockResolvedValue(detail({ status: 'active', revision: 'r2' }));
        await openBuilder();
        fireEvent.click(screen.getByRole('button', { name: 'Publicar' }));
        fireEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Publicar' }));
        const dialog = await screen.findByRole('dialog', { name: 'Antes de publicar' });
        expect(dialog.textContent).toContain('900 personas ya cumplen esta cifra hoy');
        expect(post).not.toHaveBeenCalled();
        fireEvent.click(within(dialog).getByRole('radio', { name: /Que entren todas/ }));
        fireEvent.click(within(dialog).getByRole('button', { name: 'Publicar' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/flows/fl_1/publish', { migrate: false, only_new: false, base_revision: 'r1' }));
    });
});

describe('escribir listas y cifras', () => {
    function Panel({ node: start }: { node: GraphNode }) {
        const [node, setNode] = useState(start);
        return (
            <>
                <NodePanel node={node} options={options} issues={[]} readOnly={false} webhookSecret={null} onChange={(config) => setNode({ ...node, config })} onDelete={() => undefined} />
                <output>{JSON.stringify(node.config)}</output>
            </>
        );
    }
    /** Escribe letra por letra, como una persona. */
    const type = (input: HTMLInputElement, text: string) => {
        for (const letter of text) fireEvent.change(input, { target: { value: input.value + letter } });
    };
    const saved = () => JSON.parse(screen.getByRole('status').textContent) as Record<string, unknown>;

    it('dos etiquetas, una con espacio; se ordena al salir del campo', () => {
        render(wrap(<Panel node={{ id: 'n1', type: 'tag', config: { add: [], remove: [] } }} />));
        const add = screen.getByLabelText<HTMLInputElement>(/^Agregar etiquetas/);
        type(add, 'vip, cliente frecuente, ');
        expect(add.value).toBe('vip, cliente frecuente, ');
        expect(saved().add).toEqual(['vip', 'cliente frecuente']);
        fireEvent.blur(add);
        expect(add.value).toBe('vip, cliente frecuente');
    });

    it('dos destinatarios en el aviso al equipo y varios valores en un filtro', () => {
        render(wrap(<Panel node={{ id: 'n1', type: 'notify_team', config: { channel: 'email', recipients: [] } }} />));
        type(screen.getByLabelText<HTMLInputElement>(/^Otros destinos/), 'ana@x.co, luis@x.co');
        expect(saved().recipients).toEqual(['ana@x.co', 'luis@x.co']);
        cleanup();

        const onChange = vi.fn();
        render(wrap(<FilterRows value={[{ prop: 'order.payment_method.id', operator: 'in', value: ['cod'] }]} disabled={false} onChange={onChange} />));
        fireEvent.change(screen.getByLabelText('Valor'), { target: { value: 'cod, envia' } });
        expect(onChange).toHaveBeenLastCalledWith([{ prop: 'order.payment_method.id', operator: 'in', value: ['cod', 'envia'] }]);
    });

    it('«0.7» en el disparador por riesgo de abandono', () => {
        const start: FlowSettings = { name: 'x', description: '', trigger: { type: 'threshold', metric: 'churn_risk', operator: 'gte', value: null }, goal: null, reentry_policy: { mode: 'once' }, exclusions: [], holdout_pct: 0 };
        function Settings() {
            const [value, setValue] = useState(start);
            return (
                <>
                    <SettingsPanel flowId="fl_1" value={value} options={options} readOnly={false} errors={{}} webhookUrl={null} onChange={setValue} />
                    <output>{JSON.stringify(value.trigger)}</output>
                </>
            );
        }
        render(wrap(<Settings />));
        type(screen.getByLabelText<HTMLInputElement>('Valor'), '0.7');
        expect(saved().value).toBe(0.7);
    });
});

/** Un borrador que pone una etiqueta al pagar un pedido. */
const draftGraph = {
    nodes: [
        { id: 'trigger', type: 'trigger', config: {} },
        { id: 'tag', type: 'tag', config: { add: ['vip'] } },
    ],
    edges: [{ from: 'trigger', to: 'tag', branch: null }],
};
const draftFlow = (patch: Partial<FlowDetail> = {}) => detail({ status: 'draft', current_version: null, has_published: false, has_draft: true, draft_version: 1, graph: draftGraph, ...patch });

describe('la primera vez (0.84.0, M16)', () => {
    it('un solo botón lleno, «Publicar y activar», que muestra antes qué va a pasar', async () => {
        server = draftFlow();
        const post = vi.spyOn(api, 'post').mockResolvedValue(draftFlow({ status: 'active', activated: true, revision: 'r2' }));
        await openBuilder();
        expect(screen.queryByRole('button', { name: 'Publicar' })).toBeNull();
        expect(screen.queryByRole('button', { name: 'Activar' })).toBeNull();
        expect(screen.queryByRole('button', { name: 'Resultados' })).toBeNull();

        fireEvent.click(screen.getByRole('button', { name: 'Publicar y activar' }));
        const sheet = await screen.findByRole('dialog', { name: 'Carrito' });
        expect(sheet.textContent).toContain('Qué va a hacer');
        expect(sheet.textContent).toContain('No le escribe a nadie.');
        expect(post).not.toHaveBeenCalled();
        const confirm = within(sheet).getByRole<HTMLButtonElement>('button', { name: 'Publicar y activar' });
        await waitFor(() => expect(confirm.disabled).toBe(false));
        fireEvent.click(confirm);
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/flows/fl_1/publish', { activate: true, base_revision: 'r1' }));
    });

    it('con el teclado, «Saltar a los pasos» es lo primero y lleva al primer paso (revisión M28)', async () => {
        server = draftFlow();
        await openBuilder();
        const skip = screen.getByRole('button', { name: 'Saltar a los pasos' });
        const header = skip.closest('header') as HTMLElement;
        expect(header.querySelector('a, button')).toBe(skip);
        fireEvent.click(skip);
        expect(document.activeElement?.classList.contains('react-flow__node')).toBe(true);
    });

    it('un borrador ya publicado que nunca se activó también muestra antes qué va a salir, y si falta el canal lo dice ahí', async () => {
        server = draftFlow({ has_draft: false, current_version: { id: 'flv_1', version: 1, published_at: '2026-12-01T10:00:00Z' }, missing_channels: ['email'] });
        const post = vi.spyOn(api, 'post');
        await openBuilder();
        fireEvent.click(screen.getByRole('button', { name: 'Activar' }));
        const sheet = await screen.findByRole('dialog', { name: 'Carrito' });
        expect(sheet.textContent).toContain('Le falta el correo');
        expect(within(sheet).getByRole('link', { name: 'Ir a Conexiones' }).getAttribute('href')).toBe('/w/ws_1/conexiones');
        expect(within(sheet).getByRole<HTMLButtonElement>('button', { name: 'Activar' }).disabled).toBe(true);
        expect(post).not.toHaveBeenCalled();
    });

    it('si le falta algo, no abre la hoja: abre ese paso', async () => {
        server = draftFlow({ issues: { tag: ['Escribe al menos una etiqueta.'] } });
        await openBuilder();
        fireEvent.click(screen.getByRole('button', { name: 'Publicar y activar' }));
        expect(await screen.findByRole('button', { name: 'Quitar paso' })).toBeTruthy();
        expect(screen.queryByRole('dialog')).toBeNull();
    });

    it('en blanco guía en vez de contar pendientes', async () => {
        server = draftFlow({ trigger: { type: null }, graph: { nodes: [{ id: 'trigger', type: 'trigger', config: {} }], edges: [] }, issues: { trigger: ['Elige cuándo empieza.'], '': ['Agrega al menos un paso.'] } });
        await openBuilder();
        expect(screen.getByRole('button', { name: 'Primero: elige cuándo empieza' })).toBeTruthy();
        expect(screen.queryByText(/pendientes para publicar/)).toBeNull();
        expect(screen.getByLabelText<HTMLSelectElement>('Cuándo empieza').value).toBe('');
    });

    it('sin cambios por publicar no dice «Listo para publicar», y los avisos se revisan al editar sin guardar', async () => {
        server = detail({ status: 'active', graph: draftGraph });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ issues: { tag: ['Escribe al menos una etiqueta.'] }, waits_for_meta: false });
        await openBuilder();
        expect(screen.queryByText('Listo para publicar')).toBeNull();
        expect(screen.queryByRole('button', { name: 'Publicar' })).toBeNull();
        rename('Otro nombre');
        expect(await screen.findByRole('button', { name: /1 pendiente para publicar/ }, { timeout: 3000 })).toBeTruthy();
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/flows/fl_1/check', expect.objectContaining({ trigger: { type: 'event', event: 'order.paid', filters: [] } }));
    });
});
