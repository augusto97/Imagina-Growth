import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter, useLocation } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { ResumeAction } from '@/features/connections/ResumeAction';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { forgetTab } from '@/lib/tabMemory';
import { useToasts } from '@/stores/toast';
import { ActionsPart } from '../Actions';
import type { AgentAction } from '../actions';
import type { AgentSettings } from '../types';
import type { GalleryApp, SheetTable, TableColumn } from './types';

/* «Nueva acción» de punta a punta (0.90.0, docs/diseno/conexiones-abiertas.md §2.3, §2.4 y §3), con la API simulada. */

const t = i18n.t.bind(i18n);
const g = (key: string, values?: Record<string, unknown>): string => t(`actionGallery.${key}`, values ?? {});

const workspaceWith = (abilities: string[]) =>
    ({ id: 'ws_1', name: 'Ferretería El Roble', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active', role: 'owner', abilities, capabilities: { store: false, services: false }, connections: { sheets: true } }) as unknown as Workspace;
const admin = workspaceWith(['viewWorkspace', 'useInbox', 'manageInbox', 'manageWorkspace']);

const settings = { skills: { actions: true } } as unknown as AgentSettings;

/* ---- Lo que contesta el hub ---- */

const SHEET = { file_id: 'hoja_1', file_name: 'Lista de precios', tab_id: 0, tab_name: 'Materiales' };

const column = (index: number, title: string, lookup: TableColumn['lookup'], append: Partial<TableColumn['append']> = {}): TableColumn => ({
    index,
    letter: 'ABCDEFG'[index] ?? 'Z',
    title,
    n: 1,
    of: 1,
    filled: 2,
    lookup,
    append: { source: 'field', type: 'string', required: true, ...append },
});

const prices: SheetTable = {
    empty: false,
    header_row: 0,
    titled: true,
    title_rows: [{ row: 0, text: 'Producto · Precio · Costo' }],
    columns: [column(0, 'Producto', 'name'), column(1, 'Precio', 'say'), column(2, 'Costo', 'private')],
    rows: [
        { row: 2, cells: ['Cemento gris 50 kg', '$ 32.000', '27.350'] },
        { row: 3, cells: ['Arena de río', '$ 90.000', '61.000'] },
    ],
    total: 2,
    carried: 0,
    cut: false,
    wide: false,
    read_at: new Date().toISOString(),
};

const orders: SheetTable = {
    ...prices,
    title_rows: [{ row: 0, text: 'Fecha · Cliente · Producto · Estado' }],
    columns: [column(0, 'Fecha', null, { source: 'date' }), column(1, 'Cliente', null, { source: 'name' }), column(2, 'Producto', 'name'), column(3, 'Estado', 'say', { source: null })],
    rows: [{ row: 2, cells: ['24/12/2026', 'Ana Ruiz', 'Cemento gris', 'Entregado'] }],
    total: 1,
};

const slack: GalleryApp = {
    key: 'slack',
    app: 'Slack',
    name: 'Avisar en Slack',
    does: 'Le avisa a tu equipo en un canal cuando un cliente pide algo que no puede esperar.',
    group: 'team',
    icon: 'megaphone',
    search: ['mensaje', 'canal', 'notificación'],
    kind: 'write',
    needs: null,
    other: null,
    steps: [{ text: 'Entra a **Incoming Webhooks** y copia la dirección.', url: 'https://docs.slack.dev/x' }],
    after: [],
    inputs: [
        {
            key: 'direccion',
            type: 'address',
            secret: true,
            optional: false,
            generate: false,
            label: 'La dirección que te dio Slack',
            help: null,
            placeholder: null,
            default: null,
            max: 2000,
            host: null,
            search: null,
            after: null,
            with: null,
            pattern: '^https://hooks\\.slack\\.com/services/T[A-Za-z0-9]+/B[A-Za-z0-9]+/[A-Za-z0-9]+$',
            wrong: 'Esa no es la dirección del canal para avisos.',
            manual: null,
        },
    ],
    when: 'Cuando haya que atender pronto.',
    fields: [{ key: 'motivo', label: 'Qué necesita', type: 'string', required: true, description: 'En una frase.', from_customer: false, example: 'Quiere que lo llamen', fixed: false }],
    texts: [{ key: 'mensaje', label: 'El mensaje que llega al canal', default: '{{contacto.nombre}}: {{motivo}}', max: 1000, lines: 4, optional: false }],
    columns: null,
    confirm: 'Voy a avisarle al equipo:',
    done: 'Listo, ya le avisé al equipo.',
    test: 'Llega de verdad al canal.',
    success: 'Slack lo recibió. Míralo en tu canal.',
    example: 'ok',
};
const HOOK = 'https://hooks.slack.com/services/T1/B1/secreta99';

const action = (patch: Partial<AgentAction>): AgentAction => ({
    id: 'aga_1',
    key: 'buscar_precio',
    type: 'sheet_lookup',
    system: 'Lista de precios',
    detail: { sheet: { ...SHEET, url: 'https://docs.google.com/spreadsheets/d/hoja_1/edit#gid=0' }, columns: [{ title: 'Producto', n: 1, of: 1, search: true }, { title: 'Precio', n: 1, of: 1, search: false }], header_row: 0, hidden: 1, problem: null },
    name: 'Buscar precios',
    kind: 'read',
    permission: 'alone',
    mode: 'alone',
    status: 'active',
    when: 'Cuando pregunten por un precio.',
    fields: [],
    request: null,
    auth_type: 'none',
    auth_header: null,
    auth_configured: false,
    auth_hint: null,
    response_fields: [],
    confirm_template: null,
    done_template: null,
    tested_at: new Date().toISOString(),
    test_result: { ok: true, http_status: null, ms: 120, error: null },
    tested_current: true,
    uses_30d: 4,
    last_used_at: null,
    ...patch,
} as AgentAction);

/** Lo que contesta una ruta: un valor, un error o una función con lo que se mandó. */
type Reply = unknown;

/** Cada ruta contesta lo suyo. */
function hub({ get = {}, post = {}, put = {}, actions = [], connected = true }: { get?: Record<string, Reply>; post?: Record<string, Reply>; put?: Record<string, Reply>; actions?: AgentAction[]; connected?: boolean } = {}) {
    const answer = (map: Record<string, Reply>, path: string, body: Record<string, unknown> = {}) => {
        const key = Object.keys(map).find((k) => path.includes(k));
        if (key === undefined) return Promise.reject(new Error(`sin respuesta: ${path}`));
        const reply = map[key];
        const value: unknown = typeof reply === 'function' ? (reply as (b: Record<string, unknown>) => unknown)(body) : reply;
        return value instanceof Error ? Promise.reject(value) : Promise.resolve(value);
    };
    const reads: Record<string, Reply> = {
        ...get,
        '/agent/actions': { actions, limits: { max: 20, used: actions.length }, variables: ['contacto.nombre', 'contacto.telefono', 'contacto.correo', 'conversacion.id', 'conversacion.enlace', 'fecha.hoy'] },
        '/agent/action-gallery': get['/agent/action-gallery'] ?? { apps: [slack] },
        '/agent/apps': { apps: [], limits: { apps: 10, connected: 0, tools: 15, on: 0 }, loose: false },
        '/sheet-actions/table': get['/sheet-actions/table'] ?? { table: prices },
        '/sheets/files/': { file: { id: SHEET.file_id, name: SHEET.file_name, url: 'https://docs.google.com/spreadsheets/d/hoja_1/edit', tabs: [{ id: 0, name: 'Materiales' }] } },
        '/sheets': { connected, account: connected ? 'ferreteria@gmail.com' : null, files: connected ? [{ id: SHEET.file_id, name: SHEET.file_name }] : [] },
    };
    const spyGet = vi.spyOn(api, 'get').mockImplementation((path: string) => answer(reads, path));
    const spyPost = vi.spyOn(api, 'post').mockImplementation((path: string, body?: unknown) => answer(post, path, body as Record<string, unknown>));
    const spyPut = vi.spyOn(api, 'put').mockImplementation((path: string, body?: unknown) => answer(put, path, body as Record<string, unknown>));
    return { get: spyGet, post: spyPost, put: spyPut };
}

/** Dónde quedó la persona. */
function Place() {
    const at = useLocation();
    return <output data-testid="place">{`${at.pathname}${at.search}`}</output>;
}
const place = (): string => screen.getByTestId('place').textContent;

function show(node: ReactNode = <ActionsPart s={settings} set={() => undefined} />, { at = '/w/ws_1/bandeja/agente?seccion=atiende&parte=acciones', workspace = admin } = {}) {
    return render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}>
            <MemoryRouter initialEntries={[at]}>
                <WorkspaceContext.Provider value={{ workspace, me: {} } as never}>
                    <TooltipProvider>
                        {node}
                        <Place />
                    </TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

const open = async (card: string) => {
    await userEvent.click((await screen.findAllByRole('button', { name: t('agent.actions.new') }))[0] as HTMLElement);
    await userEvent.click(await screen.findByRole('button', { name: card }));
};
const press = (name: string | RegExp) => userEvent.click(screen.getByRole('button', { name }));
const pickSheet = async () => userEvent.selectOptions(await screen.findByLabelText(t('sheets.file')), SHEET.file_id);
const lastBody = (spy: { mock: { calls: unknown[][] } }, path: string) => spy.mock.calls.filter(([p]) => String(p).endsWith(path)).at(-1)?.[1] as Record<string, unknown> | undefined;

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
    forgetTab();
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('Nueva acción', () => {
    it('es una lista con sus grupos y un buscador, y las dos que sirven para lo demás están siempre', async () => {
        hub();
        show();
        await userEvent.click((await screen.findAllByRole('button', { name: t('agent.actions.new') }))[0] as HTMLElement);
        const box = await screen.findByRole('dialog');
        expect(await within(box).findByRole('button', { name: 'Avisar en Slack' })).toBeTruthy();
        for (const card of ['sheet_lookup', 'sheet_append', 'mcp', 'own']) expect(within(box).getByRole('button', { name: g(`cards.${card}.name`) })).toBeTruthy();

        // Con sus palabras, sin tildes y en cualquier orden.
        const search = within(box).getByRole('searchbox', { name: g('list.search') });
        await userEvent.type(search, 'canal notificacion');
        expect(within(box).getByRole('button', { name: 'Avisar en Slack' })).toBeTruthy();
        expect(within(box).queryByRole('button', { name: g('cards.sheet_lookup.name') })).toBeNull();
        await userEvent.clear(search);
        await userEvent.type(search, 'contabilidad');
        expect(within(box).getByText(g('list.noneFor', { text: 'contabilidad' }))).toBeTruthy();
        expect(within(box).getByRole('button', { name: g('cards.mcp.name') })).toBeTruthy();
        expect(within(box).getByRole('button', { name: g('cards.own.name') })).toBeTruthy();

        await userEvent.clear(search);
        await userEvent.click(within(box).getByRole('button', { name: g('groups.team') }));
        expect(within(box).getByRole('button', { name: 'Avisar en Slack' })).toBeTruthy();
        expect(within(box).queryByRole('button', { name: g('cards.sheet_append.name') })).toBeNull();
    });

    it('si la plataforma todavía no puede conectar Google, las de hojas no salen', async () => {
        hub();
        show(undefined, { workspace: { ...admin, connections: { ...admin.connections, sheets: false } } as Workspace });
        await userEvent.click((await screen.findAllByRole('button', { name: t('agent.actions.new') }))[0] as HTMLElement);
        const box = await screen.findByRole('dialog');
        expect(await within(box).findByRole('button', { name: 'Avisar en Slack' })).toBeTruthy();
        for (const card of ['sheet_lookup', 'sheet_append']) expect(within(box).queryByRole('button', { name: g(`cards.${card}.name`) })).toBeNull();
        for (const card of ['mcp', 'own']) expect(within(box).getByRole('button', { name: g(`cards.${card}.name`) })).toBeTruthy();
    });

    it('las hojas se pueden usar aunque la lista de apps no cargue', async () => {
        hub({ get: { '/agent/action-gallery': new ApiError(500, 'x', 'No se pudo.') } });
        show();
        await userEvent.click((await screen.findAllByRole('button', { name: t('agent.actions.new') }))[0] as HTMLElement);
        expect(await screen.findByRole('button', { name: g('cards.sheet_lookup.name') })).toBeTruthy();
        expect(await screen.findByRole('button', { name: t('common.retry') })).toBeTruthy();
    });

    it('«Tu propio sistema» es el editor de siempre y «Otra app» abre la suya, con su dirección', async () => {
        hub();
        show();
        await open(g('cards.own.name'));
        expect(await screen.findByLabelText(t('agent.actions.fields.name'))).toBeTruthy();
        cleanup();

        hub();
        show();
        await open(g('cards.mcp.name'));
        await waitFor(() => expect(place()).toContain('app=nueva'));
        expect(await screen.findByRole('dialog', { name: 'Conectar otra app' })).toBeTruthy();
    });
});

describe('Buscar en una hoja', () => {
    it('de la hoja a la prueba: propone lo público, tacha lo demás y se activa cuando salió bien', async () => {
        const spies = hub({
            post: {
                '/sheet-actions/search': { ok: true, found: true, level: 'contains', total: 1, titles: ['Producto', 'Precio'], rows: [['Cemento gris 50 kg', '$ 32.000']], alike: [], minutes: null, cut: false, removed: false },
                '/sheet-actions': (body: Record<string, unknown>) => ({ action: action({ status: body.activate ? 'active' : 'draft' }) }),
            },
        });
        show();
        await open(g('cards.sheet_lookup.name'));
        // Seguir sin elegir la hoja dice qué falta, y no antes.
        expect(screen.queryByText(g('problems.pickSheet'))).toBeNull();
        await press(g('foot.buttons.next'));
        expect(await screen.findByText(g('problems.pickSheet'))).toBeTruthy();
        await pickSheet();
        expect(await screen.findByRole('table', { name: g('sheet.look') })).toBeTruthy();

        await press(g('foot.buttons.next'));
        expect(await screen.findByRole('heading', { name: g('columns.lookup.title') })).toBeTruthy();
        const said = screen.getByRole('group', { name: g('say.what') });
        expect(within(said).getByRole<HTMLInputElement>('checkbox', { name: /Precio/ }).checked).toBe(true);
        expect(within(said).getByRole<HTMLInputElement>('checkbox', { name: /Costo/ }).checked).toBe(false);
        // Lo que no se marca sale tachado, y se dice también a quien no lo ve.
        expect(screen.getByRole('columnheader', { name: `Costo ${g('preview.off')}` })).toBeTruthy();

        await press(g('foot.buttons.next'));
        await userEvent.type(await screen.findByLabelText(g('search.label')), 'cemento gris');
        await press(g('search.run'));
        const chat = await screen.findByRole('group', { name: g('search.chat') });
        expect(chat.textContent).toContain('Cemento gris 50 kg');
        expect(chat.textContent).toContain('Precio: $ 32.000');
        const sent = lastBody(spies.post, '/sheet-actions/search');
        expect(sent?.query).toBe('cemento gris');
        expect(JSON.stringify(sent)).not.toContain('Costo');

        await press(g('foot.buttons.activate'));
        await waitFor(() => expect(lastBody(spies.post, '/sheet-actions')).toMatchObject({ activate: true, type: 'sheet_lookup', sheet: SHEET, columns: [{ title: 'Producto', search: true }, { title: 'Precio', search: false }] }));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(useToasts.getState().toasts.at(-1)?.title).toBe(t('agent.actions.activated'));
    });

    it('sin la prueba no se activa, pero se puede guardar en borrador', async () => {
        const spies = hub({ post: { '/sheet-actions': { action: action({ status: 'draft' }) } } });
        show();
        await open(g('cards.sheet_lookup.name'));
        await pickSheet();
        await screen.findByRole('table', { name: g('sheet.look') });
        await press(g('foot.buttons.next'));
        await press(g('foot.buttons.next'));
        await screen.findByLabelText(g('search.label'));
        expect(screen.getByRole<HTMLButtonElement>('button', { name: g('foot.buttons.activate') }).disabled).toBe(true);
        expect(screen.getByText(g('foot.untested'))).toBeTruthy();
        await press(g('foot.buttons.draft'));
        await waitFor(() => expect(lastBody(spies.post, '/sheet-actions')).toMatchObject({ activate: false }));
    });

    it('sin Google conectado lleva a conectarlo y, al volver, sigue donde iba', async () => {
        hub({ connected: false });
        show();
        await open(g('cards.sheet_lookup.name'));
        expect((await screen.findByRole('link', { name: t('sheets.connect.action') })).getAttribute('href')).toBe('/w/ws_1/conexiones?tarjeta=sheets');
        await waitFor(() => expect(window.sessionStorage.length).toBeGreaterThan(0));
        cleanup();

        // En Conexiones.
        show(<ResumeAction />, { at: '/w/ws_1/conexiones?tarjeta=sheets' });
        const back = screen.getByRole('link', { name: t('connections.resumeAction.go') }).getAttribute('href') ?? '';
        expect(back).toContain('nueva=sheet_lookup');
        cleanup();

        hub();
        show(undefined, { at: back });
        expect(await screen.findByText(g('pending.resumed'))).toBeTruthy();
        expect(await screen.findByLabelText(t('sheets.file'))).toBeTruthy();
        // Se dice al llegar; al seguir, ya no hace falta.
        await pickSheet();
        await screen.findByRole('table', { name: g('sheet.look') });
        await press(g('foot.buttons.next'));
        expect(screen.queryByText(g('pending.resumed'))).toBeNull();
        // Cerrarla a propósito es dejarla: ya no queda nada a medias.
        await userEvent.keyboard('{Escape}');
        await userEvent.click(await screen.findByRole('button', { name: t('ui.discard.discard') }));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(place()).not.toContain('nueva');
        expect(screen.queryByText(g('pending.body'))).toBeNull();
    });

    it('la columna que ya no está se cambia por la de ahora desde el botón de su tarjeta', async () => {
        const broken = action({
            down: { since: new Date().toISOString(), until: new Date(Date.now() + 3_600_000).toISOString(), retrying: false, error: 'changed', http_status: null, check: 'La columna «Precio» ya no está.' },
            detail: { ...action({}).detail, problem: { reason: 'column', text: 'La columna «Precio» ya no está.', fix: 'columns' } },
        });
        const now = { ...prices, columns: [column(0, 'Producto', 'name'), column(1, 'Valor', 'say'), column(2, 'Costo', 'private')] };
        const spies = hub({
            actions: [broken],
            get: { '/sheet-actions/table': { table: now } },
            post: { '/sheet-actions/search': { ok: true, found: true, level: 'equal', total: 1, titles: ['Producto', 'Valor'], rows: [['Arena de río', '$ 90.000']], alike: [], minutes: null, cut: false, removed: false } },
            put: { '/sheet-actions/aga_1': { action: action({}) } },
        });
        show();
        await userEvent.click(await screen.findByRole('button', { name: g('fix.columns') }));
        expect(await screen.findByText(g('gone.title', { count: 1, list: '«Precio»' }))).toBeTruthy();
        await userEvent.selectOptions(screen.getByLabelText(g('gone.instead', { title: 'Precio' })), 'Valor');
        expect(screen.queryByText(g('gone.title', { count: 1, list: '«Precio»' }))).toBeNull();
        await press(g('foot.buttons.test'));
        await userEvent.type(await screen.findByLabelText(g('search.label')), 'arena');
        await press(g('search.run'));
        await screen.findByRole('group', { name: g('search.chat') });
        await press(g('foot.buttons.resume'));
        await waitFor(() => expect(lastBody(spies.put, '/sheet-actions/aga_1')).toMatchObject({ activate: true, columns: [{ title: 'Producto', search: true }, { title: 'Valor', search: false }] }));
    });
});

describe('Anotar en una hoja', () => {
    it('dice qué va en cada columna, escribe una de prueba, la quita y se activa', async () => {
        const spies = hub({
            get: { '/sheet-actions/table': { table: orders } },
            post: {
                '/sheet-actions/unnote': { removed: true },
                '/sheet-actions/note': (body: Record<string, unknown>) => ({ ok: true, row: [{ title: 'Producto', value: 'Cemento gris' }], asks: 'Voy a anotar esto:', code: body.write ? 'PRUEBA-AB12' : null }),
                '/sheet-actions': { action: action({ type: 'sheet_append' }) },
            },
        });
        show();
        await open(g('cards.sheet_append.name'));
        await pickSheet();
        await screen.findByRole('table', { name: g('sheet.look') });
        await press(g('foot.buttons.next'));
        const source = (title: string) => screen.getByLabelText<HTMLSelectElement>(new RegExp(`^${title}`), { selector: 'select' });
        await waitFor(() => expect(source('Fecha').value).toBe('date'));
        expect(source('Cliente').value).toBe('name');
        expect(source('Producto').value).toBe('field');
        // El estado lo llena el negocio: queda en «Nada».
        expect(source('Estado').value).toBe('');

        await press(g('foot.buttons.next'));
        await press(g('note.look'));
        expect(await screen.findByText(g('note.rowLook'))).toBeTruthy();
        // Verla sin escribir no comprueba que se pueda anotar.
        expect(screen.getByRole<HTMLButtonElement>('button', { name: g('foot.buttons.activate') }).disabled).toBe(true);
        await press(g('note.write'));
        expect(await screen.findByText(g('note.writtenBody', { code: 'PRUEBA-AB12' }))).toBeTruthy();
        expect(lastBody(spies.post, '/sheet-actions/note')).toMatchObject({ write: true, values: { producto: 'Cemento gris' } });
        await press(g('note.remove'));
        expect(await screen.findByText(g('note.goneTitle'))).toBeTruthy();
        expect(lastBody(spies.post, '/sheet-actions/unnote')).toMatchObject({ code: 'PRUEBA-AB12' });

        await press(g('foot.buttons.activate'));
        await waitFor(() => expect(lastBody(spies.post, '/sheet-actions')).toMatchObject({ activate: true, type: 'sheet_append', done_template: 'Listo, quedó anotado. Tu código es {{respuesta.Código}}.' }));
    });

    it('lo que contestó la prueba se trae a la vista: en el celular queda debajo de los botones de guardar', async () => {
        const seen: string[] = [];
        // jsdom no trae `scrollIntoView`.
        const proto = Element.prototype as Partial<Element>;
        proto.scrollIntoView = function (this: Element) {
            seen.push(this.textContent);
        };
        try {
            hub({
                get: { '/sheet-actions/table': { table: orders } },
                post: { '/sheet-actions/note': (body: Record<string, unknown>) => ({ ok: true, row: [{ title: 'Producto', value: 'Cemento gris' }], asks: '', code: body.write ? 'PRUEBA-AB12' : null }) },
            });
            show();
            await open(g('cards.sheet_append.name'));
            await pickSheet();
            await screen.findByRole('table', { name: g('sheet.look') });
            await press(g('foot.buttons.next'));
            await press(g('foot.buttons.next'));
            await screen.findByRole('button', { name: g('note.write') });
            seen.length = 0;
            await press(g('note.look'));
            await screen.findByText(g('note.rowLook'));
            expect(seen).toHaveLength(1);
            await press(g('note.write'));
            await screen.findByText(g('note.writtenTitle'));
            expect(seen).toHaveLength(2);
            expect(seen[1]).toContain(g('note.writtenTitle'));
        } finally {
            delete proto.scrollIntoView;
        }
    });

    it('en una pestaña vacía se empieza con unas columnas ya pensadas', async () => {
        const spies = hub({
            get: { '/sheet-actions/table': { table: { ...orders, empty: true, columns: [], rows: [], total: 0, title_rows: [] } } },
            post: { '/sheet-actions/note': { ok: true, row: [{ title: 'Producto', value: 'Prueba' }], asks: '', code: null } },
        });
        show();
        await open(g('cards.sheet_append.name'));
        await pickSheet();
        expect(await screen.findByText(g('sheet.emptyAppend'))).toBeTruthy();
        await press(g('foot.buttons.next'));
        await userEvent.click(await screen.findByRole('button', { name: new RegExp(`^${g('start.names.orders')}`) }));
        expect(screen.getAllByDisplayValue(g('start.columns.product')).length).toBeGreaterThan(0);
        expect(screen.getByText(g('fill.asked', { count: 3, max: 8 }))).toBeTruthy();
        // Sin filas de donde sacar un ejemplo, la prueba ya viene llena: se puede probar de una vez.
        await press(g('foot.buttons.next'));
        await press(g('note.look'));
        await screen.findByText(g('note.rowLook'));
        const { values } = lastBody(spies.post, '/sheet-actions/note') as { values: Record<string, unknown> };
        expect(values).toMatchObject({ producto: g('try.sample') });
    });
});

describe('Una app de la lista', () => {
    it('lo mal pegado se dice con las palabras de esa app; con la prueba bien, se activa', async () => {
        const spies = hub({
            post: {
                '/app-actions/test': { ok: true, text: slack.success, warning: null, after: [], open: null, values: {}, found: null, http_status: 200, ms: 90, asks: 'Voy a avisarle al equipo:', problem: null },
                '/app-actions': { action: action({ type: 'http' }) },
            },
        });
        show();
        await open('Avisar en Slack');
        const address = await screen.findByLabelText('La dirección que te dio Slack');
        await userEvent.type(address, 'https://miempresa.slack.com/archives/C1');
        expect(await screen.findByText('Esa no es la dirección del canal para avisos.')).toBeTruthy();
        await userEvent.clear(address);
        await userEvent.type(address, HOOK);
        expect(screen.queryByText('Esa no es la dirección del canal para avisos.')).toBeNull();

        await press(g('foot.buttons.next'));
        expect((await screen.findByLabelText<HTMLTextAreaElement>('El mensaje que llega al canal')).value).toBe('{{contacto.nombre}}: {{motivo}}');
        expect(screen.getByText(/Cliente de prueba: Quiere que lo llamen/)).toBeTruthy();
        await press(g('foot.buttons.next'));
        await press(g('try.run'));
        expect(await screen.findByText(slack.success)).toBeTruthy();
        expect(lastBody(spies.post, '/app-actions/test')).toMatchObject({ inputs: { direccion: HOOK }, values: { motivo: 'Quiere que lo llamen' } });
        await press(g('foot.buttons.activate'));
        await waitFor(() => expect(lastBody(spies.post, '/app-actions')).toMatchObject({ activate: true, template: 'slack' }));
        // Una clave no se guarda en el navegador.
        const kept = Array.from({ length: window.sessionStorage.length }, (_, i) => window.sessionStorage.getItem(window.sessionStorage.key(i) ?? ''));
        expect(kept.join(' ')).not.toContain('secreta99');
    });

    it('si esa app dice que no, cuenta qué revisar y el botón lleva a donde se cambia', async () => {
        hub({ post: { '/app-actions/test': { ok: false, text: null, warning: null, after: [], open: null, values: {}, found: null, http_status: 404, ms: 90, asks: null, problem: { reason: 'webhook_off', text: 'En Slack apagaron o borraron esa dirección.', fix: 'address' } } } });
        show();
        await open('Avisar en Slack');
        await userEvent.type(await screen.findByLabelText('La dirección que te dio Slack'), HOOK);
        await press(g('foot.buttons.next'));
        await press(g('foot.buttons.next'));
        await press(g('try.run'));
        expect(await screen.findByText('En Slack apagaron o borraron esa dirección.')).toBeTruthy();
        expect(screen.getByRole<HTMLButtonElement>('button', { name: g('foot.buttons.activate') }).disabled).toBe(true);
        await press(g('fix.address'));
        expect(await screen.findByLabelText('La dirección que te dio Slack')).toBeTruthy();
    });

    it('en una tabla, la prueba propone algo que sí está en ella, y no llega lo que no se marcó', async () => {
        const airtable: GalleryApp = {
            ...slack,
            key: 'airtable_buscar',
            app: 'Airtable',
            name: 'Buscar en Airtable',
            kind: 'read',
            inputs: slack.inputs.map((i) => ({ ...i, label: 'La dirección de tu tabla' })),
            fields: [{ key: 'busca', label: 'Qué busca', type: 'string', required: true, description: '', from_customer: false, example: 'cemento', fixed: true }],
            texts: [],
            columns: { mode: 'say', reads: true, start: [], types: {} },
            confirm: null,
            done: null,
        };
        const spies = hub({
            get: { '/agent/action-gallery': { apps: [airtable] } },
            post: {
                '/app-actions/options': { columns: [{ title: 'Costo', type: null, usable: true, guess: 'private' }, { title: 'Servicio', type: null, usable: true, guess: 'name' }], rows: [['41000', 'Corte de cabello']], empty: null, options: [], manual: false },
                '/app-actions/test': { ok: true, text: null, warning: null, after: [], open: null, values: { Servicio: 'Corte de cabello' }, found: true, http_status: 200, ms: 90, asks: null, problem: null },
            },
        });
        show();
        await open('Buscar en Airtable');
        await userEvent.type(await screen.findByLabelText('La dirección de tu tabla'), HOOK);
        await press(g('foot.buttons.next'));
        await screen.findByRole('group', { name: g('say.what') });
        await press(g('foot.buttons.next'));
        expect((await screen.findByLabelText<HTMLInputElement>('Qué busca')).value).toBe('Corte de cabello');
        await press(g('try.run'));
        await screen.findByText(g('try.ok', { app: 'Airtable' }));
        expect(lastBody(spies.post, '/app-actions/test')).toMatchObject({ values: { busca: 'Corte de cabello' }, columns: [{ title: 'Servicio', search: true }] });
    });

    it('la que ya existe no muestra su clave y deja cambiarle el nombre sin volver a probar', async () => {
        const kept = action({
            type: 'http',
            kind: 'write',
            permission: 'customer',
            mode: 'customer',
            name: 'Avisar en Slack',
            done_template: 'Listo.',
            fields: [{ key: 'motivo', label: 'Qué necesita', type: 'string', required: true, description: 'En una frase.', from_customer: false }],
            detail: { app: 'Slack', template: 'slack', icon: 'megaphone', setup: { inputs: {}, texts: { mensaje: '{{motivo}}' }, columns: [] }, saved: { direccion: 'ta99' }, address_kept: true, problem: null },
        });
        const spies = hub({ actions: [kept], put: { '/app-actions/aga_1': { action: kept } } });
        show();
        await userEvent.click(await screen.findByRole('button', { name: t('agent.actions.edit') }));
        expect(await screen.findByText(g('connect.savedEnd', { end: 'ta99' }))).toBeTruthy();
        await userEvent.click(screen.getByRole('button', { name: new RegExp(g('steps.test')) }));
        // Ya se usa: el permiso se cambia aquí con el mismo selector de la lista, sin guardar lo demás.
        await userEvent.click(await screen.findByRole('button', { name: 'Cómo usa «Avisar en Slack»: Le pide confirmación al cliente' }));
        spies.put.mockResolvedValueOnce({ items: [], alone_understood: true, can_manage: true, action: { ...kept, permission: 'team', mode: 'team' } });
        await userEvent.click(await screen.findByRole('menuitemradio', { name: /^Le pregunta a tu equipo/ }));
        await waitFor(() => expect(lastBody(spies.put, '/agent/permissions/aga_1')).toEqual({ mode: 'team' }));
        expect(await screen.findByRole('button', { name: 'Cómo usa «Avisar en Slack»: Le pregunta a tu equipo' })).toBeTruthy();
        const name = await screen.findByLabelText(g('finish.name'));
        await userEvent.clear(name);
        await userEvent.type(name, 'Avisar a ventas');
        await press(g('foot.buttons.save'));
        await waitFor(() => expect(lastBody(spies.put, '/app-actions/aga_1')).toMatchObject({ name: 'Avisar a ventas', activate: false, inputs: { direccion: '' } }));
    });
});

describe('la lista de acciones', () => {
    it('dice con qué hoja trabaja, y «Leer ahora» no espera los cinco minutos', async () => {
        const spies = hub({ actions: [action({})], post: { '/actions/aga_1/refresh': { ok: true, problem: null, action: action({}) } } });
        show();
        expect((await screen.findByRole('link', { name: /Lista de precios, pestaña Materiales/ })).getAttribute('href')).toContain('docs.google.com');
        await press(g('card.readNow'));
        await waitFor(() => expect(spies.post).toHaveBeenCalledWith(expect.stringContaining('/actions/aga_1/refresh')));
        await waitFor(() => expect(useToasts.getState().toasts.at(-1)?.title).toBe(g('card.readDone')));
    });

    it('una pausada por su hoja también se arregla en Google: se lee otra vez y vuelve a usarse', async () => {
        const down = { since: new Date().toISOString(), until: new Date(Date.now() + 3_600_000).toISOString(), retrying: false, error: 'changed', http_status: null, check: 'La columna «Precio» ya no está.' };
        const paused = (fix: 'columns' | 'connect') => action({ down, detail: { ...action({}).detail, problem: { reason: 'column', text: 'La columna «Precio» ya no está.', fix } } });
        const spies = hub({ actions: [paused('columns')], post: { '/actions/aga_1/refresh': { ok: true, problem: null, action: action({}) } } });
        show();
        expect(await screen.findByRole('button', { name: g('fix.columns') })).toBeTruthy();
        await press(g('card.readNow'));
        await waitFor(() => expect(spies.post).toHaveBeenCalledWith(expect.stringContaining('/actions/aga_1/refresh')));
        cleanup();

        // Sin la cuenta conectada, leerla no arregla nada.
        hub({ actions: [paused('connect')] });
        show();
        expect(await screen.findByRole('link', { name: g('fix.connect') })).toBeTruthy();
        expect(screen.queryByRole('button', { name: g('card.readNow') })).toBeNull();
    });

    it('quien no administra la ve y no la puede cambiar', async () => {
        const { get } = hub({ actions: [action({})] });
        show(undefined, { workspace: workspaceWith(['viewWorkspace', 'useInbox', 'manageInbox']) });
        await userEvent.click(await screen.findByRole('button', { name: t('agent.actions.view') }));
        const box = await screen.findByRole('dialog');
        expect(within(box).getByText('Cuando pregunten por un precio.')).toBeTruthy();
        expect(within(box).queryByRole('button', { name: g('foot.buttons.save') })).toBeNull();
        expect(get.mock.calls.some(([path]) => path.includes('sheet-actions') || path.includes('action-gallery'))).toBe(false);
    });

    it('volver a la lista con algo hecho pregunta antes', async () => {
        hub();
        show();
        await open(g('cards.sheet_lookup.name'));
        await pickSheet();
        await screen.findByRole('table', { name: g('sheet.look') });
        await press(g('back'));
        const sure = await screen.findByRole('alertdialog');
        await userEvent.click(within(sure).getByRole('button', { name: g('leave.go') }));
        expect(await screen.findByRole('searchbox', { name: g('list.search') })).toBeTruthy();
    });
});
