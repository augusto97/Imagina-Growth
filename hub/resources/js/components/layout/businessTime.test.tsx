import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { keys } from '@/api/queries';
import { TooltipProvider } from '@/components/ui/tooltip';
import { OnboardingShell } from '@/features/onboarding/OnboardingShell';
import { api } from '@/lib/api';
import { formatDateTime, setBusinessTimeZone } from '@/lib/format';
import { WorkspaceLayout } from './guards';

/*
 * Una fecha se ve igual en todas las pantallas del negocio (0.84.0, R29): en su hora, aunque quien mire esté en otro país. Quien abre el
 * negocio pone la zona antes de pintar lo de adentro, así que ni la primera pintura sale en la hora del equipo.
 */

const me = {
    user: { id: 'usr_1', name: 'Laura', email: 'laura@example.test', two_factor_enabled: true, locale: 'es-CO' },
    require_two_factor: false,
    workspaces: [
        { id: 'ws_1', name: 'Clínica', timezone: 'Asia/Tokyo', currency: 'COP', locale: 'es-CO', country: 'CO', settings: {}, role: 'viewer', abilities: ['viewWorkspace'], modules: [], connections: {}, business_type: 'services', requires_two_factor: false },
    ],
};

function When() {
    return <p>{formatDateTime('2026-11-17T23:05:00Z', 'es-CO')}</p>;
}

function open(path: string) {
    vi.spyOn(api, 'get').mockImplementation(() => new Promise(() => undefined));
    const client = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: Infinity } } });
    client.setQueryData(keys.me, me);
    const router = createMemoryRouter(
        [
            { path: '/w/:workspaceId/bienvenida', element: <OnboardingShell>{() => <When />}</OnboardingShell> },
            { path: '/w/:workspaceId', element: <WorkspaceLayout />, children: [{ path: 'cobros', element: <When /> }] },
        ],
        { initialEntries: [path] },
    );
    render(
        <QueryClientProvider client={client}>
            <TooltipProvider>
                <RouterProvider router={router} />
            </TooltipProvider>
        </QueryClientProvider>,
    );
}

beforeEach(() => setBusinessTimeZone(undefined));
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    setBusinessTimeZone(undefined);
});

describe('la hora del negocio', () => {
    it('en el panel', async () => {
        open('/w/ws_1/cobros');
        expect(await screen.findByText(/18 de nov.*8:05/)).toBeInTheDocument();
    });

    it('en la configuración paso a paso', async () => {
        open('/w/ws_1/bienvenida');
        expect(await screen.findByText(/18 de nov.*8:05/)).toBeInTheDocument();
    });
});
