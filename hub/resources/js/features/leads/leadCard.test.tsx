import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import i18n from '@/lib/i18n';
import { LeadCard } from './LeadCard';
import type { LeadRow } from './types';

const workspace = { id: 'ws_1', name: 'Mi negocio', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', abilities: ['useLeads'] } as unknown as Workspace;
const NOW = Date.parse('2026-12-20T15:00:00Z');

const lead: LeadRow = {
    id: 'ld_1', stage: 'new', pipeline_id: null, contact: { id: 'ct_1', name: 'Ana Ruiz', city: 'Cali' }, service: 'Asesoría', value: '1710000', currency: 'COP',
    owner: { id: 'usr_1', name: 'Laura Gil' }, score: 82, temperature: 'hot', origin: 'form', channel: null, channel_label: null, next_step: null, next_step_at: null,
    stage_changed_at: null, first_response_at: '2026-12-19T15:00:00Z', last_activity_at: '2026-12-20T12:00:00Z', won_at: null, lost_at: null, lost_reason: null,
    created_at: '2026-12-18T15:00:00Z',
};

function show(over: Partial<LeadRow> = {}) {
    return render(
        <QueryClientProvider client={new QueryClient()}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me: { workspaces: [workspace] } as never }}>
                    <LeadCard lead={{ ...lead, ...over }} onOpen={() => undefined} now={NOW} stages={[{ key: 'won', label: 'Ganado', kind: 'won' }]} onMove={() => undefined} />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});
afterEach(cleanup);

describe('la tarjeta del embudo (v5)', () => {
    it('dice quién es, cuánto vale, qué tan interesado está y quién lo atiende', () => {
        const { container } = show();
        expect(screen.getByRole('button', { name: 'Ana Ruiz' })).toBeInTheDocument();
        expect(screen.getByText('$1.710.000')).toBeInTheDocument();
        expect(screen.getByText('Asesoría · Cali')).toBeInTheDocument();
        expect(screen.getByText('Lo atiende Laura Gil')).toBeInTheDocument();
        // «Caliente» no es un error: su palabra va con la medida, sin el rojo de lo que falló.
        const tag = container.querySelector('[data-temperature="hot"]');
        expect(tag).toHaveTextContent('Caliente');
        expect(tag).toHaveAttribute('title', 'Puntaje 82 de 100');
        expect(container.innerHTML).not.toContain('destructive');
        expect(screen.getByRole('button', { name: 'Mover a Ana Ruiz de etapa' })).toBeInTheDocument();
    });

    it('si nadie le ha respondido lo dice una sola vez, con hace cuánto llegó', () => {
        const { container } = show({ first_response_at: null, last_activity_at: '2026-12-18T15:00:00Z' });
        expect(screen.getByText(/Sin respuesta · llegó/)).toBeInTheDocument();
        expect(container.textContent.match(/hace |ayer|anteayer/g)).toHaveLength(1);
    });

    it('si pagó una parte lo dice debajo de lo que vale; si no ha pagado o pagó todo, no (0.85.0)', () => {
        show({ paid: '500000.00' });
        expect(screen.getByText('$1.710.000')).toBeInTheDocument();
        expect(screen.getByText('Pagó $500.000')).toBeInTheDocument();
        cleanup();
        show({ paid: '1710000.00' });
        expect(screen.queryByText(/^Pagó/)).toBeNull();
        cleanup();
        show({ paid: null });
        expect(screen.queryByText(/^Pagó/)).toBeNull();
    });

    it('sin quien lo atienda lo dice, y cerrado ya no muestra el interés', () => {
        const { container } = show({ owner: null, won_at: '2026-12-20T10:00:00Z' });
        expect(screen.getByText(i18n.t('leads.unassigned'))).toBeInTheDocument();
        expect(container.querySelector('[data-temperature]')).toBeNull();
    });
});
