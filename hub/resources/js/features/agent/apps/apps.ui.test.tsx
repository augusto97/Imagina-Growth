import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, useLocation } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import type { AgentAppDetail, AgentAppSummary, AppTool } from './apps';
import { AppsSection } from './AppsSection';
import { appDetail, appField, appSummary, appTool, INVOICE, toolAction } from './fixtures';

/* Conectar otra app y elegir qué usa el agente (0.90.0, docs/diseno/conexiones-abiertas.md §4), con la API simulada. */

const LIMITS = { apps: 10, connected: 1, tools: 15, on: 0 };
const leave = vi.fn();

function Address() {
    return <output data-testid="address">{useLocation().search}</output>;
}

/** Lo que contesta el hub: la lista y una app (que cambia con lo que se prende). */
function hub({ apps = [], detail, limits = LIMITS, loose = false }: { apps?: AgentAppSummary[]; detail?: AgentAppDetail; limits?: typeof LIMITS; loose?: boolean } = {}) {
    return vi.spyOn(api, 'get').mockImplementation((path: string) => {
        if (path.endsWith('/agent/apps')) return Promise.resolve({ apps, limits, loose });
        if (detail && path.endsWith(`/agent/apps/${detail.id}`)) return Promise.resolve({ app: detail });
        return Promise.reject(new ApiError(404, 'not_found', 'No existe'));
    });
}

function show(at = '', abilities = ['viewWorkspace', 'useInbox', 'manageWorkspace']) {
    const workspace = { id: 'ws_1', name: 'Tienda', locale: 'es-CO', timezone: 'America/Bogota', currency: 'COP', abilities, capabilities: {} } as unknown as Workspace;
    const client = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: 60_000 }, mutations: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={[`/w/ws_1/bandeja/agente?seccion=atiende&parte=acciones${at}`]}>
                <WorkspaceContext.Provider value={{ workspace, me: {} as never }}>
                    <TooltipProvider>
                        <AppsSection />
                    </TooltipProvider>
                    <Address />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
    return userEvent.setup({ delay: null });
}

const address = () => screen.getByTestId('address').textContent;
const refused = (field: string, text: string, reason = 'auth') => new ApiError(422, 'validation', text, { [field]: text }, { message: text, reason, errors: { [field]: [text] } });
const rowOf = async (name: string) => (await screen.findByText(name)).closest('li') as HTMLElement;
/** El selector del permiso en el formulario de una herramienta: el mismo de las demás acciones. */
const permission = () => screen.getByRole('button', { name: /^Cómo la usa / });

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
    leave.mockReset();
    vi.stubGlobal('location', { href: window.location.href, origin: window.location.origin, pathname: window.location.pathname, search: '', hash: '', assign: leave });
});

afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('las apps conectadas', () => {
    it('sin ninguna no ocupa lugar', async () => {
        const get = hub();
        show();
        await waitFor(() => expect(get).toHaveBeenCalled());
        await waitFor(() => expect(screen.queryByText('Apps conectadas')).toBeNull());
    });

    it('dice de cada una lo que más importa y cuántas van prendidas entre todas', async () => {
        hub({
            apps: [
                appSummary({ on: 3, tools_count: 24 }),
                appSummary({ id: 'apg_2', name: 'Make', service: 'make', host: 'mcp.make.com', status: 'login', problem_text: 'Make ya no nos deja entrar.' }),
                appSummary({ id: 'apg_3', name: 'n8n', service: 'n8n', host: 'flujos.negocio.co', status: 'down' }),
                appSummary({ id: 'apg_4', name: 'Notion', service: 'notion', host: 'mcp.notion.com', changed: 2 }),
                appSummary({ id: 'apg_5', name: 'Bodega', service: 'other', host: 'mcp.bodega.co' }),
            ],
            limits: { ...LIMITS, connected: 5, on: 3 },
        });
        show();
        expect(await screen.findByText('3 de 15 prendidas')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: /Zapier.*mcp\.zapier\.com.*3 prendidas de 24/ })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: /Make.*Ya no nos deja entrar/ })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: /n8n.*No está contestando/ })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: /Notion.*2 cambiaron: revísalas/ })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: /Bodega.*Nada prendido/ })).toBeInTheDocument();
    });

    it('quien no administra las ve pero no las abre', async () => {
        const get = hub({ apps: [appSummary({ on: 1 })], detail: appDetail() });
        show('&app=apg_1', ['useInbox']);
        expect(await screen.findByText('Zapier')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /Zapier/ })).toBeNull();
        expect(screen.queryByRole('dialog')).toBeNull();
        expect(get).toHaveBeenCalledTimes(1);
    });

    it('si el proveedor de IA no entendió una, dice que está contestando sin ellas y qué hacer', async () => {
        hub({ apps: [appSummary()], loose: true });
        show();
        expect(await screen.findByText('Tu agente está contestando sin tus apps')).toBeInTheDocument();
        expect(screen.getByText(/Apaga la última que prendiste/)).toBeInTheDocument();
    });
});

