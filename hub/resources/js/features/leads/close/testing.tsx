import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';

/* Lo común de las pruebas del embudo que se llena solo (0.92.0). */

export const workspace = { id: 'ws_1', name: 'Pinturas Andina', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, modules: null, abilities: ['useLeads', 'viewAllContacts', 'manageServices', 'useInbox'] } as unknown as Workspace;

export function open(node: ReactNode, ws: Workspace = workspace) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace: ws, me: { workspaces: [ws] } as never }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
    return userEvent.setup();
}

/** Lo que contesta el hub: por el comienzo de la dirección, el más largo primero. */
export function answers(map: Record<string, unknown>) {
    const keys = Object.keys(map).sort((a, b) => b.length - a.length);
    return vi.spyOn(api, 'get').mockImplementation((url: string) => {
        const key = keys.find((k) => url.startsWith(`/api/w/ws_1/${k}`));
        return key === undefined ? Promise.resolve({ data: [] }) : Promise.resolve(map[key]);
    });
}
