import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { ConnectionsPage } from '@/features/connections/ConnectionsPage';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n, { loadAllTexts } from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import type { SheetsOverview } from './api';
import { dropDraft, keepDraft, readDraft, type SheetExport, type SheetFix } from './exports';
import { SheetsPanel } from './SheetsPanel';

/* La tarjeta de Google Sheets en Conexiones (0.90.0): la cuenta, cada hoja y el botón que arregla la que se detuvo. */

const t = i18n.t.bind(i18n);
const workspace = (more: Partial<Workspace> = {}) =>
    ({ id: 'ws_1', name: 'Clínica Sol', locale: 'es-CO', timezone: 'America/Bogota', currency: 'COP', business_type: 'services', settings: {}, abilities: ['manageWorkspace', 'viewWorkspace'], connections: { site: 'none', channels: [], sheets: true }, ...more }) as unknown as Workspace;
const me = (admin = false) => ({ user: { id: 'usr_1', name: 'Ana', email: 'ana@example.com', locale: 'es-CO', is_platform_admin: admin }, workspaces: [], require_two_factor: false }) as never;

const account: SheetsOverview = { connected: true, status: 'active', configured: true, picker: false, account: 'clinica@gmail.com', uses: { exports: 1, broken: 0, actions: 0 }, files: [{ id: 'hoja_1', name: 'Clínica Sol' }] };
const nobody: SheetsOverview = { ...account, connected: false, status: 'none', account: null, uses: { exports: 0, broken: 0, actions: 0 }, files: [] };
const sheet = (more: Partial<SheetExport> = {}): SheetExport => ({
    id: 'shl_1',
    subject: 'leads',
    pipeline_id: null,
    form: null,
    form_id: null,
    form_key: null,
    what: 'Pacientes',
    file: { id: 'hoja_1', name: 'Clínica Sol' },
    tab: 'Pacientes',
    url: 'https://docs.google.com/spreadsheets/d/hoja_1/edit#gid=0',
    columns: [
        { key: 'name', title: 'Nombre' },
        { key: 'value', title: 'Valor' },
    ],
    status: 'on',
    closed: false,
    problem: null,
    waiting: null,
    rows: 42,
    progress: null,
    written_at: new Date().toISOString(),
    since: '2026-11-24T00:00:00-05:00',
    ...more,
});
const broken = (reason: string, text: string, fixes: SheetFix[], more: Partial<SheetExport> = {}) => sheet({ status: 'broken', problem: { reason, text, fixes }, ...more });
const preview = {
    what: 'Pacientes',
    file: 'Pacientes · Clínica Sol',
    columns: [
        { key: 'name', title: 'Nombre', kind: 'text', chosen: true },
        { key: 'value', title: 'Valor', kind: 'money', chosen: true },
        { key: 'city', title: 'Ciudad', kind: 'text', chosen: false },
    ],
    codes: ['P-4K2M'],
    rows: [['Marta Ruiz', '$ 250.000', 'Pereira']],
    counts: { 0: 0, 30: 1, 90: 1, 365: 1 },
};

function answers({ overview = account, saved = [], more = {} }: { overview?: SheetsOverview; saved?: SheetExport[]; more?: Record<string, unknown> } = {}) {
    return vi.spyOn(api, 'get').mockImplementation((path: string) => {
        if (path.includes('/preview?')) return Promise.resolve(preview);
        if (path.endsWith('/choices')) return Promise.resolve({ subjects: [{ subject: 'leads', name: 'Pacientes', pipelines: [] }], forms: [] });
        if (path.endsWith('/exports')) return Promise.resolve({ data: saved, max: 20 });
        if (path.endsWith('/sheets')) return Promise.resolve(overview);
        const other = Object.entries(more).find(([end]) => path.endsWith(end));
        return other ? Promise.resolve(other[1]) : Promise.reject(new Error(`sin respuesta: ${path}`));
    });
}

const wrap = (node: React.ReactNode, { ws = workspace(), at = '/w/ws_1/conexiones', admin = false } = {}) =>
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter initialEntries={[at]}>
                <TooltipProvider>
                    <WorkspaceContext.Provider value={{ workspace: ws, me: me(admin) }}>{node}</WorkspaceContext.Provider>
                </TooltipProvider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
