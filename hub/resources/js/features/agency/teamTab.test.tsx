import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import { useToasts } from '@/stores/toast';
import { AgencyPage } from './AgencyPage';
import type { AgencyTeamAccount, AgencyTeamPerson } from './api';
import { reviewCount, teamGroups } from './team';

/*
 * Agencia → Equipo (0.87.0): quién entra a los negocios de todos los clientes. El dueño lo da, lo cambia y lo quita; el equipo de la agencia lo
 * ve. Quien salió de un equipo y todavía entra sale arriba, para decidirlo.
 */

const workspace = {
    id: 'ws_1',
    name: 'Imagina La Web',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    role: 'owner',
    abilities: ['viewWorkspace', 'viewAgency', 'manageMembers'],
    status: 'active',
    settings: {},
} as unknown as Workspace;
const me = { user: { id: 'usr_ana', name: 'Ana Agencia', email: 'ana@imagina.co', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as unknown as Me;

const LATER = new Date(Date.now() + 6 * 86_400_000).toISOString();
const person = (over: Partial<AgencyTeamPerson> & { id: string; name: string }): AgencyTeamPerson => ({
    email: `${over.id}@imagina.co`,
    role: 'member',
    only_owner: false,
    two_factor_enabled: true,
    last_login_at: null,
    teams: [],
    removed: null,
    keys: [],
    ...over,
});
const ana = person({ id: 'usr_ana', name: 'Ana Agencia', role: 'owner', only_owner: true, teams: [{ id: 'ws_1', name: 'Imagina La Web', role: 'owner', only_owner: true }] });
const beto = person({ id: 'usr_beto', name: 'Beto Ruiz', two_factor_enabled: false, teams: [{ id: 'ws_1', name: 'Imagina La Web', role: 'agent', only_owner: false }] });
const gone = person({ id: 'usr_gina', name: 'Gina Mora', removed: { at: '2026-12-03T15:00:00Z', business: 'Imagina La Web', by_you: true } });
const account = (over: Partial<AgencyTeamAccount> = {}): AgencyTeamAccount => ({
    id: 'acc_1',
    name: 'Imagina La Web',
    can_manage: true,
    owners: ['Ana Agencia'],
    businesses: 5,
    invite_to: 'Imagina La Web',
    people: [ana, beto],
    invitations: [],
    ...over,
});

/** Lo que responde el hub desde ahora, y cuánto se demora. */
const serve = (accounts: AgencyTeamAccount[], ms = 0) =>
    vi.spyOn(api, 'get').mockImplementation((path: string) => new Promise((resolve) => (path.endsWith('/agency/team') ? setTimeout(() => resolve({ accounts }), ms) : undefined)));

function show(...accounts: AgencyTeamAccount[]) {
    serve(accounts);
    const client = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: Infinity } } });
    render(
        <QueryClientProvider client={client}>
            <WorkspaceContext.Provider value={{ workspace, me }}>
                <TooltipProvider>
                    <MemoryRouter initialEntries={['/w/ws_1/agencia?tab=equipo']}>
                        <main id="igr-main">
                            <AgencyPage />
                        </main>
                    </MemoryRouter>
                </TooltipProvider>
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
    return userEvent.setup({ pointerEventsCheck: 0 });
}
const row = async (name: string) => (await screen.findByText(name)).closest('li') as HTMLElement;
const lastToast = () => useToasts.getState().toasts.at(-1);

