import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import type { ReactNode } from 'react';
import { createMemoryRouter, MemoryRouter, RouterProvider } from 'react-router';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import type { Ability, Me, Workspace } from '@/api/types';
import type { TemplateDetail } from '@/features/templates/api';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { loadTexts } from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { CampaignWizardPage } from './CampaignWizardPage';
import { SaveAsTemplateDialog } from './SaveAsTemplateDialog';
import type { CampaignDetail, CampaignOptions } from './types';

/*
 * El mensaje como un paso del asistente (0.62.0): elegir con qué empieza en la galería crea el mensaje de la campaña y
 * lleva a «Tu mensaje»; «Guardar como plantilla» lo copia a Plantillas con un nombre. Con la API simulada.
 */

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

const campaign: CampaignDetail = {
    id: 'cmp_1',
    name: 'Promo de diciembre',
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
    audience: { all_contacts: true, segments_include: [], segments_exclude: [], rules_include: [], rules_exclude: [] },
    template_id: null,
    variants: [],
    messages: [],
    ab_config: null,
    cost_estimate: null,
    compliance_check: null,
    editable: true,
    coupon: null,
};

const options: CampaignOptions = {
    segments: [],
    templates: [],
    active_channels: ['sms', 'email'],
    rules: [],
    workspace: { timezone: 'America/Bogota', country: 'CO', currency: 'COP' },
    coupons: { available: false, max_days: 90, prefix_max: 12 },
    wa_rates: { effective_from: null, stale: false, source_url: '' },
};

function message(over: Partial<TemplateDetail> = {}): TemplateDetail {
    return {
        id: 'tpl_msg',
        channel: 'sms',
        name: 'Promo de diciembre',
        category: 'marketing',
        subject: null,
        excerpt: null,
        status: 'ready',
        library_key: null,
        wa_template_name: null,
        wa_status: null,
        wa_rejected_reason: null,
        campaign_id: 'cmp_1',
        created_at: null,
        updated_at: '2026-12-15T10:00:00Z',
        preheader: null,
        body_mjml: null,
        body_html: null,
        body_text: '',
        sms_allow_multipart: false,
        sms_limits: null,
        editor_state: null,
        wa_template_id: null,
        variables: {},
        wa_compose: null,
        wa_numbers: null,
        checks: [],
        ...over,
    };
}

/** Lo que no se simula se queda cargando (así no cae en un error de la prueba). */
const pending = () => new Promise<never>(() => undefined);

function client() {
    return new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
}

beforeAll(async () => {
    await loadTexts(['campaigns', 'templates']);
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    useToasts.setState({ toasts: [] });
});

