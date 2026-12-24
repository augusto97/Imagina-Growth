import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter, Route, Routes } from 'react-router';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { AgendaPage } from '@/features/agenda/AgendaPage';
import { AnalyticsPage } from '@/features/analytics/AnalyticsPage';
import { LandingResults } from '@/features/capture/LandingResults';
import { LeadAdsPage } from '@/features/capture/LeadAdsPage';
import type { LandingPageDetail } from '@/features/capture/types';
import { ChargesPage } from '@/features/charges/ChargesPage';
import { ContactsPage } from '@/features/contacts/ContactsPage';
import { LeadsPage } from '@/features/leads/LeadsPage';
import { SiteFormsCard } from '@/features/leads/SiteFormsCard';
import { StatsPanel } from '@/features/onsite/StatsPanel';
import type { WidgetDetail } from '@/features/onsite/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n, { loadAllTexts } from '@/lib/i18n';

/*
 * «Guardar en una hoja» donde la persona lo necesita (0.90.0): junto a lo que ya descarga cada lista, con lo suyo elegido, solo a quien
 * administra el negocio y solo si la plataforma puede conectar cuentas de Google.
 */

vi.mock('./SaveToSheetDialog', () => ({ SaveToSheetDialog: ({ open, target }: { open: boolean; target: unknown }) => (open ? <output data-testid="target">{JSON.stringify(target)}</output> : null) }));

const t = i18n.t.bind(i18n);
const OWNER = ['manageWorkspace', 'viewWorkspace', 'viewDashboards', 'useInbox', 'useLeads', 'editContacts', 'viewAllContacts', 'viewAssignedContacts', 'exportContacts', 'manageServices', 'manageOnsite'];
const none = { count: 0, amounts: [] };
const contact = { id: 'ct_1', name: 'Marta Ruiz', email: null, phone: null };

/** Lo justo para que cada pantalla pinte su lista; lo demás se queda cargando. */
const ANSWERS: [string, unknown][] = [
    ['/payments/links', { data: [], next_page: null, any: true, totals: { pending: none, review: none, refund_due: none, paid: none, expired: none, refunded: none, cancelled: none, all: { count: 3, amounts: [] } } }],
    ['/leads/settings', { pipelines: [{ id: 'lpl_a', name: 'Ventas', is_default: true, stages: [] }, { id: 'lpl_b', name: 'Obras', is_default: false, stages: [] }] }],
    ['/bookings/appointments', { data: [] }],
    ['/bookings', { services: [{ id: 'bs_1', name: 'Consulta', active: true, staff_ids: [], price: null, payment_mode: 'none', location: 'onsite', duration_min: 30, questions: [] }], staff: [], availability: [], timezone: 'America/Bogota', calendars: { google: false, microsoft: false }, settings: {}, can_manage: true }],
    ['/onsite/widgets/wg_1/stats', { range: { from: '2026-11-11', to: '2026-12-10' }, totals: { variant: null, name: null, views: 0, visitors: 0, submissions: 0, new_contacts: 0, known_contacts: 0, orders: 0, buyers: 0, revenue: '0.00', submit_rate: null, conversion_rate: null, whatsapp: 0 }, variants: [], daily: [], ab: null, currency: 'COP', winner: null }],
    ['/onsite/widgets/wg_1/captures', { data: [{ contact, variant: 'a', was_known: false, coupon: null, prize: null, answers: null, captured_at: '2026-12-10T15:00:00Z' }], next_cursor: null }],
    ['/capture/pages/lp_1/submissions', { data: [] }],
    ['/capture/lead-ads/leads', { data: [{ id: 'l1', platform: 'google', status: 'processed', is_test: false, error: null, form_id: 'f1', form_name: 'Valoración gratis', campaign: { id: null, name: null }, adset: { id: null, name: null }, ad: { id: null, name: null }, consents: [], lead_id: null, contact, received_at: '2026-12-20T15:00:00Z', processed_at: null }] }],
    ['/capture/lead-ads', { meta: { status: 'not_configured', message: '', connection: null, missing_permissions: [], pages: [] }, google: { status: 'not_configured', message: '', webhook_url: null, key_hint: null, source: null }, linkedin: { status: 'not_configured', message: '', connection: null, ad_accounts: [], ad_account: null, accounts: [] } }],
    ['/capture/site-forms', { data: [{ id: 'sf_1', name: 'Cotización', site: 'tienda.co', questions: [{ key: 'metros', label: '¿Cuántos metros?' }], skip: [], last_at: null }] }],
];

