import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import texts from '@/locales/es-CO/insights.json';
import { toast } from '@/stores/toast';
import { CATEGORIES, type Insight, LIST_STATUSES, ONE_CLICK_KINDS } from './api';
import { InsightActionButton, InsightOutcome, actionedHint, isOneClick, outcomeText, safeExternalUrl } from './components';
import { SEVERITIES, SeverityBadge } from './severity';

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

const workspace = {
    id: 'ws_1',
    name: 'Moda Andina',
    slug: 'andina',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'manageMarketing'],
    requires_two_factor: false,
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', email: 'd@x.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false }, workspaces: [workspace], require_two_factor: false };

function wrap(children: ReactNode) {
    return (
        <QueryClientProvider client={new QueryClient()}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>{children}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

const insight = (over: Partial<Insight>): Insight => ({
    id: 'ins_1',
    detector: 'low_stock_stars',
    number: 6,
    category: 'sales',
    severity: 'warning',
    title: 'Tus estrellas se agotan',
    facts: {},
    impact: '500000.00',
    formula: null,
    assumptions: [],
    action: null,
    status: 'new',
    period_start: null,
    period_end: null,
    valid_until: null,
    created_at: null,
    updated_at: null,
    ...over,
});

type Tree = { [key: string]: string | Tree };

function has(path: string): boolean {
    let node: string | Tree = texts;
    for (const part of path.split('.')) {
        if (typeof node !== 'object' || !(part in node)) {
            return false;
        }
        node = node[part] as string | Tree;
    }
    return typeof node === 'string';
}

/** Los 30 detectores de App\Domain\Intelligence\Insights\DetectorCatalog, en orden. */
const DETECTORS = [
    'conversion_drop', 'payment_method', 'viewed_not_bought', 'cart_abandonment_products', 'search_no_results', 'low_stock_stars', 'slow_pages',
    'valuable_at_risk', 'first_purchase_stalled', 'concentration', 'channel_ltv', 'entry_product', 'city_potential', 'discount_dependency',
    'essential_flow_inactive', 'whatsapp_quality', 'email_reputation', 'fatigue', 'conversions_failing', 'data_drift',
    'leads_unanswered', 'form_low_conversion', 'lead_source_close', 'commercial_moment',
    'chats_waited', 'ai_handoff_topics', 'chat_links_unpaid', 'ad_chats_unanswered', 'calls_missed', 'ad_cost_per_visit',
];
/** Supuestos editables de config/igr-insights.php. */
const ASSUMPTIONS = ['reactivation_rate', 'payment_recovery_rate', 'cart_recovery_rate', 'second_purchase_rate', 'product_fix_share', 'cart_fix_share', 'search_capture_rate', 'city_fix_share', 'chat_link_recovery_rate'];

describe('Recomendaciones: textos', () => {
    it('tiene texto para cada severidad, estado, pestaña y detector', () => {
        const missing: string[] = [];
        const need = (key: string) => {
            if (!has(key)) missing.push(key);
        };
        SEVERITIES.forEach((s) => need(`insights.severity.${s}`));
        ['new', 'seen', 'dismissed', 'actioned', 'expired'].forEach((s) => need(`insights.status.${s}`));
        LIST_STATUSES.forEach((s) => {
            need(`insights.tabs.${s}`);
            need(`insights.empty.${s}`);
        });
        DETECTORS.forEach((d) => need(`insights.detector.${d}`));
        CATEGORIES.forEach((c) => need(`insights.category.${c}`));
        ASSUMPTIONS.forEach((a) => need(`insights.assumption.${a}`));
        [
            'flow_activated', 'flow_draft', 'flow_waiting', 'flow_off', 'already_active', 'campaign_created', 'campaign_exists', 'channel_missing', 'link',
            'strategy_activated', 'strategy_already_on', 'strategy_needs_setup', 'segment_created', 'frequency_limited', 'frequency_already',
        ].forEach((r) => need(`insights.actionResult.${r}`));
        ONE_CLICK_KINDS.forEach((k) => need(`insights.oneClick.${k}`));
        ['sold_one', 'sold_other', 'noSalesYet', 'notMeasured'].forEach((k) => need(`insights.outcome.${k}`));
        ['actionedSales_one', 'actionedSales_other', 'actionedNoSales'].forEach((k) => need(`insights.summary.${k}`));
        ['ok_one', 'ok_other', 'skipped', 'failed', 'disabled'].forEach((r) => need(`insights.settings.run.${r}`));
        ['dismissed', 'actioned', 'seen'].forEach((s) => need(`insights.toast.${s}`));
        expect(missing).toEqual([]);
    });

    it('«Hacer ahora» con 1 clic para flujos, campañas, estrategias, grupos y el límite de mensajes de hallazgos abiertos', () => {
        expect(isOneClick({ status: 'new', action: { label: 'x', kind: 'activate_flow' } })).toBe(true);
        expect(isOneClick({ status: 'seen', action: { label: 'x', kind: 'create_campaign' } })).toBe(true);
        expect(isOneClick({ status: 'new', action: { label: 'x', kind: 'activate_strategy' } })).toBe(true);
        expect(isOneClick({ status: 'snoozed', action: { label: 'x', kind: 'create_segment' } })).toBe(true);
        expect(isOneClick({ status: 'new', action: { label: 'x', kind: 'limit_frequency' } })).toBe(true);
        expect(isOneClick({ status: 'actioned', action: { label: 'x', kind: 'activate_flow' } })).toBe(false);
        expect(isOneClick({ status: 'new', action: { label: 'x', to: 'analitica' } })).toBe(false);
        expect(isOneClick({ status: 'new', action: { label: 'x', kind: 'url', url: 'https://tienda.co/wp-admin/' } })).toBe(false);
        expect(isOneClick({ status: 'new', action: null })).toBe(false);
    });

    it('una página de afuera solo con http o https', () => {
        expect(safeExternalUrl('https://tienda.co/wp-admin/post.php?post=7&action=edit')).toBe('https://tienda.co/wp-admin/post.php?post=7&action=edit');
        expect(safeExternalUrl('javascript:alert(1)')).toBeNull();
        expect(safeExternalUrl(undefined)).toBeNull();
    });

    it('la severidad nunca va solo con color: lleva texto', () => {
        void i18n.changeLanguage('es-CO');
        render(
            <div>
                <SeverityBadge severity="critical" />
                <SeverityBadge severity="opportunity" />
                <SeverityBadge severity="algo-raro" />
            </div>,
        );
        expect(screen.getByText('Urgente')).toBeTruthy();
        expect(screen.getByText('Oportunidad')).toBeTruthy();
        expect(screen.getByText('Información')).toBeTruthy();
    });
});

describe('Recomendaciones que resuelven (R11)', () => {
    it('el botón abre la página de la tienda con su texto y deja el enlace de revisar al lado', () => {
        void i18n.changeLanguage('es-CO');
        const i = insight({
            action: { label: 'Repón Camiseta en tu tienda', kind: 'url', url: 'https://tienda.co/wp-admin/post.php?post=7&action=edit', also: { label: 'Ver los productos', to: 'analitica/productos' } },
        });
        render(wrap(<InsightActionButton insight={i} />));
        const external = screen.getByRole('link', { name: /Repón Camiseta en tu tienda/ });
        expect(external.getAttribute('href')).toBe('https://tienda.co/wp-admin/post.php?post=7&action=edit');
        expect(external.getAttribute('target')).toBe('_blank');
        expect(external.getAttribute('rel')).toContain('noopener');
        expect(screen.getByRole('link', { name: 'Ver los productos' }).getAttribute('href')).toBe('/w/ws_1/analitica/productos');
    });

    it('un botón de 1 clic con lo que hace (prender la estrategia)', () => {
        void i18n.changeLanguage('es-CO');
        render(wrap(<InsightActionButton insight={insight({ action: { label: 'Prende «Avísame cuando llegue»', kind: 'activate_strategy', to: 'estrategias/back_in_stock' } })} />));
        expect(screen.getByRole('button', { name: /Prende «Avísame cuando llegue»/ })).toBeTruthy();
    });

    it('si no quedó prendida, avisa que sigue abierta en lugar de celebrarlo (0.84.0)', async () => {
        void i18n.changeLanguage('es-CO');
        const open = insight({ action: { label: 'Activa la automatización', kind: 'activate_flow', to: 'flujos' } });
        const post = vi.spyOn(api, 'post');
        const info = vi.spyOn(toast, 'info');
        const success = vi.spyOn(toast, 'success');
        render(wrap(<InsightActionButton insight={open} />));

        post.mockResolvedValueOnce({ to: 'flujos/fl_1', result: 'flow_draft', insight: open });
        fireEvent.click(screen.getByRole('button', { name: /Activa la automatización/ }));
        await waitFor(() => expect(info).toHaveBeenCalledWith(expect.stringContaining('sigue abierta')));
        expect(success).not.toHaveBeenCalled();

        post.mockResolvedValueOnce({ to: 'flujos/fl_1', result: 'flow_activated', insight: { ...open, status: 'actioned' } });
        fireEvent.click(screen.getByRole('button', { name: /Activa la automatización/ }));
        await waitFor(() => expect(success).toHaveBeenCalledWith('Listo: la automatización quedó activa'));
    });

    it('lo que da un cupón se pregunta antes: de cuánto es y se puede cambiar (0.84.0, N6)', async () => {
        void i18n.changeLanguage('es-CO');
        const discount = { name: 'Recupera carritos abandonados', percent: 10, label: 'un cupón del 10 %', expires_in_days: 2, removable: true, editable: true, to: null };
        const open = insight({ action: { label: 'Prende el recordatorio', kind: 'activate_flow', to: 'flujos', discount } });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ to: 'flujos/fl_1', result: 'flow_activated', insight: open });
        render(wrap(<InsightActionButton insight={open} />));

        fireEvent.click(screen.getByRole('button', { name: /Prende el recordatorio/ }));
        const dialog = await screen.findByRole('dialog', { name: '¿Prender «Recupera carritos abandonados»?' });
        expect(post).not.toHaveBeenCalled();
        fireEvent.change(within(dialog).getByLabelText('Porcentaje de descuento'), { target: { value: '0' } });
        expect(within(dialog).getByRole('alert').textContent).toContain('entre 1 y 100');
        expect(within(dialog).getByRole('button', { name: 'Prender' })).toHaveProperty('disabled', true);
        fireEvent.change(within(dialog).getByLabelText('Porcentaje de descuento'), { target: { value: '15' } });
        fireEvent.click(within(dialog).getByRole('button', { name: 'Prender' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/insights/ins_1/act', { discount: 15 }));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    });

    it('lo que no da un cupón se prende con un clic, sin preguntar', async () => {
        void i18n.changeLanguage('es-CO');
        const open = insight({ action: { label: 'Prende el aviso', kind: 'activate_flow', to: 'flujos', discount: null } });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ to: 'flujos/fl_1', result: 'flow_activated', insight: open });
        render(wrap(<InsightActionButton insight={open} />));
        fireEvent.click(screen.getByRole('button', { name: /Prende el aviso/ }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/insights/ins_1/act', {}));
        expect(screen.queryByRole('dialog')).toBeNull();
    });

    it('lo que vendió una atendida: ventas, aún sin ventas o no se mide', () => {
        expect(outcomeText(insight({ status: 'new', outcome: null }))).toBeNull();
        expect(outcomeText(insight({ status: 'actioned', outcome: null }))?.key).toBe('notMeasured');
        expect(outcomeText(insight({ status: 'actioned', outcome: { revenue: '0.00', orders: 0, since: '2026-12-01T15:00:00Z' } }))?.key).toBe('noSalesYet');
        expect(outcomeText(insight({ status: 'actioned', outcome: { revenue: '200000.00', orders: 2, since: '2026-12-01T15:00:00Z' } }))).toEqual({
            key: 'sold',
            revenue: 200000,
            orders: 2,
            since: '2026-12-01T15:00:00Z',
        });

        void i18n.changeLanguage('es-CO');
        render(wrap(<InsightOutcome insight={insight({ status: 'actioned', outcome: { revenue: '200000.00', orders: 2, since: '2026-12-01T15:00:00Z' } })} />));
        expect(screen.getByText(/Vendió .*200\.000 en 2 pedidos desde que la atendiste/)).toBeTruthy();
    });

    it('la pista de «Atendidas este mes» dice lo que vendieron y, si nada se mide, el dinero en juego', () => {
        void i18n.changeLanguage('es-CO');
        const t = i18n.t.bind(i18n);
        const money = (n: number) => `$${n}`;
        expect(actionedHint({ actioned_sales: { revenue: '350000.00', orders: 3, measured: 2 }, impact_actioned_month: 900000 }, money, t)).toBe('Vendieron $350000 en 3 pedidos desde que las atendiste');
        expect(actionedHint({ actioned_sales: { revenue: '0.00', orders: 0, measured: 1 }, impact_actioned_month: 900000 }, money, t)).toBe('Aún sin ventas desde que las atendiste');
        expect(actionedHint({ actioned_sales: { revenue: '0.00', orders: 0, measured: 0 }, impact_actioned_month: 900000 }, money, t)).toBe('$900000 en juego atendidos');
        expect(actionedHint({ actioned_sales: { revenue: '0.00', orders: 0, measured: 0 }, impact_actioned_month: 0 }, money, t)).toBeUndefined();
    });
});