const show = (highlight: string | null = null, options: Parameters<typeof wrap>[1] = {}) =>
    wrap(<SheetsPanel google={{ key: 'google', configured: false, missing: ['google.client_id'], redirect_uri: null, connections: [] }} highlight={highlight} />, options);
const press = async (name: string) => userEvent.click(await screen.findByRole('button', { name }));
const menu = async (what: string, item: string) => {
    await press(t('sheets.panel.more', { what }));
    await userEvent.click(await screen.findByRole('menuitem', { name: item }));
};
const said = () => useToasts.getState().toasts.map((x) => x.title);

beforeAll(() => loadAllTexts());
beforeEach(() => {
    dropDraft('ws_1');
    useToasts.setState({ toasts: [] });
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('Google Sheets en Conexiones: la cuenta', () => {
    it('sin conectar: para qué sirve, conectar y ver cómo queda antes de dar ningún permiso', async () => {
        answers({ overview: nobody });
        const assign = vi.fn();
        vi.stubGlobal('location', { href: 'http://localhost/', assign });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ url: 'https://accounts.google.com/o/oauth2/v2/auth?x=1' });
        show();
        await press(t('sheets.panel.preview'));
        expect(await screen.findByRole('dialog', { name: t('sheets.save.title') })).toBeInTheDocument();
        expect(post).not.toHaveBeenCalled();
        await userEvent.keyboard('{Escape}');
        await press(t('sheets.save.connect'));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/sheets/connect');
        await waitFor(() => expect(assign).toHaveBeenCalledWith('https://accounts.google.com/o/oauth2/v2/auth?x=1'));
    });

    it('si a la plataforma le falta Google: al negocio no se le ofrece conectar, y a quien la administra se le dice dónde ponerlo', async () => {
        answers({ overview: { ...nobody, configured: false } });
        show();
        expect(await screen.findByText(t('connections.hub.unavailableTitle'))).toBeInTheDocument();
        expect(screen.queryByRole('button')).toBeNull();
        expect(screen.queryByRole('link')).toBeNull();
        cleanup();
        show(null, { admin: true });
        expect(await screen.findByRole('link', { name: t('connections.configure') })).toHaveAttribute('href', expect.stringContaining('seccion=google'));
    });

    it('Google dejó de dar el permiso: un solo botón arriba, y cada hoja dice que espera', async () => {
        answers({
            overview: { ...account, connected: false, status: 'expired', uses: { exports: 2, broken: 2, actions: 0 } },
            saved: [broken('auth', 'Google dejó de dar el permiso.', ['connect']), broken('auth', 'Google dejó de dar el permiso.', ['connect'], { id: 'shl_2', what: 'Citas', tab: 'Citas' })],
        });
        show();
        expect(await screen.findAllByText(t('sheets.state.waitingAccount'))).toHaveLength(2);
        expect(screen.getAllByRole('button', { name: t('sheets.panel.fix.connect') })).toHaveLength(1);
        expect(screen.getByText(t('sheets.panel.again.expired'))).toBeInTheDocument();
    });

    it('desconectar dice qué deja de funcionar', async () => {
        answers({ overview: { ...account, uses: { exports: 3, broken: 0, actions: 1 } }, saved: [sheet()] });
        const remove = vi.spyOn(api, 'delete').mockResolvedValue({ ok: true });
        show();
        await press(t('connections.actions.disconnect'));
        const ask = await screen.findByRole('alertdialog');
        expect(ask).toHaveTextContent('Dejan de llenarse 3 hojas, que se quedan en tu Google como están.');
        expect(ask).toHaveTextContent('Tu agente con IA pierde 1 acción que usa una hoja.');
        expect(ask).toHaveTextContent('Si vuelves a conectar la misma cuenta, todo sigue solo.');
        expect(remove).not.toHaveBeenCalled();
        await userEvent.click(within(ask).getByRole('button', { name: t('connections.actions.disconnect') }));
        expect(remove).toHaveBeenCalledWith('/api/w/ws_1/sheets/connection');
        await waitFor(() => expect(said()).toEqual([t('connections.toast.disconnected')]));
    });

    it('cambiar de cuenta pregunta antes si ya hay hojas llenándose', async () => {
        answers({ saved: [sheet()] });
        const post = vi.spyOn(api, 'post').mockRejectedValue(new ApiError(422, 'sheets_connection', 'Google no contestó.'));
        show();
        await press(t('sheets.panel.account.change'));
        const ask = await screen.findByRole('alertdialog');
        expect(ask).toHaveTextContent(t('sheets.panel.account.changeBody'));
        expect(post).not.toHaveBeenCalled();
        await userEvent.click(within(ask).getByRole('button', { name: t('sheets.panel.account.change') }));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/sheets/connect');
        cleanup();
        answers({ overview: { ...account, uses: { exports: 0, broken: 0, actions: 0 }, files: [] } });
        post.mockClear();
        show();
        await press(t('sheets.panel.account.change'));
        expect(post).toHaveBeenCalledTimes(1);
    });

    it('al volver de Google sigue lo que se estaba armando, sin crear nada solo; si se cierra, no vuelve a salir', async () => {
        answers({ overview: { ...account, uses: { exports: 0, broken: 0, actions: 0 }, files: [] } });
        const post = vi.spyOn(api, 'post');
        keepDraft('ws_1', { target: { subject: 'leads' }, columns: ['value', 'name'], days: 90, from: '/w/ws_1/leads' });
        show();
        const dialog = await screen.findByRole('dialog', { name: t('sheets.save.title') });
        expect(await within(dialog).findByText('Marta Ruiz')).toBeInTheDocument();
        expect(within(dialog).getAllByRole('columnheader').map((th) => th.textContent)).toEqual(['Código', 'Valor', 'Nombre']);
        expect(within(dialog).getByRole('radio', { name: '90 días' })).toHaveAttribute('aria-checked', 'true');
        expect(post).not.toHaveBeenCalled();
        await userEvent.click(within(dialog).getByRole('button', { name: t('common.back') }));
        await userEvent.click(within(dialog).getByRole('button', { name: t('common.cancel') }));
        await waitFor(() => expect(readDraft('ws_1')).toBeNull());
        // Empezar otra vez empieza de cero.
        await press(t('sheets.save.open'));
        expect(await screen.findByText(t('sheets.save.what.title'))).toBeInTheDocument();
    });

    it('sin la cuenta conectada el borrador espera: no se abre nada encima', async () => {
        answers({ overview: nobody });
        keepDraft('ws_1', { target: { subject: 'leads' }, columns: null, days: null, from: null });
        show();
        expect(await screen.findByRole('button', { name: t('sheets.save.connect') })).toBeInTheDocument();
        expect(screen.queryByRole('dialog')).toBeNull();
        expect(readDraft('ws_1')).not.toBeNull();
    });
});

