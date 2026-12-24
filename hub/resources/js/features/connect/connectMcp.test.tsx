import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';
import { keys } from '@/api/queries';
import type { Ability, Me, Workspace } from '@/api/types';
import { ConnectMcpPage } from './ConnectMcpPage';
import { initialMcpWorkspace, mcpScopes, mcpWorkspaces, newMcpScopes, safeResumeUrl, workspaceHasMcp } from './mcpLogic';

/*
 * Conectar Claude o ChatGPT al servidor MCP con OAuth (0.34.0, revisión de módulos A14; docs/api-publica.md §11): la persona elige
 * el negocio y ve lo que podrá hacer desde ahí con su rol. Con varios negocios no se elige ninguno, y uno sin el MCP en el plan no se
 * puede elegir. A quien ya lo tenía conectado y le falta un permiso (0.90.0) se le dice qué es lo nuevo.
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
    it('ofrece los negocios donde su rol le permite algo desde ahí', () => {
        const list = mcpWorkspaces([ws('ws_a', 'A'), ws('ws_b', 'B', { abilities: ['viewAssignedContacts'] }), ws('ws_c', 'C', { abilities: ['useInbox', 'useLeads'] })]);
        expect(list.map((w) => w.id)).toEqual(['ws_a', 'ws_c']);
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

    it('a quien ya lo tenía conectado le deja elegido ese negocio y le dice qué es lo nuevo', () => {
        const all = [ws('ws_a', 'A'), ws('ws_b', 'B')];
        const before = { workspace: 'ws_b', scopes: ['mcp', 'analytics:read'] };
        expect(initialMcpWorkspace(all, before)).toBe('ws_b');
        expect(initialMcpWorkspace(all, { ...before, workspace: 'ws_x' })).toBe('');
        expect(newMcpScopes(['analytics:read', 'leads:read'], 'ws_b', before)).toEqual(['leads:read']);
        // En otro negocio, o la primera vez, no hay «lo nuevo»: todo lo es.
        expect(newMcpScopes(['analytics:read', 'leads:read'], 'ws_a', before)).toEqual([]);
        expect(newMcpScopes(['leads:read'], 'ws_b', null)).toEqual([]);
    });

    it('Claude puede lo que permite el rol, como en el hub', () => {
        expect(mcpScopes(OWNER)).toEqual(['analytics:read', 'segments:read', 'contacts:read', 'contacts:pii', 'campaigns:write']);
        expect(mcpScopes(['viewDashboards'])).toEqual(['analytics:read']);
        expect(mcpScopes(['viewDashboards', 'viewAllContacts', 'manageMarketing'])).toEqual(['analytics:read', 'segments:read', 'contacts:read', 'campaigns:write']);
        expect(mcpScopes(['viewAssignedContacts'])).toEqual([]);
        // 0.70.0: quien atiende la bandeja ve y cambia lo que sabe el agente.
        expect(mcpScopes(['viewDashboards', 'useInbox'])).toEqual(['analytics:read', 'agent:read', 'agent:write']);
        // 0.90.0: un asesor, que no ve los tableros, también: el agente, sus leads y sus tareas.
        expect(mcpScopes(['useInbox', 'useLeads'])).toEqual(['agent:read', 'agent:write', 'leads:read', 'leads:write']);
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

    it('un asesor lo conecta con sus leads y sus tareas, sin las cifras del negocio', () => {
        renderPage(me([ws('ws_a', 'Clínica Norte', { role: 'agent', abilities: ['useInbox', 'useLeads'] })]), { ...REQUEST, client: { name: 'ChatGPT' }, redirect_host: 'chatgpt.com' });
        expect(screen.getByText('Conectar ChatGPT con tu negocio')).toBeInTheDocument();
        expect(screen.getByText('Ver los leads, sus notas y sus tareas')).toBeInTheDocument();
        expect(screen.queryByText('Consultar métricas e indicadores')).toBeNull();
        expect(screen.queryByText('Nuevo')).toBeNull();
        // No abre API e integraciones: se le dice dónde sí lo puede quitar.
        expect(screen.getByText(/Puedes quitarlo cuando quieras en ChatGPT/)).toBeInTheDocument();
        expect(screen.getByRole('button', { name: /Aprobar y volver/ })).toBeEnabled();
    });

    it('al volver a conectarlo, el negocio de antes ya está elegido y se marca lo nuevo', () => {
        renderPage(me([ws('ws_a', 'Clínica Norte', { abilities: [...OWNER, 'useLeads'] }), ws('ws_b', 'Café del Eje')]), {
            ...REQUEST,
            connected: { workspace: 'ws_a', scopes: ['mcp', 'analytics:read', 'segments:read', 'contacts:read', 'contacts:pii', 'campaigns:write'] },
        });
        expect(screen.getByRole('radio', { name: /Clínica Norte/ })).toBeChecked();
        expect(screen.getByText(/Ya lo tenías conectado/)).toBeInTheDocument();
        expect(screen.getAllByText('Nuevo')).toHaveLength(2);
        expect(screen.getByText('Ver los leads, sus notas y sus tareas').closest('li')).toHaveTextContent('Nuevo');
        expect(screen.getByText('Consultar métricas e indicadores').closest('li')).not.toHaveTextContent('Nuevo');
    });

    it('sin un negocio donde se pueda conectar, lo dice y no ofrece aprobar', () => {
        renderPage(me([ws('ws_a', 'Clínica Norte', { abilities: ['viewAssignedContacts'] })]));
        expect(screen.getByText(/No eres parte de un negocio/)).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /Aprobar y volver/ })).toBeNull();
        expect(screen.getByRole('button', { name: 'Cancelar' })).toBeInTheDocument();
    });

    it('sin una conexión pendiente avisa sin pedir nada', () => {
        renderPage(me([ws('ws_a', 'Clínica Norte')]), {});
        expect(screen.getByRole('alert')).toHaveTextContent('No hay una conexión pendiente');
        expect(screen.queryByRole('radio')).toBeNull();
    });
});
