import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Ability, Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import '@/lib/i18n';
import { NewTemplateRoute } from '@/features/templates/NewTemplateRoute';
import { TemplateEditorPage } from '@/features/templates/TemplateEditorPage';
import { CampaignDetailPage, SendingProgress } from './CampaignDetailPage';
import { CampaignWizardPage } from './CampaignWizardPage';
import { channelParam } from './NewCampaignPage';
import { reportTemplate, stepConversion } from './report';
import { workspaceRoutes } from './routes';

const workspace: Workspace = {
    id: 'ws_1',
    name: 'Pinturas del Eje',
    slug: 'pinturas-del-eje',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    industry: null,
    legal_name: null,
    privacy_policy_url: null,
    settings: {},
    status: 'active',
    role: 'marketing',
    abilities: ['viewWorkspace', 'manageMarketing'] as Ability[],
    requires_two_factor: false,
};
const me: Me = {
    user: { id: 'usr_1', name: 'Laura Gómez', email: 'laura@pinturas.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

/** Toda la API responde 404: un ID que no existe o que es de otro espacio de trabajo. */
function mount(path: string, route: string, element: ReactNode) {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response(JSON.stringify({ error: 'not_found', message: 'No existe.' }), { status: 404, headers: { 'Content-Type': 'application/json' } })));
    const router = createMemoryRouter([{ path: route, element }], { initialEntries: [path] });
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace, me }}>
                <RouterProvider router={router} />
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
}

describe('direcciones de campañas', () => {
    it('«campanas/nueva» va antes que el reporte de una campaña: ya no cae en «Algo salió mal»', () => {
        const paths = workspaceRoutes.map((r) => r.path);
        expect(paths.indexOf('campanas/nueva')).toBeGreaterThan(-1);
        expect(paths.indexOf('campanas/nueva')).toBeLessThan(paths.indexOf('campanas/:campaignId'));
        expect(channelParam('whatsapp')).toBe('whatsapp');
        expect(channelParam('fax')).toBeNull();
        expect(channelParam(null)).toBeNull();
    });

    it('el reporte: la conversión de cada paso del embudo y la plantilla que se muestra', () => {
        const steps = [{ value: 100 }, { value: 80 }, { value: 0 }, { value: 5 }];
        expect(stepConversion(steps, 0)).toBeNull();
        expect(stepConversion(steps, 1)).toBe(0.8);
        expect(stepConversion(steps, 3)).toBeNull();
        expect(reportTemplate({ template_id: null, variants: [{ template_id: 'tpl_b' }] } as unknown as Parameters<typeof reportTemplate>[0])).toBe('tpl_b');
        expect(reportTemplate({ template_id: 'tpl_a', variants: [] })).toBe('tpl_a');
        expect(reportTemplate({ template_id: null, variants: [] })).toBeNull();
    });
});

describe('cuánto lleva una campaña (0.75.0)', () => {
    afterEach(cleanup);
    const show = (paused: boolean, next: string | null = '2026-11-18T12:00:00Z', reason = 'account_cap') =>
        render(
            <WorkspaceContext.Provider value={{ workspace, me }}>
                <SendingProgress progress={{ sent: 200, total: 5000, waiting: 4800, reason: next ? reason : null, next_at: next }} paused={paused} />
            </WorkspaceContext.Provider>,
        );

    it('dice cuántos van y cuándo siguen los que faltan', () => {
        show(false);
        expect(screen.getByText('Van 200 de 5.000')).toBeTruthy();
        expect(screen.getByRole('progressbar').getAttribute('aria-valuenow')).toBe('4');
        expect(screen.getByText(/Hoy ya salieron los que tu cuenta permite por día/)).toBeTruthy();
    });

    it('si quienes faltan ya recibieron otra promoción hoy, dice por qué esperan (0.84.0)', () => {
        show(false, '2026-11-18T12:00:00Z', 'frequency_day');
        expect(screen.getByText(/ya recibieron otra promoción.*18 de nov/)).toBeTruthy();
    });

    it('en pausa dice que no sale ninguno más', () => {
        show(true);
        expect(screen.getByText(/En pausa: no sale ninguno más/)).toBeTruthy();
    });
});

describe('un ID que no existe', () => {
    afterEach(() => {
        cleanup();
        vi.unstubAllGlobals();
    });

    it('el reporte dice «No encontramos esta campaña» y vuelve a la lista', async () => {
        mount('/w/ws_1/campanas/cmp_nada', '/w/:ws/campanas/:campaignId', <CampaignDetailPage />);
        expect(await screen.findByRole('heading', { name: 'No encontramos esta campaña' })).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Volver a campañas' }).getAttribute('href')).toBe('/w/ws_1/campanas');
    });

    it('el asistente también, con un atajo a «Nueva campaña»', async () => {
        mount('/w/ws_1/campanas/cmp_nada/editar', '/w/:ws/campanas/:campaignId/editar', <CampaignWizardPage />);
        expect(await screen.findByRole('heading', { name: 'No encontramos esta campaña' })).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Nueva campaña' }).getAttribute('href')).toBe('/w/ws_1/campanas/nueva');
    });

    it('la plantilla dice «No encontramos esta plantilla» y vuelve a plantillas', async () => {
        mount('/w/ws_1/plantillas/tpl_nada', '/w/:ws/plantillas/:templateId', <TemplateEditorPage />);
        expect(await screen.findByRole('heading', { name: 'No encontramos esta plantilla' })).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Volver a plantillas' }).getAttribute('href')).toBe('/w/ws_1/plantillas');
    });

    it('«plantillas/nueva» sin canal pregunta por dónde va el mensaje (y conserva el nombre)', async () => {
        mount('/w/ws_1/plantillas/nueva?nombre=Promo', '/w/:ws/plantillas/nueva', <NewTemplateRoute />);
        expect(await screen.findByRole('heading', { name: 'Nueva plantilla' })).toBeTruthy();
        const links = screen.getAllByRole('link').map((a) => a.getAttribute('href'));
        expect(links).toContain('/w/ws_1/plantillas/nueva?nombre=Promo&canal=whatsapp');
        expect(links).toContain('/w/ws_1/plantillas/nueva?nombre=Promo&canal=sms');
    });
});
