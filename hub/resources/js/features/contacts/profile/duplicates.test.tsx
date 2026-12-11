import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import type { ContactProfile, DuplicateRow } from '../api';
import { PossibleDuplicates } from './PossibleDuplicates';

/* «¿Es la misma persona?» en el perfil: posibles duplicados con «Fusionar» y «No es la misma» (0.33.0, K15). */

const workspace = {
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
    abilities: ['viewWorkspace', 'mergeContacts'],
    requires_two_factor: false,
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Dueño', email: 'dueno@tornillo.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

const profile = {
    id: 'ct_1',
    name: 'Ana María Gómez',
    email: null,
    phone: '+57 300 111 2233',
    currency: 'COP',
    clv: { historic: '150000', predicted_12m: null, predicted_reason: null },
} as unknown as ContactProfile;

function row(id: string, extra: Partial<DuplicateRow> = {}): DuplicateRow {
    return {
        id,
        name: 'Ana Gómez',
        email: 'ana@correo.co',
        phone: null,
        city: 'Manizales',
        lifecycle_stage: null,
        orders_count: 2,
        revenue_total_ws: '0',
        last_order_at: null,
        last_seen_at: null,
        rfm_segment: null,
        hdyhau: null,
        tags: [],
        same_city: true,
        ...extra,
    };
}

function mount() {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <PossibleDuplicates profile={profile} />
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

describe('posibles duplicados', () => {
    it('sin duplicados no muestra nada', async () => {
        const get = vi.spyOn(api, 'get').mockResolvedValue({ data: [] });
        mount();
        await waitFor(() => expect(get).toHaveBeenCalledWith('/api/w/ws_1/contacts/ct_1/duplicates'));
        expect(screen.queryByText(/¿Es la misma persona\?/)).toBeNull();
    });

    it('muestra a la persona con el mismo nombre y su dato, con «Misma ciudad»', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ data: [row('ct_2'), row('ct_3', { same_city: false, city: 'Pereira', email: 'otra@correo.co' })] });
        mount();
        expect(await screen.findByText('¿Es la misma persona? Hay 2 con el mismo nombre')).toBeTruthy();
        const list = screen.getByRole('list', { name: 'Posibles duplicados' });
        const items = within(list).getAllByRole('listitem');
        expect(items).toHaveLength(2);
        const [first, second] = items as [HTMLElement, HTMLElement];
        expect(within(first).getByRole('link', { name: 'Ana Gómez' }).getAttribute('href')).toBe('/w/ws_1/contactos/ct_2');
        expect(within(first).getByText(/ana@correo\.co · Manizales · 2 pedidos/)).toBeTruthy();
        expect(within(first).getByText('Misma ciudad')).toBeTruthy();
        expect(within(second).queryByText('Misma ciudad')).toBeNull();
    });

    it('«Fusionar» abre la confirmación con esa persona ya elegida', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ data: [row('ct_2')] });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ id: 'ct_1', merge_id: 'mrg_1' });
        mount();
        await userEvent.click(await screen.findByRole('button', { name: 'Fusionar con Ana Gómez' }));
        const dialog = await screen.findByRole('dialog');
        // Directo en la confirmación: sin buscador.
        expect(within(dialog).queryByRole('textbox')).toBeNull();
        await userEvent.click(within(dialog).getByRole('button', { name: 'Fusionar' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/contacts/ct_1/merge', { other_id: 'ct_2' }));
    });

    it('«No es la misma» la quita y no la vuelve a sugerir', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ data: [row('ct_2')] });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ ok: true });
        mount();
        await userEvent.click(await screen.findByRole('button', { name: 'Ana Gómez no es la misma persona' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/contacts/ct_1/duplicates/dismiss', { other_id: 'ct_2' }));
        await waitFor(() => expect(screen.queryByText(/¿Es la misma persona\?/)).toBeNull());
        expect(useToasts.getState().toasts.map((t) => t.title)).toContain('Listo: no volveremos a sugerir a Ana Gómez');
    });
});
