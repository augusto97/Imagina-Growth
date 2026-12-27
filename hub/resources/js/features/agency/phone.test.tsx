import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import type { AgencyOverview, AgencyReportRow } from './api';
import { ClientsTab } from './ClientsTab';
import { agencyClient } from './fixtures';
import { ReportsTab } from './ReportsTab';

/* La agencia desde el celular (0.84.0): cada cliente y cada reporte en su bloque, con sus botones a la vista. */

const cafe = agencyClient({ id: 'ws_cafe', name: 'Café Sierra' });
const overview: AgencyOverview = {
    month: '2026-12',
    accounts: [{ id: 'acc_1', name: 'Agencia' }],
    totals: { clients: 1, disconnected: 0, degraded: 0, over_limit: 0, critical_insights: 0, needs_attention: 0, waiting: 0, money_by_currency: { COP: 0 } },
    clients: [cafe],
} as unknown as AgencyOverview;
const report: AgencyReportRow = {
    workspace_id: 'ws_cafe', workspace: 'Café Sierra', period: '2026-11', owners: 1, in_progress: false,
    report: { id: 'mrp_1', period: '2026-11', month: 'noviembre de 2026', currency: 'COP', generated: 400000, change_pct: 33.3, summary_source: 'fallback', has_pdf: true, data_until: null, in_progress: false, sent_at: null, recipients: { count: 0, masked: [] }, created_at: '2026-12-01T15:00:00Z' },
    review: { status: 'ready', error: null, note: null, note_at: null, editable: true },
};

function show(node: React.ReactNode, data: unknown) {
    vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve(path.endsWith('/pieces') ? { pieces: [] } : path.endsWith('/outdated') ? { templates: [] } : data));
    const workspace = { id: 'ws_agency', name: 'Agencia', locale: 'es-CO', currency: 'COP', timezone: 'America/Bogota', abilities: [] } as unknown as Workspace;
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace, me: { user: {} } as unknown as Me }}>
                <TooltipProvider>
                    <MemoryRouter>{node}</MemoryRouter>
                </TooltipProvider>
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
}

const phone = () => vi.stubGlobal('matchMedia', (query: string) => ({ matches: query.includes('max-width: 767px'), media: query, addEventListener: () => undefined, removeEventListener: () => undefined }));

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

describe('los clientes de la agencia', () => {
    it('en el celular, cada cliente trae «Entrar» a la vista y se ordena con un selector', async () => {
        phone();
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        show(<ClientsTab />, overview);
        const row = (await screen.findByText('Café Sierra')).closest('li');
        expect(row).not.toBeNull();
        expect(screen.queryByRole('table')).toBeNull();
        expect(screen.getByRole('combobox', { name: 'Ordenar' })).toBeInTheDocument();
        await user.click(within(row as HTMLElement).getByRole('button', { name: 'Entrar a Café Sierra' }));
        expect(await screen.findByRole('dialog', { name: 'Entrar a Café Sierra' })).toBeInTheDocument();
    });

    it('tocar el nombre abre su ficha, y desde ahí también se entra (0.94.0)', async () => {
        phone();
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        show(<ClientsTab />, overview);
        await user.click(await screen.findByRole('button', { name: 'Café Sierra' }));
        const file = await screen.findByRole('dialog', { name: 'Café Sierra' });
        expect(await within(file).findByText('Todavía no tiene nada de tus plantillas.')).toBeInTheDocument();
        await user.click(within(file).getByRole('button', { name: 'Entrar' }));
        expect(await screen.findByRole('dialog', { name: 'Entrar a Café Sierra' })).toBeInTheDocument();
    });
});

describe('los reportes de la agencia en el celular', () => {
    it('cada uno trae sus botones a la vista', async () => {
        phone();
        show(<ReportsTab />, { month: '2026-11', clients: [report] });
        const row = (await screen.findByText('Café Sierra')).closest('li');
        expect(row).not.toBeNull();
        expect(screen.queryByRole('table')).toBeNull();
        const inside = within(row as HTMLElement);
        expect(inside.getByRole('link', { name: 'Revisar' })).toBeInTheDocument();
        expect(inside.getByRole('button', { name: 'Generar' })).toBeInTheDocument();
        expect(inside.getByRole('button', { name: 'Enviar' })).toBeInTheDocument();
    });
});
