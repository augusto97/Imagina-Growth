import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { ContactPanel } from '@/features/inbox/ContactPanel';
import type { ContactPanelData } from '@/features/inbox/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { bought } from './packages.fixtures';

/* La tarjeta de paquetes al lado del chat (0.83.0): solo si el negocio los usa. */

const workspace = {
    id: 'ws_1', name: 'Estudio', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active', role: 'agent', abilities: ['viewWorkspace', 'useInbox', 'useLeads'],
    capabilities: { store: false, services: true }, business_type: 'services', modules: null,
} as unknown as Workspace;
const data = {
    contact: { id: 'ct_1', name: 'Laura Ríos', phone: null, city: null, lifecycle_stage: null, orders_count: 0, revenue_total: '0', rfm_segment: null, points: 0, tier: null, wallet: '0' },
    orders: [], cart: null, segments: [], last_product_viewed: null, origin: { ad: false, source: null, first_source: null }, lead: null, ai_memory: null,
} as unknown as ContactPanelData;

function show(packages: unknown) {
    const get = vi.spyOn(api, 'get').mockImplementation((path: string) =>
        Promise.resolve(
            path.endsWith('/panel') ? data : path.endsWith('/bookings/packages/for/ct_1') ? packages : path.endsWith('/highlights') ? { kind: 'services', items: [] } : path.endsWith('/contact-suggestions') ? { data: [] } : { data: [], lines: [], source: 'fallback', generated_at: null, kind: 'services' },
        ),
    );
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter>
                <TooltipProvider>
                    <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'usr_1' }, workspaces: [workspace] } as never }}>
                        <ContactPanel id="cnv_1" />
                    </WorkspaceContext.Provider>
                </TooltipProvider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
    return get;
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('al lado del chat', () => {
    it('dice qué paquete tiene la persona y cuánto le queda', async () => {
        show({ data: [bought], can_manage: false, has_packages: true });
        expect(await screen.findByTestId('packages-card')).toHaveTextContent('10 clases de yogaLe quedan 6 de 10');
    });

    it('sin paquetes, el panel es el de siempre', async () => {
        const get = show({ data: [], can_manage: false, has_packages: false });
        await waitFor(() => expect(get).toHaveBeenCalledWith('/api/w/ws_1/bookings/packages/for/ct_1', expect.anything()));
        expect(await screen.findByText('Laura Ríos')).toBeInTheDocument();
        expect(screen.queryByTestId('packages-card')).toBeNull();
        expect(screen.queryByText(/paquete/i)).toBeNull();
    });
});
