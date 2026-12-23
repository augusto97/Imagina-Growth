import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Ability, Me, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { loadTexts } from '@/lib/i18n';
import { CampaignDetailPage } from './CampaignDetailPage';
import type { CampaignDetail, CampaignReport } from './types';

/*
 * La ficha de una campaña (0.84.0, M23): aprobada de noche dice cuándo empieza a salir (antes «Enviando» y «Los que faltan siguen
 * saliendo…» sin haber salido ninguno), y lo que vendió de más se cuenta en personas, sin «pp» ni «IC 95%».
 */

const workspace = { id: 'ws_1', name: 'Sonrisa', slug: 'sonrisa', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', industry: null, legal_name: null, privacy_policy_url: null, settings: {}, status: 'active', role: 'marketing', abilities: ['viewWorkspace', 'manageMarketing'] as Ability[], requires_two_factor: false, business_type: 'services' } as Workspace;
const me: Me = { user: { id: 'usr_1', name: 'Laura Gómez', email: 'laura@sonrisa.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false }, workspaces: [workspace], require_two_factor: false };

const campaign: CampaignDetail = {
    id: 'cmp_1', name: 'Controles de enero', channel: 'whatsapp', status: 'sending', send_mode: 'now', send_at: null, started_at: '2026-11-23T02:00:00Z', finished_at: null, holdout_pct: 10, is_ab: false, winner_variant: null,
    recipients_estimate: 32, cost_estimate_usd: 0.4, created_at: null, updated_at: null, audience: { all_contacts: true, segments_include: [], segments_exclude: [], rules_include: [], rules_exclude: [] },
    template_id: null, variants: [], messages: [], ab_config: null, cost_estimate: null, compliance_check: null, editable: false, coupon: null,
};
const report: CampaignReport = {
    currency: 'COP', recipients: { total: 100, holdout: 10, by_status: { sent: 88, denied: 2, skipped: 10 }, reasons: [{ status: 'denied', reason: 'no_consent', count: 2 }, { status: 'skipped', reason: 'holdout', count: 10 }] }, progress: null,
    delivery: { queued: 0, sent: 88, delivered: 80, read: 40, opened: 0, opened_excludes_mpp: false, clicked: 8, unsubscribed: 1, failed: 0, click_rate: 0.09 }, revenue: { orders: 4, total: 480000 },
    cost: { cost: 4500, cost_usd: 1.1, roi: 106.6, cost_per_sale: 1125, meta: { currency: 'COP', estimated: true, fx: { rate: 4090, date: '2026-11-22', source: null, manual: true, stale: false }, attribution_url: null } },
    variants: {}, winner_variant: null, uplift: null,
};
const uplift = { treatment: { recipients: 4500, converted: 189, rate: 0.042, revenue_per_recipient: 5000 }, control: { recipients: 500, converted: 10, rate: 0.02, revenue_per_recipient: 2500 }, lift: 0.022, lift_relative: 1.1, ci_low: 0.004, ci_high: 0.038, significant: true, incremental_revenue: 1250000, window_days: 5, complete: true };

function open(over: Partial<CampaignDetail> = {}, results: Partial<CampaignReport> = {}) {
    vi.spyOn(api, 'get').mockImplementation((path: string) => (path.endsWith('/report') ? Promise.resolve({ campaign: { ...campaign, ...over }, report: { ...report, ...results } }) : Promise.resolve({ segments: [], templates: [], active_channels: ['whatsapp'] })));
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
}

beforeAll(async () => {
    await loadTexts(['campaigns', 'templates', 'analytics', 'ui']);
});
beforeEach(() => {
    // Domingo 22 de noviembre de 2026, 9:05 p. m. en Bogotá.
    vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-11-23T02:05:00Z') });
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    vi.useRealTimers();
});

describe('la ficha de una campaña', () => {
    it('aprobada de noche dice «Por salir» y cuándo empieza, no que se está enviando', async () => {
        open({}, { recipients: { total: 100, holdout: 10, by_status: { pending: 90 }, reasons: [] }, delivery: { ...report.delivery, sent: 0, delivered: 0, read: 0, clicked: 0, click_rate: null }, revenue: { orders: 0, total: 0 }, progress: { sent: 0, total: 90, waiting: 90, reason: 'scheduled', next_at: '2026-11-23T12:00:00Z' } });
        expect(await screen.findByText('Por salir')).toBeTruthy();
        expect(screen.getByText(/Empieza a salir mañana a las 7:00/)).toBeTruthy();
        expect(screen.queryByText('Enviando')).toBeNull();
        expect(screen.queryByText(/siguen saliendo/)).toBeNull();
    });

    it('a medias dice cuántos van y a qué hora siguen los demás', async () => {
        open({}, { progress: { sent: 40, total: 90, waiting: 50, reason: 'account_cap', next_at: '2026-11-23T12:00:00Z' } });
        expect(await screen.findByText('Enviando')).toBeTruthy();
        expect(screen.getByText('Van 40 de 90')).toBeTruthy();
        expect(screen.getByText(/Los que faltan siguen saliendo mañana a las 7:00/)).toBeTruthy();
    });

    it('lo que vendió de más se cuenta en personas, sin porcentajes de estadística', async () => {
        open({ status: 'sent' }, { uplift });
        const card = (await screen.findByRole('heading', { name: '¿Vendió de más?' })).closest('div.igr\\:rounded-xl');
        const text = card?.textContent ?? '';
        expect(text).toContain('De cada 100 personas, compraron unas 2,2 más con la campaña que sin ella');
        expect(text).toContain('entre 0,4 y 3,8');
        expect(text).toMatch(/1\.250\.000/);
        expect(text).not.toMatch(/IC 95|pp\b|significativ/);
    });

    it('con pocas compras no da una cifra: dice que todavía no se puede saber', async () => {
        open({ status: 'sent' }, { uplift: { ...uplift, significant: false, ci_low: -0.01, ci_high: 0.05 } });
        expect(await screen.findByText(/Todavía no se puede saber/)).toBeTruthy();
        expect(screen.queryByText(/compraron unas/)).toBeNull();
        expect(screen.queryByText(/1\.250\.000/)).toBeNull();
    });

    it('cada persona cuenta una vez: los estados con su motivo en palabras', async () => {
        open({ status: 'sent' });
        const list = (await screen.findByRole('heading', { name: 'Qué pasó con cada persona' })).closest('div.igr\\:rounded-xl') as HTMLElement;
        expect(within(list).getByText('Sin consentimiento de marketing')).toBeTruthy();
        expect(within(list).getByText('Grupo de control')).toBeTruthy();
    });

    it('la programada usa las cifras de la revisión: a cuántas les llega y cuánto cuesta', async () => {
        open({ status: 'scheduled', send_mode: 'scheduled', send_at: '2026-11-25T15:00:00Z', started_at: null, editable: true, compliance_check: { checked_at: '2026-11-23T01:00:00Z', checked: 50, estimated: false, channel_available: true, will_receive: 32, will_send: 30, deferred: [], deferred_total: 2, excluded: [], excluded_total: 12, first_send_at: null, last_send_at: null, holdout: 6, audience: 50 } }, { recipients: { total: 0, holdout: 0, by_status: {}, reasons: [] } });
        expect(await screen.findByRole('heading', { name: 'La campaña aún no empieza' })).toBeTruthy();
        expect(screen.getByText('32')).toBeTruthy();
        expect(screen.getByText(/Sale el miércoles, 25 de noviembre a las 10:00/)).toBeTruthy();
    });
});
