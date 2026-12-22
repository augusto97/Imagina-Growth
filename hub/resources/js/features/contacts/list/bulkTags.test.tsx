import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { DEFAULT_FILTERS } from '../filters';
import { BulkTagsDialog } from './BulkTagsDialog';

const workspace = { id: 'ws_1', locale: 'es-CO', timezone: 'America/Bogota', currency: 'COP', settings: {}, abilities: ['editContacts'] } as unknown as Workspace;

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('etiquetas en lote (0.78.0)', () => {
    it('quita varias etiquetas a todas las que cumplen los filtros', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ changed: 12, selected: 40, full: 0 });
        const done = vi.fn();
        const user = userEvent.setup();
        render(
            <QueryClientProvider client={new QueryClient()}>
                <WorkspaceContext.Provider value={{ workspace, me: { workspaces: [workspace] } as never }}>
                    <BulkTagsDialog open onOpenChange={() => undefined} selection={{ all: true, filters: { ...DEFAULT_FILTERS, city: 'Cali' } }} count={40} known={['vip']} onDone={done} />
                </WorkspaceContext.Provider>
            </QueryClientProvider>,
        );
        expect(screen.getByRole('button', { name: 'Poner etiquetas' })).toBeDisabled();
        await user.click(screen.getByLabelText('Quitar'));
        await user.type(screen.getByLabelText('Etiquetas'), 'vip,  mayorista, VIP');
        await user.click(screen.getByRole('button', { name: 'Quitar etiquetas' }));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/contacts/tags', { all: true, city: 'Cali', remove: ['vip', 'mayorista'], add: undefined });
        await vi.waitFor(() => expect(done).toHaveBeenCalled());
    });
});