describe('Google Sheets en Conexiones: cada hoja', () => {
    it('dice qué se guarda, dónde, cuántas filas y cuándo se escribió, con la hoja a un toque', async () => {
        answers({ saved: [sheet({ tab: 'Pacientes 2' }), sheet({ id: 'shl_2', what: 'Citas', tab: 'Citas', progress: { done: 1200, total: 4000 } }), sheet({ id: 'shl_3', what: 'Ventas', status: 'off' })] });
        show('shl_2');
        expect(await screen.findByText('Clínica Sol · pestaña «Pacientes 2»')).toBeInTheDocument();
        expect(screen.getByText(/^42 filas · se escribió/)).toBeInTheDocument();
        expect(screen.getByText('Trayendo lo anterior: 1.200 de 4.000')).toBeInTheDocument();
        expect(screen.getByText('En pausa · 42 filas')).toBeInTheDocument();
        expect(screen.getAllByRole('link', { name: t('sheets.open') })[0]).toHaveAttribute('href', sheet().url);
        // La que trae el enlace de un aviso queda resaltada.
        expect(screen.getByText('Citas').closest('li')?.className).toContain('bg-brand-soft');
        expect(screen.getByText('Ventas').closest('li')?.className).not.toContain('bg-brand-soft');
    });

    it('si se detuvo: qué pasó en una línea y el botón que lo arregla', async () => {
        const get = answers({ overview: { ...account, uses: { exports: 1, broken: 1, actions: 0 } }, saved: [broken('column_missing', 'Falta la columna «Teléfono»: la borraron o le cambiaron el título.', ['column', 'drop'])] });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: sheet(), done: 'column' });
        show();
        expect(await screen.findByText(/Falta la columna «Teléfono»/)).toBeInTheDocument();
        // Con algo que arreglar no se ofrece cambiar columnas ni pausar.
        await press(t('sheets.panel.more', { what: 'Pacientes' }));
        expect((await screen.findAllByRole('menuitem')).map((i) => i.textContent)).toEqual([t('sheets.panel.stop.open')]);
        await userEvent.keyboard('{Escape}');
        const before = get.mock.calls.length;
        await press(t('sheets.panel.fix.column'));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/sheets/exports/shl_1/fix', { fix: 'column' });
        await waitFor(() => expect(said()).toEqual([t('sheets.panel.fixed.column')]));
        expect(get.mock.calls.length).toBeGreaterThan(before);
    });

    it('si el arreglo no salió, dice por qué', async () => {
        answers({ saved: [broken('gone', 'Google ya no encuentra el archivo «Clínica Sol».', ['new', 'file', 'retry'])] });
        vi.spyOn(api, 'post').mockRejectedValue(new ApiError(409, 'sheets_busy', 'Estamos escribiendo en esa hoja en este momento.'));
        show();
        await press(t('sheets.panel.fix.new'));
        await waitFor(() => expect(useToasts.getState().toasts[0]).toMatchObject({ title: t('sheets.panel.failed'), description: 'Estamos escribiendo en esa hoja en este momento.' }));
    });

    it('«Elegir otra hoja» solo sale si hay cuál: una de las que ya usa, sin ofrecer la misma', async () => {
        const gone = broken('gone', 'Google ya no encuentra el archivo «Clínica Sol».', ['new', 'file', 'retry']);
        answers({ saved: [gone] });
        show();
        expect(await screen.findByRole('button', { name: t('sheets.panel.fix.new') })).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: t('sheets.panel.fix.file') })).toBeNull();
        cleanup();
        answers({ overview: { ...account, files: [{ id: 'hoja_1', name: 'Clínica Sol' }, { id: 'hoja_2', name: 'Ventas 2026' }] }, saved: [gone] });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: sheet(), done: 'file' });
        show();
        await press(t('sheets.panel.fix.file'));
        const dialog = await screen.findByRole('dialog');
        expect(within(dialog).getAllByRole('option').map((o) => o.textContent)).toEqual(['Ventas 2026']);
        await userEvent.click(within(dialog).getByRole('button', { name: t('sheets.panel.other.action') }));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/sheets/exports/shl_1/fix', { fix: 'file', file_id: 'hoja_2' });
    });

    it('pausar y seguir', async () => {
        answers({ saved: [sheet()] });
        const patch = vi.spyOn(api, 'patch').mockResolvedValue({ data: sheet({ status: 'off' }) });
        show();
        await menu('Pacientes', t('sheets.panel.pause'));
        expect(patch).toHaveBeenCalledWith('/api/w/ws_1/sheets/exports/shl_1', { status: 'off' });
        cleanup();
        answers({ saved: [sheet({ status: 'off' })] });
        show();
        await press(t('sheets.panel.resume'));
        expect(patch).toHaveBeenLastCalledWith('/api/w/ws_1/sheets/exports/shl_1', { status: 'on' });
    });

    it('cambiar columnas: lo nuevo al final, sin mover las que ya están, y nunca ninguna', async () => {
        answers({ saved: [sheet()] });
        const patch = vi.spyOn(api, 'patch').mockResolvedValue({ data: sheet() });
        show();
        await menu('Pacientes', t('sheets.panel.columns.open'));
        const dialog = await screen.findByRole('dialog');
        await within(dialog).findByText('Marta Ruiz');
        await userEvent.click(within(dialog).getByRole('button', { name: t('sheets.save.how.columnRemove', { title: 'Nombre' }) }));
        // El orden se cambia en la hoja, no aquí.
        expect(screen.queryByRole('menuitem', { name: t('sheets.save.how.right') })).toBeNull();
        await userEvent.click(await screen.findByRole('menuitem', { name: t('sheets.save.how.remove') }));
        await userEvent.click(within(dialog).getByRole('button', { name: t('sheets.save.how.columnRemove', { title: 'Valor' }) }));
        await userEvent.click(await screen.findByRole('menuitem', { name: t('sheets.save.how.remove') }));
        await userEvent.click(within(dialog).getByRole('button', { name: t('common.save') }));
        expect(within(dialog).getByText(t('sheets.save.how.none'))).toBeInTheDocument();
        expect(patch).not.toHaveBeenCalled();
        await userEvent.click(within(dialog).getByRole('button', { name: t('sheets.save.how.add') }));
        await userEvent.click(await screen.findByRole('menuitem', { name: 'Ciudad' }));
        await userEvent.click(within(dialog).getByRole('button', { name: t('common.save') }));
        expect(patch).toHaveBeenCalledWith('/api/w/ws_1/sheets/exports/shl_1', { columns: ['city'] });
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    });

    it('dejar de guardar deja la hoja como está; si quedaron filas de quien pidió borrar sus datos, dice cuáles', async () => {
        answers({ saved: [sheet()] });
        const remove = vi.spyOn(api, 'delete').mockResolvedValue({ left: ['P-4K2M', 'P-9XQ1'] });
        show();
        await menu('Pacientes', t('sheets.panel.stop.open'));
        const ask = await screen.findByRole('alertdialog');
        expect(ask).toHaveTextContent(t('sheets.panel.stop.description'));
        await userEvent.click(within(ask).getByRole('button', { name: t('sheets.panel.stop.open') }));
        expect(remove).toHaveBeenCalledWith('/api/w/ws_1/sheets/exports/shl_1');
        expect(await screen.findByText('P-4K2M, P-9XQ1')).toBeInTheDocument();
        expect(screen.getByText(t('sheets.panel.left.title'))).toBeInTheDocument();
    });
});

