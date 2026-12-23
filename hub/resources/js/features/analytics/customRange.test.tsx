import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, useLocation } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import '@/lib/i18n';
import type { PeriodInfo } from './api';
import { FilterBar } from './components/FilterBar';
import { makeFormatters } from './format';
import { presetRange, useAnalyticsParams } from './params';

/* «Personalizado» en Resultados y en los tableros (0.84.0): antes el selector volvía a «Este mes» y no salía ninguna fecha. */

const workspace = { id: 'ws_1', name: 'Taller', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active', role: 'owner', abilities: ['viewDashboards'] } as unknown as Workspace;

function Bar({ period, asOf }: { period?: PeriodInfo; asOf?: string }) {
    const { params, update } = useAnalyticsParams(workspace.timezone, workspace.id);
    const { search } = useLocation();
    return (
        <>
            <FilterBar params={params} update={update} period={period} asOf={asOf} fmt={makeFormatters('es-CO', 'COP')} periodOnly />
            <output>{search}</output>
        </>
    );
}

function show(url: string, period?: PeriodInfo, asOf?: string) {
    return render(
        <QueryClientProvider client={new QueryClient()}>
            <MemoryRouter initialEntries={[url]}>
                <WorkspaceContext.Provider value={{ workspace, me: undefined as never }}>
                    <TooltipProvider>
                        <Bar period={period} asOf={asOf} />
                    </TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

beforeEach(() => window.localStorage.clear());
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('el periodo personalizado (0.84.0)', () => {
    it('al elegirlo salen las dos fechas con el periodo que se estaba viendo, y se cambian', async () => {
        const user = userEvent.setup();
        show('/w/ws_1/resultados?range=last_month');
        const seen = presetRange('last_month', workspace.timezone);

        await user.selectOptions(screen.getByRole('combobox', { name: 'Rango de fechas' }), 'Personalizado');

        expect(screen.getByRole('combobox', { name: 'Rango de fechas' })).toHaveValue('custom');
        expect(screen.getByLabelText('Desde')).toHaveValue(seen.from);
        expect(screen.getByLabelText('Hasta')).toHaveValue(seen.to);
        expect(screen.getByRole('status')).toHaveTextContent(`range=custom&from=${seen.from}&to=${seen.to}`);

        const start = `${seen.from.slice(0, 8)}02`;
        fireEvent.change(screen.getByLabelText('Desde'), { target: { value: start } });
        expect(screen.getByLabelText('Desde')).toHaveValue(start);
        expect(screen.getByLabelText('Hasta')).toHaveValue(seen.to);
    });

    it('un negocio nuevo dice desde cuándo hay datos en lugar de comparar (R18)', () => {
        show('/w/ws_1/resultados?range=12m', { from: '2026-01-01', to: '2026-12-23', timezone: 'America/Bogota', granularity: 'month', compare: null, history_from: '2025-10-22' });
        expect(screen.getByText(/Sin comparar: tus datos empiezan el 22 de oct de 2025/)).toBeInTheDocument();
    });

    it('dice una sola vez las fechas, contra qué se comparan y de cuándo son las cifras (M2)', () => {
        show('/w/ws_1/resultados', { from: '2026-12-01', to: '2026-12-22', timezone: 'America/Bogota', granularity: 'day', compare: { mode: 'month', from: '2026-11-01', to: '2026-11-22' } }, '2026-12-23T02:30:00+00:00');
        expect(screen.getByText(/1 a 22 de dic de 2026 · vs\. 1 a 22 de nov/)).toHaveTextContent(/· Cifras al 22 de dic, 9:30/);
    });

    it('al volver a un periodo fijo se van las fechas de la dirección', async () => {
        const user = userEvent.setup();
        show('/w/ws_1/resultados?range=custom&from=2026-05-01&to=2026-05-15');
        expect(screen.getByLabelText('Desde')).toHaveValue('2026-05-01');

        await user.selectOptions(screen.getByRole('combobox', { name: 'Rango de fechas' }), '7d');

        expect(screen.queryByLabelText('Desde')).not.toBeInTheDocument();
        expect(screen.getByRole('status')).toHaveTextContent('range=7d');
        expect(screen.getByRole('status')).not.toHaveTextContent('from=');
    });
});
