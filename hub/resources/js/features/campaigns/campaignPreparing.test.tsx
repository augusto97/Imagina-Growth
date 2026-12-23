import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Ability, Me, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import '@/lib/i18n';
import { CampaignDetailPage } from './CampaignDetailPage';
import type { CampaignStatus } from './types';

/* «Preparando…» (0.84.0): aprobar responde al instante y la lista se arma después; mientras tanto se puede parar. */

const workspace = {
    id: 'ws_1', name: 'Clínica Sonrisa', slug: 'clinica', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO',
    industry: null, legal_name: null, privacy_policy_url: null, settings: {}, status: 'active', role: 'marketing',
    abilities: ['viewWorkspace', 'manageMarketing'] as Ability[], requires_two_factor: false,
} as Workspace;
const me = { user: { id: 'usr_1', name: 'Laura', email: 'l@x.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false }, workspaces: [workspace], require_two_factor: false } as Me;

const report = (status: CampaignStatus) => ({
    campaign: {
        id: 'cmp_1', name: 'Limpieza de fin de año', channel: 'whatsapp', status, send_mode: 'now', send_at: null, started_at: null, finished_at: null, holdout_pct: 0, is_ab: false,
        winner_variant: null, recipients_estimate: 320, cost_estimate_usd: 4, created_at: null, updated_at: null, audience: { all_contacts: true, segments_include: [], segments_exclude: [] },
        template_id: null, variants: [], ab_config: null, cost_estimate: null, compliance_check: { will_send: 320, will_receive: 320 }, editable: true,
    },
    report: { currency: 'COP', recipients: { total: 0, holdout: 0, by_status: {}, reasons: [] }, delivery: {}, revenue: { orders: 0, total: 0 }, cost: { meta: {} }, variants: {}, winner_variant: null, uplift: null, progress: null },
});

function mount(status: CampaignStatus) {
    const calls: string[] = [];
    vi.stubGlobal(
        'fetch',
        vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
            const url = String(input instanceof Request ? input.url : input);
            calls.push(`${init?.method ?? 'GET'} ${url.replace(/^.*\/campaigns/, '/campaigns')}`);
            const body = url.includes('/report') ? report(status) : url.includes('/options') ? { segments: [], templates: [], active_channels: [] } : report(status).campaign;
            return Promise.resolve(new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } }));
        }),
    );
    const router = createMemoryRouter([{ path: '/w/:ws/campanas/:campaignId', element: <CampaignDetailPage /> }], { initialEntries: ['/w/ws_1/campanas/cmp_1'] });
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace, me }}>
                <TooltipProvider>
                    <RouterProvider router={router} />
                </TooltipProvider>
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
    return calls;
}

describe('la campaña mientras se arma la lista', () => {
    afterEach(() => {
        cleanup();
        vi.unstubAllGlobals();
    });

    it('dice que se está preparando y lo primero es poder pararla', async () => {
        const calls = mount('preparing');
        expect(await screen.findByText('Preparando…')).toBeTruthy();
        expect(screen.getByRole('heading', { name: 'Preparando el envío' })).toBeTruthy();
        expect(screen.getByText(/no sale nada/)).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: 'Pausar' }));
        await waitFor(() => expect(calls.some((c) => c.startsWith('POST') && c.includes('/cmp_1/pause'))).toBe(true));
    });

    it('la programada sigue ofreciendo editarla', async () => {
        mount('scheduled');
        expect(await screen.findByText('Programada')).toBeTruthy();
        expect(screen.getAllByRole('link', { name: 'Editar' }).length).toBeGreaterThan(0);
        expect(screen.getByRole('heading', { name: 'La campaña aún no empieza' })).toBeTruthy();
    });
});
