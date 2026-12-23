import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { SpendTab } from './SpendTab';

const workspace = { id: 'ws_1', name: 'Pinturas', role: 'owner', locale: 'es-CO', timezone: 'America/Bogota', currency: 'COP', abilities: ['manageMarketing'] } as unknown as Workspace;

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('gasto por campaña', () => {
    it('muestra 25 y «Ver más» dice cuántas quedan, sin cortar en silencio (0.81.0)', async () => {
        const campaign = (i: number) => ({ platform: 'meta', campaign_id: `c${i}`, campaign_name: `Campaña ${i}`, currency: 'COP', spend: '10.00', impressions: 1, clicks: 1 });
        vi.spyOn(api, 'get').mockResolvedValue({
            from: '2026-11-22',
            to: '2026-12-21',
            notes: [],
            by_platform: [{ platform: 'meta', currency: 'COP', spend: '600.00', impressions: 60, clicks: 60 }],
            by_campaign: Array.from({ length: 60 }, (_, i) => campaign(i + 1)),
            daily: [],
        });
        render(
            <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
                <MemoryRouter>
                    <WorkspaceContext.Provider value={{ workspace, me: { user: {} } } as never}>
                        <SpendTab />
                    </WorkspaceContext.Provider>
                </MemoryRouter>
            </QueryClientProvider>,
        );
        expect(await screen.findByText('Campaña 25')).toBeTruthy();
        expect(screen.queryByText('Campaña 26')).toBeNull();
        await userEvent.click(screen.getByRole('button', { name: 'Ver más (quedan 35 campañas)' }));
        expect(screen.getByText('Campaña 50')).toBeTruthy();
        await userEvent.click(screen.getByRole('button', { name: 'Ver más (quedan 10 campañas)' }));
        expect(screen.getByText('Campaña 60')).toBeTruthy();
        expect(screen.queryByRole('button', { name: /Ver más/ })).toBeNull();
    });

    it('el gasto de cada plataforma va en filas de una sola tarjeta, y sin gasto se puede mirar otro periodo', async () => {
        const answer = { from: '2026-11-22', to: '2026-12-21', notes: [], daily: [] };
        const spent = [
            { platform: 'meta', currency: 'COP', spend: '600000.00', impressions: 60, clicks: 1200 },
            { platform: 'google', currency: 'COP', spend: '150000.00', impressions: 60, clicks: 1 },
        ];
        const get = vi.spyOn(api, 'get').mockResolvedValue({ ...answer, by_platform: spent, by_campaign: [{ ...spent[0], campaign_id: 'c1', campaign_name: 'Navidad' }] });
        const page = () =>
            render(
                <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
                    <MemoryRouter>
                        <WorkspaceContext.Provider value={{ workspace, me: { user: {} } } as never}>
                            <SpendTab />
                        </WorkspaceContext.Provider>
                    </MemoryRouter>
                </QueryClientProvider>,
            );
        page();
        expect((await screen.findAllByRole('listitem')).map((li) => li.textContent)).toEqual([expect.stringMatching(/Meta.*1\.200 clics.*600\.000/), expect.stringMatching(/Google.*1 clic.*150\.000/)]);
        expect(screen.getByRole('table', { name: 'Campañas' })).toBeInTheDocument();
        cleanup();

        get.mockResolvedValue({ ...answer, by_platform: [], by_campaign: [] });
        page();
        expect(await screen.findByText('Aún no hay gasto importado')).toBeInTheDocument();
        expect(screen.queryByRole('table')).toBeNull();
        await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Periodo' }), '90');
    });
});