describe('«¿Con qué empiezas?»', () => {
    it('«En blanco» crea el mensaje de la campaña y lleva a «Tu mensaje»', async () => {
        // El hub: la campaña cambia cuando se crea su mensaje.
        let saved = campaign;
        vi.spyOn(api, 'get').mockImplementation((path: string) => {
            if (path.endsWith('/campaigns/cmp_1')) return Promise.resolve(saved);
            if (path.endsWith('/campaigns/options')) return Promise.resolve(options);
            if (path.includes('/templates?')) return Promise.resolve({ data: [], meta: { whatsapp_connected: false } });
            if (path.endsWith('/templates/variables')) return Promise.resolve({ groups: [] });
            if (path.endsWith('/templates/tpl_msg')) return Promise.resolve(message());
            return pending();
        });
        const post = vi.spyOn(api, 'post').mockImplementation((path: string) => {
            if (path.endsWith('/audience-count')) return Promise.resolve({ count: 120, by_channel: { sms: { consented: 80, connected: true }, email: { consented: 60, connected: true }, whatsapp: { consented: 0, connected: false } } });
            if (path.endsWith('/campaigns/cmp_1/message')) {
                saved = { ...campaign, template_id: 'tpl_msg', messages: [{ variant: 'A', id: 'tpl_msg', owned: true, name: 'Promo de diciembre', channel: 'sms', updated_at: '2026-12-15T10:00:00Z' }] };
                return Promise.resolve({ campaign: saved, message: message() });
            }
            return pending();
        });
        const patch = vi.spyOn(api, 'patch');

        const router = createMemoryRouter([{ path: '/w/:ws/campanas/:campaignId/editar', element: <CampaignWizardPage /> }], { initialEntries: ['/w/ws_1/campanas/cmp_1/editar?paso=content'] });
        render(
            <QueryClientProvider client={client()}>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <RouterProvider router={router} />
                </WorkspaceContext.Provider>
            </QueryClientProvider>,
        );

        expect(await screen.findByRole('heading', { name: '¿Con qué empiezas?' })).toBeTruthy();
        // Sin mensaje todavía, no se puede seguir sin elegir.
        expect(screen.queryByRole('button', { name: /Seguir con este mensaje/ })).toBeNull();
        fireEvent.click(await screen.findByRole('button', { name: /En blanco/ }));

        await waitFor(() => expect(router.state.location.search).toBe('?paso=message'));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/campaigns/cmp_1/message', { variant: 'A', from: 'blank' });
        // El nombre y el canal no cambiaron: no se toca la campaña antes de crear el mensaje.
        expect(patch).not.toHaveBeenCalled();
        expect(await screen.findByRole('heading', { name: 'Tu mensaje' })).toBeTruthy();
        // Es de la campaña: se puede guardar como plantilla.
        expect(await screen.findByRole('button', { name: 'Guardar como plantilla' })).toBeTruthy();
    });

    it('con dos números de WhatsApp guarda el elegido antes de crear el mensaje (0.77.0)', async () => {
        const wa: CampaignDetail = { ...campaign, channel: 'whatsapp', channel_account_id: null };
        const numbers = [
            { id: 'cha_1', name: 'Ventas', phone: null, is_default: true },
            { id: 'cha_2', name: 'Soporte', phone: null, is_default: false },
        ];
        vi.spyOn(api, 'get').mockImplementation((path: string) => {
            if (path.endsWith('/campaigns/cmp_1')) return Promise.resolve(wa);
            if (path.endsWith('/campaigns/options')) return Promise.resolve({ ...options, active_channels: ['whatsapp'], whatsapp_numbers: numbers });
            if (path.includes('/templates?')) return Promise.resolve({ data: [], meta: { whatsapp_connected: true } });
            return pending();
        });
        vi.spyOn(api, 'post').mockImplementation(() => pending());
        const patch = vi.spyOn(api, 'patch').mockResolvedValue({ ...wa, channel_account_id: 'cha_2' });
        const router = createMemoryRouter([{ path: '/w/:ws/campanas/:campaignId/editar', element: <CampaignWizardPage /> }], { initialEntries: ['/w/ws_1/campanas/cmp_1/editar?paso=content'] });
        render(
            <QueryClientProvider client={client()}>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <RouterProvider router={router} />
                </WorkspaceContext.Provider>
            </QueryClientProvider>,
        );

        fireEvent.change(await screen.findByLabelText('¿Desde qué número sale?'), { target: { value: 'cha_2' } });
        fireEvent.click(await screen.findByRole('button', { name: /Escribir uno nuevo/ }));
        await waitFor(() => expect(patch).toHaveBeenCalledWith('/api/w/ws_1/campaigns/cmp_1', { channel_account_id: 'cha_2' }));
    });

    it('sin nombre no crea nada y pide ponerle uno', async () => {
        vi.spyOn(api, 'get').mockImplementation((path: string) => {
            if (path.endsWith('/campaigns/cmp_1')) return Promise.resolve({ ...campaign, name: '' });
            if (path.endsWith('/campaigns/options')) return Promise.resolve(options);
            if (path.includes('/templates?')) return Promise.resolve({ data: [], meta: { whatsapp_connected: false } });
            return pending();
        });
        const post = vi.spyOn(api, 'post').mockImplementation(() => pending());
        const router = createMemoryRouter([{ path: '/w/:ws/campanas/:campaignId/editar', element: <CampaignWizardPage /> }], { initialEntries: ['/w/ws_1/campanas/cmp_1/editar?paso=content'] });
        render(
            <QueryClientProvider client={client()}>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <RouterProvider router={router} />
                </WorkspaceContext.Provider>
            </QueryClientProvider>,
        );

        fireEvent.click(await screen.findByRole('button', { name: /En blanco/ }));
        expect(await screen.findByText('Ponle un nombre a la campaña.')).toBeTruthy();
        expect(post.mock.calls.some(([p]) => p.endsWith('/message'))).toBe(false);
        expect(router.state.location.search).toBe('?paso=content');
    });
});

