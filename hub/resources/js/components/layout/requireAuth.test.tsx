import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { keys } from '@/api/queries';
import { api, ApiError } from '@/lib/api';
import { RequireAuth } from './guards';

const me = { user: { id: 'usr_1', name: 'Laura', email: 'laura@example.test' }, workspaces: [], require_two_factor: false };

function show() {
    const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={qc}>
            <MemoryRouter>
                <RequireAuth>
                    <input aria-label="Nombre de la campaña" />
                </RequireAuth>
            </MemoryRouter>
        </QueryClientProvider>,
    );
    return qc;
}

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('quién está dentro (RequireAuth)', () => {
    it('un tropiezo de la conexión no borra la pantalla ni lo que se estaba escribiendo', async () => {
        const get = vi.spyOn(api, 'get').mockResolvedValueOnce(me);
        const qc = show();
        await userEvent.type(await screen.findByLabelText('Nombre de la campaña'), 'Navidad');
        get.mockRejectedValue(new ApiError(502, 'server', '', {}, '<html>'));
        await act(async () => {
            await qc.refetchQueries({ queryKey: keys.me });
            await new Promise((r) => setTimeout(r, 20)); // la caché avisa a la pantalla en el siguiente turno
        });
        expect(qc.getQueryState(keys.me)?.status).toBe('error');
        expect(screen.getByLabelText('Nombre de la campaña')).toHaveValue('Navidad');
        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    });

    it('si nunca se supo quién es, lo dice y deja reintentar', async () => {
        const get = vi.spyOn(api, 'get').mockRejectedValueOnce(new ApiError(502, 'server', '', {}, '<html>'));
        show();
        expect(await screen.findByRole('alert')).toBeInTheDocument();
        get.mockResolvedValue(me);
        await userEvent.click(screen.getByRole('button', { name: 'Reintentar' }));
        await waitFor(() => expect(screen.getByLabelText('Nombre de la campaña')).toBeInTheDocument());
    });
});
