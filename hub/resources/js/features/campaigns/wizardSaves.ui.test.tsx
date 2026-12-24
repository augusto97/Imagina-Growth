import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { createMemoryRouter, Outlet, RouterProvider } from 'react-router';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import type { Ability, Me, Workspace } from '@/api/types';
import { UnsavedHost } from '@/components/layout/UnsavedHost';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import { loadTexts } from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { CampaignWizardPage } from './CampaignWizardPage';
import type { CampaignDetail, CampaignOptions } from './types';

/*
 * El asistente guarda al cambiar de paso (0.84.0, M8): antes, tocar un paso en la barra borraba lo elegido sin avisar y
 * una campaña para el 15 de enero salía el mismo día.
 */

const workspace: Workspace = {
    id: 'ws_1',
    name: 'Sonrisa',
    slug: 'sonrisa',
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
    business_type: 'services',
};
const me: Me = {
    user: { id: 'usr_1', name: 'Laura Gómez', email: 'laura@sonrisa.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

const campaign: CampaignDetail = {
    id: 'cmp_1',
    name: 'Controles de enero',
    channel: 'sms',
    status: 'draft',
    send_mode: 'now',
    send_at: null,
    started_at: null,
    finished_at: null,
    holdout_pct: 0,
    is_ab: false,
    winner_variant: null,
    recipients_estimate: null,
    cost_estimate_usd: null,
    created_at: null,
    updated_at: null,
    audience: { all_contacts: false, segments_include: ['seg_1'], segments_exclude: [], rules_include: [], rules_exclude: [] },
    template_id: 'tpl_1',
    variants: [],
    messages: [{ variant: 'A', id: 'tpl_1', owned: false, name: 'Control semestral', channel: 'sms', updated_at: null }],
    ab_config: null,
    cost_estimate: null,
    compliance_check: null,
    editable: true,
    coupon: null,
};

const options: CampaignOptions = {
    segments: [
        { id: 'seg_1', name: 'Ya fueron a una cita', member_count: 96, is_system: true, folder: 'Servicios', audience: 'services' },
        { id: 'seg_2', name: 'Con una cita próxima', member_count: 12, is_system: true, folder: 'Servicios', audience: 'services' },
        { id: 'seg_3', name: 'Nunca usan cupón', member_count: 0, is_system: true, folder: 'Descuentos', audience: 'store' },
        { id: 'seg_4', name: 'Vecinos del barrio', member_count: 0, is_system: false, folder: null, audience: null },
    ],
    templates: [],
    active_channels: ['sms'],
    rules: [],
    workspace: { timezone: 'America/Bogota', country: 'CO', currency: 'COP' },
    coupons: { available: false, max_days: 90, prefix_max: 12 },
    wa_rates: { effective_from: null, stale: false, source_url: '' },
};

const pending = () => new Promise<never>(() => undefined);

/** Lo que propone el hub para una campaña sin ritmo (0.93.0). */
const paceView = {
    pace: null,
    status: null,
    proposal: { pace: { size: 50, every: 10, hours: 'legal', pause_at: 30, resume_at: 20 }, basis: { campaigns: 0, sent: 0, replied: 0, reply_rate: null, per_hour: null, hours: 0, to_people: null, chats_per_hour: null }, forecast: null },
    chats: 2,
    team_hours: null,
};

/** El asistente en un paso, con un hub que guarda lo que se le manda. */
function wizard(step: string, over: Partial<CampaignDetail> = {}) {
    let saved: CampaignDetail = { ...campaign, ...over };
    vi.spyOn(api, 'get').mockImplementation((path: string) => {
        if (path.endsWith('/campaigns/cmp_1')) return Promise.resolve(saved);
        if (path.endsWith('/campaigns/cmp_1/pace')) return Promise.resolve(paceView);
        if (path.endsWith('/campaigns/options')) return Promise.resolve(options);
        return pending();
    });
    vi.spyOn(api, 'post').mockImplementation(() => pending());
    const patch = vi.spyOn(api, 'patch').mockImplementation((_path: string, body?: unknown) => {
        saved = { ...saved, ...(body as Partial<CampaignDetail>) };
        return Promise.resolve(saved);
    });
    const router = createMemoryRouter(
        [
            {
                element: (
                    <>
                        <Outlet />
                        <UnsavedHost />
                    </>
                ),
                children: [
                    { path: '/w/:ws/campanas/:campaignId/editar', element: <CampaignWizardPage /> },
                    { path: '/w/:ws/otra', element: <p>Otra pantalla</p> },
                ],
            },
        ],
        { initialEntries: [`/w/ws_1/campanas/cmp_1/editar?paso=${step}`] },
    );
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace, me }}>
                <RouterProvider router={router} />
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
    return { patch, router };
}

