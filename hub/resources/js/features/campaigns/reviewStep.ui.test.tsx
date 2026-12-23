import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import type { Ability, Me, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { loadTexts } from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { ReviewStep } from './ReviewStep';
import type { CampaignDetail, CampaignOptions, ComplianceCheck, CostEstimate, SendWindow } from './types';
import { willReceive } from './wizard';

/*
 * «Revisar y aprobar» (0.84.0, M19, M20 y M23): las cifras suman, los motivos se leen en palabras y al aprobar de noche dice a
 * qué hora sale de verdad, no que «empezó el envío».
 */

const workspace = { id: 'ws_1', name: 'Sonrisa', slug: 'sonrisa', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', industry: null, legal_name: null, privacy_policy_url: null, settings: {}, status: 'active', role: 'marketing', abilities: ['viewWorkspace', 'manageMarketing'] as Ability[], requires_two_factor: false, business_type: 'services' } as Workspace;
const me: Me = { user: { id: 'usr_1', name: 'Laura Gómez', email: 'laura@sonrisa.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false }, workspaces: [workspace], require_two_factor: false };

const compliance: ComplianceCheck = {
    checked_at: '2026-11-23T01:00:00Z', checked: 162, estimated: false, channel_available: true,
    will_receive: 32, will_send: 30, deferred: [{ reason: 'active_chat', label: 'Está conversando ahora: le sale 12 horas después de su último mensaje', count: 2 }], deferred_total: 2,
    excluded: [{ reason: 'no_consent', label: 'No ha dado su consentimiento para recibir promociones por este canal', count: 114 }], excluded_total: 114,
    first_send_at: null, last_send_at: null, holdout: 16, audience: 162,
};
const cost: CostEstimate = { channel: 'whatsapp', recipients: 32, by_country: [{ country: 'CO', recipients: 32, rate_usd: 0.0125, total_usd: 0.4 }], total_usd: 0.4, currency: 'COP', total_local: 1600, fx: null, rates_effective_from: '2026-10-01', rates_stale: false, missing_rates: false, note: 'Meta cobra cada mensaje entregado directamente a tu cuenta.' };
const campaign: CampaignDetail = {
    id: 'cmp_1', name: 'Controles de enero', channel: 'whatsapp', status: 'draft', send_mode: 'now', send_at: null, started_at: null, finished_at: null, holdout_pct: 10, is_ab: false, winner_variant: null,
    recipients_estimate: 32, cost_estimate_usd: 0.4, created_at: null, updated_at: null, audience: { all_contacts: true, segments_include: [], segments_exclude: [], rules_include: [], rules_exclude: [] },
    template_id: 'tpl_1', variants: [], messages: [{ variant: 'A', id: 'tpl_1', owned: true, name: 'Controles de enero', channel: 'whatsapp', updated_at: null }], ab_config: null, cost_estimate: cost, compliance_check: compliance, editable: true, coupon: null,
};
const options: CampaignOptions = { segments: [], templates: [], active_channels: ['whatsapp'], rules: [], workspace: { timezone: 'America/Bogota', country: 'CO', currency: 'COP' }, coupons: { available: false, max_days: 90, prefix_max: 12 }, wa_rates: { effective_from: null, stale: false, source_url: '' } };
const night: SendWindow = { country: 'CO', timezone: 'America/Bogota', requested_at: '2026-11-23T01:00:00Z', sends_at: '2026-11-23T12:00:00Z', moved: true, reason: 'sunday', requested_window: null, skipped: [], holiday: null, per_contact: false, windows: {} };

function review(over: Partial<CampaignDetail> = {}, window: SendWindow = night) {
    const onEdit = vi.fn();
    const detail = { ...campaign, ...over };
    vi.spyOn(api, 'get').mockImplementation((path: string) => (path.includes('/send-window') ? Promise.resolve(window) : new Promise<never>(() => undefined)));
    vi.spyOn(api, 'post').mockImplementation((path: string) => (path.endsWith('/schedule') ? Promise.resolve({ ...detail, status: 'preparing' }) : new Promise<never>(() => undefined)));
    const router = createMemoryRouter(
        [
            { path: '/', element: <ReviewStep campaign={detail} options={options} canManage onEdit={onEdit} /> },
            { path: '/w/:ws/campanas/:id', element: <p>Ficha</p> },
        ],
        { initialEntries: ['/'] },
    );
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace, me }}>
                <TooltipProvider>
                    <RouterProvider router={router} />
                </TooltipProvider>
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
    return { onEdit };
}

/** El valor de una cifra de la franja por su nombre. */
const figure = (name: string) => screen.getByText(name, { selector: 'dt span' }).closest('dt')?.nextElementSibling?.textContent;

beforeAll(async () => {
    await loadTexts(['campaigns', 'templates']);
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    useToasts.setState({ toasts: [] });
});

describe('«Revisar y aprobar»', () => {
    it('muestra cuántas la reciben, cuántas salen más tarde, las que quedan fuera y el control, con los motivos en palabras', async () => {
        review();
        expect(await screen.findByText('De las 162 personas que elegiste.')).toBeTruthy();
        expect(figure('La recibirán')).toBe('32');
        expect(screen.getByText('A 2 les sale más tarde')).toBeTruthy();
        expect(figure('Quedan fuera')).toBe('114');
        expect(figure('Grupo de control')).toBe('16');
        expect(screen.getByText(/Está conversando ahora/)).toBeTruthy();
        expect(screen.queryByText(/active_chat/)).toBeNull();
    });

    it('si sale otro día, el botón y el aviso lo dicen', async () => {
        review();
        fireEvent.click(await screen.findByRole('button', { name: 'Aprobar y programar' }));
        await waitFor(() => expect(useToasts.getState().toasts[0]?.title).toBe('Campaña aprobada: sale el lunes, 23 de noviembre a las 7:00\u00a0a.\u00a0m.'));
    });

    it('si sale enseguida, dice que ya empieza', async () => {
        review({}, { ...night, requested_at: '2026-11-23T15:00:00Z', sends_at: '2026-11-23T15:00:00Z', moved: false, reason: null });
        await screen.findByText('Si la apruebas ahora, sale enseguida');
        fireEvent.click(screen.getByRole('button', { name: 'Aprobar y enviar' }));
        await waitFor(() => expect(useToasts.getState().toasts[0]?.title).toBe('Campaña aprobada: empieza a salir en unos segundos'));
    });

    it('si nadie la puede recibir, lo dice y lleva a cambiar a quién', async () => {
        const { onEdit } = review({ compliance_check: { ...compliance, will_receive: 0, will_send: 0, deferred: [], deferred_total: 0, excluded_total: 162, holdout: 0 } });
        expect(await screen.findByText('Hoy nadie de los que elegiste la puede recibir')).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: 'Elegir a otras personas' }));
        expect(onEdit).toHaveBeenCalledWith('audience');
        expect(screen.getByRole<HTMLButtonElement>('button', { name: /^Aprobar/ }).disabled).toBe(true);
    });
});

describe('willReceive', () => {
    it('una revisión guardada antes suma lo aplazado y quita el grupo de control', () => {
        const old = { ...compliance, will_send: 33 } as Partial<ComplianceCheck>;
        delete old.will_receive;
        expect(willReceive(old as ComplianceCheck)).toBe(19);
        expect(willReceive(compliance)).toBe(32);
    });
});
