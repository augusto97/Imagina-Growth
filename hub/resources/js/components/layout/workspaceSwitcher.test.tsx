import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, useLocation } from 'react-router';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { Sidebar } from './Sidebar';

/* El menú para cambiar de negocio (0.81.0): con muchos, trae buscador; con pocos, queda como estaba. */

const names = ['Café del Eje', 'Óptica Visión', 'Panadería La Espiga', 'Ferretería El Tornillo', 'Dental Sonrisa', 'Moda Lina', 'Vivero Verde', 'Taller Norte'];
const businesses = names.map((name, i) => ({ id: `ws_${i + 1}`, name, role: 'owner', abilities: ['viewWorkspace'], settings: {} }) as unknown as Workspace);

function Where() {
    return <output>{useLocation().pathname}</output>;
}

async function open(workspaces: Workspace[]) {
    const user = userEvent.setup();
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <TooltipProvider>
                <MemoryRouter initialEntries={['/w/ws_1']}>
                    <WorkspaceContext.Provider value={{ workspace: workspaces[0] as Workspace, me: { user: { name: 'Laura' }, workspaces } as unknown as Me }}>
                        <Sidebar mode="drawer" />
                        <Where />
                    </WorkspaceContext.Provider>
                </MemoryRouter>
            </TooltipProvider>
        </QueryClientProvider>,
    );
    await user.click(screen.getByRole('button', { name: /Café del Eje/ }));
    return user;
}

beforeAll(() => {
    if (!('ResizeObserver' in globalThis)) {
        vi.stubGlobal('ResizeObserver', class { observe() {} unobserve() {} disconnect() {} });
    }
});
afterEach(cleanup);

describe('cambiar de negocio', () => {
    it('con muchos, se busca sin tildes y Enter abre el que quedó', async () => {
        const user = await open(businesses);
        const search = await screen.findByRole('searchbox', { name: 'Buscar un negocio' });
        await user.click(search);
        await user.keyboard('optica');
        await waitFor(() => expect(screen.getAllByRole('menuitem').map((el) => el.textContent)).toEqual([expect.stringContaining('Óptica Visión'), 'Nuevo espacio de trabajo']));
        expect(document.activeElement).toBe(search); // escribir no salta a una opción de la lista
        await user.keyboard('{Enter}');
        await waitFor(() => expect(screen.getByRole('status', { name: '' }).textContent).toBe('/w/ws_2'));
    });

    it('la flecha abajo pasa a la lista, y si nada coincide lo dice', async () => {
        const user = await open(businesses);
        const search = await screen.findByRole('searchbox');
        await user.click(search);
        await user.keyboard('taller{ArrowDown}');
        expect(document.activeElement?.textContent).toContain('Taller Norte');
        await user.click(search);
        await user.keyboard('xyz');
        expect(await screen.findByText('Ningún negocio se llama así.')).toBeTruthy();
    });

    it('con pocos no hay buscador', async () => {
        await open(businesses.slice(0, 3));
        expect(await screen.findAllByRole('menuitem')).toHaveLength(4);
        expect(screen.queryByRole('searchbox')).toBeNull();
    });
});
