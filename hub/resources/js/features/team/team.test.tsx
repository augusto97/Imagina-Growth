import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import { keys } from '@/api/queries';
import { TooltipProvider } from '@/components/ui/tooltip';
import type { Ability, Me, MembersResponse, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { useToasts } from '@/stores/toast';
import { busyInvitation, EXPIRES_SOON_MS, invitationStatus, seatsFull, seatsLabel, teamSummary } from './logic';
import { TeamPage } from './TeamPage';

/*
 * Equipo (0.26.1): el límite de personas del plan se ve y se respeta al invitar (E20) y «Revocar» solo carga en la
 * invitación que se tocó (E21). 0.31.0 (A9): el enlace al invitar, «Copiar enlace», «Reenviar» y las vencidas.
 */

function ws(abilities: Ability[]): Workspace {
    return {
        id: 'ws_1',
        name: 'Café del Eje',
        slug: 'cafe',
        account_id: 'acc_1',
        country: 'CO',
        timezone: 'America/Bogota',
        currency: 'COP',
        locale: 'es-CO',
        role: 'owner',
        abilities,
        status: 'active',
        settings: {},
    } as unknown as Workspace;
}

const me = {
    user: { id: 'usr_1', name: 'Laura Gómez', email: 'laura@cafe.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [],
    require_two_factor: false,
} as unknown as Me;

/** Una invitación vigente sin importar el día en que corran las pruebas (no «a punto de vencer»). */
const LATER = new Date(Date.now() + 6 * 86_400_000).toISOString();

function data(seats: MembersResponse['seats']): MembersResponse {
    return {
        members: [
            { id: 'usr_1', name: 'Laura Gómez', email: 'laura@cafe.co', role: 'owner', two_factor_enabled: true, last_login_at: null },
            { id: 'usr_2', name: 'Pedro Ruiz', email: 'pedro@cafe.co', role: 'agent', two_factor_enabled: false, last_login_at: null },
        ],
        invitations: [
            { id: 'inv_1', email: 'ana@cafe.co', role: 'agent', expires_at: LATER },
            { id: 'inv_2', email: 'luis@cafe.co', role: 'viewer', expires_at: LATER },
        ],
        seats,
    };
}

function renderPage(response: MembersResponse, abilities: Ability[] = ['manageMembers', 'manageBilling', 'viewWorkspace']) {
    const workspace = ws(abilities);
    const client = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: Infinity } } });
    client.setQueryData(keys.members(workspace.id), response);
    render(
        <QueryClientProvider client={client}>
            <WorkspaceContext.Provider value={{ workspace, me }}>
                <TooltipProvider>
                    <MemoryRouter initialEntries={['/w/ws_1/equipo']}>
                        <TeamPage />
                    </MemoryRouter>
                </TooltipProvider>
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
}

async function chooseRole(name: string) {
    await userEvent.click(screen.getByLabelText('Rol'));
    await userEvent.click(await screen.findByRole('menuitemradio', { name: new RegExp(`^${name}`) }));
}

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

describe('reglas de Equipo', () => {
    it('sabe si el plan ya no tiene lugar (miembros e invitaciones pendientes)', () => {
        expect(seatsFull({ used: 4, limit: 4 })).toBe(true);
        expect(seatsFull({ used: 3, limit: 4 })).toBe(false);
        expect(seatsFull({ used: 40, limit: null })).toBe(false);
        expect(seatsFull(undefined)).toBe(false);
        expect(seatsLabel({ used: 3, limit: 4 })).toEqual({ used: 3, limit: 4 });
        expect(seatsLabel({ used: 3, limit: null })).toBeNull();
    });

    it('«Copiar enlace» y «Reenviar» cargan solo en la fila que se tocó', () => {
        expect(busyInvitation(true, { id: 'inv_2' }, 'inv_2')).toBe(true);
        expect(busyInvitation(true, { id: 'inv_2' }, 'inv_1')).toBe(false);
        expect(busyInvitation(false, { id: 'inv_2' }, 'inv_2')).toBe(false);
        expect(busyInvitation(true, undefined, 'inv_2')).toBe(false);
    });

    it('dice si una invitación venció, vence pronto o está al día', () => {
        const now = Date.parse('2026-12-11T12:00:00Z');
        expect(invitationStatus({ expires_at: '2026-12-10T12:00:00Z' }, now)).toBe('expired');
        expect(invitationStatus({ expires_at: '2026-12-20T12:00:00Z', expired: true }, now)).toBe('expired');
        expect(invitationStatus({ expires_at: new Date(now + EXPIRES_SOON_MS - 1).toISOString() }, now)).toBe('soon');
        expect(invitationStatus({ expires_at: '2026-12-18T12:00:00Z', expired: false }, now)).toBe('pending');
    });
});

