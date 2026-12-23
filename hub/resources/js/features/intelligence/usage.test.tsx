import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import '@/lib/i18n';
import type { AiUsage } from './api';
import { UsageLine } from './IntelligencePage';

/*
 * El uso de la IA del mes (0.84.0, R25): se decide con «¿está disponible y por qué no?», no con si la paga la plataforma. Con la
 * clave del negocio funcionando decía «IA sin configurar» y debajo mostraba el gasto de esa misma IA. Va en una línea, con el
 * detalle en Consumo; por qué no hay IA lo dice el aviso de la pantalla (`pages.test.tsx`).
 */

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

const usage: AiUsage = { available: true, reason: null, configured: true, spent_usd: 4, budget_usd: 25, own_usd: 0, own_budget_usd: null, features: [{ feature: 'sales_agent', requests: 12, tokens_in: 1, tokens_out: 1, cost_usd: 4 }] };

async function show(patch: Partial<AiUsage>) {
    vi.spyOn(api, 'get').mockResolvedValue({ ...usage, ...patch });
    const ws = { id: 'ws_a', name: 'Clínica', abilities: ['viewDashboards'], locale: 'es-CO', currency: 'COP' } as unknown as Workspace;
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace: ws, me: { workspaces: [ws], user: { is_platform_admin: false } } as unknown as Me }}>
                    <UsageLine />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
    await screen.findByText(/^Uso de IA este mes/);
}

describe('uso de IA este mes', () => {
    it('con la clave del negocio funcionando dice cuánto va y con qué clave, sin avisos ni el tope del plan', async () => {
        await show({ configured: false, spent_usd: 0, own_usd: 3.5 });
        expect(screen.getByText(/3,50 con la clave de tu negocio: lo pagas a tu proveedor/)).toBeInTheDocument();
        expect(screen.queryByText(/de tu plan/)).not.toBeInTheDocument();
    });

    it('con un tope puesto a la clave, el avance es contra ese tope', async () => {
        await show({ configured: false, spent_usd: 0, own_usd: 5, own_budget_usd: 20 });
        expect(screen.getByText(/20,00.*que le pusiste a tu clave/)).toBeInTheDocument();
        expect(screen.getByText(/5,00 de/)).toBeInTheDocument();
    });

    it('si la paga la plataforma, frente al tope del plan', async () => {
        await show({});
        expect(screen.getByText(/25,00.*de tu plan/)).toBeInTheDocument();
        expect(screen.getByText(/4,00 de/)).toBeInTheDocument();
        expect(screen.queryByText(/con la clave de tu negocio/)).not.toBeInTheDocument();
    });

    it('sin tope de plan dice solo lo que va', async () => {
        await show({ budget_usd: 0 });
        expect(screen.getByText(/^Uso de IA este mes: US\$\s?4,00$/)).toBeInTheDocument();
    });
});