describe('«Tu mensaje»', () => {
    it('con cambios sin guardar, cambiar de paso pregunta; «Guardar y salir» guarda el mensaje y sigue', async () => {
        const withMessage: CampaignDetail = {
            ...campaign,
            template_id: 'tpl_msg',
            messages: [{ variant: 'A', id: 'tpl_msg', owned: true, name: 'Promo de diciembre', channel: 'sms', updated_at: '2026-12-15T10:00:00Z' }],
        };
        vi.spyOn(api, 'get').mockImplementation((path: string) => {
            if (path.endsWith('/campaigns/cmp_1')) return Promise.resolve(withMessage);
            if (path.endsWith('/campaigns/options')) return Promise.resolve(options);
            if (path.endsWith('/templates/variables')) return Promise.resolve({ groups: [] });
            if (path.endsWith('/templates/tpl_msg')) return Promise.resolve(message({ body_text: 'Hola' }));
            return pending();
        });
        vi.spyOn(api, 'post').mockImplementation(() => pending());
        const patch = vi.spyOn(api, 'patch').mockImplementation((_path: string, body?: unknown) => Promise.resolve(message(body as Partial<TemplateDetail>)));
        const router = createMemoryRouter([{ path: '/w/:ws/campanas/:campaignId/editar', element: <CampaignWizardPage /> }], { initialEntries: ['/w/ws_1/campanas/cmp_1/editar?paso=message'] });
        render(
            <QueryClientProvider client={client()}>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <RouterProvider router={router} />
                </WorkspaceContext.Provider>
            </QueryClientProvider>,
        );

        const text = await screen.findByLabelText('Mensaje');
        fireEvent.change(text, { target: { value: 'Hola, {{ contacto.nombre }}: 20 % en pintura hasta el domingo.' } });
        fireEvent.click(screen.getByRole('button', { name: /¿Cuándo\?/ }));

        expect(await screen.findByText('Tienes cambios sin guardar')).toBeTruthy();
        expect(router.state.location.search).toBe('?paso=message');
        fireEvent.click(screen.getByRole('button', { name: 'Guardar y salir' }));

        await waitFor(() => expect(router.state.location.search).toBe('?paso=schedule'));
        expect(patch).toHaveBeenCalledTimes(1);
        expect(patch.mock.calls[0]?.[0]).toBe('/api/w/ws_1/templates/tpl_msg');
        expect(patch.mock.calls[0]?.[1]).toMatchObject({ body_text: 'Hola, {{ contacto.nombre }}: 20 % en pintura hasta el domingo.' });
    });
});

describe('«Guardar como plantilla»', () => {
    function mount(node: ReactNode) {
        render(
            <QueryClientProvider client={client()}>
                <MemoryRouter>
                    <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
                </MemoryRouter>
            </QueryClientProvider>,
        );
    }

    it('guarda primero lo del editor y copia el mensaje a Plantillas con el nombre que se escribe', async () => {
        const order: string[] = [];
        const beforeSave = vi.fn(() => {
            order.push('editor');
            return Promise.resolve();
        });
        const post = vi.spyOn(api, 'post').mockImplementation((path: string) => {
            order.push(path);
            return Promise.resolve(message({ id: 'tpl_lib', name: 'Promo navideña', campaign_id: null }));
        });
        const onOpenChange = vi.fn();
        mount(<SaveAsTemplateDialog open onOpenChange={onOpenChange} templateId="tpl_msg" defaultName="Promo de diciembre" beforeSave={beforeSave} />);

        const input = screen.getByLabelText('Nombre de la plantilla');
        expect((input as HTMLInputElement).value).toBe('Promo de diciembre');
        fireEvent.change(input, { target: { value: '  Promo navideña ' } });
        fireEvent.click(screen.getByRole('button', { name: 'Guardar en Plantillas' }));

        await waitFor(() => expect(onOpenChange).toHaveBeenCalledWith(false));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/templates/tpl_msg/save-as-template', { name: 'Promo navideña' });
        expect(order).toEqual(['editor', '/api/w/ws_1/templates/tpl_msg/save-as-template']);
        const toast = useToasts.getState().toasts.at(-1);
        expect(toast?.title).toBe('«Promo navideña» quedó en Plantillas');
        expect(toast?.action?.label).toBe('Ver en Plantillas');
    });

    it('sin nombre no se puede guardar', () => {
        const post = vi.spyOn(api, 'post');
        mount(<SaveAsTemplateDialog open onOpenChange={() => undefined} templateId="tpl_msg" defaultName="" />);
        const button = screen.getByRole('button', { name: 'Guardar en Plantillas' });
        expect((button as HTMLButtonElement).disabled).toBe(true);
        fireEvent.click(button);
        expect(post).not.toHaveBeenCalled();
    });
});