describe('en qué anda cada persona (0.88.0)', () => {
    it('dice por qué no está y cuándo vuelve; quien no está disponible muestra su último ingreso', () => {
        const base = data(undefined);
        const back = new Date(Date.now() + 40 * 60_000).toISOString();
        const [laura, pedro] = base.members as [MembersResponse['members'][number], MembersResponse['members'][number]];
        renderPage({
            ...base,
            members: [
                { ...laura, online: true, status: 'available', back_at: null },
                { ...pedro, online: false, status: 'lunch', back_at: back },
                { ...pedro, id: 'usr_3', name: 'Marta Díaz', online: false, status: 'off', back_at: null, last_login_at: new Date(Date.now() - 3 * 3_600_000).toISOString() },
            ],
        });
        expect(screen.getByText('Atendiendo ahora')).toBeInTheDocument();
        expect(screen.getByText(/^Almuerzo, vuelve (mañana )?a las? \d/)).toBeInTheDocument();
        expect(screen.getByText('hace 3 horas')).toBeInTheDocument();
        expect(screen.queryByText('No disponible')).toBeNull();
    });
});

describe('resumen del equipo (0.61.0)', () => {
    it('cuenta quién atiende ahora, la verificación en dos pasos y los equipos de la bandeja', () => {
        expect(
            teamSummary([
                { two_factor_enabled: true, online: true, teams: ['Ventas', 'Soporte'] },
                { two_factor_enabled: false, online: false, teams: ['Ventas'] },
                { two_factor_enabled: true },
            ]),
        ).toEqual({ people: 3, online: 1, twoFactor: 2, teams: [{ name: 'Ventas', count: 2 }, { name: 'Soporte', count: 1 }] });
        expect(teamSummary([])).toEqual({ people: 0, online: 0, twoFactor: 0, teams: [] });
    });
});

