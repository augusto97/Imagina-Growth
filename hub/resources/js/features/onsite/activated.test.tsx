import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, Route, Routes } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { ApiError, api } from '@/lib/api';
import { useToasts } from '@/stores/toast';
import { afterActivate } from './activated';
import { OnsitePage } from './OnsitePage';
import type { OnsiteOptions, WidgetCaptureRow, WidgetDetail } from './types';
import { WidgetEditorPage } from './WidgetEditorPage';

/*
 * Al activar un widget (0.84.0): decir si de verdad ya se ve (S23), anunciar el error y llevar el foco ahí (S33), los
 * botones de las plantillas con el nombre de cada una (S33) y el estado del cupón de quien dejó sus datos (S1).
 */

const workspace = {
    id: 'ws_1', name: 'Pinturas', slug: 'p', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active', role: 'owner',
    abilities: ['viewWorkspace', 'viewDashboards', 'viewAllContacts', 'manageMarketing'], requires_two_factor: false, business_type: 'store',
} as unknown as Workspace;
const me = { user: { id: 'usr_1' }, workspaces: [workspace] } as unknown as Me;
const old = { id: 'site_2', name: 'Tienda vieja', plugin_version: '0.1.17' };

const options = (patch: Partial<OnsiteOptions> = {}): OnsiteOptions =>
    ({
        kinds: ['popup', 'store_bar', 'web_chat'], page_types: [], devices: [], triggers: ['immediate', 'click'], segments: [], consent_texts: [], email_templates: [], categories: [], brands: [],
        templates: [
            { key: 'whatsapp_coupon', kind: 'popup', objective: 'capture', audience: 'store', gives_coupon: true },
            { key: 'sticky_buy', kind: 'sticky_buy', objective: 'sell', audience: 'store', gives_coupon: false },
        ],
        sites: [
            { id: 'site_1', name: 'Tienda nueva', url: 'https://tienda.co', status: 'connected' },
            { id: 'site_2', name: 'Tienda vieja', url: 'https://vieja.co', status: 'connected' },
        ],
        workspace: { currency: 'COP', country: 'CO', timezone: 'America/Bogota' },
        web_chat: { min_plugin: '0.1.6', outdated_sites: [] },
        conversion_widgets: { plugin: '0.1.18', old_sites: [] },
        ...patch,
    }) as unknown as OnsiteOptions;

const widget = (patch: Partial<WidgetDetail> = {}): WidgetDetail =>
    ({
        id: 'wg_1', name: 'Barra', kind: 'store_bar', status: 'draft', live: false, priority: 0, site_id: null, variants_count: 1, gives_coupon: false, starts_at: null, ends_at: null, updated_at: null, created_at: null,
        targeting: { trigger: { type: 'immediate', value: null }, pages: { include: [], exclude: [] }, page_types: [], devices: [], new_visitors: null, utm: {}, referral: false, countries: [], segments: [], cart_value_min: null, hide_for_subscribers: false, frequency: { max_views: 0, cooldown_days: 0 }, cities: [] },
        variants: [{ key: 'a', weight: 100, design: { position: 'top', theme: { background: '#111827', text: '#FFFFFF', accent: '#FACC15', accent_text: '#111827' } }, content: { mode: 'free_shipping', text: 'Te faltan {faltan}', done_text: 'Listo', amount: '100000', cutoff: '14:00', ship_days: [1], cta: '', url: '' } }],
        consent_config: { channels: [], double_opt_in: false, template_id: null }, coupon_config: { enabled: false, kind: 'percent', amount: '0', expires_in_days: 0, prefix: '', minimum_amount: null },
        quiz: null, ab: { auto_winner: false, winner: null }, ...patch,
    }) as unknown as WidgetDetail;

let captures: Partial<WidgetCaptureRow>[] = [];
let current = widget();
let opts = options();

function show(path = '/w/ws_1/en-el-sitio/wg_1') {
    vi.spyOn(api, 'get').mockImplementation(((url: string) => {
        if (url.includes('/options')) return Promise.resolve(opts);
        if (url.includes('/captures')) return Promise.resolve({ next_cursor: null, data: captures });
        if (url.includes('/stats')) return Promise.resolve({ range: { from: '', to: '' }, totals: { views: 9, submissions: 3, new_contacts: 1, orders: 0, revenue: '0', submit_rate: 0.3 }, variants: [], daily: [], ab: null, currency: 'COP', winner: null });
        if (/widgets\/wg_1$/.test(url)) return Promise.resolve(current);
        if (url.includes('/onsite/widgets')) return Promise.resolve({ data: [] });
        return Promise.resolve({ data: [] });
    }));
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    return render(
        <QueryClientProvider client={client}>
            <TooltipProvider>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <MemoryRouter initialEntries={[path]}>
                        <Routes>
                            <Route path="/w/:ws/en-el-sitio" element={<OnsitePage />} />
                            <Route path="/w/:ws/en-el-sitio/:widgetId" element={<WidgetEditorPage />} />
                        </Routes>
                    </MemoryRouter>
                </WorkspaceContext.Provider>
            </TooltipProvider>
        </QueryClientProvider>,
    );
}

