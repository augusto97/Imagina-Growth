import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, expect, it, vi } from 'vitest';
import type { SiteDetail, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import { diagnosticsRows } from './DiagnosticsSummary';
import { SiteActions } from './SiteActions';

/* «Estado del plugin»: lo que el plugin no respondió no puede salir como si estuviera bien (0.84.0). */

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

const keys = (raw: unknown) => diagnosticsRows(raw).map((r) => `${r.key}:${r.tone}`);

it('dice cómo está cada cosa que el plugin respondió', () => {
    expect(
        keys({
            versions: { plugin: '0.1.30', wp: '6.8', wc: '9.9', php: '8.3' },
            outbox: { pending: 0, dead: 2 },
            action_scheduler: { available: true, lag_minutes: 45, wp_cron: true },
            recent_errors: [],
        }),
    ).toEqual(['versions:ok', 'schedulerLate:warn', 'outboxEmpty:ok', 'outboxDead:warn', 'noErrors:ok']);
});

it('de lo que no respondió no dice nada', () => {
    expect(keys({ error: 'El sitio no respondió.' })).toEqual([]);
    expect(keys({ versions: { plugin: '0.1.2' } })).toEqual(['versions:ok']);
    expect(keys(null)).toEqual([]);
});

it('si el sitio no responde lo dice, sin marcas verdes, y deja volver a probar', async () => {
    const user = userEvent.setup();
    const post = vi.spyOn(api, 'post').mockRejectedValueOnce(new ApiError(502, 'server', 'El sitio respondió con un error (500).'));
    const workspace = { id: 'ws_1', name: 'Tienda', locale: 'es-CO', role: 'owner', abilities: ['manageSites'], settings: {} } as unknown as Workspace;
    const site = { id: 'st_1', host: 'mitienda.co', platform: 'woocommerce', status: 'connected' } as unknown as SiteDetail;
    render(
        <QueryClientProvider client={new QueryClient()}>
            <TooltipProvider>
                <MemoryRouter>
                    <WorkspaceContext.Provider value={{ workspace, me: {} as never }}>
                        <SiteActions site={site} workspaceId="ws_1" canManage />
                    </WorkspaceContext.Provider>
                </MemoryRouter>
            </TooltipProvider>
        </QueryClientProvider>,
    );
    await user.click(screen.getByRole('button', { name: /Más acciones|Acciones/ }));
    await user.click(await screen.findByRole('menuitem', { name: /plugin/i }));
    expect(await screen.findByRole('alert')).toHaveTextContent('El sitio respondió con un error (500).');
    expect(screen.queryByText('Las tareas programadas están al día')).toBeNull();

    post.mockResolvedValueOnce({ data: { versions: { plugin: '0.1.30', wp: '6.8', wc: null, php: '8.3' }, recent_errors: [] } });
    await user.click(screen.getByRole('button', { name: 'Reintentar' }));
    expect(await screen.findByText('Sin errores recientes')).toBeInTheDocument();
    expect(screen.queryByRole('alert')).toBeNull();
});
