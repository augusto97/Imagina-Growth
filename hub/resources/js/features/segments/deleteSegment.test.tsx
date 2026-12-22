import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import type { SegmentUse } from './api';
import { DeleteSegmentDialog } from './dialogs';
import type { SegmentSummary } from './types';

/* Un grupo en uso no se borra (0.78.0): dice dónde está y lleva a cada lugar. */

const workspace = { id: 'ws_1', locale: 'es-CO', timezone: 'America/Bogota', currency: 'COP', settings: {}, abilities: ['manageMarketing'] } as unknown as Workspace;
const segment = { id: 'sg_1', name: 'Mayoristas' } as unknown as SegmentSummary;

function mount(uses: SegmentUse[]) {
    vi.spyOn(api, 'get').mockResolvedValue({ data: uses });
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me: { workspaces: [workspace] } as never }}>
                    <DeleteSegmentDialog segment={segment} open onClose={() => undefined} />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('borrar un grupo', () => {
    it('en uso, muestra dónde con su enlace y no deja borrar', async () => {
        mount([
            { kind: 'campaign', id: 'cmp_1', name: 'Navidad' },
            { kind: 'audience', id: null, name: 'Meta mayoristas' },
        ]);
        const list = await screen.findByRole('list', { name: 'Dónde se usa' });
        expect(within(list).getByRole('link', { name: 'Ir a «Navidad»' }).getAttribute('href')).toBe('/w/ws_1/campanas/cmp_1');
        expect(within(list).getByRole('link', { name: 'Ir a «Meta mayoristas»' }).getAttribute('href')).toBe('/w/ws_1/medicion?tab=audiencias');
        expect(screen.queryByRole('button', { name: 'Borrar grupo' })).toBeNull();
    });

    it('sin uso, se borra', async () => {
        const remove = vi.spyOn(api, 'delete').mockResolvedValue({ ok: true });
        mount([]);
        await screen.findByText(/No se usa en ninguna campaña/);
        await userEvent.click(screen.getByRole('button', { name: 'Borrar grupo' }));
        await waitFor(() => expect(remove).toHaveBeenCalledWith('/api/w/ws_1/segments/sg_1'));
    });
});
