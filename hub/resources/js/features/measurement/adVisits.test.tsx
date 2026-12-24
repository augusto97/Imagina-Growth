import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { adVisitsEmpty, broughtByAds, costWhy, fixPath, hasAdVisits, listedAds, toMark } from './adVisits';
import type { AdVisitsCampaign, AdVisitsReport, AdVisitsResponse, AdVisitsRow, VisitCounts } from './adVisitsApi';
import { AdResultsTab } from './AdVisitsTab';
import { visibleMeasurementTabs } from './logic';

/* «Del anuncio a la venta» en un negocio con agenda (0.94.0): cuántas personas llegaron por cada anuncio y cuánto costó cada una. */

const counts = (over: Partial<VisitCounts> = {}): VisitCounts => ({ visits: 0, arrived: 0, missed: 0, upcoming: 0, unmarked: 0, unmarked_old: 0, cancelled: 0, people: 0, ...over });
const row = (over: Partial<AdVisitsRow> = {}): AdVisitsRow => ({
    platform: 'meta', id: 'C', name: 'Campaña', spend: '0.00', chats: 0, sales: { revenue: '0.00', orders: 0 }, return: null, cost_per_visit: null, cost_per_arrival: null, why: null, ...counts(), ...over,
});
const campaign = (over: Partial<AdVisitsCampaign> = {}): AdVisitsCampaign => ({ ...row(over), ads: over.ads ?? [] });

const gratis = campaign({
    id: 'C1', name: 'Valoración gratis', spend: '252000.00', chats: 34, sales: { revenue: '1200000.00', orders: 3 }, return: 4.8, cost_per_visit: '12000.00', cost_per_arrival: '18000.00',
    ...counts({ visits: 21, arrived: 14, upcoming: 3, missed: 2, unmarked: 2, people: 21 }),
    ads: [row({ id: 'A1', name: 'Video de la doctora', spend: '150000.00', cost_per_visit: '10000.00', cost_per_arrival: '15000.00', ...counts({ visits: 15, arrived: 10 }) }), row({ id: 'A2', name: 'Carrusel', spend: '102000.00', cost_per_visit: '17000.00', cost_per_arrival: '25500.00', ...counts({ visits: 6, arrived: 4 }) })],
});
const report: AdVisitsReport = {
    enabled: true, currency: 'COP', from: '2026-11-25', to: '2026-12-24', window_days: 5, min: 3, platforms: ['meta', 'google', 'tiktok'], missing_rate: false, notes: [], fx: null,
    all: counts({ visits: 40, arrived: 27, upcoming: 5, missed: 3, unmarked: 5, unmarked_old: 1 }),
    totals: { ...counts({ visits: 32, arrived: 20, upcoming: 3, missed: 2, unmarked: 4 }), spend: '862000.00', chats: 40, sales: { revenue: '1200000.00', orders: 3 }, return: 1.4, cost_per_visit: '26900.00', cost_per_arrival: '43100.00', why: null, left_out: ['tiktok'] },
    campaigns: [
        gratis,
        campaign({ id: 'C2', name: 'Promo enero', spend: '610000.00', chats: 6, cost_per_visit: '61000.00', cost_per_arrival: '61000.00', ...counts({ visits: 10, arrived: 10 }), ads: [row({ id: 'A3', name: 'Foto del consultorio', ...counts({ visits: 10, arrived: 10 }) })] }),
        campaign({ id: 'C3', name: 'Búsqueda', platform: 'google', chats: null, sales: null, why: 'account', ...counts({ visits: 1, arrived: 1 }) }),
        campaign({ id: 'C4', name: 'Nueva', platform: 'google', chats: null, sales: null, spend: '9000.00', ...counts({ visits: 2, arrived: 1 }) }),
    ],
    campaigns_total: 4, rest: null,
    unidentified: [
        { reason: 'campaign', platform: 'tiktok', chats: null, sales: null, ...counts({ visits: 3, arrived: 1 }) },
        { reason: 'none', platform: null, chats: null, sales: null, ...counts({ visits: 8, arrived: 7 }) },
    ],
    fixes: [{ key: 'account', platform: 'google' }, { key: 'web', platform: null }, { key: 'tags', platform: 'tiktok' }],
    conclusion: { text: '«Valoración gratis» trae cada persona que llega por $18.000; «Promo enero», por $61.000.' },
};