function show(node: ReactNode, { path = '/w/ws_1', abilities = OWNER, sheets = true, phone = false } = {}) {
    vi.stubGlobal('matchMedia', (query: string) => ({ matches: phone && query.includes('767'), media: query, addEventListener: () => undefined, removeEventListener: () => undefined }));
    vi.spyOn(api, 'get').mockImplementation((url: string) => {
        const found = ANSWERS.find(([part]) => url.split('?')[0]?.endsWith(part));
        return found ? Promise.resolve(found[1]) : new Promise(() => undefined);
    });
    const workspace = { id: 'ws_1', name: 'Clínica Sol', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active', role: 'owner', abilities, modules: null, business_type: 'both', capabilities: { store: true }, connections: { site: 'connected', channels: ['whatsapp'], payments: true, charges: true, sheets } } as unknown as Workspace;
    return render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter initialEntries={[path]}>
                <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'usr_1', name: 'Ana', is_platform_admin: false }, workspaces: [workspace] } as never }}>
                    <TooltipProvider>{node}</TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}
const target = async () => JSON.parse((await screen.findByTestId('target')).textContent) as unknown;
const press = async (name: string) => userEvent.click(await screen.findByRole('button', { name }));
const pick = async () => userEvent.click(await screen.findByRole('menuitem', { name: t('sheets.save.open') }));
const widget = (status = 'active') => <StatsPanel widget={{ id: 'wg_1', kind: 'popup', status, variants: [] } as unknown as WidgetDetail} />;
const landing = (status: LandingPageDetail['status']) => <LandingResults page={{ id: 'lp_1', status } as unknown as LandingPageDetail} />;