// jsdom no trae ResizeObserver y la ayuda de un botón (floating-ui) lo usa para ubicarse.
beforeAll(() => {
    if (!('ResizeObserver' in globalThis)) {
        vi.stubGlobal('ResizeObserver', class { observe() {} unobserve() {} disconnect() {} });
    }
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('cómo se ordena la gente', () => {
    it('quien salió y todavía entra va aparte y una sola vez; los demás, por perfil', () => {
        const groups = teamGroups([ana, gone, beto]);
        expect(groups.gone.map((p) => p.id)).toEqual(['usr_gina']);
        expect(groups.owner.map((p) => p.id)).toEqual(['usr_ana']);
        expect(groups.member.map((p) => p.id)).toEqual(['usr_beto']);
    });

    it('cuenta lo que falta por decidir solo donde se puede decidir', () => {
        expect(reviewCount([account({ people: [ana, gone] }), account({ id: 'acc_2', can_manage: false, people: [gone] })])).toBe(1);
        expect(reviewCount(undefined)).toBe(0);
    });
});

describe('Agencia → Equipo', () => {
    it('dice quién entra a todos los clientes, qué puede cada perfil y en qué equipos está', async () => {
        show(account());
        expect(await screen.findByRole('heading', { name: 'Quién entra a los negocios de todos tus clientes' })).toBeInTheDocument();
        expect(screen.getByText('Entra a cada cliente como dueño. Decide el plan, la marca, los dominios y quién entra.')).toBeInTheDocument();
        expect(screen.getByText('Entra a cada cliente como administrador. Crea clientes, kits, plantillas y reportes.')).toBeInTheDocument();
        const other = within(await row('Beto Ruiz'));
        expect(other.getByText('usr_beto@imagina.co')).toBeInTheDocument();
        expect(other.getByText('Sin verificación en 2 pasos')).toBeInTheDocument();
        expect(other.getByText('Nunca ha entrado')).toBeInTheDocument();
        expect(other.getByText('Del equipo de Imagina La Web')).toBeInTheDocument();
        // La única persona dueña no se puede quitar ni bajar: dice qué hacer antes.
        const self = within(await row('Ana Agencia'));
        expect(self.queryByRole('button')).toBeNull();
        expect(self.getByText('Eres la única persona dueña. Para salir, haz dueña a otra antes.')).toBeInTheDocument();
    });

    it('el equipo de la agencia lo ve y sabe a quién pedirle un cambio', async () => {
        show(account({ can_manage: false, invite_to: null, owners: ['Ana Agencia', 'Carla Díaz'], people: [ana, beto, gone] }));
        expect(await screen.findByText('Solo el dueño de la agencia cambia quién entra. Pídeselo a Ana Agencia o Carla Díaz.')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Agregar a alguien' })).toBeNull();
        expect(screen.queryByRole('button', { name: /Quitar acceso/ })).toBeNull();
        expect(screen.queryByRole('button', { name: 'Que siga entrando' })).toBeNull();
        expect(screen.queryByLabelText(/^Perfil de/)).toBeNull();
    });

    it('una agencia sin dueño dice a quién acudir', async () => {
        show(account({ can_manage: false, invite_to: null, owners: [], people: [beto] }));
        expect(await screen.findByText(/ahora no tiene dueño.*Pídele a quien administra la plataforma que nombre uno/)).toBeInTheDocument();
    });

    it('cambia el perfil con lo que puede cada uno a la vista', async () => {
        const patch = vi.spyOn(api, 'patch').mockResolvedValue({ ok: true });
        const user = show(account());
        await user.click(within(await row('Beto Ruiz')).getByLabelText('Perfil de Beto Ruiz en la agencia'));
        const owner = await screen.findByRole('menuitemradio', { name: /^Dueño de la agencia/ });
        expect(owner.textContent).toContain('Decide el plan, la marca, los dominios y quién entra.');
        await user.click(owner);
        await waitFor(() => expect(patch).toHaveBeenCalledWith('/api/w/ws_1/agency/team/usr_beto', { account_id: 'acc_1', role: 'owner' }));
        await waitFor(() => expect(lastToast()?.title).toBe('Beto Ruiz ahora es «Dueño de la agencia»'));
    });
});

describe('quien salió de un equipo y todavía entra', () => {
    it('sale arriba, en palabras, y la pestaña lo cuenta', async () => {
        const user = show(account({ people: [ana, beto, gone] }));
        const item = await row('Gina Mora');
        expect(within(item).getByText(/^Quitaste a esta persona del equipo de Imagina La Web el .*2026, pero todavía entra a tus clientes\.$/)).toBeInTheDocument();
        expect(item.compareDocumentPosition(await row('Beto Ruiz')) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
        expect(screen.getByRole('tab', { name: 'Equipo: 1 por revisar' })).toBeInTheDocument();
        const keep = vi.spyOn(api, 'post').mockResolvedValue({ ok: true });
        await user.click(within(item).getByRole('button', { name: 'Que siga entrando' }));
        await waitFor(() => expect(keep).toHaveBeenCalledWith('/api/w/ws_1/agency/team/usr_gina/keep', { account_id: 'acc_1' }));
        await waitFor(() => expect(lastToast()?.title).toBe('Gina Mora sigue entrando a tus clientes'));
    });

    it('si lo hizo otra persona, lo dice distinto', async () => {
        show(account({ people: [ana, { ...gone, removed: { at: '2026-12-03T15:00:00Z', business: 'Café Sierra', by_you: false } }] }));
        expect(within(await row('Gina Mora')).getByText(/^Salió del equipo de Café Sierra el /)).toBeInTheDocument();
    });
});

describe('un dueño que ya no es de un equipo', () => {
    it('se lee en segunda persona y puede decidir seguir entrando', async () => {
        const keep = vi.spyOn(api, 'post').mockResolvedValue({ ok: true });
        const user = show(account({ people: [{ ...ana, teams: [], removed: { at: '2026-12-03T15:00:00Z', business: 'Café Sierra', by_you: false } }] }));
        const item = within(await row('Ana Agencia'));
        expect(item.getByText(/^Ya no eres del equipo de Café Sierra desde el .*, pero todavía entras a tus clientes\.$/)).toBeInTheDocument();
        // Es la única persona dueña: no se puede quitar, pero sí dejar esto resuelto.
        expect(item.queryByRole('button', { name: 'Quitarme el acceso' })).toBeNull();
        await user.click(item.getByRole('button', { name: 'Seguir entrando' }));
        await waitFor(() => expect(keep).toHaveBeenCalledWith('/api/w/ws_1/agency/team/usr_ana/keep', { account_id: 'acc_1' }));
    });
});

describe('«Quitar acceso»', () => {
    const sara = person({
        id: 'usr_sara',
        name: 'Sara Lara',
        teams: [
            { id: 'ws_2', name: 'Café Sierra', role: 'agent', only_owner: false },
            { id: 'ws_3', name: 'Moda Andina', role: 'owner', only_owner: true },
        ],
        keys: [{ id: 'ws_1', business: 'Imagina La Web', count: 2 }],
    });
    const open = async (name: string, over: Partial<AgencyTeamAccount>) => {
        const user = show(account(over));
        await user.click(within(await row(name)).getByRole('button', { name: `Quitar acceso a ${name}` }));
        return { user, dialog: screen.getByRole('alertdialog', { name: `¿Quitarle a ${name} el acceso a tus clientes?` }) };
    };

    it('dice cuántos negocios deja de ver, en cuáles sigue y qué queda funcionando', async () => {
        const remove = vi.spyOn(api, 'delete').mockResolvedValue({ ok: true, left: ['Café Sierra'], stays: [{ name: 'Moda Andina', only_owner: true }] });
        const { user, dialog } = await open('Sara Lara', { people: [ana, sara], invitations: [{ id: 'inv_1', email: 'leo@x.co', role: 'member', business: 'Imagina La Web', by: 'usr_sara', expires_at: LATER, expired: false }] });
        expect(within(dialog).getByText(/Deja de entrar a 3 negocios/)).toBeInTheDocument();
        const teams = within(dialog).getByRole('checkbox', { name: 'Que salga también del equipo de Café Sierra' });
        expect(teams).not.toBeChecked();
        expect(teams).toHaveAccessibleDescription('Si no, sigue entrando ahí, porque es de su equipo.');
        expect(within(dialog).getByText(/Sigue en Moda Andina, porque es la única persona dueña/)).toBeInTheDocument();
        expect(within(dialog).getByText(/Se cancela la invitación que mandó y nadie ha aceptado/)).toBeInTheDocument();
        // Las claves de la API son del negocio: no se apagan solas.
        expect(within(dialog).getByRole('link', { name: 'Imagina La Web (2)' })).toHaveAttribute('href', '/w/ws_1/integraciones?tab=tokens');
        await user.click(teams);
        await user.click(within(dialog).getByRole('button', { name: 'Quitar acceso' }));
        await waitFor(() => expect(remove).toHaveBeenCalledWith('/api/w/ws_1/agency/team/usr_sara', { account_id: 'acc_1', teams: true }));
        await waitFor(() => expect(lastToast()?.title).toBe('Le quitaste a Sara Lara el acceso a tus clientes'));
        expect(lastToast()?.description).toBe('Salió también del equipo de Café Sierra. Sigue entrando a Moda Andina, porque es de su equipo.');
    });

    it('sin equipos no pregunta nada más', async () => {
        const remove = vi.spyOn(api, 'delete').mockResolvedValue({ ok: true, left: [], stays: [] });
        const { user, dialog } = await open('Gina Mora', { people: [ana, gone] });
        expect(within(dialog).queryByRole('checkbox')).toBeNull();
        expect(within(dialog).getByText(/Deja de entrar a 5 negocios/)).toBeInTheDocument();
        await user.click(within(dialog).getByRole('button', { name: 'Quitar acceso' }));
        await waitFor(() => expect(remove).toHaveBeenCalledWith('/api/w/ws_1/agency/team/usr_gina', { account_id: 'acc_1', teams: false }));
        await waitFor(() => expect(lastToast()?.description).toBeUndefined());
    });

    it('si es del equipo de todos, lo dice en vez de «0 negocios»', async () => {
        const everywhere = person({ id: 'usr_teo', name: 'Teo Paz', teams: [1, 2, 3, 4, 5].map((n) => ({ id: `ws_${n}`, name: `Negocio ${n}`, role: 'agent' as const, only_owner: false })) });
        const { dialog } = await open('Teo Paz', { people: [ana, everywhere] });
        expect(within(dialog).getByText(/Es del equipo de todos tus negocios, así que sigue entrando a todos/)).toBeInTheDocument();
    });

    it('un dueño se lo puede quitar a sí mismo si hay otro', async () => {
        const remove = vi.spyOn(api, 'delete').mockResolvedValue({ ok: true, left: [], stays: [] });
        const user = show(account({ owners: ['Ana Agencia', 'Carla Díaz'], people: [{ ...ana, only_owner: false, teams: [] }, person({ id: 'usr_carla', name: 'Carla Díaz', role: 'owner' })] }));
        await user.click(within(await row('Ana Agencia')).getByRole('button', { name: 'Quitarme el acceso' }));
        const dialog = screen.getByRole('alertdialog', { name: '¿Quitarte el acceso a tus clientes?' });
        expect(within(dialog).getByText(/Dejas de entrar a 5 negocios/)).toBeInTheDocument();
        await user.click(within(dialog).getByRole('button', { name: 'Quitarme el acceso' }));
        await waitFor(() => expect(remove).toHaveBeenCalledWith('/api/w/ws_1/agency/team/usr_ana', { account_id: 'acc_1', teams: false }));
    });
});

describe('«Agregar a alguien»', () => {
    const fill = async (user: ReturnType<typeof userEvent.setup>, email: string, role: RegExp) => {
        await user.click(await screen.findByRole('button', { name: 'Agregar a alguien' }));
        const dialog = screen.getByRole('dialog', { name: 'Agregar a alguien' });
        await user.type(within(dialog).getByLabelText('Correo'), email);
        await user.click(within(dialog).getByRole('radio', { name: role }));
        return dialog;
    };

    it('no propone un perfil ni una lista de personas: pide el correo y elegir qué podrá hacer', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ status: 'added', name: 'x' });
        const user = show(account());
        await user.click(await screen.findByRole('button', { name: 'Agregar a alguien' }));
        const dialog = screen.getByRole('dialog', { name: 'Agregar a alguien' });
        expect(within(dialog).getByText('Si ya es de tu equipo, entra de una vez. Si no, le llega una invitación para unirse a Imagina La Web.')).toBeInTheDocument();
        await user.click(within(dialog).getByRole('button', { name: 'Agregar' }));
        expect(within(dialog).getByText('Escribe su correo.')).toBeInTheDocument();
        expect(within(dialog).getByText('Elige qué podrá hacer.')).toBeInTheDocument();
        for (const radio of within(dialog).getAllByRole('radio')) expect(radio).not.toBeChecked();
        expect(post).not.toHaveBeenCalled();
    });

    it('a quien ya es del equipo le abre los clientes de una vez y lo dice', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ status: 'added', name: 'Leo Gil' });
        const user = show(account());
        const dialog = await fill(user, 'leo@imagina.co', /^Equipo de la agencia/);
        await user.click(within(dialog).getByRole('button', { name: 'Agregar' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/agency/team', { account_id: 'acc_1', email: 'leo@imagina.co', role: 'member' }));
        await waitFor(() => expect(lastToast()?.title).toBe('Leo Gil ya entra a los negocios de todos tus clientes'));
        expect(screen.queryByRole('dialog')).toBeNull();
    });

    it('a alguien nuevo le manda la invitación y da el enlace para copiarlo', async () => {
        vi.spyOn(api, 'post').mockResolvedValue({ status: 'invited', business: 'Imagina La Web', invitation: { id: 'inv_9' }, invite_url: 'https://growth.test/invitacion/abc' });
        const user = show(account());
        const dialog = await fill(user, 'nora@imagina.co', /^Dueño de la agencia/);
        await user.click(within(dialog).getByRole('button', { name: 'Agregar' }));
        const done = await screen.findByRole('dialog', { name: 'Invitación lista' });
        // «Agregar» ya no está: el foco sigue dentro del diálogo.
        await waitFor(() => expect(done.contains(document.activeElement)).toBe(true));
        expect(screen.getByText(/Le enviamos un correo a nora@imagina.co.*queda en el equipo de Imagina La Web y entra a los negocios de todos tus clientes/)).toBeInTheDocument();
        expect(screen.getByDisplayValue('https://growth.test/invitacion/abc')).toBeInTheDocument();
    });

    it('si solo es del equipo de un cliente, pregunta antes de abrirle los de los demás', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValueOnce({ status: 'confirm', name: 'Carlos Sierra', teams: ['Café Sierra'] }).mockResolvedValueOnce({ status: 'added', name: 'Carlos Sierra' });
        const user = show(account());
        const dialog = await fill(user, 'carlos@sierra.co', /^Equipo de la agencia/);
        await user.click(within(dialog).getByRole('button', { name: 'Agregar' }));
        const ask = await screen.findByRole('dialog', { name: '¿Abrirle todos tus clientes a Carlos Sierra?' });
        expect(within(ask).getByText(/Hoy solo es del equipo de Café Sierra/)).toBeInTheDocument();
        expect(within(ask).getByRole('button', { name: 'Volver' })).toHaveFocus();
        await user.click(within(ask).getByRole('button', { name: 'Sí, que entre a todos' }));
        await waitFor(() => expect(post).toHaveBeenLastCalledWith('/api/w/ws_1/agency/team', { account_id: 'acc_1', email: 'carlos@sierra.co', role: 'member', confirm: true }));
        await waitFor(() => expect(lastToast()?.title).toBe('Carlos Sierra ya entra a los negocios de todos tus clientes'));
    });

    it('lo que el hub no deja se lee junto al correo, sin perder lo escrito', async () => {
        vi.spyOn(api, 'post').mockRejectedValue(new ApiError(422, 'validation', '', { email: 'Esa persona ya entra a todos tus clientes.' }));
        const user = show(account());
        const dialog = await fill(user, 'beto@imagina.co', /^Equipo de la agencia/);
        await user.click(within(dialog).getByRole('button', { name: 'Agregar' }));
        expect(await within(dialog).findByText('Esa persona ya entra a todos tus clientes.')).toBeInTheDocument();
        expect(within(dialog).getByLabelText('Correo')).toHaveValue('beto@imagina.co');
    });

    it('sin un negocio a donde invitar, dice qué hacer antes', async () => {
        const user = show(account({ invite_to: null }));
        await user.click(await screen.findByRole('button', { name: 'Agregar a alguien' }));
        expect(screen.getByText('Tiene que ser ya del equipo de alguno de tus negocios. Si no lo es, invítala primero en Equipo de ese negocio.')).toBeInTheDocument();
    });
});