function show(data: AdVisitsResponse, { abilities = ['viewDashboards', 'manageWorkspace', 'useLeads'], chats }: { abilities?: string[]; chats?: unknown } = {}) {
    vi.spyOn(api, 'get').mockImplementation((url: string) => Promise.resolve(url.includes('ad-visits') ? data : chats) as never);
    const workspace = { id: 'ws_1', name: 'Clínica Sonrisa', locale: 'es-CO', currency: 'COP', timezone: 'America/Bogota', abilities } as unknown as Workspace;
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace, me: { user: {} } as unknown as Me }}>
                <TooltipProvider>
                    <MemoryRouter>
                        <AdResultsTab />
                    </MemoryRouter>
                </TooltipProvider>
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
}

const phone = () => vi.stubGlobal('matchMedia', (query: string) => ({ matches: query.includes('max-width: 767px'), media: query, addEventListener: () => undefined, removeEventListener: () => undefined }));
const cells = (name: string) => within(screen.getByText(name).closest('tr') as HTMLElement).getAllByRole('cell').map((c) => c.textContent.replaceAll('\u00a0', ' '));

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

describe('qué mostrar', () => {
    it('la pestaña sale con citas aunque no haya chats ni gasto; un negocio sin agenda sigue igual', () => {
        expect(visibleMeasurementTabs([], 0, hasAdVisits(report))).toContain('ventas');
        expect(visibleMeasurementTabs([], 0, hasAdVisits({ enabled: false }))).not.toContain('ventas');
        expect(broughtByAds({ ...report, totals: { ...report.totals, ...counts(), chats: 0 } })).toBe(false);
    });

    it('dice por qué no hay costo, y con pocas citas lo dice distinto a cuando falta el gasto', () => {
        expect(costWhy(row({ why: 'partial', visits: 9 }))).toBe('partial');
        expect(costWhy(row({ visits: 2 }))).toBe('few');
        expect(costWhy(row({ visits: 5, cost_per_visit: '1000.00' }))).toBeNull();
        expect(costWhy(row())).toBeNull();
    });

    it('un solo anuncio no repite la fila de su campaña, y cada arreglo lleva a su pantalla', () => {
        expect(listedAds(gratis)).toHaveLength(2);
        expect(listedAds(campaign({ ads: [row()] }))).toHaveLength(0);
        expect(listedAds(campaign({ ads: [row({ id: null }), row({ id: 'A1' })] })).map((ad) => ad.id)).toEqual(['A1', null]);
        expect(fixPath('ws_1', { key: 'account', platform: 'google' })).toBe('/w/ws_1/conexiones?tarjeta=google');
        expect(fixPath('ws_1', { key: 'tags', platform: 'meta' })).toBeNull();
        expect(toMark({ unmarked: 5, unmarked_old: 1 })).toEqual({ now: 4, late: 1 });
        expect(adVisitsEmpty({ all: counts(), campaigns: [], unidentified: [] })).toBe(true);
    });
});

