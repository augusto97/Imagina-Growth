import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { leadsExportUrl } from './api';
import { LeadList } from './LeadList';
import type { LeadRow } from './types';

const workspace = { id: 'ws_1', locale: 'es-CO', timezone: 'America/Bogota', currency: 'COP', settings: {}, abilities: ['useLeads', 'viewAllContacts'] } as unknown as Workspace;
const row = (id: string, name: string): LeadRow =>
    ({ id, stage: 'new', contact: { id: `ct_${id}`, name, city: null }, service: null, value: null, currency: 'COP', owner: null, score: 40, temperature: 'warm', origin: 'form', channel: null, created_at: '2026-12-01T10:00:00Z', last_activity_at: null, won_at: null, lost_at: null }) as unknown as LeadRow;

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('leads en lote (0.78.0)', () => {
    it('elige varios y los pasa de etapa, sin ofrecer «Ganado»', async () => {
        vi.spyOn(api, 'get').mockImplementation((url: string) =>
            Promise.resolve(
                url.includes('/leads/team')
                    ? { data: [] }
                    : {
                          pipeline: { id: 'lpl_1', name: 'Ventas', is_default: true, stages: [{ key: 'new', label: 'Nuevo', kind: 'open' }, { key: 'won', label: 'Ganado', kind: 'won' }, { key: 'lost', label: 'Perdido', kind: 'lost' }] },
                          data: [row('ld_1', 'Ana'), row('ld_2', 'Luis')],
                          meta: { page: 1, last_page: 2, total: 30 },
                      },
            ),
        );
        const post = vi.spyOn(api, 'post').mockResolvedValue({ changed: 30, selected: 30, won: 0 });
        const user = userEvent.setup();
        render(
            <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
                <MemoryRouter>
                    <WorkspaceContext.Provider value={{ workspace, me: { workspaces: [workspace] } as never }}>
                        <LeadList filters={{ temperature: 'warm', sort: 'recent', page: 1 }} onOpen={() => undefined} onChange={() => undefined} />
                    </WorkspaceContext.Provider>
                </MemoryRouter>
            </QueryClientProvider>,
        );
        await user.click(await screen.findByRole('checkbox', { name: 'Elegir todos los de esta página' }));
        const bar = screen.getByRole('region', { name: 'Acciones con los leads elegidos' });
        expect(within(bar).getByText('2 elegidos')).toBeInTheDocument();
        await user.click(within(bar).getByRole('button', { name: 'Elegir los 30 que cumplen los filtros' }));
        await user.click(within(bar).getByRole('button', { name: 'Cambiar etapa' }));
        const dialog = screen.getByRole('dialog');
        const stage = within(dialog).getByLabelText('Pasar a');
        expect(within(stage).queryByRole('option', { name: 'Ganado' })).toBeNull();
        await user.selectOptions(stage, 'lost');
        await user.type(within(dialog).getByLabelText('Motivo'), 'No contestó');
        await user.click(within(dialog).getByRole('button', { name: 'Cambiar 30 leads' }));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/leads/bulk?temperature=warm', { all: true, to_stage: 'lost', lost_reason: 'No contestó' });
    });

    it('exporta con los mismos filtros de la lista, sin página ni orden', () => {
        expect(leadsExportUrl('ws_1', { stage: 'new', q: 'ana', page: 3, sort: 'score' })).toBe('/api/w/ws_1/leads/export?q=ana&stage=new');
    });
});
