import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import type { AgencyReportRow } from './api';
import { ReportsTab } from './ReportsTab';

/*
 * El reporte de un mes sin terminar es un borrador (0.76.0): dice hasta qué día tiene datos, no sale en lote y mandarlo
 * pide confirmar.
 */

const row = (over: Partial<AgencyReportRow> = {}): AgencyReportRow => ({
    workspace_id: 'ws_a',
    workspace: 'Pinturas La 14',
    period: '2026-12',
    owners: 1,
    in_progress: true,
    report: {
        id: 'mrp_1',
        period: '2026-12',
        month: 'diciembre de 2026',
        currency: 'COP',
        generated: 400000,
        change_pct: 33.3,
        summary_source: 'fallback',
        has_pdf: true,
        data_until: '2026-12-20',
        in_progress: true,
        sent_at: null,
        recipients: { count: 0, masked: [] },
        created_at: '2026-12-20T15:00:00Z',
    },
    review: { status: 'draft', error: null, note: null, note_at: null, editable: true },
    ...over,
});

function show(rows: AgencyReportRow[]) {
    vi.spyOn(api, 'get').mockResolvedValue({ month: '2026-12', clients: rows });
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    const workspace = { id: 'ws_agency', name: 'Agencia', locale: 'es-CO', currency: 'COP', abilities: [] } as unknown as Workspace;
    render(
        <QueryClientProvider client={client}>
            <WorkspaceContext.Provider value={{ workspace } as never}>
                <MemoryRouter>
                    <ReportsTab />
                </MemoryRouter>
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
}

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('reportes de los clientes: un mes sin terminar', () => {
    it('dice que es un borrador, no deja enviar a todos y manda uno solo después de confirmar', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ sent: { status: 'sent', count: 1 } });
        show([row()]);

        expect(await screen.findByText(/^Borrador · datos hasta el 20 de diciembre/)).toBeInTheDocument();
        expect(screen.getByText(/Este mes todavía no termina/)).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Enviar a todos' })).toBeDisabled();

        fireEvent.click(screen.getByRole('button', { name: 'Enviar' }));
        expect(post).not.toHaveBeenCalled();
        expect(screen.getByRole('alertdialog')).toHaveTextContent('¿Enviar el borrador de diciembre de 2026?');
        fireEvent.click(screen.getByRole('button', { name: 'Enviar el borrador' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_agency/agency/reports/ws_a/mrp_1/send', { draft: true }));
    });

    it('con el mes terminado se envía sin preguntar', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ sent: { status: 'sent', count: 1 } });
        const done = row();
        show([row({ in_progress: false, report: done.report ? { ...done.report, data_until: null, in_progress: false } : null, review: { ...done.review, status: 'ready' } })]);

        fireEvent.click(await screen.findByRole('button', { name: 'Enviar' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_agency/agency/reports/ws_a/mrp_1/send', { draft: false }));
        // Se entra con el mes pasado, ya cerrado: la tabla no habla de «este mes».
        expect(screen.getByRole('columnheader', { name: 'Generado en el mes' })).toBeInTheDocument();
        expect(screen.getByRole('columnheader', { name: 'Frente al mes anterior' })).toBeInTheDocument();
        expect(screen.queryByText(/Borrador/)).not.toBeInTheDocument();
    });
});