describe('pantalla de Equipo', () => {
    it('dice una sola vez cuántas personas caben en el plan (0.81.0)', () => {
        renderPage(data({ used: 2, limit: 25 }));
        expect(screen.getByText('2 de 25 personas de tu plan')).toBeInTheDocument();
        expect(screen.queryByText('/ 25')).not.toBeInTheDocument();
        expect(screen.getAllByText(/25/)).toHaveLength(1);
    });

    it('qué puede hacer cada rol se abre con un enlace; en la pantalla no hay una tarjeta fija (0.84.0)', async () => {
        renderPage(data({ used: 2, limit: 25 }));
        expect(screen.queryByText('Todo, también el plan, los pagos y borrar el negocio.')).toBeNull();
        await userEvent.click(screen.getByRole('button', { name: 'Qué puede hacer cada rol' }));
        expect(await screen.findByText('Todo, también el plan, los pagos y borrar el negocio.')).toBeInTheDocument();
    });

    it('con el plan lleno dice el límite, apaga «Invitar» y lleva a los planes al dueño', () => {
        renderPage(data({ used: 4, limit: 4 }));
        expect(screen.getByText('4 de 4 personas de tu plan')).toBeTruthy();
        expect(screen.getByText('Llegaste al límite de personas de tu plan')).toBeTruthy();
        expect(screen.getByText(/Tu plan permite 4 personas en el equipo y ya están todas/)).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Ver planes' }).getAttribute('href')).toBe('/w/ws_1/facturacion#planes');
        expect(screen.getByRole<HTMLButtonElement>('button', { name: /Invitar/ }).disabled).toBe(true);
    });

    it('quien no maneja el plan sabe a quién pedírselo', () => {
        renderPage(data({ used: 2, limit: 2 }), ['manageMembers', 'viewWorkspace']);
        expect(screen.getByText(/pídele al dueño del negocio un plan más grande/)).toBeTruthy();
        expect(screen.queryByRole('link', { name: 'Ver planes' })).toBeNull();
    });

    it('con lugar o sin límite no avisa nada', () => {
        renderPage(data({ used: 4, limit: null }));
        expect(screen.queryByText('Llegaste al límite de personas de tu plan')).toBeNull();
        expect(screen.queryByText(/personas de tu plan/)).toBeNull();
        expect(screen.getByRole<HTMLButtonElement>('button', { name: /Invitar/ }).disabled).toBe(false);
    });

    it('revocar pregunta con el correo de esa invitación y no hace nada hasta confirmar (0.84.0)', async () => {
        const gone = vi.spyOn(api, 'delete').mockResolvedValue({});
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        renderPage(data({ used: 4, limit: 10 }));
        const buttons = screen.getAllByRole('button', { name: 'Revocar' });
        expect(buttons).toHaveLength(2);
        await user.click(buttons[1] as HTMLElement);
        const dialog = screen.getByRole('alertdialog', { name: '¿Revocar la invitación de luis@cafe.co?' });
        expect(gone).not.toHaveBeenCalled();
        await user.click(within(dialog).getByRole('button', { name: 'Revocar invitación' }));
        await waitFor(() => expect(gone).toHaveBeenCalledWith('/api/w/ws_1/invitations/inv_2'));
    });

    it('al invitar muestra el enlace para copiarlo, por si el correo no llega', async () => {
        vi.spyOn(api, 'post').mockResolvedValue({ id: 'inv_9', email: 'sara@cafe.co', role: 'agent', expires_at: '2026-12-18T00:00:00Z', invite_url: 'https://growth.test/invitacion/abc' });
        renderPage(data({ used: 2, limit: 10 }));
        await userEvent.click(screen.getByRole('button', { name: /Invitar/ }));
        await userEvent.type(screen.getByLabelText('Correo'), 'sara@cafe.co');
        await chooseRole('Agente');
        await userEvent.click(screen.getByRole('button', { name: /Enviar invitación/ }));
        expect(await screen.findByText('Invitación lista')).toBeTruthy();
        expect(screen.getByDisplayValue('https://growth.test/invitacion/abc')).toBeTruthy();
        expect(screen.getByText(/Le enviamos un correo a sara@cafe.co/)).toBeTruthy();
    });

    it('«Invitar» no trae un rol puesto: lo elige quien invita (0.84.0)', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ id: 'inv_9', email: 'sara@cafe.co', role: 'agent', expires_at: '2026-12-18T00:00:00Z', invite_url: 'https://growth.test/invitacion/abc' });
        renderPage(data({ used: 2, limit: 10 }));
        await userEvent.click(screen.getByRole('button', { name: /Invitar/ }));
        const role = screen.getByLabelText('Rol');
        expect(role).toHaveTextContent('Elige un rol');
        await userEvent.type(screen.getByLabelText('Correo'), 'sara@cafe.co');
        await userEvent.click(screen.getByRole('button', { name: /Enviar invitación/ }));
        await waitFor(() => expect(role).toHaveFocus());
        expect(role).toHaveAccessibleDescription(/Elige qué podrá hacer/);
        expect(post).not.toHaveBeenCalled();
        await chooseRole('Agente');
        expect(screen.queryByText('Elige qué podrá hacer.')).toBeNull();
        expect(role).toHaveAccessibleDescription(/^Agente Solo responde los chats que le asignan/);
        await userEvent.click(screen.getByRole('button', { name: /Enviar invitación/ }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/invitations', { email: 'sara@cafe.co', role: 'agent' }));
    });

    it('«Copiar enlace» pide un enlace nuevo sin correo y lo muestra', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ id: 'inv_2', email: 'luis@cafe.co', role: 'viewer', expires_at: '2026-12-18T00:00:00Z', invite_url: 'https://growth.test/invitacion/nuevo' });
        renderPage(data({ used: 4, limit: 10 }));
        await userEvent.click(screen.getAllByRole('button', { name: /Copiar enlace/ })[1] as HTMLElement);
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/invitations/inv_2/resend', { send_email: false });
        expect(await screen.findByText('Enlace nuevo para luis@cafe.co')).toBeTruthy();
        expect(screen.getByDisplayValue('https://growth.test/invitacion/nuevo')).toBeTruthy();
    });

    it('«Reenviar» manda el correo otra vez y una vencida se ve como vencida', async () => {
        const response = data({ used: 4, limit: 10 });
        response.invitations[0] = { id: 'inv_1', email: 'ana@cafe.co', role: 'agent', expires_at: '2026-12-01T00:00:00Z', expired: true };
        const post = vi.spyOn(api, 'post').mockResolvedValue({ ...response.invitations[0], expired: false, invite_url: 'https://growth.test/invitacion/x' });
        renderPage(response);
        expect(screen.getByText(/Venció el /)).toBeTruthy();
        await userEvent.click(screen.getAllByRole('button', { name: /Reenviar/ })[0] as HTMLElement);
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/invitations/inv_1/resend', { send_email: true });
    });
    it('0.67.2: el perfil se elige en un menú que dice debajo de cada opción qué puede hacer', async () => {
        const patch = vi.spyOn(api, 'patch').mockResolvedValue({});
        renderPage(data({ used: 2, limit: 10 }));
        await userEvent.click(screen.getByLabelText('Rol de Pedro Ruiz'));
        const marketing = await screen.findByRole('menuitemradio', { name: /^Marketing/ });
        expect(marketing.textContent).toContain('No cambia los ajustes ni invita personas.');
        expect(screen.getByRole('menuitemradio', { name: /^Agente/ }).getAttribute('aria-checked')).toBe('true');
        await userEvent.click(marketing);
        expect(patch).toHaveBeenCalledWith(expect.stringMatching(/\/members\/usr_2$/), { role: 'marketing' });
    });
});

