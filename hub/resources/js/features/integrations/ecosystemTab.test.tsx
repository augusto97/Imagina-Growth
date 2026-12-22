import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import '@/lib/i18n';
import type { EcosystemPreset, IntegrationsOverview, ProposalsOverview } from './api';
import { EcosystemTab } from './EcosystemTab';

/* Las tarjetas de los productos de Imagina con el camino que funciona hoy (0.80.0). */

const ws = { id: 'ws_1', name: 'Negocio', locale: 'es-CO', timezone: 'America/Bogota', currency: 'COP' } as unknown as Workspace;
const product = (key: string, over: Partial<EcosystemPreset> = {}): EcosystemPreset => ({ key, name: `Imagina ${key}`, scopes: ['contacts:read'], events: [], connected: false, connections: 0, way: null, link: null, ...over });

function show(ecosystem: EcosystemPreset[]) {
    const overview = { plan: { api: true, mcp: true }, base_url: 'https://growth.test/api/v1', ecosystem } as unknown as IntegrationsOverview;
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace: ws } as never}>
                <MemoryRouter>
                    <EcosystemTab ws="ws_1" overview={overview} />
                </MemoryRouter>
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
}

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('tarjetas de los productos de Imagina', () => {
    it('no muestra los que no se pueden conectar todavía y dice el último paso de Base', () => {
        show([
            product('crm'),
            product('base', { way: 'sync', connected: true, link: { status: 'ok', since: '2026-12-01T10:00:00Z', at: new Date().toISOString(), detail: 'Clientes' } }),
            product('search', { connect_url: 'https://search.imagina.cloud/growth' }),
        ]);
        expect(screen.queryByTestId('preset-crm')).toBeNull();
        expect(screen.getByTestId('preset-base')).toHaveTextContent(/Sincronizó .* con «Clientes»/);
        expect(screen.getByTestId('preset-base')).not.toHaveTextContent('todavía sin usar');
        expect(screen.getByTestId('preset-search')).toHaveTextContent('Conectar a mano');
        expect(screen.getByText('1 de 2 conectados')).toBeInTheDocument();
        expect(screen.queryByText(/busca «Conectar con Imagina Growth»/)).toBeNull();
    });

    it('muestra por qué falló la sincronización', () => {
        show([product('base', { way: 'sync', connected: true, link: { status: 'error', since: null, at: null, detail: 'La lista ya no existe.' } })]);
        expect(screen.getByTestId('preset-base')).toHaveTextContent('La sincronización falló: La lista ya no existe.');
    });

    it('Reports trae los pasos con la dirección, la clave y las cifras para copiar', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: {}, token: 'igr_1|abc', webhook: null, secret: null });
        show([product('reports', { way: 'report' })]);
        await userEvent.click(screen.getByRole('button', { name: 'Ver los pasos' }));
        expect(screen.getByLabelText('Dirección')).toHaveValue('https://growth.test/api/v1/analytics/kpis?from={start}&to={end}&daily=1');
        expect(screen.getByLabelText<HTMLInputElement>('Métricas').value).toContain('"key":"revenue","label":"Ventas"');
        expect(screen.getByText(/una sola fuente «Endpoint» por sitio/)).toBeInTheDocument();
        await userEvent.click(screen.getByRole('button', { name: 'Crear la clave' }));
        expect(await screen.findByTestId('secret-value')).toHaveTextContent('igr_1|abc');
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/integrations/ecosystem/reports', { webhook_url: null });
    });

    it('Proposals guarda la clave y a qué etapa pasa el lead', async () => {
        const data: ProposalsOverview = {
            connection: { url: 'https://growth.test/webhooks/imagina-proposals/prc_1', ready: false, stages: {}, last_event_at: null, last_result: null },
            stages: [{ key: 'proposal', label: 'Propuesta' }, { key: 'won', label: 'Ganado' }],
        };
        vi.spyOn(api, 'get').mockResolvedValue(data);
        const put = vi.spyOn(api, 'put').mockResolvedValue(data);
        show([product('proposals', { way: 'signals' })]);
        await userEvent.click(screen.getByRole('button', { name: 'Recibir sus avisos' }));
        expect(await screen.findByLabelText('Dirección para Proposals')).toHaveValue(data.connection?.url);
        expect(screen.getByRole('button', { name: 'Guardar' })).toBeDisabled();
        await userEvent.type(screen.getByLabelText('Clave que te muestra Proposals'), 'ea1fe1b799b3b586');
        await userEvent.selectOptions(screen.getByLabelText('La aceptó o firmó'), 'won');
        await userEvent.click(screen.getByRole('button', { name: 'Guardar' }));
        await waitFor(() => expect(put).toHaveBeenCalledWith('/api/w/ws_1/integrations/imagina-proposals', { secret: 'ea1fe1b799b3b586', stages: { signed: 'won' } }));
    });
});
