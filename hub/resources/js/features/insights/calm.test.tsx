import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { MemoryRouter, Route, Routes } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import '@/lib/i18n';
import type { Insight } from './api';
import { InsightDetailPage } from './InsightDetailPage';
import { InsightSettingsPage } from './InsightSettingsPage';
import { InsightsPage } from './InsightsPage';

/* Recomendaciones en calma (0.84.0, rediseño v5): lo que comparten todas no se repite en cada una y cada cosa se dice una vez. */

const workspace = { id: 'ws_1', name: 'Taller', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active', role: 'owner', abilities: ['viewDashboards', 'manageMarketing'] } as unknown as Workspace;

function show(node: ReactNode, at = '/w/ws_1/hallazgos') {
    return render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter initialEntries={[at]}>
                <WorkspaceContext.Provider value={{ workspace, me: undefined as never }}>
                    <TooltipProvider>{node}</TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

const insight = (over: Partial<Insight>): Insight => ({
    id: 'ins_1',
    detector: 'at_risk_customers',
    number: 8,
    category: 'customers',
    severity: 'opportunity',
    title: '37 clientes valiosos están en riesgo de irse',
    facts: {},
    impact: '4400000.00',
    formula: null,
    assumptions: [],
    action: { label: 'Crea una campaña de recuperación para «En riesgo»', kind: 'create_campaign', to: 'campanas/nueva' },
    status: 'new',
    period_start: '2026-12-01',
    period_end: '2026-12-15',
    valid_until: null,
    created_at: '2026-12-20T10:00:00Z',
    updated_at: '2026-12-22T10:00:00Z',
    ...over,
});

const list = (data: Insight[]) =>
    vi.spyOn(api, 'get').mockResolvedValue({ data, meta: { open: data.length, impact_open: 4400000, actioned_month: 0, impact_actioned_month: 0, by_category: { customers: data.length }, checked_at: '2026-12-23T03:00:00Z' } });

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('Recomendaciones en calma', () => {
    it('si todas son nuevas, ninguna lo dice; «Oportunidad» es lo normal y solo la urgencia lleva insignia', async () => {
        list([insight({}), insight({ id: 'ins_2', title: 'Un formulario se queda sin enviar', severity: 'warning' })]);
        show(<InsightsPage />);
        await screen.findByText('37 clientes valiosos están en riesgo de irse');
        const cards = within(screen.getAllByRole('list').at(-1) as HTMLElement);
        expect(cards.queryByText('Nueva')).toBeNull();
        expect(cards.queryByText('Oportunidad')).toBeNull();
        expect(cards.getAllByText('Atención')).toHaveLength(1);
    });

    it('la que llegó después de las que ya viste sí se marca', async () => {
        list([insight({}), insight({ id: 'ins_2', title: 'Un formulario se queda sin enviar', status: 'seen' })]);
        show(<InsightsPage />);
        expect(await screen.findAllByText('Nueva')).toHaveLength(1);
    });

    it('en el detalle, qué hacer se lee una vez (el botón) y el periodo no repite el mes', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(insight({}));
        show(
            <Routes>
                <Route path="/w/:ws/hallazgos/:insightId" element={<InsightDetailPage />} />
            </Routes>,
            '/w/ws_1/hallazgos/ins_1',
        );
        expect(await screen.findAllByText('Crea una campaña de recuperación para «En riesgo»')).toHaveLength(1);
        expect(screen.getByText(/^Con datos del 1 al 15 de diciembre de 2026 · Encontrada el/)).toBeTruthy();
    });

    it('en «Cómo se calculan», «Guardar» sale solo cuando cambias un valor', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ assumptions: [{ key: 'reactivation_rate', value: 0.18, default: 0.18, unit: 'rate', min: 0, max: 1, edited: false }], detectors: [] });
        show(<InsightSettingsPage />);
        const field = await screen.findByRole('textbox');
        expect(screen.queryByRole('button', { name: 'Guardar' })).toBeNull();
        fireEvent.change(field, { target: { value: '12,5' } });
        expect(screen.getByRole('button', { name: 'Guardar' })).toBeTruthy();
        fireEvent.change(field, { target: { value: '18' } });
        expect(screen.queryByRole('button', { name: 'Guardar' })).toBeNull();
    });
});
