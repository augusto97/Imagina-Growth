import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { ModeCard } from './ModeCard';

/*
 * Privacidad y consentimiento → «Modo de consentimiento» (0.84.0): las tres opciones son opciones de verdad, con su círculo a la vista
 * y las flechas del teclado para cambiar entre ellas.
 */

const workspace = { id: 'ws_1', name: 'Café Andino', locale: 'es-CO', timezone: 'America/Bogota' } as unknown as Workspace;

function mount(canManage = true) {
    const router = createMemoryRouter([{ path: '/', element: <ModeCard current="auto" canManage={canManage} /> }]);
    render(
        <QueryClientProvider client={new QueryClient()}>
            <TooltipProvider>
                <WorkspaceContext.Provider value={{ workspace, me: {} as never }}>
                    <RouterProvider router={router} />
                </WorkspaceContext.Provider>
            </TooltipProvider>
        </QueryClientProvider>,
    );
}

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('Modo de consentimiento', () => {
    it('se elige con las flechas del teclado y se guarda', async () => {
        const put = vi.spyOn(api, 'put').mockResolvedValue({ mode: 'strict' });
        const user = userEvent.setup();
        mount();

        const auto = screen.getByRole('radio', { name: /^Según el sitio/ });
        expect(auto).toBeChecked();
        expect(auto.tagName).toBe('INPUT');
        expect(screen.getByRole('group', { name: 'Modo de consentimiento' })).toContainElement(auto);

        await user.tab();
        expect(auto).toHaveFocus();
        await user.keyboard('{ArrowDown}');
        expect(screen.getByRole('radio', { name: /^Estricto/ })).toBeChecked();

        await user.click(screen.getByRole('button', { name: 'Guardar el modo' }));
        await waitFor(() => expect(put).toHaveBeenCalledWith(expect.stringContaining('/consent/mode'), { mode: 'strict' }));
    });

    it('avisa antes de relajar la protección y no se puede cambiar sin permiso', async () => {
        const user = userEvent.setup();
        mount();
        await user.click(screen.getByRole('radio', { name: /^Informado/ }));
        expect(screen.getByText(/antes de que la persona responda/)).toBeInTheDocument();
        cleanup();

        mount(false);
        expect(screen.getByRole('radio', { name: /^Estricto/ })).toBeDisabled();
        expect(screen.queryByRole('button', { name: 'Guardar el modo' })).not.toBeInTheDocument();
    });
});
