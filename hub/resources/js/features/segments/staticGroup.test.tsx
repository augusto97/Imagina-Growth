import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, Route, Routes } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { Toaster } from '@/components/ui/toaster';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { SegmentDetailPage } from './SegmentDetailPage';
import type { SegmentContact, SegmentDetail } from './types';

/* Grupo fijo (0.33.0, revisión de módulos K15): quitar personas con «Deshacer» y «Usar en anuncios». */

const workspace = {
    id: 'ws_1',
    name: 'Clínica Sonrisa',
    slug: 'sonrisa',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'viewDashboards', 'manageMarketing', 'viewAllContacts'],
    requires_two_factor: false,
    capabilities: { store: false, services: true },
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Dueña', email: 'duena@sonrisa.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

const segment = (over: Partial<SegmentDetail> = {}): SegmentDetail => ({
    id: 'sg_feria',
    name: 'Feria de salud',
    description: null,
    folder: null,
    kind: 'static',
    is_system: false,
    system_key: null,
    audience: null,
    member_count: 2,
    revenue_ws: '0',
    channel_counts: { whatsapp: 2 },
    last_computed_at: '2026-12-10T12:00:00Z',
    updated_at: null,
    definition: null,
    ...over,
});

const person = (id: string, name: string): SegmentContact => ({
    id, name, email: null, phone: null, city: 'Manizales', lifecycle_stage: 'lead', rfm_segment: null, orders_count: 0, revenue_total_ws: '0', last_order_at: null, last_seen_at: null,
});

const audiences = (destinations: unknown[], data: unknown[] = []) => ({
    data,
    destinations,
    segments: [],
    presets: [],
    consent_rule: 'unless_revoked',
    min_recommended_size: 100,
});

