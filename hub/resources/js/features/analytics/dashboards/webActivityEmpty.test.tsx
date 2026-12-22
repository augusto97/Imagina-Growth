import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import texts from '@/locales/es-CO/analytics.json';
import type { ServicesResults } from '@/features/services/types';
import { makeFormatters } from '../format';
import { ServicesTiles } from '../summary/ServicesTiles';
import { WebActivityEmpty } from './WebActivityEmpty';

/*
 * Contactos y formularios sin formularios ni clics de la web (0.61.0): sin cuadros en cero y con un estado vacío que
 * dice qué se cuenta, con un ejemplo marcado y el camino a revisar el seguimiento.
 */

afterEach(cleanup);

function wrap(node: React.ReactNode, abilities: string[]) {
    const ws = { id: 'ws_1', name: 'Clínica', currency: 'COP', locale: 'es-CO', timezone: 'America/Bogota', abilities } as unknown as Workspace;
    return render(
        <MemoryRouter>
            <TooltipProvider>
                <WorkspaceContext.Provider value={{ workspace: ws, me: { workspaces: [ws], user: { is_platform_admin: false } } as unknown as Me }}>{node}</WorkspaceContext.Provider>
            </TooltipProvider>
        </MemoryRouter>,
    );
}

describe('contactos y formularios sin actividad de la web', () => {
    const s = texts.analytics.services;

    it('explica qué se cuenta, muestra el ejemplo marcado y lleva a revisar el seguimiento', () => {
        wrap(<WebActivityEmpty />, ['viewSites']);
        expect(screen.getByText(s.empty)).toBeTruthy();
        expect(screen.getByText(s.counted.forms)).toBeTruthy();
        expect(screen.getByRole('group', { name: s.exampleLabel })).toBeTruthy();
        expect(screen.getByText(s.example)).toBeTruthy();
        expect(screen.getByRole('link', { name: s.checkTracking }).getAttribute('href')).toBe('/w/ws_1/sitios');
    });

    it('sin permiso de ver los sitios no ofrece el enlace', () => {
        wrap(<WebActivityEmpty />, []);
        expect(screen.queryByRole('link', { name: s.checkTracking })).toBeNull();
    });

    it('los cuadros de servicios muestran solo los indicadores pedidos', () => {
        const kpi = (value: number | null, previous: number | null = null) => ({ value, previous, change_pct: null });
        const results = {
            period: { compare: { mode: 'month', from: '2026-10-01', to: '2026-10-17' } },
            units: { leads: 'count', first_response_minutes: 'minutes', appointments_booked: 'count', appointments_attended: 'count', close_rate: 'percent', won_value: 'money' },
            kpis: { leads: kpi(12, 27), first_response_minutes: kpi(13), appointments_booked: kpi(4), appointments_attended: kpi(3), close_rate: kpi(8.3), won_value: kpi(9290000) },
        } as unknown as ServicesResults;
        wrap(<ServicesTiles results={results} fmt={makeFormatters('es-CO', 'COP')} keys={['leads', 'first_response_minutes', 'close_rate', 'won_value']} />, []);
        const k = texts.analytics.summary.services.kpi;
        expect(screen.getByText(k.leads)).toBeTruthy();
        expect(screen.getByText(k.won_value)).toBeTruthy();
        expect(screen.queryByText(k.appointments_booked)).toBeNull();
    });
});
