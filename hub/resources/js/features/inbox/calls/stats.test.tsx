import { cleanup, render, screen, within } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { CallsMetrics } from './CallsMetrics';
import { callPeople, hasCalls, missedTone, type CallStats } from './stats';

/* Cifras de las llamadas de WhatsApp en Métricas de la bandeja (0.35.0, docs/diseno/llamadas-whatsapp.md §6). */

afterEach(cleanup);

const stats = (patch: Partial<CallStats> = {}): CallStats => ({
    received: 12,
    answered: 9,
    missed: 3,
    missed_rate: 0.25,
    answer_seconds: 8,
    duration_seconds: 260,
    talk_seconds: 2340,
    by_person: [
        { id: 'usr_2', name: 'Bea', answered: 3, rejected: 1, answer_seconds: 12, duration_seconds: 180, talk_seconds: 540 },
        { id: 'usr_3', name: 'Carlos', answered: 0, rejected: 0, answer_seconds: null, duration_seconds: null, talk_seconds: 0 },
        { id: 'usr_1', name: 'Ana', answered: 6, rejected: 0, answer_seconds: 6, duration_seconds: 300, talk_seconds: 1800 },
    ],
    by_day: [],
    ...patch,
});

function renderMetrics(s: CallStats) {
    const workspace = { id: 'ws_1', currency: 'COP', locale: 'es-CO', timezone: 'America/Bogota', abilities: ['useInbox'] } as unknown as Workspace;
    return render(
        <TooltipProvider>
            <WorkspaceContext.Provider value={{ workspace, workspaces: [workspace] } as never}>
                <CallsMetrics stats={s} />
            </WorkspaceContext.Provider>
        </TooltipProvider>,
    );
}

describe('lógica de las cifras', () => {
    it('solo hay qué mostrar con llamadas recibidas', () => {
        expect(hasCalls(stats())).toBe(true);
        expect(hasCalls(stats({ received: 0 }))).toBe(false);
        expect(hasCalls(null)).toBe(false);
        expect(hasCalls(undefined)).toBe(false);
    });

    it('por persona: sin las que no tuvieron llamadas y de la que más contestó a la que menos', () => {
        expect(callPeople(stats()).map((p) => p.name)).toEqual(['Ana', 'Bea']);
    });

    it('más de una perdida de cada cinco es para revisar', () => {
        expect(missedTone(stats())).toBe('warn');
        expect(missedTone(stats({ missed_rate: 0.2 }))).toBe('ok');
        expect(missedTone(stats({ missed_rate: null }))).toBe('ok');
    });
});

describe('CallsMetrics', () => {
    it('recibidas, perdidas con su porcentaje, tiempos y la tabla por persona', () => {
        renderMetrics(stats());
        const block = screen.getByRole('region', { name: 'Llamadas de WhatsApp' });
        expect(within(block).getByText('Llamadas recibidas')).toBeInTheDocument();
        expect(within(block).getByText('9 contestadas')).toBeInTheDocument();
        expect(within(block).getByText(/25\s?% de las llamadas/)).toBeInTheDocument();
        expect(within(block).getByText('39 min en llamadas')).toBeInTheDocument();
        const rows = within(block).getAllByRole('row');
        expect(rows).toHaveLength(3); // encabezado + Ana + Bea (Carlos no tuvo llamadas)
        expect(rows[1]).toHaveTextContent('Ana');
        expect(within(block).getByText(/Las llamadas no se graban/)).toBeInTheDocument();
    });

    it('el costo de las llamadas hechas cita la tasa de cambio y su fuente (revisión 2026-12)', () => {
        const outbound = { made: 3, answered: 2, talk_seconds: 121, cost: 32, currency: 'COP', estimated: true };
        renderMetrics(stats({ outbound: { ...outbound, fx: null } }));
        expect(screen.queryByText(/tasa de cambio/)).toBeNull();
        cleanup();

        renderMetrics(
            stats({
                outbound: {
                    ...outbound,
                    fx: { currency: 'COP', fx: { rate: 4000, date: '2026-12-01', source: 'open.er-api.com', manual: false, stale: false }, attribution_url: 'https://www.exchangerate-api.com' },
                },
            }),
        );
        const block = screen.getByRole('region', { name: 'Llamadas de WhatsApp' });
        expect(within(block).getByText(/Convertido con la tasa de cambio del .+: 1 USD = 4\.000 COP\. Cada monto usa la tasa de su día\./)).toBeInTheDocument();
        expect(within(block).getByRole('link', { name: 'Tasas de Exchange Rate API' })).toHaveAttribute('href', 'https://www.exchangerate-api.com');
    });

    it('sin llamadas en el periodo lo dice en palabras, sin ceros', () => {
        renderMetrics(stats({ received: 0, answered: 0, missed: 0, missed_rate: null, by_person: [] }));
        expect(screen.getByText('Todavía no hay llamadas en este periodo.')).toBeInTheDocument();
        expect(screen.queryByText('Llamadas recibidas')).toBeNull();
    });
});
