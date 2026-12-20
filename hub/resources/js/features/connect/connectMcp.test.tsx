import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';
import { keys } from '@/api/queries';
import type { Ability, Me, Workspace } from '@/api/types';
import { ConnectMcpPage } from './ConnectMcpPage';
import { initialMcpWorkspace, mcpScopes, mcpWorkspaces, safeResumeUrl, workspaceHasMcp } from './mcpLogic';

/*
 * Conectar Claude al servidor MCP con OAuth (0.34.0, revisión de módulos A14; docs/api-publica.md §11): la persona elige
 * el negocio entre los que ve en sus tableros y ve lo que Claude podrá hacer con su rol. Con varios negocios no se elige
 * ninguno, y uno sin el MCP en el plan no se puede elegir.
 */

const OWNER: Ability[] = ['viewDashboards', 'viewAllContacts', 'exportContacts', 'manageMarketing', 'manageApi'];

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
        abilities: OWNER,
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

const REQUEST = { client: { name: 'Claude' }, redirect_host: 'claude.ai', auth_token: 'tok' };

function renderPage(data: Me, request: object = REQUEST) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: Infinity } } });
    client.setQueryData(keys.me, data);
    client.setQueryData(['mcp-oauth-request'], request);
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={['/conectar-mcp']}>
                <ConnectMcpPage />
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

afterEach(cleanup);

describe('lógica de /conectar-mcp', () => {
    it('ofrece los negocios donde la persona ve los tableros', () => {
        const list = mcpWorkspaces([ws('ws_a', 'A'), ws('ws_b', 'B', { abilities: ['viewAssignedContacts'] })]);
        expect(list.map((w) => w.id)).toEqual(['ws_a']);
        expect(mcpWorkspaces(undefined)).toEqual([]);
    });

    it('un plan sin el MCP no se puede elegir; con uno solo que lo tenga, queda elegido', () => {
        expect(workspaceHasMcp(ws('a', 'A', { modules: ['mcp'] }))).toBe(true);
        expect(workspaceHasMcp(ws('a', 'A', { modules: ['inbox'] }))).toBe(false);
        expect(workspaceHasMcp(ws('a', 'A'))).toBe(true);
        expect(initialMcpWorkspace([ws('ws_a', 'A')])).toBe('ws_a');
        expect(initialMcpWorkspace([ws('ws_a', 'A'), ws('ws_b', 'B')])).toBe('');
        expect(initialMcpWorkspace([ws('ws_a', 'A', { modules: ['inbox'] })])).toBe('');
    });

    it('Claude puede lo que permite el rol, como en el hub', () => {
        expect(mcpScopes(OWNER)).toEqual(['analytics:read', 'segments:read', 'contacts:read', 'contacts:pii', 'campaigns:write']);
        expect(mcpScopes(['viewDashboards'])).toEqual(['analytics:read']);
        expect(mcpScopes(['viewDashboards', 'viewAllContacts', 'manageMarketing'])).toEqual(['analytics:read', 'segments:read', 'contacts:read', 'campaigns:write']);
        expect(mcpScopes(['viewAssignedContacts'])).toEqual([]);
        // 0.70.0: quien atiende la bandeja ve y cambia lo que sabe el agente (sin el Inicio, nada).
        expect(mcpScopes(['viewDashboards', 'useInbox'])).toEqual(['analytics:read', 'agent:read', 'agent:write']);
        expect(mcpScopes(['useInbox'])).toEqual([]);
    });

    it('solo retoma una autorización del mismo hub', () => {
        expect(safeResumeUrl('/oauth/authorize?client_id=1')).toBe('/oauth/authorize?client_id=1');
        expect(safeResumeUrl('https://malo.test/oauth/authorize?x')).toBeNull();
        expect(safeResumeUrl('//malo.test/oauth/authorize?x')).toBeNull();
        expect(safeResumeUrl(undefined)).toBeNull();
    });
});

describe('ConnectMcpPage', () => {
    it('con varios negocios no elige ninguno y al elegir dice lo que podrá hacer Claude con ese rol', async () => {
        const user = userEvent.setup();
        renderPage(
            me([
                ws('ws_a', 'Clínica Norte'),
                ws('ws_b', 'Café del Eje', { role: 'viewer', abilities: ['viewDashboards'] }),
                ws('ws_c', 'Tienda Sur', { modules: ['inbox'] }),
            ]),
        );

        expect(screen.getByText('Conectar Claude con tu negocio')).toBeInTheDocument();
        expect(screen.getByText('¿Qué negocio conectas?')).toBeInTheDocument();
        const radios = screen.getAllByRole('radio');
        expect(radios).toHaveLength(3);
        expect(radios.every((r) => !(r as HTMLInputElement).checked)).toBe(true);
        expect(screen.getByRole('radio', { name: /Tienda Sur/ })).toBeDisabled();
        expect(screen.getByText('Su plan no incluye el servidor MCP')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: /Aprobar y volver/ })).toBeDisabled();

        await user.click(screen.getByRole('radio', { name: /Café del Eje/ }));
        expect(screen.getByRole('button', { name: /Aprobar y volver/ })).toBeEnabled();
        expect(screen.getByText('Lo que podrá hacer Claude')).toBeInTheDocument();
        expect(screen.getAllByRole('listitem')).toHaveLength(1);
        expect(screen.getByText('Volverás a claude.ai para terminar')).toBeInTheDocument();

        await user.click(screen.getByRole('radio', { name: /Clínica Norte/ }));
        expect(screen.getAllByRole('listitem')).toHaveLength(5);
    });

    it('sin acceso a los tableros de ningún negocio, lo dice y no ofrece aprobar', () => {
        renderPage(me([ws('ws_a', 'Clínica Norte', { abilities: ['viewAssignedContacts'] })]));
        expect(screen.getByText(/No tienes acceso a los tableros/)).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /Aprobar y volver/ })).toBeNull();
        expect(screen.getByRole('button', { name: 'Cancelar' })).toBeInTheDocument();
    });

    it('sin una conexión pendiente avisa sin pedir nada', () => {
        renderPage(me([ws('ws_a', 'Clínica Norte')]), {});
        expect(screen.getByRole('alert')).toHaveTextContent('No hay una conexión pendiente');
        expect(screen.queryByRole('radio')).toBeNull();
    });
});