beforeAll(() => loadAllTexts());
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('«Guardar en una hoja» en cada lista', () => {
    it('Leads: en «Más», con el embudo que se está viendo', async () => {
        show(<LeadsPage />, { path: '/w/ws_1/leads?pipeline=lpl_b' });
        await press(t('leads.more'));
        await pick();
        expect(await target()).toEqual({ subject: 'leads', pipeline_id: 'lpl_b' });
        cleanup();
        // Sin filtro se ve el principal, y es ese el que se guarda.
        show(<LeadsPage />, { path: '/w/ws_1/leads' });
        await press(t('leads.more'));
        await pick();
        expect(await target()).toEqual({ subject: 'leads', pipeline_id: 'lpl_a' });
    });

    it('Clientes: en «Más»', async () => {
        show(<ContactsPage />, { path: '/w/ws_1/contactos' });
        await press(t('contacts.list.more'));
        await pick();
        expect(await target()).toEqual({ subject: 'contacts' });
    });

    it('Cobros: junto a «Descargar», y en el celular dentro del mismo menú', async () => {
        show(<ChargesPage />);
        await press(t('sheets.save.open'));
        expect(await target()).toEqual({ subject: 'charges' });
        cleanup();
        show(<ChargesPage />, { phone: true });
        await press(t('chargeList.actions'));
        await pick();
        expect(await target()).toEqual({ subject: 'charges' });
        expect(screen.queryByRole('button', { name: t('sheets.save.more') })).toBeNull();
    });

    it('Agenda: las citas, mientras se ve el calendario', async () => {
        show(<AgendaPage />, { path: '/w/ws_1/agenda' });
        await press(t('sheets.save.open'));
        expect(await target()).toEqual({ subject: 'appointments' });
        cleanup();
        show(<AgendaPage />, { path: '/w/ws_1/agenda?pestana=servicios' });
        await screen.findByRole('tab', { name: t('agenda.tabs.servicios'), selected: true });
        expect(screen.queryByRole('button', { name: t('sheets.save.open') })).toBeNull();
    });

    it('Resultados: cada venta, solo en Ventas', async () => {
        const page = (
            <Routes>
                <Route path="/w/:workspaceId/resultados/:dashboard?" element={<AnalyticsPage />} />
            </Routes>
        );
        show(page, { path: '/w/ws_1/resultados' });
        await press(t('sheets.save.open'));
        expect(await target()).toEqual({ subject: 'sales' });
        cleanup();
        show(page, { path: '/w/ws_1/resultados/cupones' });
        expect(await screen.findByRole('heading', { name: t('analytics.dashboards.coupons') })).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: t('sheets.save.open') })).toBeNull();
    });

    it('Formularios: el que se está mirando, sea del sitio, una página de captura, una ventana o de los anuncios', async () => {
        show(<SiteFormsCard />);
        await press(t('sheets.save.open'));
        expect(await target()).toEqual({ subject: 'form', form: 'site', form_id: 'sf_1' });
        cleanup();
        show(landing('published'));
        await press(t('sheets.save.open'));
        expect(await target()).toEqual({ subject: 'form', form: 'landing', form_id: 'lp_1' });
        cleanup();
        show(widget());
        await press(t('sheets.save.open'));
        expect(await target()).toEqual({ subject: 'form', form: 'widget', form_id: 'wg_1' });
        cleanup();
        // Los de los anuncios van juntos en una lista: el asistente pregunta cuál si hay más de uno.
        show(<LeadAdsPage />);
        await press(t('sheets.save.open'));
        expect(await target()).toEqual({ subject: 'form', form: 'ad' });
    });

    it('un formulario en borrador todavía no tiene nada que guardar', async () => {
        show(widget('draft'));
        expect((await screen.findAllByText('Marta Ruiz'))[0]).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: t('sheets.save.open') })).toBeNull();
        cleanup();
        show(landing('draft'));
        expect(await screen.findByText(t('capture.submissions.emptyTitle'))).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: t('sheets.save.open') })).toBeNull();
    });

    it('en el celular, el botón suelto se recoge en «Más»', async () => {
        show(<AgendaPage />, { path: '/w/ws_1/agenda', phone: true });
        await press(t('sheets.save.more'));
        await pick();
        expect(await target()).toEqual({ subject: 'appointments' });
        // Donde sobra espacio va completo: tres puntos solos no dicen nada.
        cleanup();
        show(<SiteFormsCard />, { phone: true });
        expect(await screen.findByRole('button', { name: t('sheets.save.open') })).toBeInTheDocument();
    });

    it('a quien no administra el negocio, o si la plataforma no tiene Google, no se le ofrece en ninguna', async () => {
        const without = OWNER.filter((a) => a !== 'manageWorkspace');
        for (const options of [{ abilities: without }, { sheets: false }]) {
            show(<ChargesPage />, options);
            expect(await screen.findByRole('heading', { name: t('chargeList.title') })).toBeInTheDocument();
            await waitFor(() => expect(screen.getByRole('button', { name: t('payments.charge.new') })).toBeInTheDocument());
            expect(screen.queryByRole('button', { name: t('sheets.save.open') })).toBeNull();
            cleanup();
            show(<LeadsPage />, { path: '/w/ws_1/leads', ...options });
            await press(t('leads.more'));
            expect(await screen.findByRole('menuitem', { name: t('leads.bulk.export') })).toBeInTheDocument();
            expect(screen.queryByRole('menuitem', { name: t('sheets.save.open') })).toBeNull();
            cleanup();
            show(<SiteFormsCard />, options);
            expect(await screen.findByText('Cotización')).toBeInTheDocument();
            expect(screen.queryByRole('button', { name: t('sheets.save.open') })).toBeNull();
            cleanup();
        }
    });
});
