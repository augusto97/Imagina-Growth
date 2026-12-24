import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent, { PointerEventsCheckLevel } from '@testing-library/user-event';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi, type MockInstance } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import type { ListFilters } from '../api';
import type { SendPreview } from '../bulk/sends';
import { activeFilterCount, chosen, narrowed, withoutFigure, withSearch } from '../calm';
import { InboxPage } from '../InboxPage';
import { statusHub } from '../status.fixtures';
import type { Incident } from './api';
import { incident } from './incidents.fixtures';
import { IncidentsCard } from './IncidentsCard';
import { IncidentsSettings } from './IncidentsSettings';
import { incidentFilters } from './IncidentStrip';

// Las otras pestañas no son de aquí: basta con saber que se abrieron.
vi.mock('../quality/MetricsViews', () => ({ MetricsViews: () => <p>Las métricas</p> }));
vi.mock('../SettingsTab', () => ({ SettingsTab: () => <p>Los ajustes</p> }));

/*
 * «Muchos escriben por lo mismo» en el panel (0.93.0, docs/diseno/reglas-y-ritmo.md §4): se ve sin tapar nada, «Ver los chats» abre justo esos, y
 * responderles a todos o decirle al agente qué contestar se revisa antes.
 */

const space = (abilities: string[]) =>
    ({
        id: 'ws_1', name: 'Pinturas Andinas', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active', role: 'owner', abilities,
        capabilities: { store: false, services: true },
    }) as unknown as Workspace;

const summary = (id: string, name: string) => ({
    id, contact: { id: `cnt_${id}`, name, relationship: null }, channel: 'whatsapp', window_state: 'open', status: 'open', assignee: null, labels: [], intent: null, ai_mode: 'off', ai_hold: null,
    unread_count: 0, last_message_at: '2026-12-24T15:00:00Z', awaiting_since: null, preview: { direction: 'in', type: 'text', text: 'Hola' },
});
const chats = { data: [summary('cnv_1', 'Laura Gómez')], next_before: null, next_waiting: null, counts: { mine: 0, unassigned: 0, unread: 0 }, accounts: [], ai_agents: [] };
const preview: SendPreview = {
    to: 10, total: 12, seconds: 10, skipped: [{ reason: 'answered', text: 'ya les escribieron y no han contestado', count: 2, people: [] }],
    first: { name: 'Laura Gómez', text: 'Ya quedó, Laura', file: null, location: null, messages: 1 }, gaps: [], does: [], version: 'v1',
};
const moments = {
    max: 5, max_days: 7, length: 280, can_add: true, agent_on: true, presets: [{ key: 'in_1h', at: new Date(Date.now() + 3_600_000).toISOString(), local: '2026-12-24T11:52' }], data: [] as unknown[],
};

let open: Incident[];
let one: Incident | ApiError;
let asked: string[];
let post: MockInstance<typeof api.post>;
const user = userEvent.setup({ pointerEventsCheck: PointerEventsCheckLevel.Never });
const lists = () => asked.filter((path) => /inbox\/conversations\?/.test(path)).map((path) => path.split('?')[1]);
const posted = (end: string) => (post.mock.calls as [string, Record<string, unknown>][]).filter(([path]) => path.endsWith(end)).map(([, body]) => body);
const strips = () => screen.queryAllByRole('region', { name: 'Muchos escriben por lo mismo' });

