import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import type { AgencyClient, AgencyOverview, ClientVisits } from './api';
import { ClientsTab } from './ClientsTab';
import { agencyClient } from './fixtures';

/* Las citas de cada cliente en el panel de la agencia (0.94.0): cuántas personas llegaron y cuánto costó cada una. */

const visits = (over: Partial<ClientVisits> = {}): ClientVisits => ({ currency: 'COP', visits: 16, arrived: 11, upcoming: 3, unmarked: 1, spend: '565356.00', cost_per_arrival: '51396.00', ...over });

function show(clients: AgencyClient[]) {
    const data = { accounts: [{ id: 'acc_1', name: 'Agencia', billing_status: null, can_manage: false }], clients, totals: { clients: clients.length, money_by_currency: { COP: 0 }, critical_insights: 0, disconnected: 0, over_limit: 0, needs_attention: 0, waiting: 0, pending: 0 }, refreshing: false } satisfies AgencyOverview;
    vi.spyOn(api, 'get').mockResolvedValue(data as never);
    const workspace = { id: 'ws_agency', name: 'Agencia', locale: 'es-CO', currency: 'COP', timezone: 'America/Bogota', abilities: [] } as unknown as Workspace;
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace, me: { user: {} } as unknown as Me }}>
                <TooltipProvider>
                    <MemoryRouter>
                        <ClientsTab />
                    </MemoryRouter>
                </TooltipProvider>
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
}

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

describe('las citas de cada cliente', () => {
    it('la columna sale cuando alguno agendó, y cada quien con lo suyo', async () => {
        show([agencyClient({ name: 'Clínica', visits: visits() }), agencyClient({ name: 'Spa', visits: visits({ visits: 1, arrived: 0, spend: null, cost_per_arrival: null }) }), agencyClient({ name: 'Café', visits: null }), agencyClient({ name: 'Nuevo', money: null, pending: true })]);
        expect(await screen.findByRole('columnheader', { name: 'Llegaron a su cita' })).toBeInTheDocument();
        const cell = (name: string) => within(screen.getByRole('button', { name }).closest('tr') as HTMLElement).getAllByRole('cell')[3]?.textContent.replaceAll('\u00a0', ' ');
        expect(cell('Clínica')).toBe('11 personasde 16 citas · $51.396 cada una');
        expect(cell('Spa')).toBe('Nadie todavíade 1 cita');
        expect(cell('Café')).toBe('—');
    });

    it('si ninguno tiene agenda, el panel sigue como estaba', async () => {
        show([agencyClient({ name: 'Café' }), agencyClient({ name: 'Tienda', visits: null })]);
        expect(await screen.findByRole('button', { name: 'Café' })).toBeInTheDocument();
        expect(screen.queryByRole('columnheader', { name: 'Llegaron a su cita' })).toBeNull();
    });

    it('en el celular van en el bloque del cliente', async () => {
        vi.stubGlobal('matchMedia', (query: string) => ({ matches: query.includes('max-width: 767px'), media: query, addEventListener: () => undefined, removeEventListener: () => undefined }));
        show([agencyClient({ name: 'Clínica', visits: visits() }), agencyClient({ name: 'Café' })]);
        const item = (await screen.findByText('Clínica')).closest('li') as HTMLElement;
        expect(within(item).getByText('11 personas')).toBeInTheDocument();
        expect(within(screen.getByText('Café').closest('li') as HTMLElement).queryByText('Llegaron a su cita')).toBeNull();
    });
});
