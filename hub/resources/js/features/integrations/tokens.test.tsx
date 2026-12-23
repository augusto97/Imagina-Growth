import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import type { ApiClientRow, IntegrationsOverview } from './api';
import { CreateTokenDialog, TokensTab } from './TokensTab';

/* Vencimiento y edición de un token de la API (0.81.0): la clave no cambia; el día es el del negocio. */

const overview = { plan: { api: true, mcp: true }, base_url: 'https://hub.test/api/v1', docs_url: 'https://hub.test/api/docs', rate_limit_per_minute: 300, requests_this_month: 0, scopes: ['orders:read', 'leads:read', 'mcp'], default_scopes: ['orders:read'] } as unknown as IntegrationsOverview;
const workspace = { id: 'ws_1', locale: 'es-CO', timezone: 'America/Bogota' } as unknown as Workspace;
const token: ApiClientRow = {
    id: 'api_1',
    name: 'Zapier',
    kind: 'token',
    preset: null,
    scopes: ['orders:read'],
    token_prefix: 'igr_abc',
    last_used_at: null,
    revoked_at: null,
    created_at: '2026-12-01T15:00:00Z',
    // El final del 31 de enero en Bogotá.
    expires_at: '2099-02-01T04:59:59Z',
    editable: true,
};

function show(ui: React.ReactNode, rows: ApiClientRow[] = []) {
    vi.spyOn(api, 'get').mockResolvedValue({ data: rows });
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace, me: {} as Me }}>{ui}</WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
}

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('tokens de la API', () => {
    it('dice cuándo vence y edita nombre, permisos y vencimiento', async () => {
        const patch = vi.spyOn(api, 'patch').mockResolvedValue({ data: token });
        show(<TokensTab ws="ws_1" overview={overview} onCreate={() => undefined} />, [token, { ...token, id: 'api_2', name: 'Viejo', expires_at: '2026-01-01T04:59:59Z', editable: false }]);
        expect(await screen.findByText(/^Vence el 31/)).toBeInTheDocument();
        expect(screen.getByText(/^Venció el 31/)).toBeInTheDocument();
        // El que no se puede editar (de un producto o de Claude) no ofrece el botón.
        fireEvent.click(screen.getByRole('button', { name: 'Editar' }));

        const expires = screen.getByLabelText('Vence el (opcional)');
        expect(expires).toHaveValue('2099-01-31');
        fireEvent.change(expires, { target: { value: '' } });
        fireEvent.click(screen.getByRole('checkbox', { name: /leads:read/ }));
        fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        await vi.waitFor(() => expect(patch).toHaveBeenCalledWith('/api/w/ws_1/integrations/tokens/api_1', { name: 'Zapier', scopes: ['orders:read', 'leads:read'], expires_on: null }));
    });

    it('la dirección, la documentación y el límite viven aquí; lo usado del mes, solo si ya se usó (0.84.0)', async () => {
        show(<TokensTab ws="ws_1" overview={overview} onCreate={() => undefined} />, [token, { ...token, id: 'api_2', name: 'Antiguo', revoked_at: '2026-12-02T00:00:00Z' }]);
        expect(await screen.findByText('Zapier')).toBeInTheDocument();
        expect(screen.getByLabelText('Dirección de la API')).toHaveValue('https://hub.test/api/v1');
        expect(screen.getByRole('link', { name: 'Documentación' })).toHaveAttribute('href', 'https://hub.test/api/docs');
        expect(screen.getByText('Cada token puede hacer hasta 300 peticiones por minuto.')).toBeInTheDocument();
        // El que ya no sirve queda aparte y no se puede revocar otra vez.
        expect(screen.getByText('1 que ya no sirve')).toBeInTheDocument();
        expect(screen.getAllByRole('button', { name: 'Revocar' })).toHaveLength(1);
        cleanup();
        show(<TokensTab ws="ws_1" overview={{ ...overview, requests_this_month: 1234 }} onCreate={() => undefined} />, []);
        expect(await screen.findByText(/Este mes van 1\.234\./)).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Crear token' })).toBeEnabled();
    });

    it('al crear se puede elegir hasta cuándo sirve', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: token, token: 'igr_secreto' });
        show(<CreateTokenDialog ws="ws_1" overview={overview} open kind="token" onClose={() => undefined} />);
        fireEvent.change(screen.getByLabelText('Nombre'), { target: { value: 'Contador' } });
        fireEvent.change(screen.getByLabelText('Vence el (opcional)'), { target: { value: '2027-03-31' } });
        fireEvent.click(screen.getByRole('button', { name: 'Crear token' }));
        await vi.waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/integrations/tokens', { name: 'Contador', kind: 'token', scopes: ['orders:read'], expires_on: '2027-03-31' }));
    });
});
