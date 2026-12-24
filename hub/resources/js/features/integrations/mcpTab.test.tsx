import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import '@/lib/i18n';
import type { IntegrationsOverview } from './api';
import { McpTab } from './McpTab';

/* Conectar Claude o ChatGPT (0.84.0): los pasos con la dirección a la vista, un solo enlace y los borradores solo si los hay. */

const overview = { plan: { api: true, mcp: true }, mcp_url: 'https://hub.test/api/mcp' } as unknown as IntegrationsOverview;

function show(drafts: unknown[], abilities: string[] = ['manageMarketing']) {
    const get = vi.spyOn(api, 'get').mockResolvedValue({ data: drafts });
    const workspace = { id: 'ws_1', locale: 'es-CO', timezone: 'America/Bogota', abilities } as unknown as Workspace;
    const onCreateToken = vi.fn();
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace, me: {} as Me }}>
                <McpTab ws="ws_1" overview={overview} highlight={null} onCreateToken={onCreateToken} />
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
    return { get, onCreateToken };
}

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('conectar Claude o ChatGPT', () => {
    it('trae la dirección, los pasos y un solo enlace; sin borradores no sale su tarjeta', async () => {
        const { onCreateToken } = show([]);
        expect(screen.getByLabelText('Dirección para conectarlo')).toHaveValue('https://hub.test/api/mcp');
        expect(screen.getByText(/Pégala, pulsa «Continue»/)).toBeInTheDocument();
        expect(screen.getAllByRole('link')).toHaveLength(1);
        expect(screen.queryByText('Borradores propuestos por agentes')).toBeNull();
        await userEvent.click(screen.getByText('Claude Code u otro programa'));
        await userEvent.click(screen.getByRole('button', { name: 'Crear token MCP' }));
        expect(onCreateToken).toHaveBeenCalled();
    });

    it('con un borrador, sale arriba con «Aprobar»', async () => {
        show([{ id: 'drf_1', name: 'Clientas dormidas', description: null, status: 'draft', created_at: '2026-12-20T15:00:00Z' }]);
        expect(await screen.findByText('Clientas dormidas')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Aprobar' })).toBeInTheDocument();
    });
});