describe('Google Sheets en la pantalla de Conexiones', () => {
    const page = {
        '/connections': { providers: [{ key: 'google', configured: true, missing: [], redirect_uri: null, connections: [] }], calendar_connections: 0 },
        '/connections/alerts': { data: [] },
        '/channels': { data: [], meta: {} },
        '/measurement/destinations': { destinations: [], events: [] },
    };

    it('quien administra ve la tarjeta con su estado; a los demás no se les muestra ni se pregunta', async () => {
        const get = answers({ overview: { ...account, uses: { exports: 2, broken: 1, actions: 0 } }, saved: [sheet()], more: page });
        wrap(<ConnectionsPage />);
        const name = await screen.findByRole('heading', { name: 'Google Sheets' });
        const row = name.closest('li') as HTMLElement;
        expect(await within(row).findByText('1 hoja necesita atención')).toBeInTheDocument();
        await userEvent.click(within(row).getByRole('button', { name: `${t('connections.hub.actions.fix')}: Google Sheets` }));
        expect(await screen.findByRole('dialog')).toHaveTextContent('42 filas');
        cleanup();
        get.mockClear();
        wrap(<ConnectionsPage />, { ws: workspace({ abilities: ['viewWorkspace'] }), at: '/w/ws_1/conexiones?tarjeta=sheets&hoja=shl_1' });
        expect(await screen.findByRole('heading', { name: 'Google Calendar y Outlook' })).toBeInTheDocument();
        expect(screen.queryByText('Google Sheets')).toBeNull();
        expect(screen.queryByRole('dialog')).toBeNull();
        expect(get.mock.calls.some(([path]) => path.includes('/sheets'))).toBe(false);
    });

    it('al volver de Google con la cuenta conectada se abre su tarjeta, sin pedir que elija cuentas', async () => {
        answers({ overview: { ...account, uses: { exports: 0, broken: 0, actions: 0 }, files: [] }, more: page });
        wrap(<ConnectionsPage />, { at: '/w/ws_1/conexiones?tarjeta=sheets&conexion=sheets&estado=ok&id=oac_7' });
        const side = await screen.findByRole('dialog');
        expect(await within(side).findByText('clinica@gmail.com')).toBeInTheDocument();
        expect(await within(side).findByRole('button', { name: t('sheets.save.open') })).toBeInTheDocument();
        await waitFor(() => expect(said()).toEqual([t('connections.toast.connected', { provider: 'Google Sheets' })]));
        expect(screen.getAllByRole('dialog')).toHaveLength(1);
    });
});
