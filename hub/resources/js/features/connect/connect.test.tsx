import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';
import { keys } from '@/api/queries';
import type { Me, Workspace } from '@/api/types';
import { ConnectPage } from './ConnectPage';
import { connectableWorkspaces, connectWorkspaceState, initialConnectWorkspace, sameNameAsSite } from './logic';

/*
 * Conectar un sitio (0.26.1, E13): con más de un negocio no se elige ninguno por defecto. Una agencia que conectaba la
 * web de un cliente sin fijarse la dejaba en el primer negocio de la lista y mezclaba los datos de dos clientes.
 */

function ws(id: string, name: string, extra: Partial<Workspace> = {}): Workspace {
    return {
        id,
        name,
        slug: id,
        account_id: 'acc_1',
        country: 'CO',
        timezone: 'America/Bogota',
        currency: 'COP',
        locale: 'es-CO',
        industry: null,
        legal_name: null,
        privacy_policy_url: null,
        settings: {},
        status: 'active',
        role: 'owner',
        abilities: ['manageSites'],
        requires_two_factor: false,
        ...extra,
    };
}

function me(workspaces: Workspace[]): Me {
    return {
        user: { id: 'usr_1', name: 'Laura Gómez', email: 'laura@agencia.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
        workspaces,
        require_two_factor: false,
    };
}

const QUERY = '?site=https%3A%2F%2Fcafedeleje.co&nonce=abc&return=https%3A%2F%2Fcafedeleje.co%2Fwp-admin&name=Caf%C3%A9%20del%20Eje';

function renderPage(data: Me) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: Infinity } } });
    client.setQueryData(keys.me, data);
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={[`/connect${QUERY}`]}>
                <ConnectPage />
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

afterEach(cleanup);

describe('lógica de /connect', () => {
    it('solo ofrece los negocios donde la persona puede conectar sitios', () => {
        const list = connectableWorkspaces([ws('ws_a', 'A'), ws('ws_b', 'B', { abilities: [] })]);
        expect(list.map((w) => w.id)).toEqual(['ws_a']);
        expect(connectableWorkspaces(undefined)).toEqual([]);
    });

    it('con un solo negocio lo elige; con varios, ninguno', () => {
        expect(initialConnectWorkspace([ws('ws_a', 'A')])).toBe('ws_a');
        expect(initialConnectWorkspace([ws('ws_a', 'A'), ws('ws_b', 'B')])).toBe('');
        expect(initialConnectWorkspace([])).toBe('');
    });

    it('marca el negocio con el mismo nombre del sitio sin elegirlo', () => {
        expect(sameNameAsSite('Café del Eje', 'Cafe del eje')).toBe(true);
        expect(sameNameAsSite('Café del Eje SAS', 'Café del Eje')).toBe(true);
        expect(sameNameAsSite('Clínica Norte', 'Café del Eje')).toBe(false);
        expect(sameNameAsSite('Clínica Norte', null)).toBe(false);
    });

    it('dice si el negocio ya tiene una web', () => {
        expect(connectWorkspaceState(ws('a', 'A', { connections: { site: 'connected', channels: [] } }))).toBe('has_site');
        expect(connectWorkspaceState(ws('a', 'A', { connections: { site: 'disconnected', channels: [] } }))).toBe('site_disconnected');
        expect(connectWorkspaceState(ws('a', 'A'))).toBe('no_site');
    });
});

describe('ConnectPage', () => {
    it('con varios negocios no elige ninguno y «Conectar» espera a que la persona elija', async () => {
        const user = userEvent.setup();
        renderPage(
            me([
                ws('ws_a', 'Clínica Norte', { connections: { site: 'connected', channels: [] } }),
                ws('ws_b', 'Café del Eje'),
            ]),
        );

        expect(screen.getByText('¿De qué negocio es esta web?')).toBeInTheDocument();
        const radios = screen.getAllByRole('radio');
        expect(radios).toHaveLength(2);
        expect(radios.every((r) => !(r as HTMLInputElement).checked)).toBe(true);
        expect(screen.getByRole('button', { name: /Conectar/ })).toBeDisabled();
        expect(screen.getByText('Elige el negocio para seguir')).toBeInTheDocument();
        expect(screen.getByText('Ya tiene una web conectada')).toBeInTheDocument();
        expect(screen.getByText('Mismo nombre')).toBeInTheDocument();

        await user.click(screen.getByRole('radio', { name: /Café del Eje/ }));
        await waitFor(() => expect(screen.getByRole('button', { name: /Conectar/ })).toBeEnabled());
        expect(screen.getByText('Volverás a cafedeleje.co para terminar')).toBeInTheDocument();
    });

    it('con un solo negocio queda elegido', async () => {
        renderPage(me([ws('ws_b', 'Café del Eje')]));
        expect(screen.getByRole('radio', { name: /Café del Eje/ })).toBeChecked();
        await waitFor(() => expect(screen.getByRole('button', { name: /Conectar/ })).toBeEnabled());
    });
});