beforeEach(() => {
    captures = [];
    current = widget();
    opts = options();
    useToasts.setState({ toasts: [] });
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('qué se dice al activar', () => {
    const live = { live: true, status: 'active' as const };

    it('ya se ve, no se ve todavía por el plugin, solo en algunos sitios, sin sitio conectado o más adelante', () => {
        expect(afterActivate(widget(live), options())).toEqual({ say: 'live' });
        const conversion = { conversion_widgets: { plugin: '0.1.18', old_sites: [old] } };
        expect(afterActivate(widget(live), options(conversion))).toEqual({ say: 'some', plugin: '0.1.18', sites: ['Tienda vieja'] });
        expect(afterActivate(widget({ ...live, site_id: 'site_2' }), options(conversion))).toEqual({ say: 'old', plugin: '0.1.18', sites: ['Tienda vieja'] });
        expect(afterActivate(widget({ ...live, site_id: 'site_1' }), options(conversion))).toEqual({ say: 'live' });
        const chat = { web_chat: { min_plugin: '0.1.6', outdated_sites: [{ ...old, plugin_version: null }] } } as Partial<OnsiteOptions>;
        expect(afterActivate(widget({ ...live, kind: 'web_chat', site_id: 'site_2' }), options(chat))).toEqual({ say: 'old', plugin: '0.1.6', sites: ['Tienda vieja'] });
        expect(afterActivate(widget({ ...live, kind: 'popup' }), options({ ...conversion, ...chat }))).toEqual({ say: 'live' });
        expect(afterActivate(widget(live), options({ sites: [{ id: 'site_1', name: 'Vieja', url: null, status: 'disconnected' }] }))).toEqual({ say: 'no_site' });
        expect(afterActivate(widget({ ...live, live: false }), options())).toEqual({ say: 'later' });
        expect(afterActivate(widget(live), undefined)).toEqual({ say: 'live' });
    });

    it('con un plugin viejo no dice que ya se muestra', async () => {
        opts = options({ sites: [{ id: 'site_2', name: 'Tienda vieja', url: null, status: 'connected' }], conversion_widgets: { plugin: '0.1.18', old_sites: [old] } });
        vi.spyOn(api, 'post').mockResolvedValue(widget({ status: 'active', live: true }));
        show();
        await userEvent.click(await screen.findByRole('button', { name: 'Activar' }));
        await waitFor(() => expect(useToasts.getState().toasts).toHaveLength(1));
        const [shown] = useToasts.getState().toasts;
        expect(shown?.title).toBe('Activo, pero todavía no se ve');
        expect(shown?.description).toBe('Actualiza el plugin de Tienda vieja a la versión 0.1.18 para que aparezca.');
        expect(shown?.tone).toBe('default');
    });

    it('si no se puede activar, el error se anuncia y recibe el foco', async () => {
        vi.spyOn(api, 'post').mockRejectedValue(new ApiError(422, 'validation', 'Escribe el monto del envío gratis.', { content: 'Escribe el monto del envío gratis.' }));
        show();
        await userEvent.click(await screen.findByRole('button', { name: 'Activar' }));
        const alert = await screen.findByRole('alert');
        expect(alert.textContent).toContain('Escribe el monto del envío gratis.');
        await waitFor(() => expect(alert.contains(document.activeElement) || document.activeElement?.contains(alert)).toBe(true));
        expect(document.activeElement).not.toBe(document.body);
    });
});

it('cada plantilla tiene su botón con nombre propio', async () => {
    show('/w/ws_1/en-el-sitio');
    const buttons = await screen.findAllByRole('button', { name: /^Usar la plantilla «/ });
    const names = buttons.map((b) => b.getAttribute('aria-label'));
    expect(names).toHaveLength(2);
    expect(new Set(names).size).toBe(2);
});

it('de quien dejó sus datos se ve si el cupón está en camino o la tienda no lo pudo crear', async () => {
    current = widget({ kind: 'popup', status: 'active', live: true, variants: [{ key: 'a', weight: 100, design: { position: 'center', theme: { background: '#FFFFFF', text: '#111827', accent: '#4F46E5', accent_text: '#FFFFFF' } }, content: { title: 'Hola', body: '', fields: [], cta: 'Ok', success: '', footer: '' } }] } as unknown as Partial<WidgetDetail>);
    const row = { contact: { id: 'ct_1', name: 'Ana', email: null }, variant: 'a', was_known: false, coupon: null, prize: null, answers: null, captured_at: '2026-12-20T15:00:00Z' };
    captures = [{ ...row, coupon: 'BIENV-1', coupon_state: null }, { ...row, coupon_state: 'pending' }, { ...row, coupon_state: 'failed' }];
    show();
    const table = await screen.findByRole('table');
    expect(within(table).getByText('En camino')).toBeTruthy();
    expect(within(table).getByText('BIENV-1')).toBeTruthy();
    expect(within(table).getByText('La tienda no lo creó')).toBeTruthy();
});