function mount(seg: SegmentDetail, ads = audiences([]), get?: (url: string) => Promise<unknown>) {
    vi.spyOn(api, 'get').mockImplementation((url: string) => {
        if (get) return get(url);
        if (url.endsWith('/measurement/audiences')) return Promise.resolve(ads);
        if (url.includes('/members')) return Promise.resolve({ data: [person('ct_ana', 'Ana Ruiz'), person('ct_luis', 'Luis Mejía')], meta: { total: 2, page: 1, per_page: 25 } });
        return Promise.resolve(seg);
    });
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={[`/w/ws_1/segmentos/${seg.id}`]}>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <TooltipProvider>
                        <Routes>
                            <Route path="/w/:workspaceId/segmentos/:segmentId" element={<SegmentDetailPage />} />
                            <Route path="*" element={<p>otra pantalla</p>} />
                        </Routes>
                        <Toaster />
                    </TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('grupo fijo', () => {
    it('quita a una persona al instante y «Deshacer» la vuelve a poner', async () => {
        const post = vi.spyOn(api, 'post').mockImplementation((url: string) =>
            Promise.resolve(url.endsWith('/members/remove') ? { removed: 1, segment: segment({ member_count: 1 }) } : { added: 1 }),
        );
        mount(segment());
        const user = userEvent.setup();

        await user.click(await screen.findByRole('button', { name: 'Quitar a Ana Ruiz del grupo' }));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/segments/sg_feria/members/remove', { contact_ids: ['ct_ana'] });
        await screen.findByText('Quitamos a Ana Ruiz del grupo');

        await user.click(screen.getByRole('button', { name: 'Deshacer' }));
        expect(post).toHaveBeenLastCalledWith('/api/w/ws_1/contacts/group', { ids: ['ct_ana'], segment_id: 'sg_feria' });
    });

    it('un grupo que se arma con condiciones no deja quitar a nadie', async () => {
        mount(segment({ kind: 'dynamic', definition: { op: 'and', conditions: [] } }));
        await screen.findByText('Luis Mejía');
        expect(screen.queryByRole('button', { name: /Quitar a .* del grupo/ })).toBeNull();
    });
});

describe('grupo recién creado (0.59.0)', () => {
    it('cuando termina de calcularse, la lista de personas se vuelve a pedir', async () => {
        vi.useFakeTimers({ shouldAdvanceTime: true });
        let computed = false;
        const dynamic = { kind: 'dynamic' as const, definition: { op: 'and' as const, conditions: [] } };
        mount(segment(), audiences([]), (url) => {
            if (url.endsWith('/measurement/audiences')) return Promise.resolve(audiences([]));
            if (url.includes('/members')) return Promise.resolve(computed ? { data: [person('ct_ana', 'Ana Ruiz')], meta: { total: 1, page: 1, per_page: 25 } } : { data: [], meta: { total: 0, page: 1, per_page: 25 } });
            if (url.includes('/sg_feria')) return Promise.resolve(computed ? segment({ ...dynamic, member_count: 1 }) : segment({ ...dynamic, member_count: 0, last_computed_at: null }));
            return Promise.resolve({});
        });
        await screen.findByText('Feria de salud');
        computed = true;
        await act(async () => {
            await vi.advanceTimersByTimeAsync(3500);
        });
        expect(await screen.findByText('Ana Ruiz')).toBeTruthy();
        vi.useRealTimers();
    });
});

describe('usar en anuncios', () => {
    it('crea la audiencia con la cuenta y el para qué elegidos, y dice si el grupo es pequeño', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ id: 'aud_1' });
        mount(
            segment(),
            audiences(
                [
                    { id: 'ad_meta', platform: 'meta_capi', name: 'Meta · Clínica', active: true, missing: null },
                    { id: 'ad_tt', platform: 'tiktok', name: 'TikTok', active: true, missing: 'Falta el permiso de audiencias.' },
                ],
                [{ id: 'aud_0', name: 'Feria', purpose: 'exclusion', platform: 'meta_capi', destination: { id: 'ad_meta', name: 'Meta · Clínica' }, segment: { id: 'sg_feria', name: 'Feria', members: 2 } }],
            ),
        );
        const user = userEvent.setup();
        await user.click(await screen.findByRole('button', { name: 'Más acciones' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Usar en anuncios' }));

        const dialog = await screen.findByRole('dialog');
        expect(within(dialog).getByText(/Este grupo ya va a: Meta · Clínica/)).toBeTruthy();
        expect(within(dialog).getByText(/las plataformas suelen pedir al menos 100/)).toBeTruthy();
        expect(within(dialog).queryByRole('option', { name: 'TikTok' })).toBeNull();
        await user.click(within(dialog).getByRole('radio', { name: /La plataforma busca personas parecidas/ }));
        await user.click(within(dialog).getByRole('button', { name: 'Crear audiencia' }));

        expect(post).toHaveBeenCalledWith('/api/w/ws_1/measurement/audiences', { destination_id: 'ad_meta', segment_id: 'sg_feria', purpose: 'lookalike_seed', name: 'Feria de salud' });
        await screen.findByText('Audiencia creada');
        await act(async () => {
            await user.click(screen.getByRole('button', { name: 'Ver en Medición' }));
        });
        expect(screen.getByText('otra pantalla')).toBeTruthy();
    });

    it('sin cuentas de anuncios listas, lleva a conectar', async () => {
        mount(segment(), audiences([{ id: 'ad_g', platform: 'google_data_manager', name: 'Google', active: false, missing: 'Vuelve a conectar Google.' }]));
        const user = userEvent.setup();
        await user.click(await screen.findByRole('button', { name: 'Más acciones' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Usar en anuncios' }));
        const dialog = await screen.findByRole('dialog');
        expect(within(dialog).getByText(/conecta tu cuenta de Meta, Google o TikTok/)).toBeTruthy();
        expect(within(dialog).getByText(/Vuelve a conectar Google/)).toBeTruthy();
        expect(within(dialog).getByRole('link', { name: 'Conectar anuncios' }).getAttribute('href')).toBe('/w/ws_1/conexiones');
    });
});
