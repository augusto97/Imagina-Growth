import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { businessOf } from '@/features/contacts/business';
import { BRIEF_KEYS, type Brief, type Stage } from '@/features/leads/types';
import { ContactPanel } from './ContactPanel';
import { canChangeStage, stageOptions } from './funnel';
import type { ContactPanelData, PanelLead } from './types';

/* El embudo para todos (0.41.0): «Agregar al embudo» desde el chat y la etapa ahí mismo, también en una tienda. */

const workspace = {
    id: 'ws_1',
    name: 'Moda Andina',
    slug: 'moda',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'useInbox', 'manageInbox', 'useLeads'],
    modules: ['inbox', 'services'],
    capabilities: { store: true, services: false },
    business_type: 'store',
    requires_two_factor: false,
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Dueña', email: 'duena@moda.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

const STAGES: Stage[] = [
    { key: 'new', label: 'Nuevo', kind: 'open' },
    { key: 'contacted', label: 'Conversando', kind: 'open' },
    { key: 'qualified', label: 'Interesado', kind: 'open' },
    { key: 'offer', label: 'Le enviaste la oferta', kind: 'open' },
    { key: 'won', label: 'Compró', kind: 'won' },
    { key: 'lost', label: 'No compró', kind: 'lost' },
];

const brief = Object.fromEntries(BRIEF_KEYS.map((k) => [k, null])) as Brief;

const lead: PanelLead = {
    id: 'ld_1',
    stage: 'contacted',
    stage_label: 'Conversando',
    service: null,
    score: 40,
    temperature: 'warm',
    owner: null,
    brief,
    brief_updated_at: null,
    qualification: null,
    can_open: true,
    stages: STAGES,
    won_order: false,
};

function panel(extra: Partial<ContactPanelData>): ContactPanelData {
    return {
        contact: { id: 'cnt_1', name: 'Camila Ríos', phone: '+57 300 *** 4567', city: 'Pereira', lifecycle_stage: 'lead', orders_count: 0, revenue_total: '0', rfm_segment: null, points: 0, tier: null, wallet: '0' },
        orders: [],
        cart: null,
        segments: [],
        last_product_viewed: null,
        origin: { ad: false, source: null, first_source: null },
        lead: null,
        lead_offer: false,
        ai_memory: null,
        ...extra,
    };
}

