import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter, Route, Routes } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import i18n from '@/lib/i18n';
import { AffiliateDetailPage } from './AffiliateDetailPage';

/* 0.61.0: un afiliado que no existe (enlace viejo, archivado o de otro negocio) no es «Algo salió mal». */

const workspace = {
    id: 'ws_1', name: 'Moda Andina', slug: 'andina', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO',
    settings: {}, status: 'active', role: 'owner', abilities: ['viewWorkspace', 'manageMarketing', 'viewDashboards'], requires_two_factor: false,
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', email: 'd@x.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false }, workspaces: [], require_two_factor: false };

let status = 404;

beforeEach(() => {
    void i18n.changeLanguage('es-CO');
    vi.stubGlobal(
        'fetch',
        vi.fn(() =>
            Promise.resolve(
                new Response(JSON.stringify(status === 404 ? { message: 'Not Found' } : { message: 'Server Error' }), { status, headers: { 'Content-Type': 'application/json' } }),
            ),
        ),
    );
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

function show() {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <TooltipProvider>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <MemoryRouter initialEntries={['/w/ws_1/referidos/afiliados/af_NOEXISTE']}>
                        <Routes>
                            <Route path="/w/:ws/referidos/afiliados/:affiliateId" element={<AffiliateDetailPage />} />
                        </Routes>
                    </MemoryRouter>
                </WorkspaceContext.Provider>
            </TooltipProvider>
        </QueryClientProvider>,
    );
}

describe('el detalle de un afiliado que no existe', () => {
    it('dice que no lo encontramos y ofrece volver a la lista de afiliados', async () => {
        status = 404;
        show();
        expect(await screen.findByText('No encontramos este afiliado')).toBeTruthy();
        const back = screen.getByRole('link', { name: /Volver a afiliados/ });
        expect(back.getAttribute('href')).toBe('/w/ws_1/referidos?tab=afiliados');
    });

    it('un error del servidor sigue mostrando el error con «Reintentar»', async () => {
        status = 500;
        show();
        expect(await screen.findByRole('button', { name: /Reintentar|Intentar de nuevo/ })).toBeTruthy();
        expect(screen.queryByText('No encontramos este afiliado')).toBeNull();
    });
});
