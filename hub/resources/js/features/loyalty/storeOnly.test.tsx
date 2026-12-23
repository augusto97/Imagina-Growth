import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeAll, beforeEach, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { BannersPage } from '@/features/recommendations/BannersPage';
import { ReferralsPage } from '@/features/referrals/ReferralsPage';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { loadTexts } from '@/lib/i18n';
import { LoyaltyPage } from './LoyaltyPage';

/*
 * Puntos, referidos y banners funcionan con los pedidos de una tienda (0.84.0): quien llega por un enlace guardado a un negocio de
 * servicios lee por qué no aplican, en lugar de un asistente que no serviría de nada.
 */

const workspace = { id: 'ws_1', name: 'Clínica', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', role: 'owner', abilities: ['viewDashboards', 'manageMarketing'], business_type: 'services' } as unknown as Workspace;
const get = vi.spyOn(api, 'get');

function open(page: ReactNode) {
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace, me: { workspaces: [] } as never }}>
                <TooltipProvider>
                    <MemoryRouter>{page}</MemoryRouter>
                </TooltipProvider>
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
}

beforeAll(() => loadTexts(['loyalty', 'referrals', 'onsite-commerce', 'strategies']));
beforeEach(() => {
    get.mockReset();
    get.mockImplementation((url: string) => Promise.resolve(url.endsWith('/loyalty') ? { program: { id: null }, currency: 'COP' } : { data: [], sites: [], pending_review: 0, total: 0 }));
});
afterEach(cleanup);

it.each([
    ['Puntos y recompensas', <LoyaltyPage key="p" />],
    ['Referidos y afiliados', <ReferralsPage key="r" />],
    ['Banners personalizados', <BannersPage key="b" />],
])('%s: en un negocio de servicios dice que es para tiendas', async (title, page) => {
    open(page);
    expect(await screen.findByText('Esto es para tiendas en línea')).toBeInTheDocument();
    expect(screen.getByRole('heading', { level: 1, name: title })).toBeInTheDocument();
    expect(screen.queryByRole('tab')).toBeNull();
    expect(screen.queryByRole('button', { name: /Siguiente|Empezar en blanco/ })).toBeNull();
});