function wrap(node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

function answer(data: ContactPanelData) {
    return (path: string) =>
        Promise.resolve(
            path.endsWith('/panel')
                ? data
                : path.endsWith('/contact-suggestions')
                  ? { data: [] }
                  : path.endsWith('/highlights')
                    ? { kind: 'store', items: [] }
                    : { lines: [], source: 'fallback', generated_at: null, kind: 'store' },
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

describe('la lógica del embudo en el chat', () => {
    it('solo se cambia la etapa con permiso para abrir el lead y con etapas', () => {
        expect(canChangeStage(lead)).toBe(true);
        expect(canChangeStage({ ...lead, can_open: false })).toBe(false);
        expect(canChangeStage({ ...lead, stages: undefined })).toBe(false);
        expect(stageOptions({ stages: undefined })).toEqual([]);
    });

    it('una tienda con el plan ve el embudo; sin el módulo, no', () => {
        expect(businessOf(workspace).leads).toBe(true);
        expect(businessOf(workspace).services).toBe(false);
        expect(businessOf({ ...workspace, modules: ['inbox'] }).leads).toBe(false);
        expect(businessOf({ ...workspace, modules: null } as unknown as Workspace).leads).toBe(true);
    });
});

describe('el embudo en el perfil del chat', () => {
    it('sin lead, «Agregar al embudo» lo crea para la persona del chat', async () => {
        vi.spyOn(api, 'get').mockImplementation(answer(panel({ lead_offer: true })));
        const post = vi.spyOn(api, 'post').mockResolvedValue({ lead });
        render(wrap(<ContactPanel id="cnv_1" />));
        fireEvent.click(await screen.findByRole('button', { name: /Agregar al embudo/ }));
        await waitFor(() => expect(post).toHaveBeenCalledTimes(1));
        expect(post.mock.calls[0]?.[0]).toBe('/api/w/ws_1/inbox/conversations/cnv_1/lead');
    });

    it('sin la oferta (familia, sin plan o sin permiso) no aparece el botón', async () => {
        vi.spyOn(api, 'get').mockImplementation(answer(panel({ lead_offer: false })));
        render(wrap(<ContactPanel id="cnv_1" />));
        expect(await screen.findByText('Camila Ríos')).toBeTruthy();
        expect(screen.queryByRole('button', { name: /Agregar al embudo/ })).toBeNull();
    });

    it('con lead, la etapa se cambia desde el chat: nada se mueve hasta elegir, el perfil se pone al día y se puede deshacer', async () => {
        const user = userEvent.setup();
        const get = vi.spyOn(api, 'get').mockImplementation(answer(panel({ lead })));
        const post = vi.spyOn(api, 'post').mockResolvedValue({ stage: 'contacted' });
        const asked = () => get.mock.calls.filter(([path]) => path.endsWith('/panel')).length;
        render(wrap(<ContactPanel id="cnv_1" />));
        const field = await screen.findByLabelText('Etapa');
        expect(field).toHaveTextContent('Conversando');
        const before = asked();
        field.focus();
        await user.keyboard('{Enter}');
        await screen.findByRole('menuitemradio', { name: 'Conversando' });
        await user.keyboard('{ArrowDown}{ArrowDown}');
        expect(post).not.toHaveBeenCalled();
        await user.keyboard('{Enter}');
        await waitFor(() => expect(post).toHaveBeenCalledTimes(1));
        expect(post.mock.calls[0]).toEqual(['/api/w/ws_1/leads/ld_1/stage', { stage: 'qualified', value: undefined, lost_reason: undefined }]);
        await waitFor(() => expect(asked()).toBeGreaterThan(before));
        const [note] = useToasts.getState().toasts;
        expect(note).toMatchObject({ title: 'Ahora está en «Interesado»', action: { label: 'Deshacer' } });
        note?.action?.onClick();
        await waitFor(() => expect(post).toHaveBeenLastCalledWith('/api/w/ws_1/leads/ld_1/stage/undo'));
        await waitFor(() => expect(useToasts.getState().toasts.at(-1)?.title).toBe('Volvió a «Conversando»'));
    });

    it('«Compró» pide el valor antes de mover', async () => {
        const user = userEvent.setup();
        vi.spyOn(api, 'get').mockImplementation(answer(panel({ lead })));
        const post = vi.spyOn(api, 'post').mockResolvedValue({});
        render(wrap(<ContactPanel id="cnv_1" />));
        await user.click(await screen.findByLabelText('Etapa'));
        await user.click(await screen.findByRole('menuitemradio', { name: 'Compró' }));
        expect(post).not.toHaveBeenCalled();
        const value = await screen.findByLabelText(i18n.t('leads.move.value'));
        // «180.000» son ciento ochenta mil: el hub recibe el monto normalizado (0.75.0).
        fireEvent.change(value, { target: { value: '180.000' } });
        expect(screen.getByTestId('money-note').textContent).toMatch(/180\.000/);
        await user.click(screen.getByRole('button', { name: i18n.t('leads.move.markWon') }));
        await waitFor(() => expect(post).toHaveBeenCalledTimes(1));
        expect(post.mock.calls[0]?.[1]).toEqual({ stage: 'won', value: '180000', lost_reason: undefined });
    });

    it('si acaba de comprar mientras se atiende, no lo saca de «Compró» sin preguntar', async () => {
        const user = userEvent.setup();
        vi.spyOn(api, 'get').mockImplementation(answer(panel({ lead })));
        vi.spyOn(api, 'post').mockRejectedValue(new ApiError(422, 'validation', 'x', { leave_won: 'Este lead ya está en «Compró»' }));
        render(wrap(<ContactPanel id="cnv_1" />));
        await user.click(await screen.findByLabelText('Etapa'));
        await user.click(await screen.findByRole('menuitemradio', { name: 'Le enviaste la oferta' }));
        expect(await screen.findByRole('dialog', { name: '¿Sacarlo de «Compró»?' })).toBeInTheDocument();
        expect(useToasts.getState().toasts).toHaveLength(0);
    });

    it('la etapa y los tableros van juntos, arriba de todo lo demás del perfil (0.80.0)', async () => {
        const boards = [{ id: 'brd_1', name: 'Seguimiento', columns: [{ key: 'precios', label: 'Le envié precios', color: 'yellow' }], card: null }];
        const rest = answer(panel({ lead }));
        vi.spyOn(api, 'get').mockImplementation((path: string) => (path.endsWith('/boards') ? Promise.resolve({ data: boards }) : rest(path)));
        render(wrap(<ContactPanel id="cnv_1" />));
        const card = await screen.findByRole('region', { name: 'En qué va' });
        expect(await within(card).findByLabelText('Seguimiento')).toBeTruthy();
        expect(within(card).getByLabelText('Etapa')).toBeTruthy();
        expect(within(card).getByRole('link', { name: 'Ver tableros' }).getAttribute('href')).toBe('/w/ws_1/tableros');
        const summary = screen.getByRole('heading', { name: 'Destacados' });
        expect(card.compareDocumentPosition(summary) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    });

    it('quien no puede abrir el lead ve la etapa como etiqueta, sin cambiarla', async () => {
        vi.spyOn(api, 'get').mockImplementation(answer(panel({ lead: { ...lead, can_open: false } })));
        render(wrap(<ContactPanel id="cnv_1" />));
        expect(await screen.findByText('Conversando')).toBeTruthy();
        expect(screen.queryByLabelText('Etapa')).toBeNull();
    });
});