describe('conectar', () => {
    it('con Zapier: dice de dónde sale la clave, la manda y abre la app con todo apagado', async () => {
        const detail = appDetail();
        hub({ detail });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ app: detail });
        const user = show('&app=nueva');
        const box = await screen.findByRole('dialog', { name: 'Conectar otra app' });
        expect(within(box).queryByRole('button', { name: 'Conectar' })).toBeNull();
        await user.click(within(box).getByRole('radio', { name: /Zapier/ }));
        expect(within(box).getByText(/toca «Add MCP server» y elige «Other»/)).toBeInTheDocument();
        expect(within(box).getByText(/«API token»/)).toBeInTheDocument();
        await user.click(within(box).getByRole('button', { name: 'Conectar' }));
        expect(within(box).getByText('Pega la clave.')).toBeInTheDocument();
        expect(post).not.toHaveBeenCalled();
        const key = within(box).getByLabelText('La clave de Zapier');
        expect(key).toHaveAttribute('type', 'password');
        await user.type(key, 'clave-secreta');
        await user.click(within(box).getByRole('button', { name: 'Conectar' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/apps', { service: 'zapier', link: 'clave-secreta' }));
        expect(await screen.findByRole('dialog', { name: 'Zapier' })).toBeInTheDocument();
        expect(await screen.findByText('Todo está apagado')).toBeInTheDocument();
        expect(address()).toContain('app=apg_1');
        // Ni una clave a la vista: no queda en la página ni en la dirección.
        expect(document.body.innerHTML).not.toContain('clave-secreta');
        expect(address()).not.toContain('clave');
    });

    it('si la app pide una clave, aparece el campo con el foco y no se pierde el enlace', async () => {
        hub();
        const post = vi.spyOn(api, 'post').mockResolvedValue({ needs: 'key', service: 'other', name: 'mcp.bodega.co', host: 'mcp.bodega.co' });
        const user = show('&app=nueva');
        await user.click(await screen.findByRole('radio', { name: /Otra app/ }));
        expect(screen.queryByLabelText('La clave')).toBeNull();
        await user.type(screen.getByLabelText('El enlace'), 'https://mcp.bodega.co/mcp');
        await user.click(screen.getByRole('button', { name: 'Conectar' }));
        const key = await screen.findByLabelText('La clave');
        expect(screen.getByText('mcp.bodega.co pide una clave para entrar.')).toBeInTheDocument();
        await waitFor(() => expect(key).toHaveFocus());
        await user.click(screen.getByRole('button', { name: 'Conectar' }));
        expect(await screen.findByText('Pega la clave.')).toBeInTheDocument();
        expect(post).toHaveBeenCalledTimes(1);
        await user.type(key, 'k1');
        await user.click(screen.getByRole('button', { name: 'Conectar' }));
        await waitFor(() => expect(post).toHaveBeenLastCalledWith('/api/w/ws_1/agent/apps', { service: 'other', link: 'https://mcp.bodega.co/mcp', key: 'k1' }));
    });

    it('en n8n van el enlace y la clave que se le puso, también si va en un encabezado propio', async () => {
        const detail = appDetail([], { name: 'n8n', service: 'n8n' });
        hub({ detail });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ app: detail });
        const user = show('&app=nueva');
        await user.click(await screen.findByRole('radio', { name: /n8n/ }));
        expect(screen.getByText(/«Production URL»/)).toBeInTheDocument();
        await user.type(screen.getByLabelText('El enlace de n8n'), 'https://flujos.negocio.co/mcp/abc');
        await user.type(screen.getByLabelText(/^La clave de n8n/), 'k1');
        await user.click(screen.getByText('La clave va en un encabezado con otro nombre'));
        await user.type(screen.getByLabelText('Nombre del encabezado'), 'X-Api-Key');
        await user.click(screen.getByRole('button', { name: 'Conectar' }));
        await waitFor(() => expect(post).toHaveBeenLastCalledWith('/api/w/ws_1/agent/apps', { service: 'n8n', link: 'https://flujos.negocio.co/mcp/abc', key: 'k1', header: 'X-Api-Key' }));
    });

    it('lo que no sirvió se dice al lado del campo', async () => {
        hub();
        vi.spyOn(api, 'post').mockRejectedValue(refused('link', 'Ese es el enlace de prueba de n8n.', 'gone'));
        const user = show('&app=nueva');
        await user.click(await screen.findByRole('radio', { name: /n8n/ }));
        await user.type(screen.getByLabelText('El enlace de n8n'), 'https://flujos.negocio.co/mcp-test/abc');
        await user.click(screen.getByRole('button', { name: 'Conectar' }));
        expect(await screen.findByText('Ese es el enlace de prueba de n8n.')).toBeInTheDocument();
        expect(screen.getByLabelText('El enlace de n8n')).toHaveAttribute('aria-invalid', 'true');
    });

    it('con Make se entra con la cuenta: se abre su pantalla', async () => {
        hub();
        const post = vi.spyOn(api, 'post').mockResolvedValue({ url: 'https://www.make.com/oauth/authorize?state=x' });
        const user = show('&app=nueva');
        await user.click(await screen.findByRole('radio', { name: /Make/ }));
        expect(screen.getByText(/no espera más de 15 segundos/)).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Entrar con mi cuenta de Make' }));
        await waitFor(() => expect(leave).toHaveBeenCalledWith('https://www.make.com/oauth/authorize?state=x'));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/apps/login', { service: 'make' });
    });

    it('si se queda en la página (tenía algo sin guardar), el botón vuelve a servir', async () => {
        vi.useFakeTimers({ shouldAdvanceTime: true });
        hub();
        vi.spyOn(api, 'post').mockResolvedValue({ url: 'https://www.make.com/oauth/authorize?state=x' });
        const user = show('&app=nueva');
        await user.click(await screen.findByRole('radio', { name: /Make/ }));
        const enter = screen.getByRole('button', { name: 'Entrar con mi cuenta de Make' });
        await user.click(enter);
        await waitFor(() => expect(leave).toHaveBeenCalledTimes(1));
        // Mientras se abre la otra página sigue ocupado.
        expect(enter).toHaveAttribute('aria-busy', 'true');
        await act(() => vi.advanceTimersByTimeAsync(10_000));
        expect(enter).not.toHaveAttribute('aria-busy');
        await user.click(enter);
        await waitFor(() => expect(leave).toHaveBeenCalledTimes(2));
    });

    it('con Notion también se puede usar una clave', async () => {
        const detail = appDetail([], { id: 'apg_1', name: 'Notion', service: 'notion' });
        hub({ detail });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ app: detail });
        const user = show('&app=nueva');
        await user.click(await screen.findByRole('radio', { name: /Notion/ }));
        await user.click(screen.getByRole('button', { name: 'Tengo una clave' }));
        await user.type(screen.getByLabelText('La clave de Notion'), 'ntn_1');
        await user.click(screen.getByRole('button', { name: 'Conectar' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/apps', { service: 'notion', key: 'ntn_1' }));
    });

    it('otra app que pide entrar con la cuenta: el botón cambia y el enlace va con él', async () => {
        hub();
        const post = vi.spyOn(api, 'post').mockImplementation((path: string) =>
            Promise.resolve(path.endsWith('/login') ? { url: 'https://cuentas.bodega.co/entrar' } : { needs: 'login', service: 'other', name: 'mcp.bodega.co', host: 'mcp.bodega.co' }),
        );
        const user = show('&app=nueva');
        await user.click(await screen.findByRole('radio', { name: /Otra app/ }));
        await user.type(screen.getByLabelText('El enlace'), 'https://mcp.bodega.co/mcp');
        await user.click(screen.getByRole('button', { name: 'Conectar' }));
        expect(await screen.findByText('mcp.bodega.co pide entrar con tu cuenta.')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Entrar con mi cuenta' }));
        await waitFor(() => expect(leave).toHaveBeenCalledWith('https://cuentas.bodega.co/entrar'));
        expect(post).toHaveBeenLastCalledWith('/api/w/ws_1/agent/apps/login', { service: 'other', link: 'https://mcp.bodega.co/mcp' });
    });

    it('si no deja entrar con la cuenta desde aquí, queda la clave', async () => {
        hub();
        const post = vi.spyOn(api, 'post').mockImplementation((path: string) =>
            path.endsWith('/login') ? Promise.reject(refused('link', 'Notion pide entrar con tu cuenta, pero no deja hacerlo desde aquí. Si te da una clave, úsala.', 'no_login')) : Promise.resolve({ app: appDetail() }),
        );
        const user = show('&app=nueva');
        await user.click(await screen.findByRole('radio', { name: /Notion/ }));
        await user.click(screen.getByRole('button', { name: 'Entrar con mi cuenta de Notion' }));
        expect(await screen.findByText(/Si te da una clave, úsala/)).toBeInTheDocument();
        await user.type(screen.getByLabelText('La clave de Notion'), 'k');
        await user.click(screen.getByRole('button', { name: 'Conectar' }));
        await waitFor(() => expect(post).toHaveBeenLastCalledWith('/api/w/ws_1/agent/apps', { service: 'notion', key: 'k' }));
        expect(leave).not.toHaveBeenCalled();
    });

    it('cerrar sin conectar no pregunta nada si no se escribió nada, y pregunta si se pegó algo', async () => {
        hub();
        const user = show('&app=nueva');
        await user.click(await screen.findByRole('radio', { name: /n8n/ }));
        await user.type(screen.getByLabelText('El enlace de n8n'), 'https://x.co');
        await user.click(screen.getByRole('button', { name: 'Cerrar' }));
        expect(await screen.findByRole('alertdialog')).toBeInTheDocument();
        await user.click(within(screen.getByRole('alertdialog')).getByRole('button', { name: /Seguir/ }));
        await user.clear(screen.getByLabelText('El enlace de n8n'));
        await user.click(screen.getByRole('button', { name: 'Cerrar' }));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(address()).toBe('?seccion=atiende&parte=acciones');
    });

    it('con el máximo de apps dice qué hacer en vez de dejar intentarlo', async () => {
        hub({ limits: { ...LIMITS, connected: 10 } });
        show('&app=nueva');
        expect(await screen.findByText(/Ya tienes 10 apps conectadas/)).toBeInTheDocument();
        expect(screen.queryByRole('radio')).toBeNull();
    });
});

describe('la vuelta de entrar con la cuenta', () => {
    it('bien: abre la app y lo dice una vez, con la dirección limpia', async () => {
        hub({ apps: [appSummary({ name: 'Make' })], detail: appDetail([appTool()], { name: 'Make', service: 'make' }) });
        show('&app=apg_1&entrada=ok');
        expect(await screen.findByRole('dialog', { name: 'Make' })).toBeInTheDocument();
        await waitFor(() => expect(useToasts.getState().toasts.map((x) => x.title)).toEqual(['Listo: Make está conectada.']));
        expect(address()).toBe('?seccion=atiende&parte=acciones&app=apg_1');
    });

    it('si dijo que no, vuelve a la misma app con lo que pasó y puede intentarlo otra vez', async () => {
        hub();
        show('&entrada=cancelada&servicio=make');
        const box = await screen.findByRole('dialog', { name: 'Conectar otra app' });
        expect(within(box).getByText('No diste el permiso en Make. Cuando quieras, inténtalo otra vez.')).toBeInTheDocument();
        expect(within(box).getByRole('button', { name: 'Entrar con mi cuenta de Make' })).toBeInTheDocument();
        expect(address()).toBe('?seccion=atiende&parte=acciones&app=nueva');
    });

    it('si no se pudo volver a entrar a una que ya estaba, lo dice en ella', async () => {
        hub({ apps: [appSummary({ status: 'login' })], detail: appDetail([], { status: 'login', auth: 'login', problem: 'auth', problem_text: 'Zapier ya no nos deja entrar con tu cuenta. Vuelve a entrar.' }) });
        show('&app=apg_1&entrada=error&motivo=lenta');
        const box = await screen.findByRole('dialog', { name: 'Zapier' });
        expect(await within(box).findByText(/tardó demasiado en contestar/)).toBeInTheDocument();
    });
});

describe('una app', () => {
    const put = (detail: AgentAppDetail) => vi.spyOn(api, 'put').mockResolvedValue({ app: detail, limits: LIMITS });

    it('prende una por una: con la propuesta escrita, y dice qué significa que la use sola', async () => {
        const on = { ...INVOICE, action: toolAction({ id: 'aga_2', name: 'Crear factura', kind: 'write', permission: 'alone' }) };
        hub({ apps: [appSummary()], detail: appDetail() });
        const send = put(appDetail([appTool(), on]));
        const user = show('&app=apg_1');
        const row = await rowOf('Crear factura');
        expect(within(row).getByText('«Create an invoice for a customer.»')).toBeInTheDocument();
        await user.click(within(row).getByRole('button', { name: 'Prender «Crear factura»' }));

        expect(await screen.findByRole('dialog', { name: 'Crear factura' })).toBeInTheDocument();
        expect(screen.getByLabelText('Cuándo la usa')).toHaveValue('Cuando haga falta crear factura y ya tengas los datos.');
        expect(permission()).toHaveTextContent('Le pregunta a tu equipo');
        expect(screen.queryByText('Nadie lo revisa antes')).toBeNull();
        await user.click(permission());
        // Apagarla es no prenderla: no se ofrece aquí.
        expect(screen.queryByRole('menuitemradio', { name: /^Apagada/ })).toBeNull();
        await user.click(await screen.findByRole('menuitemradio', { name: /^La usa sola/ }));
        expect(screen.getByText('Nadie lo revisa antes')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Prender' }));
        await waitFor(() => expect(send).toHaveBeenCalledTimes(1));
        expect(send.mock.calls[0]?.[0]).toBe('/api/w/ws_1/agent/apps/apg_1/tools');
        expect(send.mock.calls[0]?.[1]).toMatchObject({ tool: 'create_invoice', on: true, seen: 'h2', permission: 'alone', data: { customer_email: { from: 'email' } } });
        // Vuelve a la lista, con ella prendida, y ofrece probarla.
        expect(await screen.findByRole('dialog', { name: 'Zapier' })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Cambiar «Crear factura»' })).toBeInTheDocument();
        const told = useToasts.getState().toasts.at(-1);
        expect(told?.title).toBe('Prendida. Tu agente ya la puede usar.');
        told?.action?.onClick();
        await waitFor(() => expect(address()).toBe('?seccion=probar'));
    });

    it('la que solo consulta no ofrece pedirle confirmación al cliente; si cambia algo, propone preguntar', async () => {
        hub({ apps: [appSummary()], detail: appDetail() });
        const user = show('&app=apg_1');
        await user.click(await screen.findByRole('button', { name: 'Prender «Buscar pedidos»' }));
        expect(permission()).toHaveTextContent('La usa sola');
        await user.click(permission());
        expect((await screen.findAllByRole('menuitemradio')).map((o) => o.querySelector('span > span')?.textContent)).toEqual(['La usa sola', 'Le pregunta a tu equipo']);
        await user.keyboard('{Escape}');
        await user.click(screen.getByRole('radio', { name: 'Cambia algo' }));
        expect(permission()).toHaveTextContent('Le pregunta a tu equipo');
        await user.click(permission());
        expect(await screen.findByRole('menuitemradio', { name: /^Le pide confirmación al cliente/ })).toBeInTheDocument();
    });

    it('en una prendida, el permiso se cambia en la lista con el mismo selector', async () => {
        const detail = appDetail([appTool({ action: toolAction() })]);
        const get = hub({ apps: [appSummary({ on: 1 })], detail });
        const send = vi.spyOn(api, 'put').mockResolvedValue({ items: [], alone_understood: true, can_manage: true, action: { id: 'aga_1', name: 'Buscar pedidos' } });
        const user = show('&app=apg_1');
        const row = await rowOf('Buscar pedidos');
        expect(within(row).getByText('Solo consulta · 4 usos en 30 días')).toBeInTheDocument();
        const asked = get.mock.calls.filter(([path]) => path.endsWith('/agent/apps/apg_1')).length;
        await user.click(within(row).getByRole('button', { name: 'Cómo usa «Buscar pedidos»: La usa sola' }));
        await user.click(await screen.findByRole('menuitemradio', { name: /^Le pregunta a tu equipo/ }));
        await waitFor(() => expect(send).toHaveBeenCalledWith('/api/w/ws_1/agent/permissions/aga_1', { mode: 'team' }));
        expect(useToasts.getState().toasts.at(-1)?.title).toBe('«Buscar pedidos»: Le pregunta a tu equipo');
        // Lo que se ve de la app se pone al día.
        await waitFor(() => expect(get.mock.calls.filter(([path]) => path.endsWith('/agent/apps/apg_1')).length).toBeGreaterThan(asked));
    });

    it('quién pone cada dato: el agente, la ficha o siempre lo mismo', async () => {
        const detail = appDetail([{ ...INVOICE, fields: [...INVOICE.fields, appField({ key: 'status', label: 'Estado', type: 'enum', type_text: 'Una opción de la lista', options: ['draft', 'sent'], from_contact: false })] }]);
        hub({ apps: [appSummary()], detail });
        const send = put(detail);
        const user = show('&app=apg_1');
        await user.click(await screen.findByRole('button', { name: 'Prender «Crear factura»' }));
        // Sin abrirlo ya se sabe de dónde sale cada uno.
        expect(screen.getByText('En el chat: Valor, Etiquetas, Estado · De la ficha: Correo del cliente')).toBeInTheDocument();
        await user.click(screen.getByText('Los 4 datos que pide'));
        const from = (label: string) => within(screen.getByRole('group', { name: label })).getByLabelText('Quién lo pone');
        expect(from('Correo del cliente')).toHaveValue('email');
        expect(within(from('Valor')).queryByRole('option', { name: /ficha/ })).toBeNull();
        expect(within(from('Etiquetas')).getAllByRole('option')).toHaveLength(1);
        await user.selectOptions(from('Estado'), 'fixed');
        await user.click(screen.getByRole('button', { name: 'Prender' }));
        expect(await screen.findByText('Escribe qué va siempre aquí.')).toBeInTheDocument();
        expect(send).not.toHaveBeenCalled();
        // El foco queda en lo que falta y, al corregirlo, nada se cierra ni se pierde el campo.
        const always = screen.getByLabelText('Qué va siempre');
        await waitFor(() => expect(always).toHaveFocus());
        await user.selectOptions(always, 'draft');
        expect(always).toBeInTheDocument();
        expect(always.closest('details')?.open).toBe(true);
        await user.click(screen.getByRole('button', { name: 'Prender' }));
        await waitFor(() => expect(send.mock.calls[0]?.[1]).toMatchObject({ data: { status: { from: 'fixed', value: 'draft' }, amount: { from: 'agent' } } }));
    });

    it('si lo que falta está en los datos, los abre', async () => {
        const detail = appDetail([{ ...INVOICE, action: toolAction({ id: 'aga_2', kind: 'write', permission: 'team', fill: { amount: { from: 'fixed', value: 5 } } }) }]);
        hub({ apps: [appSummary({ on: 1 })], detail });
        vi.spyOn(api, 'put').mockRejectedValue(refused('data.amount.value', '«Valor» tiene que ser un número.', 'validation'));
        const user = show('&app=apg_1');
        await user.click(await screen.findByRole('button', { name: 'Cambiar «Buscar pedidos»' }));
        const fold = screen.getByText('Los 3 datos que pide').closest('details');
        expect(fold?.open).toBe(false);
        expect(screen.getByText('En el chat: Correo del cliente, Etiquetas · Siempre igual: Valor')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Guardar' }));
        expect(await screen.findByText('«Valor» tiene que ser un número.')).toBeInTheDocument();
        expect(fold?.open).toBe(true);
    });

    it('si la app la cambió mientras la miraba, la muestra como está ahora sin borrar lo escrito', async () => {
        const now = { ...INVOICE, hash: 'h3', about: 'Create an invoice and email it.' };
        const get = hub({ apps: [appSummary()], detail: appDetail() });
        const send = vi.spyOn(api, 'put').mockRejectedValue(refused('seen', 'Zapier cambió esta herramienta mientras la mirabas.', 'seen'));
        const user = show('&app=apg_1');
        await user.click(await screen.findByRole('button', { name: 'Prender «Crear factura»' }));
        await user.clear(screen.getByLabelText('Cuándo la usa'));
        await user.type(screen.getByLabelText('Cuándo la usa'), 'Si ya pagó.');
        get.mockImplementation((path: string) => Promise.resolve(path.endsWith('/agent/apps') ? { apps: [appSummary()], limits: LIMITS } : { app: appDetail([appTool(), now]) }));
        await user.click(screen.getByRole('button', { name: 'Prender' }));
        expect(await screen.findByText(/la cambió mientras la mirabas/)).toBeInTheDocument();
        expect(await screen.findByText('Create an invoice and email it.')).toBeInTheDocument();
        expect(screen.getByLabelText('Cuándo la usa')).toHaveValue('Si ya pagó.');
        await user.click(screen.getByRole('button', { name: 'Prender' }));
        await waitFor(() => expect(send).toHaveBeenCalledTimes(2));
        expect(send.mock.calls[1]?.[1]).toMatchObject({ seen: 'h3', when: 'Si ya pagó.' });
    });

    it('una que cambió se ve con el antes y el después: volver a usarla o dejarla apagada', async () => {
        const changed: AppTool = {
            ...INVOICE,
            hash: 'h5',
            action: toolAction({ id: 'aga_2', on: false, name: 'Facturar', when: 'Si pagó.', kind: 'write', permission: 'customer', change: { at: null, name: null, rows: [{ what: 'field_must', title: 'NIT', before: 'Era opcional', after: 'Ahora es obligatorio' }] } }),
        };
        const detail = appDetail([appTool(), changed]);
        hub({ apps: [appSummary({ changed: 1 })], detail });
        const send = put(appDetail([appTool(), { ...INVOICE, action: toolAction({ id: 'aga_2', name: 'Facturar' }) }]));
        const user = show('&app=apg_1');
        const row = await rowOf('Facturar');
        expect(within(row).getByText('NIT')).toBeInTheDocument();
        expect(within(row).getByText('Era opcional')).toBeInTheDocument();
        expect(within(row).getByText('Ahora es obligatorio')).toBeInTheDocument();
        await user.click(within(row).getByRole('button', { name: 'Volver a usar «Facturar»' }));
        await waitFor(() => expect(send).toHaveBeenCalledWith('/api/w/ws_1/agent/apps/apg_1/tools', expect.objectContaining({ tool: 'create_invoice', on: true, seen: 'h5', name: 'Facturar', permission: 'customer' })));
        expect(await screen.findByRole('button', { name: 'Cambiar «Facturar»' })).toBeInTheDocument();
    });

    it('la que pide un dato nuevo no se vuelve a usar sin mirarla: llega con lo que se propone', async () => {
        const rows = [{ what: 'field_new', title: 'Correo del cliente', before: 'No lo pedía', after: 'Ahora es obligatorio' }];
        const asks: AppTool = { ...INVOICE, action: toolAction({ id: 'aga_2', on: false, name: 'Facturar', kind: 'write', permission: 'customer', change: { at: null, name: null, rows } }) };
        hub({ apps: [appSummary({ changed: 1 })], detail: appDetail([asks]) });
        const user = show('&app=apg_1');
        const row = await rowOf('Facturar');
        expect(within(row).queryByRole('button', { name: /Volver a usar/ })).toBeNull();
        expect(within(row).getByText(/hay algo que tienes que elegir tú/)).toBeInTheDocument();
        await user.click(within(row).getByRole('button', { name: 'Revisar y cambiar «Facturar»' }));
        expect(await screen.findByText('En el chat: Valor, Etiquetas · De la ficha: Correo del cliente')).toBeInTheDocument();
    });

    it('la que cambió de nombre conserva lo que se escribió de ella', async () => {
        const now = { ...INVOICE, name: 'invoice_create', title: 'Nueva factura', hash: 'h9' };
        const was: AppTool = {
            ...INVOICE,
            gone: true,
            action: toolAction({ id: 'aga_2', on: false, name: 'Facturar', when: 'Si pagó.', kind: 'write', permission: 'team', change: { at: null, name: 'invoice_create', rows: [{ what: 'renamed', title: 'Cambió de nombre', before: 'create_invoice', after: 'invoice_create' }] } }),
        };
        hub({ apps: [appSummary({ changed: 1 })], detail: appDetail([was, now]) });
        const send = put(appDetail([{ ...now, action: toolAction({ id: 'aga_2', name: 'Facturar' }) }]));
        const user = show('&app=apg_1');
        expect(await screen.findByText('Ahora se llama «Nueva factura» en Zapier.')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Revisar y cambiar «Facturar»' }));
        expect(await screen.findByRole('dialog', { name: 'Facturar' })).toBeInTheDocument();
        expect(screen.getByLabelText('Cuándo la usa')).toHaveValue('Si pagó.');
        await user.click(screen.getByRole('button', { name: 'Prender' }));
        await waitFor(() => expect(send).toHaveBeenCalledWith('/api/w/ws_1/agent/apps/apg_1/tools', expect.objectContaining({ tool: 'invoice_create', was: 'create_invoice', seen: 'h9', name: 'Facturar' })));
    });

    it('si «Volver a usarla» no se puede, abre su formulario y dice qué pasó', async () => {
        const changed: AppTool = { ...INVOICE, hash: 'h5', action: toolAction({ id: 'aga_2', on: false, name: 'Facturar', kind: 'write', permission: 'team', change: { at: null, name: null, rows: [{ what: 'about', title: 'Lo que dice que hace', before: 'Crea una factura.', after: 'Crea y envía una factura.' }] } }) };
        hub({ apps: [appSummary({ changed: 1 })], detail: appDetail([changed]) });
        vi.spyOn(api, 'put').mockRejectedValue(refused('data.amount.value', '«Valor» tiene que ser un número.', 'validation'));
        const user = show('&app=apg_1');
        await user.click(await screen.findByRole('button', { name: 'Volver a usar «Facturar»' }));
        expect(await screen.findByRole('dialog', { name: 'Facturar' })).toBeInTheDocument();
        expect(useToasts.getState().toasts.at(-1)?.title).toBe('«Valor» tiene que ser un número.');
    });

    it('si la app la cambió otra vez mientras tanto, su formulario la muestra como está ahora', async () => {
        const was: AppTool = {
            ...INVOICE,
            gone: true,
            action: toolAction({ id: 'aga_2', on: false, name: 'Facturar', kind: 'write', permission: 'team', change: { at: null, name: 'invoice_create', rows: [{ what: 'renamed', title: 'Cambió de nombre', before: 'create_invoice', after: 'invoice_create' }] } }),
        };
        const now = { ...INVOICE, name: 'invoice_create', title: 'Nueva factura', hash: 'h9' };
        const get = hub({ apps: [appSummary({ changed: 1 })], detail: appDetail([was, now]) });
        const send = vi.spyOn(api, 'put').mockRejectedValue(refused('seen', 'Zapier cambió esta herramienta mientras la mirabas.', 'seen'));
        const user = show('&app=apg_1');
        const again = await screen.findByRole('button', { name: 'Volver a usar «Facturar»' });
        get.mockImplementation((path: string) => Promise.resolve(path.endsWith('/agent/apps') ? { apps: [appSummary({ changed: 1 })], limits: LIMITS } : { app: appDetail([was, { ...now, hash: 'h10', about: 'Crea la factura y la envía.' }]) }));
        await user.click(again);
        expect(await screen.findByText('Crea la factura y la envía.')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Prender' }));
        await waitFor(() => expect(send).toHaveBeenCalledTimes(2));
        expect(send.mock.calls[1]?.[1]).toMatchObject({ tool: 'invoice_create', was: 'create_invoice', seen: 'h10' });
    });

    it('lo que se estaba cambiando no se pierde al volver a la lista', async () => {
        hub({ apps: [appSummary()], detail: appDetail() });
        const user = show('&app=apg_1');
        await user.click(await screen.findByRole('button', { name: 'Prender «Crear factura»' }));
        await user.click(screen.getByRole('button', { name: 'Volver a Zapier' }));
        // Sin cambiar nada vuelve de una, con el foco donde estaba.
        const open = await screen.findByRole('button', { name: 'Prender «Crear factura»' });
        await waitFor(() => expect(open).toHaveFocus());
        await user.click(open);
        await user.type(screen.getByLabelText('Cuándo la usa'), ' Y si hay cupo.');
        await user.click(screen.getByRole('button', { name: 'Volver a Zapier' }));
        const box = await screen.findByRole('alertdialog');
        await user.click(within(box).getByRole('button', { name: /Seguir/ }));
        expect(screen.getByLabelText('Cuándo la usa')).toHaveValue('Cuando haga falta crear factura y ya tengas los datos. Y si hay cupo.');
    });

    it('la que ya no está en la app se quita', async () => {
        const gone: AppTool = { ...INVOICE, gone: true, action: toolAction({ id: 'aga_2', on: false, name: 'Facturar', change: { at: null, name: null, rows: [{ what: 'gone', title: 'Ya no está en esa app', before: 'create_invoice', after: null }] } }) };
        hub({ apps: [appSummary({ changed: 1 })], detail: appDetail([appTool(), gone]) });
        const remove = vi.spyOn(api, 'delete').mockResolvedValue({ deleted: true });
        const user = show('&app=apg_1');
        const row = await rowOf('Facturar');
        expect(within(row).queryByRole('button', { name: /Volver a usar/ })).toBeNull();
        await user.click(within(row).getByRole('button', { name: 'Quitar «Facturar»' }));
        await waitFor(() => expect(remove).toHaveBeenCalledWith('/api/w/ws_1/agent/actions/aga_2'));
    });

    it('apagar una es un toque y se dice', async () => {
        const detail = appDetail([{ ...appTool(), action: toolAction() }]);
        hub({ apps: [appSummary({ on: 1 })], detail });
        const send = put(appDetail([{ ...appTool(), action: toolAction({ on: false }) }]));
        const user = show('&app=apg_1');
        await user.click(await screen.findByRole('button', { name: 'Cambiar «Buscar pedidos»' }));
        await user.click(screen.getByRole('button', { name: 'Apagar' }));
        await waitFor(() => expect(send).toHaveBeenCalledWith('/api/w/ws_1/agent/apps/apg_1/tools', { tool: 'search_orders', on: false }));
        expect(await screen.findByText('Todo está apagado')).toBeInTheDocument();
    });

    it('con 300 se ven de a poco, se busca, y las que no se pueden usar dicen por qué', async () => {
        const many = Array.from({ length: 300 }, (_, i) => appTool({ name: `t_${i}`, title: `Tarea ${i}`, about: null }));
        const files = appTool({ name: 'upload', title: 'Subir archivo', why: 'files', why_text: 'Pide un archivo, y tu agente no puede mandar archivos a otra app.' });
        hub({ apps: [appSummary()], detail: appDetail([...many, files], { tools_complete: false }) });
        const user = show('&app=apg_1');
        expect(await screen.findByText('Tarea 0')).toBeInTheDocument();
        expect(screen.getAllByRole('button', { name: /^Prender «/ })).toHaveLength(20);
        expect(screen.getByText('Quedan 280 más')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: /Ver más/ }));
        expect(screen.getAllByRole('button', { name: /^Prender «/ })).toHaveLength(60);
        expect(screen.getByText(/sabe hacer muchas más cosas/)).toBeInTheDocument();
        await user.click(screen.getByText('1 que tu agente no puede usar'));
        expect(screen.getByText(/no puede mandar archivos/)).toBeInTheDocument();
        await user.type(screen.getByRole('searchbox'), 'tarea 299');
        await waitFor(() => expect(screen.getAllByRole('button', { name: /^Prender «/ })).toHaveLength(1));
        await user.clear(screen.getByRole('searchbox'));
        await user.type(screen.getByRole('searchbox'), 'zzz');
        expect(await screen.findByText('Nada con «zzz».')).toBeInTheDocument();
    });

    it('con 15 prendidas dice que apague una antes de prender otra', async () => {
        hub({ apps: [appSummary()], detail: appDetail(), limits: { ...LIMITS, on: 15 } });
        show('&app=apg_1');
        expect(await screen.findByText(/Ya tienes 15 prendidas entre todas tus apps/)).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Prender «Crear factura»' })).toBeDisabled();
    });

    it('si ya no deja entrar, el botón que lo arregla: volver a entrar o cambiar la clave', async () => {
        const problem = { status: 'login' as const, problem: 'auth', problem_text: 'Make ya no nos deja entrar con tu cuenta. Vuelve a entrar.' };
        hub({ apps: [appSummary({ status: 'login' })], detail: appDetail([], { name: 'Make', auth: 'login', ...problem }) });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ url: 'https://www.make.com/entrar' });
        const user = show('&app=apg_1');
        await user.click(await screen.findByRole('button', { name: 'Volver a entrar' }));
        await waitFor(() => expect(leave).toHaveBeenCalledWith('https://www.make.com/entrar'));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/apps/apg_1/login', {});
    });

    it('cambiar la clave: la manda sola y se queda en la app', async () => {
        const down = appDetail([appTool()], { status: 'login', auth: 'key', problem: 'auth', problem_text: 'Zapier no aceptó la clave.' });
        hub({ apps: [appSummary({ status: 'login' })], detail: down });
        const send = put(appDetail([appTool()]));
        const user = show('&app=apg_1');
        await user.click(await screen.findByRole('button', { name: 'Cambiar la clave' }));
        const box = await screen.findByRole('dialog', { name: 'Cambiar la clave de Zapier' });
        await user.click(within(box).getByRole('button', { name: 'Guardar' }));
        expect(within(box).getByText('Pega la clave.')).toBeInTheDocument();
        await user.type(within(box).getByLabelText('La clave de Zapier'), 'otra-clave');
        await user.click(within(box).getByRole('button', { name: 'Guardar' }));
        await waitFor(() => expect(send).toHaveBeenCalledWith('/api/w/ws_1/agent/apps/apg_1', { service: 'zapier', link: 'otra-clave' }));
        await waitFor(() => expect(screen.queryByText('Zapier no aceptó la clave.')).toBeNull());
        expect(document.body.innerHTML).not.toContain('otra-clave');
    });

    it('si no contesta se revisa ahora', async () => {
        const down = appDetail([appTool()], { status: 'down', problem: 'timeout', problem_text: 'Zapier tardó más de 15 segundos en contestar.' });
        hub({ apps: [appSummary({ status: 'down' })], detail: down });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ ok: true, app: appDetail([appTool()]) });
        const user = show('&app=apg_1');
        expect(await screen.findByText('Zapier tardó más de 15 segundos en contestar.')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Revisar ahora' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/apps/apg_1/check'));
        await waitFor(() => expect(screen.queryByText('Zapier tardó más de 15 segundos en contestar.')).toBeNull());
        expect(useToasts.getState().toasts.at(-1)?.title).toBe('Zapier contesta bien.');
    });

    it('cambiarle el nombre, para distinguir dos cuentas de la misma app', async () => {
        hub({ apps: [appSummary()], detail: appDetail() });
        const send = put(appDetail(undefined, { name: 'Zapier de ventas' }));
        const user = show('&app=apg_1');
        await user.click(await screen.findByRole('button', { name: 'Más opciones de Zapier' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Cambiar el nombre' }));
        const box = await screen.findByRole('dialog', { name: 'Cambiar el nombre' });
        await user.clear(within(box).getByLabelText('Nombre'));
        await user.type(within(box).getByLabelText('Nombre'), 'Zapier de ventas');
        await user.click(within(box).getByRole('button', { name: 'Guardar' }));
        await waitFor(() => expect(send).toHaveBeenCalledWith('/api/w/ws_1/agent/apps/apg_1', { name: 'Zapier de ventas' }));
        expect(await screen.findByRole('dialog', { name: 'Zapier de ventas' })).toBeInTheDocument();
    });

    it('desconectar pregunta antes y dice qué se pierde', async () => {
        const get = hub({ apps: [appSummary({ on: 2 })], detail: appDetail([{ ...appTool(), action: toolAction() }, { ...INVOICE, action: toolAction({ id: 'aga_2' }) }]) });
        const remove = vi.spyOn(api, 'delete').mockResolvedValue({ deleted: true });
        const user = show('&app=apg_1');
        await user.click(await screen.findByRole('button', { name: 'Más opciones de Zapier' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Desconectar' }));
        const box = await screen.findByRole('alertdialog');
        expect(within(box).getByText(/deja de hacer las 2 cosas que prendiste aquí y borramos su enlace y su clave/)).toBeInTheDocument();
        await user.click(within(box).getByRole('button', { name: 'Desconectar' }));
        await waitFor(() => expect(remove).toHaveBeenCalledWith('/api/w/ws_1/agent/apps/apg_1'));
        await waitFor(() => expect(address()).toBe('?seccion=atiende&parte=acciones'));
        // La que ya no está no se vuelve a pedir: saldría un error de una app que la misma persona acaba de quitar.
        expect(get.mock.calls.filter(([path]) => path.endsWith('/agent/apps/apg_1'))).toHaveLength(1);
        expect(screen.queryByText('Esa app ya no está conectada')).toBeNull();
    });

    it('una que ya no está conectada lo dice', async () => {
        hub({ apps: [] });
        show('&app=apg_9');
        expect(await screen.findByText('Esa app ya no está conectada')).toBeInTheDocument();
    });
});
