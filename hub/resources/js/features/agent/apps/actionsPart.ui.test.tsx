import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, useLocation } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import type { AgentAction } from '../actions';
import { ActionsPart, SandboxActionNotes } from '../Actions';
import type { AgentSettings } from '../types';
import type { AgentAppDetail, AgentAppSummary } from './apps';
import { appDetail, appSummary, appTool, toolAction } from './fixtures';

/* Las apps dentro de «Acciones» y de «Pruébalo» (0.90.0): lo que se prende de una app es una acción más del agente. */

const own = { id: 'aga_9', key: 'rastreo', type: 'http', name: 'Consultar mi envío', kind: 'read', permission: 'alone', mode: 'alone', status: 'active', detail: {}, when: 'Cuando pregunte por su envío.', fields: [], uses_30d: 2, tested_at: null, test_result: null } as unknown as AgentAction;
const ofApp = {
    ...own,
    id: 'aga_1',
    key: 'crear_factura',
    type: 'mcp',
    name: 'Crear factura',
    kind: 'write',
    permission: 'team',
    mode: 'team',
    detail: { app: { id: 'apg_1', name: 'Zapier', service: 'zapier' }, tool: 'create_invoice' },
} as unknown as AgentAction;

function hub({ actions = [], apps = [], detail }: { actions?: AgentAction[]; apps?: AgentAppSummary[]; detail?: AgentAppDetail } = {}) {
    return vi.spyOn(api, 'get').mockImplementation((path: string) => {
        if (path.endsWith('/agent/apps')) return Promise.resolve({ apps, limits: { apps: 10, connected: apps.length, tools: 15, on: 1 }, loose: false });
        if (path.endsWith('/agent/permissions')) return Promise.resolve({ items: [], alone_understood: true, can_manage: true });
        if (path.endsWith('/agent/actions')) return Promise.resolve({ actions, limits: { max: 20, used: actions.length }, variables: [] });
        if (detail && path.endsWith(`/agent/apps/${detail.id}`)) return Promise.resolve({ app: detail });
        return Promise.reject(new ApiError(404, 'not_found', 'No existe'));
    });
}

function Address() {
    return <output data-testid="address">{useLocation().search}</output>;
}

function show(node = <ActionsPart s={{ skills: {} } as unknown as AgentSettings} set={() => undefined} />, at = '', abilities = ['useInbox', 'manageWorkspace']) {
    const workspace = { id: 'ws_1', name: 'Tienda', locale: 'es-CO', timezone: 'America/Bogota', currency: 'COP', abilities, capabilities: {} } as unknown as Workspace;
    const client = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: 60_000 }, mutations: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={[`/w/ws_1/bandeja/agente?seccion=atiende&parte=acciones${at}`]}>
                <WorkspaceContext.Provider value={{ workspace, me: {} as never }}>
                    <TooltipProvider>{node}</TooltipProvider>
                    <Address />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
    return userEvent.setup({ delay: null });
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('las apps en «Acciones»', () => {
    it('sin nada todavía ofrece las dos maneras; «Conectar otra app» abre su hoja', async () => {
        hub();
        const user = show();
        expect(await screen.findByText(i18n.t('agent.actions.emptyTitle'))).toBeInTheDocument();
        expect(screen.getAllByRole('button', { name: 'Nueva acción' })).toHaveLength(1);
        await user.click(screen.getByRole('button', { name: 'Conectar otra app' }));
        expect(await screen.findByRole('dialog', { name: 'Conectar otra app' })).toBeInTheDocument();
        expect(screen.getByTestId('address').textContent).toBe('?seccion=atiende&parte=acciones&app=nueva');
    });

    it('con una app y ninguna acción propia no vuelve a vender la idea', async () => {
        hub({ apps: [appSummary({ on: 1 })], actions: [ofApp] });
        show();
        expect(await screen.findByRole('button', { name: /Zapier.*1 prendida de 3/ })).toBeInTheDocument();
        expect(screen.queryByText(i18n.t('agent.actions.emptyTitle'))).toBeNull();
        expect(screen.getByRole('button', { name: 'Nueva acción' })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Conectar otra app' })).toBeInTheDocument();
    });

    it('lo prendido en una app se ve en su app, no entre las propias, y cuenta en el tope', async () => {
        hub({ apps: [appSummary({ on: 1 })], actions: [own, ofApp] });
        show();
        expect((await screen.findByText('Consultar mi envío')).closest('article')).not.toBeNull();
        expect(screen.queryByText('Crear factura')).toBeNull();
        expect(screen.getByText('2 de 20, contando lo prendido en tus apps')).toBeInTheDocument();
    });

    it('el enlace a una acción de una app abre esa app', async () => {
        hub({ apps: [appSummary({ on: 1 })], actions: [ofApp], detail: appDetail([appTool({ action: toolAction() })]) });
        show(undefined, '&accion=aga_1');
        expect(await screen.findByRole('dialog', { name: 'Zapier' })).toBeInTheDocument();
        expect(screen.getByTestId('address').textContent).toBe('?seccion=atiende&parte=acciones&app=apg_1');
    });

    it('quien no administra no conecta', async () => {
        hub({ apps: [appSummary({ on: 1 })], actions: [own, ofApp] });
        show(undefined, '', ['useInbox']);
        await screen.findByText('Consultar mi envío');
        expect(screen.queryByRole('button', { name: 'Conectar otra app' })).toBeNull();
    });
});

describe('las apps en «Pruébalo»', () => {
    const call = (output: Record<string, unknown>, name = 'action_crear_factura') => ({ name, input: {}, output: JSON.stringify(output), error: null });

    it('la que cambia algo dice qué se habría mandado, sin hacerlo', async () => {
        hub({ actions: [ofApp] });
        show(<SandboxActionNotes last={{ tool_calls: [call({ ok: true, simulated: true, summary: 'Crear factura\nCorreo del cliente: ana@tienda.co\nValor: 120000' })], validation: null }} />);
        const note = await screen.findByText(/Habría usado «Crear factura»/);
        expect(note.textContent).toContain('en la prueba no se ejecuta');
        const item = note.closest('li') as HTMLElement;
        expect(within(item).getByText(/Correo del cliente: ana@tienda\.co/)).toBeInTheDocument();
        expect(within(item).getByText(/Valor: 120000/)).toBeInTheDocument();
        // El nombre no se repite: la primera línea del resumen es la misma acción.
        expect(item.textContent.match(/Crear factura/g)).toHaveLength(1);
    });

    it('la que consulta dice que consultó, y la que falló por falta de turno lo dice en palabras', async () => {
        hub({ actions: [own, ofApp] });
        show(<SandboxActionNotes last={{ tool_calls: [call({ ok: true, values: { estado: 'En camino' } }, 'action_rastreo'), call({ ok: false, error: 'no_turn' })], validation: null }} />);
        expect(await screen.findByText('Consultó «Consultar mi envío»')).toBeInTheDocument();
        await waitFor(() => expect(screen.getByText(/«Crear factura» falló: Muchos chats la estaban usando a la vez/)).toBeInTheDocument());
    });
});
