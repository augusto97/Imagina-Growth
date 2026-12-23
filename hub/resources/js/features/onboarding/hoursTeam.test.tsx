import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { keys } from '@/api/queries';
import type { Ability, Me, MembersResponse, Workspace } from '@/api/types';
import { useHoursForm } from '@/features/settings/useHoursForm';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { hasUnsaved } from '@/lib/unsaved';
import { HoursAndTeam } from './steps/HoursAndTeam';

/*
 * «Tu horario y tu equipo» en el asistente (0.34.0, A11): pide el único horario (un horario por día y «cerrado en
 * festivos») y deja invitar al equipo con el rol «agente»; cada parte solo con su permiso.
 */

function ws(abilities: Ability[], settings: Record<string, unknown> = {}): Workspace {
    return {
        id: 'ws_1',
        name: 'Café del Eje',
        country: 'CO',
        timezone: 'America/Bogota',
        currency: 'COP',
        role: 'owner',
        abilities,
        settings,
    } as unknown as Workspace;
}

const me = { user: { id: 'usr_1', name: 'Laura' }, workspaces: [] } as unknown as Me;
const members: MembersResponse = {
    members: [{ id: 'usr_1', name: 'Laura', email: 'laura@cafe.co', role: 'owner', two_factor_enabled: true, last_login_at: null }],
    invitations: [{ id: 'inv_1', email: 'ana@cafe.co', role: 'agent', expires_at: '2026-12-20T00:00:00Z' }],
};

function Part() {
    return <HoursAndTeam hours={useHoursForm()} />;
}

function renderPart(workspace: Workspace) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: Infinity } } });
    client.setQueryData(keys.members(workspace.id), members);
    return render(
        <QueryClientProvider client={client}>
            <WorkspaceContext.Provider value={{ workspace, me }}>
                <Part />
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
}

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('Tu horario y tu equipo', () => {
    it('guarda el horario por día que eligió la persona', async () => {
        const patch = vi.spyOn(api, 'patch').mockResolvedValue({});
        renderPart(ws(['manageWorkspace', 'manageMembers']));

        expect(screen.getByText('En el equipo: 1 persona · 1 invitación pendiente')).toBeTruthy();
        // Abre el sábado (cerrado de fábrica) con la franja más común.
        await userEvent.click(screen.getByRole('switch', { name: 'Abre el sábado' }));
        await userEvent.click(screen.getByRole('button', { name: 'Guardar mi horario' }));

        expect(patch).toHaveBeenCalledWith('/api/w/ws_1', {
            business_hours: { mon: '08:00-18:00', tue: '08:00-18:00', wed: '08:00-18:00', thu: '08:00-18:00', fri: '08:00-18:00', sat: '08:00-18:00', sun: null, closed_holidays: true },
        });
    });

    it('con un horario guardado lo dice en palabras y no deja guardar sin cambios', () => {
        renderPart(ws(['manageWorkspace'], { business_hours: { days: [1, 2, 3, 4, 5, 6], start: '09:00', end: '17:00' } }));

        expect(screen.getByText('Guardado: lunes a sábado de 9:00 a 17:00. Festivos, cerrado.')).toBeTruthy();
        expect(screen.getByRole<HTMLButtonElement>('button', { name: 'Guardar cambios' }).disabled).toBe(true);
        // Sin permiso para el equipo, no aparece la invitación.
        expect(screen.queryByRole('button', { name: 'Invitar a alguien' })).toBeNull();
    });

    it('invita con el rol «agente» por defecto', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ id: 'inv_9', email: 'sara@cafe.co', role: 'agent', expires_at: '2026-12-18T00:00:00Z', invite_url: 'https://growth.test/invitacion/abc' });
        renderPart(ws(['manageMembers']));

        expect(screen.queryByRole('button', { name: 'Guardar mi horario' })).toBeNull();
        await userEvent.click(screen.getByRole('button', { name: 'Invitar a alguien' }));
        await userEvent.type(screen.getByLabelText('Correo'), 'sara@cafe.co');
        await userEvent.click(screen.getByRole('button', { name: /Enviar invitación/ }));

        expect(post).toHaveBeenCalledWith('/api/w/ws_1/invitations', { email: 'sara@cafe.co', role: 'agent' });
        expect(await screen.findByText(/sara@cafe.co/)).toBeTruthy();
    });

    it('lo que cambió queda anotado para preguntar antes de salir; el horario de ejemplo que nadie tocó, no (0.84.0)', async () => {
        const view = renderPart(ws(['manageWorkspace']));
        expect(hasUnsaved()).toBe(false);
        await userEvent.click(screen.getByRole('switch', { name: 'Abre el sábado' }));
        expect(hasUnsaved()).toBe(true);
        view.unmount();
        expect(hasUnsaved()).toBe(false);
    });

    it('sin permisos no aparece', () => {
        const { container } = renderPart(ws(['viewDashboards']));
        expect(container.textContent).toBe('');
    });
});
