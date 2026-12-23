import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, Route, Routes } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import * as apiModule from '@/lib/api';
import i18n from '@/lib/i18n';
import { SegmentBuilderPage } from './SegmentBuilderPage';
import type { SegmentChange } from './api';

/*
 * Cambiar las condiciones de un grupo que arranca una automatización (0.84.0, K27): antes de guardar dice cuántas personas
 * entran ahora y pregunta si también arranca para ellas. Sin preguntar, solo cuenta de ahora en adelante.
 */

const workspace = { id: 'ws_1', locale: 'es-CO', timezone: 'America/Bogota', currency: 'COP', settings: {}, abilities: ['manageMarketing', 'viewAllContacts'] } as unknown as Workspace;
const definition = { op: 'and', conditions: [{ type: 'attribute', field: 'city', operator: 'eq', value: 'Manizales' }] };
const segment = { id: 'sg_1', name: 'De mi ciudad', description: null, folder: null, kind: 'dynamic', is_system: false, definition, member_count: 2, last_computed_at: '2026-12-01T10:00:00Z' };
const options = {
    attributes: [{ key: 'city', type: 'string', operators: ['eq', 'in'], values: null }],
    purchase_fields: [], predictions: [], custom_attributes: [], events: [], event_columns: [], rfm_segments: [], values: { city: ['Manizales', 'Pereira'] },
    segments: [], message_actions: [], message_channels: [], engagement_days: 90, flows: [], campaigns: [], lead_fields: [], service_fields: [], loyalty_fields: [], loyalty_tiers: [],
};
const flow = { id: 'fl_1', name: 'Bienvenida del grupo', on: 'entered' as const };

type Sent = Record<string, unknown>;
const post = vi.fn<(url: string, body: Sent) => Promise<unknown>>();
const patch = vi.fn<(url: string, body: Sent) => Promise<unknown>>();

async function mount(change: SegmentChange | ApiError) {
    vi.spyOn(api, 'get').mockImplementation((url: string) => {
        if (url.endsWith('/segments/sg_1')) return Promise.resolve(segment);
        return Promise.resolve(url.includes('/segments/options') ? options : { data: [] });
    });
    vi.spyOn(apiModule, 'apiRequest').mockResolvedValue({ count: 62, sample: [], channels: { email: 0, whatsapp: 0 }, value: { revenue_ws: '0', predicted_clv_ws: null }, took_ms: 3 });
    post.mockReset().mockImplementation(() => (change instanceof ApiError ? Promise.reject(change) : Promise.resolve(change)));
    patch.mockReset().mockResolvedValue(segment);
    vi.spyOn(api, 'post').mockImplementation(post as typeof api.post);
    vi.spyOn(api, 'patch').mockImplementation(patch as typeof api.patch);
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={['/w/ws_1/segmentos/sg_1/editar']}>
                <WorkspaceContext.Provider value={{ workspace, me: { workspaces: [workspace] } as never }}>
                    <Routes>
                        <Route path="/w/:ws/segmentos/:segmentId/editar" element={<SegmentBuilderPage />} />
                        <Route path="/w/:ws/segmentos/:segmentId" element={<p>Detalle</p>} />
                    </Routes>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
    await screen.findByRole('heading', { name: 'Editar grupo' });
}

const sent = (): Sent[] => patch.mock.calls.map(([, body]) => body);

async function saveNow() {
    const [button] = screen.getAllByRole('button', { name: /Guardar cambios/ });
    if (button) await userEvent.click(button);
}

async function widen() {
    const value = screen.getByDisplayValue('Manizales');
    await userEvent.clear(value);
    await userEvent.type(value, 'Pereira');
    await saveNow();
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('guardar un grupo que arranca una automatización', () => {
    it('dice cuántas personas entran ahora y guarda «solo de ahora en adelante»', async () => {
        await mount({ entering: 60, leaving: 0, flows: [flow] });
        await widen();

        const dialog = await screen.findByRole('dialog', { name: '60 personas entran ahora a «De mi ciudad»' });
        expect(dialog.textContent).toContain('Con este grupo arranca «Bienvenida del grupo».');
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/segments/sg_1/changes', { definition: { op: 'and', conditions: [expect.objectContaining({ value: 'Pereira' })] } });
        expect(patch).not.toHaveBeenCalled();

        await userEvent.click(within(dialog).getByRole('button', { name: 'Solo de ahora en adelante' }));
        await waitFor(() => expect(sent()).toHaveLength(1));
        expect(sent()[0]).not.toHaveProperty('enter_now');
    });

    it('si elige «También para ellas», lo pide al guardar', async () => {
        await mount({ entering: 1, leaving: 0, flows: [flow] });
        await widen();
        const dialog = await screen.findByRole('dialog', { name: '1 persona entra ahora a «De mi ciudad»' });
        await userEvent.click(within(dialog).getByRole('button', { name: 'También para ella' }));
        await waitFor(() => expect(sent()[0]).toMatchObject({ enter_now: true }));
    });

    it('cuando arranca al salir, habla de quienes salen', async () => {
        await mount({ entering: 60, leaving: 3, flows: [{ ...flow, name: 'Te extrañamos', on: 'exited' }] });
        await widen();
        expect((await screen.findByRole('dialog')).textContent).toContain('3 personas salen ahora de «De mi ciudad»');
    });

    it('cerrar el aviso no guarda nada', async () => {
        await mount({ entering: 60, leaving: 0, flows: [flow] });
        await widen();
        await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Seguir editando' }));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(patch).not.toHaveBeenCalled();
    });

    it('si nadie entra ni sale, o no hay automatización, guarda sin preguntar', async () => {
        await mount({ entering: 0, leaving: 5, flows: [flow] });
        await widen();
        await waitFor(() => expect(sent()).toHaveLength(1));
        expect(screen.queryByRole('dialog')).toBeNull();
    });

    it('si no se pudo contar, guarda sin arrancar nada', async () => {
        await mount(new ApiError(422, 'segment_timeout', 'Tardó demasiado.', {}));
        await widen();
        await waitFor(() => expect(sent()).toHaveLength(1));
        expect(sent()[0]).not.toHaveProperty('enter_now');
    });

    it('cambiar solo el nombre no pregunta', async () => {
        await mount({ entering: 60, leaving: 0, flows: [flow] });
        await userEvent.type(screen.getByLabelText('Nombre'), ' nuevo');
        await saveNow();
        await waitFor(() => expect(sent()).toHaveLength(1));
        expect(post).not.toHaveBeenCalled();
    });
});