describe('en pantalla', () => {
    it('la conclusión arriba, las cifras y cada campaña con lo que costó cada persona que llegó', async () => {
        show(report);
        expect(await screen.findByText(report.conclusion?.text ?? '')).toBeInTheDocument();
        const figures = screen.getByLabelText('Lo que trajeron tus anuncios');
        expect(within(figures).getByText('de 40 que se agendaron')).toBeInTheDocument();
        expect(within(figures).getByText('Sin contar TikTok')).toBeInTheDocument();
        expect(cells('Valoración gratis')).toEqual(['Valoración gratisMeta', '$252.000', '34', '21', '143 por venir · 2 sin marcar', '$12.000', '$18.000', '$1.200.0004,8 veces']);
        expect(screen.getByText('Video de la doctora')).toBeInTheDocument();
        expect(screen.getByText('Meta · Anuncio: Foto del consultorio')).toBeInTheDocument();
        // Lo que falta se dice en palabras, y con pocas citas no se inventa cuánto costó cada una.
        expect(cells('Búsqueda')).toEqual(['BúsquedaGoogle Ads', '—', '—', '1', '1', 'Falta conectar la cuenta de anuncios', '—']);
        expect(cells('Nueva')).toEqual(['NuevaGoogle Ads', '$9.000', '—', '2', '1', 'Con 3 o más te decimos el costo', '—']);
        // Las que no se sabe de dónde vinieron van en su fila: la suma es el total.
        expect(cells('Sin un anuncio conocido').slice(3, 5)).toEqual(['8', '7']);
        const visits = report.campaigns.reduce((n, c) => n + c.visits, 0) + report.unidentified.reduce((n, u) => n + u.visits, 0);
        expect(visits).toBe(21 + 10 + 1 + 2 + 3 + 8);
    });

    it('las citas sin marcar llevan a la lista; lo que falta para saber más, a dónde se arregla', async () => {
        show(report);
        expect(await screen.findByText('4 citas sin marcar')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Marcarlas' })).toHaveAttribute('href', '/w/ws_1/agenda?sin-marcar=1');
        expect(screen.getByText(/1 cita de hace más de 60 días quedó sin marcar/)).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Conectar Google Ads' })).toHaveAttribute('href', '/w/ws_1/conexiones?tarjeta=google');
        expect(screen.getByRole('link', { name: 'Conectar mi web' })).toHaveAttribute('href', '/w/ws_1/conexiones?tarjeta=web');
        expect(screen.getByLabelText('Etiqueta para TikTok')).toHaveValue('utm_source=tiktok&utm_medium=cpc&utm_campaign=__CAMPAIGN_ID__');
    });

    it('quien solo mira no ve botones que no puede usar', async () => {
        show(report, { abilities: ['viewDashboards'] });
        expect(await screen.findByText('4 citas sin marcar')).toBeInTheDocument();
        expect(screen.queryByRole('link', { name: 'Marcarlas' })).toBeNull();
        expect(screen.queryByRole('link', { name: 'Conectar Google Ads' })).toBeNull();
    });

    it('en el celular, cada campaña en su bloque con lo que importa primero y sus anuncios plegados', async () => {
        phone();
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        show(report);
        const item = (await screen.findByText('Valoración gratis')).closest('li') as HTMLElement;
        expect(screen.queryByRole('table')).toBeNull();
        expect(within(item).getByText('Llegaron 14 personas')).toBeInTheDocument();
        expect(within(item).getByText(/18\.000 cada una/)).toBeInTheDocument();
        await user.click(within(item).getByText('Ver sus 2 anuncios'));
        expect(within(item).getByText('Video de la doctora')).toBeInTheDocument();
    });

    it('sin agenda, la pantalla de siempre', async () => {
        show(
            { enabled: false },
            { chats: { currency: 'COP', from: '', to: '', window_days: 5, has_spend: false, missing_rate: false, notes: [], fx: null, totals: { spend: '0.00', chats: 0, sales: { revenue: '0', orders: 0 }, return: null }, campaigns: [], unidentified: { chats: 0, sales: { revenue: '0', orders: 0 } } } },
        );
        expect(await screen.findByText('Mira cuánto venden los chats de tus anuncios')).toBeInTheDocument();
        expect(screen.queryByText('Llegaron')).toBeNull();
    });

    it('con agenda y sin una sola cita, dice para qué sirve y qué conectar', async () => {
        show({ ...report, all: counts(), totals: { ...report.totals, ...counts(), chats: 0, left_out: [] }, campaigns: [], unidentified: [], conclusion: null });
        expect(await screen.findByText('Mira cuánto te cuesta cada persona que llega')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Conectar mi web' })).toBeInTheDocument();
    });
});
