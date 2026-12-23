import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, useLocation } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import type { PlatformOverview } from './api';
import { PlatformPage } from './PlatformPage';
import { PLATFORM_GROUPS, platformTab } from './tabs';

/* Las pestañas de Plataforma en cuatro grupos (0.81.0, hub/CLAUDE.md §16): los enlaces de antes siguen llevando a su lugar. */

const overview: PlatformOverview = {
    alerts: [{ key: 'backups', reason: 'old', title: 'No hay copias recientes', detail: 'x', tab: 'backups' }],
    accounts: [], plans: [], modules: [],
    plan_requests: [{ id: 'pcr_1', account_id: 'acc_1', account: 'Café', from_plan: null, to_plan: 'inicio', billing_cycle: null, note: null, created_at: null }],
};

function Where() {
    return <output data-testid="where">{useLocation().search}</output>;
}

function open(search: string, data: PlatformOverview = overview) {
    vi.spyOn(api, 'get').mockImplementation((url: string) => (url === '/api/platform/overview' ? Promise.resolve(data) : new Promise(() => undefined)));
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace: { id: 'ws_1', locale: 'es-CO', timezone: 'America/Bogota', currency: 'COP', abilities: [] } as unknown as Workspace, me: { user: { is_platform_admin: true } } as unknown as Me }}>
                <MemoryRouter initialEntries={[`/w/ws_1/plataforma${search}`]}>
                    <PlatformPage />
                    <Where />
                </MemoryRouter>
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
}

const groups = () => screen.getByRole('tablist', { name: 'Secciones de la plataforma' });
const selected = () => screen.getAllByRole('tab', { selected: true }).map((el) => el.textContent);

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('las pestañas de Plataforma', () => {
    it('todas las claves de antes siguen, una sola vez, y una que no existe abre Clientes', () => {
        const before = ['accounts', 'plans', 'health', 'ia', 'doctor', 'ajustes', 'marca', 'updates', 'backups', 'fx', 'invoices', 'cobros', 'requests'];
        expect(PLATFORM_GROUPS.flatMap((g) => g.tabs.map((x) => x.key)).sort()).toEqual([...before].sort());
        for (const key of before) expect(platformTab(key).tab).toBe(key);
        expect(platformTab(null)).toMatchObject({ tab: 'accounts', group: { key: 'clients' } });
        expect(platformTab('otra').tab).toBe('accounts');
    });

    it('un enlace de antes abre su pestaña dentro de su grupo', async () => {
        open('?pestana=fx');
        expect(selected()).toEqual(['Dinero', 'Tasas de cambio']);
        expect(within(screen.getByRole('tablist', { name: 'Dinero' })).getAllByRole('tab').map((el) => el.textContent)).toEqual(['Facturas', 'Cobros', 'Planes', 'IA', 'Tasas de cambio']);
        // Lo pendiente de los otros grupos se ve sin entrar: el problema del servidor y el pedido de plan.
        expect(await within(groups()).findByText('No hay copias recientes')).toBeTruthy();
        expect(within(groups()).getByRole('tab', { name: 'Clientes 1' })).toBeTruthy();
    });

    it('elegir un grupo abre su primera pestaña y deja la dirección al día', async () => {
        const user = userEvent.setup();
        open('?pestana=ajustes&seccion=mail');
        expect(selected()).toEqual(['Ajustes', 'Ajustes']);
        await user.click(within(groups()).getByRole('tab', { name: /^Servidor/ }));
        expect(selected()[0]).toMatch(/^Servidor/);
        expect(screen.getByTestId('where').textContent).toBe('?pestana=doctor');
        await user.click(screen.getByRole('tab', { name: 'Actualizaciones' }));
        expect(screen.getByTestId('where').textContent).toBe('?pestana=updates');
        await user.click(within(groups()).getByRole('tab', { name: /^Clientes/ }));
        expect(screen.getByTestId('where').textContent).toBe('');
    });

    it('un pedido para quedarse con el plan de la prueba no dice «de un plan al mismo» (0.84.0)', async () => {
        const plan_requests = overview.plan_requests.map((r) => ({ ...r, from_plan: 'inicio' }));
        open('?pestana=requests', { ...overview, plans: [{ id: 'inicio', name: 'Inicio' }] as PlatformOverview['plans'], plan_requests });
        expect(await screen.findByText('Se queda con Inicio')).toBeInTheDocument();
        expect(screen.queryByText('Inicio → Inicio')).toBeNull();
    });
});