const bar = async () => within(await screen.findByRole('navigation', { name: 'Pasos de la campaña' }));

beforeAll(async () => {
    await loadTexts(['campaigns', 'campaigns-pace', 'templates']);
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    useToasts.setState({ toasts: [] });
});

describe('cambiar de paso guarda lo elegido', () => {
    it('al ritmo del equipo (0.93.0): guarda lo propuesto, y elegir otra hora lo quita', async () => {
        const { patch, router } = wizard('schedule');
        fireEvent.click(await screen.findByLabelText(/Por tandas/));
        expect(await screen.findByRole('slider', { name: 'Personas por tanda' })).toHaveAttribute('aria-valuetext', '50 personas por tanda');
        fireEvent.click((await bar()).getByRole('button', { name: /Revisar y aprobar/ }));
        expect(await screen.findByText(/Se detiene sola con más de 30 chats sin responder/)).toBeTruthy();
        expect(router.state.location.search).toBe('?paso=review');
        expect(patch).toHaveBeenLastCalledWith('/api/w/ws_1/campaigns/cmp_1', { send_mode: 'now', send_at: null, send_until: null, pace: paceView.proposal.pace });

        fireEvent.click((await bar()).getByRole('button', { name: /Cuándo/ }));
        expect(await screen.findByLabelText(/Por tandas/)).toBeChecked();
        fireEvent.click(screen.getAllByRole('radio', { name: /^Al aprobar/ })[0] as HTMLElement);
        fireEvent.click((await bar()).getByRole('button', { name: /Revisar y aprobar/ }));
        await waitFor(() => expect(patch).toHaveBeenLastCalledWith('/api/w/ws_1/campaigns/cmp_1', { send_mode: 'now', send_at: null, send_until: null, pace: null }));
    });

    it('la fecha elegida no se pierde al tocar «Revisar» en la barra', async () => {
        const { patch, router } = wizard('schedule');
        fireEvent.click(await screen.findByLabelText(/En una fecha y hora/));
        fireEvent.change(screen.getByLabelText('Fecha y hora'), { target: { value: '2027-01-15T10:00' } });
        fireEvent.click((await bar()).getByRole('button', { name: /Revisar y aprobar/ }));

        await waitFor(() => expect(router.state.location.search).toBe('?paso=review'));
        expect(patch).toHaveBeenCalledTimes(1);
        expect(patch).toHaveBeenCalledWith('/api/w/ws_1/campaigns/cmp_1', { send_mode: 'scheduled', send_at: '2027-01-15T15:00:00.000Z', send_until: null });
    });

    it('con la fecha a medias se queda en el paso y dice qué falta', async () => {
        const { patch, router } = wizard('schedule');
        fireEvent.click(await screen.findByLabelText(/En una fecha y hora/));
        fireEvent.click((await bar()).getByRole('button', { name: /Revisar y aprobar/ }));

        expect(await screen.findByText('Elige la fecha y la hora, o vuelve a «Al aprobar».')).toBeTruthy();
        expect(router.state.location.search).toBe('?paso=schedule');
        expect(patch).not.toHaveBeenCalled();
    });

    it('los grupos elegidos y el grupo de control también se guardan', async () => {
        const { patch, router } = wizard('audience');
        fireEvent.click(await screen.findByRole('checkbox', { name: /Con una cita próxima/ }));
        fireEvent.click((await bar()).getByRole('button', { name: /Tu mensaje/ }));
        await waitFor(() => expect(router.state.location.search).toBe('?paso=message'));
        expect(patch.mock.calls[0]?.[1]).toMatchObject({ audience: { segments_include: ['seg_1', 'seg_2'] } });

        fireEvent.click(await screen.findByRole('button', { name: /^Grupo de control/ }));
        fireEvent.change(await screen.findByLabelText('Grupo de control (%)'), { target: { value: '10' } });
        fireEvent.click((await bar()).getByRole('button', { name: /¿A quién\?/ }));
        await waitFor(() => expect(router.state.location.search).toBe(''));
        expect(patch.mock.calls[1]?.[1]).toEqual({ holdout_pct: 10 });
    });

    it('sin cambios no guarda nada: solo cambia de paso', async () => {
        const { patch, router } = wizard('audience');
        await screen.findByRole('checkbox', { name: /Con una cita próxima/ });
        fireEvent.click((await bar()).getByRole('button', { name: /¿Cuándo\?/ }));
        await waitFor(() => expect(router.state.location.search).toBe('?paso=schedule'));
        expect(patch).not.toHaveBeenCalled();
        // El foco va al título del paso que se abrió: el lector de pantalla sabe que ya es otro (0.84.0).
        await waitFor(() => expect(document.activeElement?.tagName).toBe('H2'));
    });

    it('si no se pudo guardar, se queda en el paso y dice por qué', async () => {
        const { patch, router } = wizard('audience');
        patch.mockRejectedValue(new ApiError(422, 'validation', 'Ese grupo ya no existe.'));
        fireEvent.click(await screen.findByRole('checkbox', { name: /Con una cita próxima/ }));
        fireEvent.click((await bar()).getByRole('button', { name: /¿Cuándo\?/ }));
        await waitFor(() => expect(useToasts.getState().toasts.length).toBe(1));
        expect(router.state.location.search).toBe('?paso=audience');
        expect(screen.getByRole<HTMLInputElement>('checkbox', { name: /Con una cita próxima/ }).checked).toBe(true);
    });

    it('al salir del asistente con cambios, pregunta', async () => {
        const { patch, router } = wizard('audience');
        fireEvent.click(await screen.findByRole('checkbox', { name: /Con una cita próxima/ }));
        void router.navigate('/w/ws_1/otra');
        expect(await screen.findByText('Tienes cambios sin guardar')).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: 'Guardar y salir' }));
        expect(await screen.findByText('Otra pantalla')).toBeTruthy();
        expect(patch).toHaveBeenCalledTimes(1);
    });

    it('si al salir no se pudo guardar, se queda y dice por qué', async () => {
        const { patch, router } = wizard('audience');
        patch.mockRejectedValue(new ApiError(422, 'validation', 'Ese grupo ya no existe.'));
        fireEvent.click(await screen.findByRole('checkbox', { name: /Con una cita próxima/ }));
        void router.navigate('/w/ws_1/otra');
        fireEvent.click(await screen.findByRole('button', { name: 'Guardar y salir' }));
        await waitFor(() => expect(useToasts.getState().toasts.length).toBe(1));
        expect(screen.queryByText('Otra pantalla')).toBeNull();
        // Y el cambio de paso ya guardado no deja pendiente ninguna pregunta.
        expect(router.state.location.search).toBe('?paso=audience');
    });
});

describe('a quién va', () => {
    it('una clínica no ve los grupos de tienda; el elegido y los propios van primero y los vacíos quedan aparte', async () => {
        wizard('audience');
        await screen.findByRole('checkbox', { name: /Con una cita próxima/ });
        const names = () => screen.getAllByRole('checkbox').map((c) => c.closest('label')?.textContent);

        expect(names()).toEqual(['Ya fueron a una cita96 personas', 'Con una cita próxima12 personas']);
        fireEvent.click(screen.getByRole('button', { name: 'Ver 1 grupo sin personas' }));
        expect(names()).toEqual(['Ya fueron a una cita96 personas', 'Con una cita próxima12 personas', 'Vecinos del barrio0 personas']);
        expect(screen.queryByRole('checkbox', { name: /Nunca usan cupón/ })).toBeNull();
    });
});