/* Quitar a alguien que además entra a todos los clientes por la agencia (0.87.0): son dos accesos y se deciden los dos. */
describe('Equipo de un negocio de una agencia (0.87.0)', () => {
    const agency = (over: Partial<NonNullable<MembersResponse['agency']>> = {}): MembersResponse => ({
        ...data({ used: 2, limit: null }),
        members: [
            { id: 'usr_1', name: 'Laura Gómez', email: 'laura@cafe.co', role: 'owner', two_factor_enabled: true, last_login_at: null, agency: 'owner', also_in: [] },
            { id: 'usr_2', name: 'Pedro Ruiz', email: 'pedro@cafe.co', role: 'agent', two_factor_enabled: false, last_login_at: null, agency: 'member', also_in: ['Café Sierra'] },
            { id: 'usr_3', name: 'Sara Mora', email: 'sara@cafe.co', role: 'agent', two_factor_enabled: false, last_login_at: null, agency: null, also_in: [] },
        ],
        invitations: [{ id: 'inv_1', email: 'ana@cafe.co', role: 'admin', agency: 'member', expires_at: LATER }],
        agency: { name: 'Imagina La Web', owners: ['Laura Gómez'], can_remove: true, review: 0, ...over },
    });
    const row = (name: string) => screen.getByText(name).closest('li') as HTMLElement;
    const openRemove = async (name: string) => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        await user.click(within(row(name)).getByRole('button', { name: 'Quitar del equipo' }));
        return { user, dialog: screen.getByRole('alertdialog', { name: `¿Quitar a ${name} del equipo?` }) };
    };
    const lastToast = () => useToasts.getState().toasts.at(-1);

    it('debajo del nombre dice quién entra a todos los clientes, y en la invitación también', () => {
        renderPage(agency());
        expect(within(row('Laura Gómez')).getByText('Entra a todos los clientes de la agencia')).toBeInTheDocument();
        expect(within(row('Pedro Ruiz')).getByText('Entra a todos los clientes de la agencia')).toBeInTheDocument();
        expect(within(row('Sara Mora')).queryByText('Entra a todos los clientes de la agencia')).toBeNull();
        expect(within(row('ana@cafe.co')).getByText('Al aceptar entra también a todos los clientes de la agencia')).toBeInTheDocument();
        // Nadie salió y sigue entrando: no hay nada que revisar.
        expect(screen.queryByRole('link', { name: 'Revisar' })).toBeNull();
    });

    it('el dueño de la agencia le quita las dos cosas: la casilla viene encendida', async () => {
        const send = vi.spyOn(api, 'delete').mockResolvedValue({ ok: true, agency: null });
        renderPage(agency());
        const { user, dialog } = await openRemove('Pedro Ruiz');
        const box = within(dialog).getByRole('checkbox', { name: /^Que tampoco entre a los negocios de tus clientes/ });
        expect(box).toBeChecked();
        expect(within(dialog).getByText(/Va a seguir entrando a Café Sierra, porque es de su equipo/)).toBeInTheDocument();
        // «Deja de entrar a este negocio» es cierto con la casilla encendida.
        await user.click(within(dialog).getByRole('button', { name: 'Quitar del equipo' }));
        await waitFor(() => expect(send).toHaveBeenCalledWith('/api/w/ws_1/members/usr_2', { agency: true }));
        await waitFor(() => expect(lastToast()?.title).toBe('Pedro Ruiz ya no es del equipo de Café del Eje ni entra por la agencia'));
        expect(lastToast()?.description).toBe('Sigue entrando a Café Sierra, porque es de su equipo.');
    });

    it('sin la casilla, el resultado dice que sigue entrando y dónde se le quita', async () => {
        const send = vi.spyOn(api, 'delete').mockResolvedValue({ ok: true, agency: 'member' });
        renderPage(agency());
        const { user, dialog } = await openRemove('Pedro Ruiz');
        await user.click(within(dialog).getByRole('checkbox', { name: /^Que tampoco entre/ }));
        expect(within(dialog).getByText(/Va a seguir entrando a este negocio y a los de todos tus clientes/)).toBeInTheDocument();
        await user.click(within(dialog).getByRole('button', { name: 'Quitar del equipo' }));
        await waitFor(() => expect(send).toHaveBeenCalledWith('/api/w/ws_1/members/usr_2', { agency: false }));
        await waitFor(() => expect(lastToast()?.title).toBe('Pedro Ruiz ya no es del equipo de Café del Eje, pero sigue entrando por la agencia'));
        expect(lastToast()?.description).toContain('Agencia → Equipo');
    });

    it('la casilla vuelve encendida con cada persona, y quien no entra por la agencia no la ve', async () => {
        renderPage(agency());
        const first = await openRemove('Pedro Ruiz');
        await first.user.click(within(first.dialog).getByRole('checkbox', { name: /^Que tampoco entre/ }));
        await first.user.click(within(first.dialog).getByRole('button', { name: 'Cancelar' }));
        const other = await openRemove('Sara Mora');
        expect(within(other.dialog).queryByRole('checkbox')).toBeNull();
        expect(within(other.dialog).getByText(/^Deja de entrar a este negocio/)).toBeInTheDocument();
        await other.user.click(within(other.dialog).getByRole('button', { name: 'Cancelar' }));
        const again = await openRemove('Pedro Ruiz');
        expect(within(again.dialog).getByRole('checkbox', { name: /^Que tampoco entre/ })).toBeChecked();
    });

    it('el dueño del cliente sabe que va a seguir entrando y a quién pedírselo', async () => {
        const send = vi.spyOn(api, 'delete').mockResolvedValue({ ok: true, agency: 'member' });
        renderPage(agency({ can_remove: false, owners: ['Ana Agencia', 'Beto Agencia'] }));
        const { user, dialog } = await openRemove('Pedro Ruiz');
        expect(within(dialog).queryByRole('checkbox')).toBeNull();
        expect(within(dialog).getByText('Va a seguir entrando por la agencia')).toBeInTheDocument();
        expect(within(dialog).getByText(/Es de Imagina La Web, que administra este negocio.*pídele a Ana Agencia o Beto Agencia/)).toBeInTheDocument();
        // No se le dice que deja de entrar: no es cierto.
        expect(within(dialog).queryByText(/Deja de entrar a este negocio/)).toBeNull();
        await user.click(within(dialog).getByRole('button', { name: 'Quitar del equipo' }));
        await waitFor(() => expect(send).toHaveBeenCalledWith('/api/w/ws_1/members/usr_2'));
        await waitFor(() => expect(lastToast()?.title).toBe('Pedro Ruiz ya no es del equipo de Café del Eje, pero sigue entrando por la agencia'));
        expect(lastToast()?.description).toBe('Para que tampoco entre, pídele a Ana Agencia o Beto Agencia que le quite el acceso.');
    });

    it('la confirmación se cierra cuando la persona ya no está en la lista: el foco no se queda en una fila que se borra', async () => {
        vi.spyOn(api, 'delete').mockResolvedValue({ ok: true, agency: null });
        const after = agency();
        after.members = after.members.filter((m) => m.id !== 'usr_3');
        vi.spyOn(api, 'get').mockImplementation(() => new Promise((resolve) => setTimeout(() => resolve(after as never), 40)));
        renderPage(agency());
        const { user, dialog } = await openRemove('Sara Mora');
        await user.click(within(dialog).getByRole('button', { name: 'Quitar del equipo' }));
        await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());
        expect(screen.queryByText('sara@cafe.co')).toBeNull();
    });

    it('si alguien salió y todavía entra, el dueño de la agencia lo sabe y va a decidirlo', () => {
        renderPage(agency({ review: 2 }));
        expect(screen.getByText('2 personas que salieron de un equipo todavía entran a los negocios de tus clientes')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Revisar' })).toHaveAttribute('href', '/w/ws_1/agencia?tab=equipo');
    });
});