function mount(element: React.ReactNode, at = '/w/ws_1/bandeja', abilities = ['viewWorkspace', 'useInbox', 'viewAllContacts', 'manageInbox']) {
    const workspace = space(abilities);
    const me = { user: { id: 'usr_1', name: 'Ana', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;
    const page = <TooltipProvider>{element}</TooltipProvider>;
    const router = createMemoryRouter(
        [
            { path: '/w/:workspace/bandeja', element: page },
            { path: '/w/:workspace/bandeja/:conversation', element: page },
        ],
        { initialEntries: [at] },
    );
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace, me }}>
                <RouterProvider router={router} />
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
    return router;
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    localStorage.clear();
    useToasts.setState({ toasts: [] });
    open = [incident()];
    one = incident();
    asked = [];
    const hub = statusHub();
    Element.prototype.scrollIntoView = vi.fn();
    post = vi.spyOn(api, 'post').mockImplementation((path: string, body?: unknown) => {
        if (path.endsWith('/known')) {
            const known = (body as { known: boolean }).known;
            open = open.map((i) => ({ ...i, known }));
            return Promise.resolve({ data: open[0] });
        }
        if (path.endsWith('/bulk-sends/preview')) return Promise.resolve(preview);
        if (path.endsWith('/bulk-sends')) {
            const sent = { id: 'ibs_1', status: 'done', title: 'el cupón NAVIDAD no funciona', total: 12, to: 10, sent: 10, waiting: 0, not: [], missing: [], created_at: null, finished_at: new Date().toISOString() };
            return Promise.resolve({ send: sent });
        }
        if (path.endsWith('/agent/moments')) return Promise.resolve({ ...moments, data: [{ id: 'amo_1', text: 'x', until: 'hoy a las 11:52 a. m.' }] });
        return Promise.resolve({});
    });
    vi.spyOn(api, 'put').mockImplementation((path: string, body?: unknown) => Promise.resolve((path.endsWith('/inbox/incidents') ? body : { data: {} }) as never));
    vi.spyOn(api, 'get').mockImplementation((path: string) => {
        asked.push(path);
        if (path.endsWith('/inbox/incidents')) return Promise.resolve({ enabled: true, data: open });
        if (path.includes('/inbox/incidents/')) return one instanceof ApiError ? Promise.reject(one) : Promise.resolve({ data: one });
        if (path.endsWith('/inbox/status')) return Promise.resolve({ data: hub.show() });
        if (path.endsWith('/inbox/bulk-sends')) return Promise.resolve({ send: null });
        if (path.endsWith('/inbox/settings')) return Promise.resolve({ incidents: true });
        if (path.endsWith('/agent/moments')) return Promise.resolve(moments);
        if (/inbox\/conversations(\?|$)/.test(path)) return Promise.resolve(chats);
        return Promise.resolve({ data: [] });
    });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('la franja de la bandeja', () => {
    it('dice cuántos, por qué y desde cuándo; «Ver los chats» abre justo esos y ahí se explica', async () => {
        mount(<InboxPage />);
        const strip = await screen.findByRole('region', { name: 'Muchos escriben por lo mismo' });
        expect(strip).toHaveTextContent('12 personas escriben porque el cupón NAVIDAD no funciona · Empezó a las 10:40 a. m.');
        await user.click(within(strip).getByRole('button', { name: 'Ver los chats: el cupón NAVIDAD no funciona' }));
        await waitFor(() => expect(lists().at(-1)).toBe('status=all&incident=inc_1'));
        // Se dice una vez: la franja se va y queda encima de la lista, con lo normal y lo que se puede hacer.
        await waitFor(() => expect(strips()).toHaveLength(1));
        const head = strips()[0] as HTMLElement;
        expect(head).toHaveTextContent('Empezó a las 10:40 a. m. · A esta hora casi nadie escribe por eso');
        expect(within(head).getAllByRole('button').map((b) => b.textContent)).toEqual(['Responderles a todos', 'Ya lo sé', 'Decirle al agente qué contestar', '']);
        await user.click(within(head).getByRole('button', { name: 'Volver a todos los chats' }));
        await waitFor(() => expect(lists().at(-1)).toBe('status=open'));
        expect(strips()[0]).toHaveTextContent('Ver los chats');
    });

    it('dos problemas a la vez son dos, y «Ya lo sé» quita el que se toca y se puede deshacer', async () => {
        open = [incident(), incident({ id: 'inc_2', title: '7 personas escriben porque no les llega el pedido', name: 'no les llega el pedido', known: true }), incident({ id: 'inc_3', title: '6 personas preguntan por el parqueadero', name: 'el parqueadero' })];
        mount(<InboxPage />);
        const strip = await screen.findByRole('region', { name: 'Muchos escriben por lo mismo' });
        expect(strip).toHaveTextContent('el cupón NAVIDAD no funciona');
        expect(strip).toHaveTextContent('el parqueadero');
        expect(strip).not.toHaveTextContent('no les llega el pedido');
        open = [incident()];
        await user.click(within(strip).getByRole('button', { name: 'Ya lo sé: el cupón NAVIDAD no funciona' }));
        await waitFor(() => expect(posted('/inbox/incidents/inc_1/known')).toEqual([{ known: true }]));
        const toast = useToasts.getState().toasts[0];
        expect(toast?.title).toBe('Listo, no te lo mostramos más');
        toast?.action?.onClick();
        await waitFor(() => expect(posted('/inbox/incidents/inc_1/known')).toEqual([{ known: true }, { known: false }]));
    });

    it('a quien no le toca ninguno de esos chats se lo cuenta sin un botón que no abre nada', async () => {
        open = [incident({ chats: 0 })];
        mount(<InboxPage />, '/w/ws_1/bandeja', ['viewWorkspace', 'useInbox']);
        const strip = await screen.findByRole('region', { name: 'Muchos escriben por lo mismo' });
        expect(within(strip).queryByRole('button', { name: /Ver los chats/ })).toBeNull();
    });

    it('solo sale donde se atiende: en Métricas y en Ajustes no estorba', async () => {
        const router = mount(<InboxPage />);
        await screen.findByRole('region', { name: 'Muchos escriben por lo mismo' });
        for (const [tab, text] of [['metricas', 'Las métricas'], ['ajustes', 'Los ajustes']] as const) {
            await act(() => router.navigate(`/w/ws_1/bandeja?tab=${tab}`));
            await screen.findByText(text);
            expect(strips()).toHaveLength(0);
        }
    });

    it('sin problemas no se ve nada', async () => {
        open = [];
        mount(<InboxPage />);
        await screen.findByText('Laura Gómez');
        expect(strips()).toHaveLength(0);
    });
});

describe('el enlace de un aviso', () => {
    it('abre esos chats aunque ya haya terminado, y no se queda en la dirección', async () => {
        open = [];
        one = incident({ ended_at: '2026-12-24T17:10:00Z', ended: 'a las 12:10 p. m.', chats: 4, moment: { id: 'amo_1', text: 'Ya lo estamos arreglando', until: 'hoy a las 2:00 p. m.' }, say: { agent: null, people: '' } });
        const router = mount(<InboxPage />, '/w/ws_1/bandeja?problema=inc_1');
        await screen.findByText('Ya nadie escribe por esto');
        const head = screen.getByRole('region', { name: 'Muchos escriben por lo mismo' });
        expect(head).toHaveTextContent('Terminó a las 12:10 p. m. · Puedes abrir 4 de esos chats');
        expect(head).toHaveTextContent('El agente sigue contestando, hasta hoy a las 2:00 p. m.: «Ya lo estamos arreglando»');
        expect(within(head).getByRole('button', { name: 'Cambiar lo que dice el agente' })).toBeInTheDocument();
        expect(within(head).queryByRole('button', { name: 'Ya lo sé' })).toBeNull();
        expect(router.state.location.search).toBe('');
        expect(lists().at(-1)).toBe('status=all&incident=inc_1');
    });

    it('si ya no existe lo dice y deja volver', async () => {
        open = [];
        one = new ApiError(404, 'not_found', 'No encontrado');
        mount(<InboxPage />, '/w/ws_1/bandeja?problema=inc_9');
        expect(await screen.findByText('Ese aviso ya no está.')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Volver a todos los chats' }));
        await waitFor(() => expect(lists().at(-1)).toBe('status=open'));
    });
});

describe('la lista de un problema', () => {
    const base: ListFilters = { view: 'all', status: 'open', q: '', label: '', intent: '', channel: '' };
    const of: ListFilters = { ...base, ...incidentFilters({ id: 'inc_1' }) };

    it('son abiertos y cerrados, y al salir vuelve a las abiertas', () => {
        expect(of).toMatchObject({ status: 'all', incident: 'inc_1' });
        expect(narrowed(of)).toBe(true);
        // Lo dice el encabezado: el botón «Filtros» no lo cuenta como algo que eligió la persona.
        expect(activeFilterCount(of)).toBe(0);
        expect(chosen(of, { incident: undefined })).toMatchObject({ status: 'open', incident: undefined });
        expect(chosen(of, { view: 'mine' })).toEqual({ ...base, view: 'mine' });
        expect(withoutFigure(of)).toEqual(base);
    });

    it('buscar, otro canal u otro estado no lo quitan', () => {
        expect(chosen(of, { channel: 'whatsapp' })).toEqual({ ...of, channel: 'whatsapp' });
        expect(chosen(of, { status: 'open', widened: undefined })).toMatchObject({ status: 'open', incident: 'inc_1' });
        expect(withSearch(withSearch(of, 'ana'), '')).toMatchObject({ status: 'all', incident: 'inc_1' });
    });
});

describe('responderles a todos y decirle al agente', () => {
    it('se escribe, se ve a quién le llega y después sale', async () => {
        mount(<IncidentsCard onShow={() => undefined} />);
        await user.click(await screen.findByRole('button', { name: 'Responderles a todos' }));
        const dialog = await screen.findByRole('dialog', { name: 'Responderles a todos' });
        const box = within(dialog).getByRole('textbox', { name: 'Qué les quieres decir' });
        expect(box).toHaveValue('Hola, ya sabemos que el cupón NAVIDAD no funciona.');
        await user.clear(box);
        expect(within(dialog).getByRole('button', { name: 'Ver a quién le llega' })).toBeDisabled();
        await user.type(box, 'Ya quedó,');
        await user.click(within(dialog).getByRole('button', { name: 'Poner su nombre' }));
        expect(box).toHaveValue('Ya quedó, {{ contacto.nombre }}');
        await user.click(within(dialog).getByRole('button', { name: 'Ver a quién le llega' }));
        expect(await within(dialog).findByText('Le llega a 10 de los 12 que escribieron')).toBeInTheDocument();
        expect(dialog).toHaveTextContent('2 no: ya les escribieron y no han contestado');
        expect(dialog).toHaveTextContent('Así le llega a Laura Gómez');
        expect(dialog).not.toHaveTextContent('promoción');
        expect(posted('/inbox/bulk-sends')).toHaveLength(0);
        await user.click(within(dialog).getByRole('button', { name: 'Enviar a 10 chats' }));
        await waitFor(() => expect(posted('/inbox/bulk-sends')[0]).toMatchObject({ incident: 'inc_1', text: 'Ya quedó, {{ contacto.nombre }}', version: 'v1', key: expect.any(String) as string }));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    });

    it('el aviso para el agente sale escrito, con una hora, y queda unido al problema', async () => {
        mount(<IncidentsCard onShow={() => undefined} />);
        await user.click(await screen.findByRole('button', { name: 'Decirle al agente qué contestar' }));
        const dialog = await screen.findByRole('dialog', { name: 'Qué contesta el agente' });
        expect(await within(dialog).findByRole('textbox', { name: 'Qué tiene que saber' })).toHaveValue('Ya sabemos que el cupón NAVIDAD no funciona. Lo estamos arreglando y esperamos que quede en una hora.');
        expect(within(dialog).getByRole('combobox', { name: 'Hasta cuándo vale' })).toHaveValue('in_1h');
        await user.click(within(dialog).getByRole('button', { name: 'Poner el aviso' }));
        await waitFor(() => expect(posted('/agent/moments')[0]).toMatchObject({ until: 'in_1h', incident: 'inc_1' }));
    });

    it('con el agente apagado no se ofrece contarle nada', async () => {
        open = [incident({ say: { agent: null, people: '' } })];
        mount(<IncidentsCard onShow={() => undefined} />);
        expect(await screen.findByRole('button', { name: 'Responderles a todos' })).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Decirle al agente qué contestar' })).toBeNull();
    });
});

it('en Ajustes se apaga para todo el negocio', async () => {
    mount(<IncidentsSettings />);
    const toggle = await screen.findByRole('switch', { name: 'Avisarle al equipo' });
    expect(toggle).toBeChecked();
    await user.click(toggle);
    await waitFor(() => expect(api.put).toHaveBeenCalledWith('/api/w/ws_1/inbox/incidents', { enabled: false }));
    await waitFor(() => expect(toggle).not.toBeChecked());
});
