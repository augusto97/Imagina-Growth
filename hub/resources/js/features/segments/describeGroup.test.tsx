import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, Route, Routes } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import type { DescribedGroup } from './api';
import { SegmentBuilderPage } from './SegmentBuilderPage';
import type { SegmentOptions } from './types';

/* «Descríbelo con tus palabras» en un grupo nuevo (0.33.0, revisión de módulos K15). */

const workspace = (abilities: string[]) =>
    ({
        id: 'ws_1',
        name: 'Ferretería El Tornillo',
        slug: 'tornillo',
        account_id: 'acc_1',
        country: 'CO',
        timezone: 'America/Bogota',
        currency: 'COP',
        locale: 'es-CO',
        settings: {},
        status: 'active',
        role: 'owner',
        abilities: ['viewWorkspace', 'viewAllContacts', 'manageMarketing', ...abilities],
        requires_two_factor: false,
        capabilities: { store: true, services: false },
    }) as unknown as Workspace;

const options = {
    attributes: [{ key: 'city', type: 'string', operators: ['eq', 'neq', 'in', 'not_in', 'contains', 'starts_with', 'is_set', 'is_not_set'], values: null }],
    purchase_fields: [],
    predictions: [],
    custom_attributes: [],
    events: [],
    event_columns: [],
    rfm_segments: [],
    values: { city: ['Manizales', 'Pereira'], region_code: [], country: ['CO'], payment_method: [], brand: [], hdyhau: [] },
    segments: [],
    message_actions: [],
    message_channels: ['any'],
    engagement_days: 90,
    flows: [],
    campaigns: [],
    lead_fields: [],
    service_fields: [],
    loyalty_fields: [],
    loyalty_tiers: [],
} as unknown as SegmentOptions;

const described: DescribedGroup = {
    name: 'Clientes de Manizales',
    definition: { op: 'and', conditions: [{ type: 'attribute', field: 'city', operator: 'in', value: ['Manizales'] }] },
    left_out: ['Que tengan perro'],
};

function mount(abilities: string[], available = true) {
    vi.spyOn(globalThis, 'fetch').mockRejectedValue(new Error('sin red en la prueba'));
    const get = vi.spyOn(api, 'get').mockImplementation((url: string) => {
        if (url.endsWith('/copilot/status')) return Promise.resolve({ available, tone: null });
        if (url.endsWith('/segments/options')) return Promise.resolve(options);
        return Promise.resolve({ data: [] });
    });
    const post = vi.spyOn(api, 'post').mockResolvedValue(described);
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    const ws = workspace(abilities);
    render(
        <QueryClientProvider client={client}>
            <TooltipProvider>
                <MemoryRouter initialEntries={['/w/ws_1/segmentos/nuevo']}>
                    <WorkspaceContext.Provider value={{ workspace: ws, me: { user: { id: 'usr_1', name: 'Dueño', email: 'd@t.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false }, workspaces: [ws], require_two_factor: false } }}>
                        <Routes>
                            <Route path="/w/:ws/segmentos/nuevo" element={<SegmentBuilderPage />} />
                        </Routes>
                    </WorkspaceContext.Provider>
                </MemoryRouter>
            </TooltipProvider>
        </QueryClientProvider>,
    );
    return { get, post };
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('describir un grupo con tus palabras', () => {
    it('arma las condiciones, pone el nombre y dice qué no se pudo armar', async () => {
        const { post } = mount(['useAi']);
        const box = await screen.findByLabelText('Descríbelo con tus palabras');
        const submit = screen.getByRole('button', { name: 'Armar el grupo' });
        expect(submit).toHaveProperty('disabled', true);

        await userEvent.type(box, 'Los clientes de Manizales que tienen perro');
        await userEvent.click(submit);

        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/copilot/segments', { text: 'Los clientes de Manizales que tienen perro' }));
        expect(await screen.findByText('Lo armó la IA: revisa las condiciones antes de guardar')).toBeTruthy();
        expect(screen.getByText('No se pudo armar: Que tengan perro')).toBeTruthy();
        expect(screen.getByLabelText<HTMLInputElement>('Nombre').value).toBe('Clientes de Manizales');
        expect(screen.queryByLabelText('Descríbelo con tus palabras')).toBeNull();
    });

    it('sin la IA disponible o sin permiso de usarla, no aparece', async () => {
        const { get } = mount([]);
        expect(await screen.findByText('¿A quién quieres encontrar?')).toBeTruthy();
        expect(screen.queryByLabelText('Descríbelo con tus palabras')).toBeNull();
        expect(get.mock.calls.some(([url]) => url.endsWith('/copilot/status'))).toBe(false);
        cleanup();
        vi.restoreAllMocks();

        mount(['useAi'], false);
        expect(await screen.findByText('¿A quién quieres encontrar?')).toBeTruthy();
        expect(screen.queryByLabelText('Descríbelo con tus palabras')).toBeNull();
    });
});
