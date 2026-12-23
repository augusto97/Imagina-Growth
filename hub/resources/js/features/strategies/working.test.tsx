import { cleanup, render, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { HomeStrategies } from '@/features/home/HomeStrategies';
import type { Home } from '@/features/home/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import '@/lib/i18n';
import { workLine } from './presentation';
import type { StrategyStatus, StrategySummary } from './types';
import i18n from '@/lib/i18n';

/* «Trabajando» solo dice las que de verdad trabajan (0.84.0, auditoría 84 M3): una por revisar no está trabajando. */

afterEach(cleanup);

const workspace = { id: 'ws_1', name: 'Clínica', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', abilities: [] } as unknown as Workspace;

const s = (status: StrategyStatus, i = 0): StrategySummary =>
    ({
        key: `k${i}`,
        name: `Estrategia ${i}`,
        promise: 'Promesa',
        goal: 'attention',
        status,
        problems: status === 'attention' ? [{ message: 'El correo no está conectado.' }] : [],
        requirements: [],
        result: { revenue: '0.00', orders: 0, conversions: null, messages: null },
        change_pct: null,
    }) as unknown as StrategySummary;

const line = (...statuses: StrategyStatus[]) => workLine(statuses.map(s), i18n.t.bind(i18n), 'es-CO');

function wrap(node: ReactNode) {
    return (
        <MemoryRouter>
            <TooltipProvider>
                <WorkspaceContext.Provider value={{ workspace, me: {} } as never}>{node}</WorkspaceContext.Provider>
            </TooltipProvider>
        </MemoryRouter>
    );
}

describe('cuántas estrategias están trabajando', () => {
    it('si todas trabajan lo dice junto, y si no, separa las que hay que revisar y las que esperan a Meta', () => {
        expect(line('active', 'active', 'active')).toBe('3 prendidas y trabajando');
        expect(line('active')).toBe('1 prendida y trabajando');
        expect(line('active', 'active', 'attention')).toBe('3 prendidas: 2 trabajando y 1 por revisar');
        expect(line('active', 'attention', 'waiting')).toBe('3 prendidas: 1 trabajando, 1 por revisar y 1 esperando a Meta');
        expect(line('attention')).toBe('1 por revisar');
        expect(line('waiting', 'waiting')).toBe('2 esperando a Meta');
        // Las que no están prendidas no cuentan.
        expect(line('available', 'paused')).toBe('');
    });

    it('«Tus estrategias» del Inicio no dice que trabaja una que hay que revisar', () => {
        const home = { workspace: { currency: 'COP' }, strategies: { active: [s('active', 1), s('attention', 2)], suggested: [] } } as unknown as Pick<Home, 'strategies' | 'workspace'>;
        render(wrap(<HomeStrategies home={home} base="/w/ws_1" />));
        expect(screen.getByText('2 prendidas: 1 trabajando y 1 por revisar')).toBeInTheDocument();
        expect(screen.queryByText('2 prendidas y trabajando')).not.toBeInTheDocument();
    });
});
