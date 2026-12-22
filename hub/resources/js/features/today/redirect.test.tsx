import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter, Route, Routes } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { TodayPage } from './TodayPage';

/* `/hoy` en una tienda lleva a «Hoy en tu tienda» (0.81.0). */

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

function open(entry: string, over: Partial<Workspace>) {
    vi.stubGlobal(
        'fetch',
        vi.fn((input: RequestInfo | URL) => {
            const ok = !String(input instanceof Request ? input.url : input).includes('pace');
            return Promise.resolve(new Response(JSON.stringify({ items: [], counts: {}, stale_days: 7, data: [] }), { status: ok ? 200 : 404, headers: { 'Content-Type': 'application/json' } }));
        }),
    );
    const workspace = {
        id: 'ws_1',
        name: 'Tienda',
        timezone: 'America/Bogota',
        currency: 'COP',
        locale: 'es-CO',
        role: 'owner',
        abilities: ['viewWorkspace', 'useLeads', 'viewAllContacts', 'useInbox'],
        business_type: 'store',
        ...over,
    } as unknown as Workspace;
    const me = { user: { id: 'usr_1' }, workspaces: [workspace], require_two_factor: false } as never;
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter initialEntries={[entry]}>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <Routes>
                        <Route path="/w/:id/hoy" element={<TodayPage />} />
                        <Route path="/w/:id/hoy/tienda" element={<p>Hoy en tu tienda</p>} />
                    </Routes>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

describe('/hoy según el negocio', () => {
    it('una tienda va a «Hoy en tu tienda»', () => {
        open('/w/ws_1/hoy', {});
        expect(screen.getByText('Hoy en tu tienda')).toBeTruthy();
    });

    it('la lista de su embudo sigue en su enlace, sin decir «Todo al día»', async () => {
        open('/w/ws_1/hoy?ver=embudo', {});
        expect(await screen.findByText('Nada pendiente en tu embudo')).toBeTruthy();
        expect(screen.queryByText('Todo al día')).toBeNull();
    });

    it('servicios, los dos y quien no ve toda la base se quedan en su «Hoy»', async () => {
        open('/w/ws_1/hoy', { business_type: 'services' });
        expect(await screen.findByText('Todo al día')).toBeTruthy();
        cleanup();
        open('/w/ws_1/hoy', { business_type: 'both' });
        expect(await screen.findByText('Todo al día')).toBeTruthy();
        cleanup();
        open('/w/ws_1/hoy', { abilities: ['useLeads'] as never });
        expect(await screen.findByText('Nada pendiente en tu embudo')).toBeTruthy();
    });
});