describe('con el teclado', () => {
    it('al cambiar el perfil la fila pasa al otro grupo y el foco va con ella', async () => {
        vi.spyOn(api, 'patch').mockResolvedValue({ ok: true });
        const user = show(account());
        await user.click(within(await row('Beto Ruiz')).getByLabelText('Perfil de Beto Ruiz en la agencia'));
        serve([account({ people: [ana, { ...beto, role: 'owner' }] })], 40);
        await user.click(await screen.findByRole('menuitemradio', { name: /^Dueño de la agencia/ }));
        const owners = screen.getByRole('region', { name: 'Dueño de la agencia' });
        await waitFor(() => expect(within(owners).getByLabelText('Perfil de Beto Ruiz en la agencia')).toHaveFocus());
    });

    it('«Que siga entrando» también lleva el foco a donde quedó la persona', async () => {
        vi.spyOn(api, 'post').mockResolvedValue({ ok: true });
        const user = show(account({ people: [ana, gone] }));
        const button = within(await row('Gina Mora')).getByRole('button', { name: 'Que siga entrando' });
        serve([account({ people: [ana, { ...gone, removed: null }] })], 40);
        await user.click(button);
        await waitFor(() => expect(screen.getByLabelText('Perfil de Gina Mora en la agencia')).toHaveFocus());
    });

    it('al quitar a alguien la confirmación se cierra cuando ya no está en la lista, y el foco va al título de la página', async () => {
        vi.spyOn(api, 'delete').mockResolvedValue({ ok: true, left: [], stays: [] });
        const user = show(account());
        await user.click(within(await row('Beto Ruiz')).getByRole('button', { name: 'Quitar acceso a Beto Ruiz' }));
        serve([account({ people: [ana] })], 40);
        await user.click(within(screen.getByRole('alertdialog')).getByRole('button', { name: 'Quitar acceso' }));
        await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());
        expect(screen.queryByText('Beto Ruiz')).toBeNull();
        await waitFor(() => expect(screen.getByRole('heading', { level: 1, name: 'Agencia' })).toHaveFocus());
    });
});

describe('invitaciones pendientes', () => {
    it('se pueden copiar, reenviar y revocar aquí mismo', async () => {
        const user = show(account({ invitations: [{ id: 'inv_1', email: 'nora@imagina.co', role: 'member', business: 'Imagina La Web', by: 'usr_ana', expires_at: LATER, expired: false }] }));
        const item = await row('nora@imagina.co');
        expect(within(item).getByText(/^Equipo de la agencia · Vence el /)).toBeInTheDocument();
        expect(within(item).getByText('Queda también en el equipo de Imagina La Web')).toBeInTheDocument();
        const post = vi.spyOn(api, 'post').mockResolvedValue({ email: 'nora@imagina.co', invite_url: 'https://growth.test/invitacion/nuevo' });
        await user.click(within(item).getByRole('button', { name: /Copiar enlace/ }));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/agency/team/invitations/inv_1/resend', { send_email: false });
        expect(await screen.findByDisplayValue('https://growth.test/invitacion/nuevo')).toBeInTheDocument();
    });
});
