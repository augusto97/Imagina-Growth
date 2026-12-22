import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { loadAllTexts } from '@/lib/i18n';
import texts from '@/locales/es-CO/connections.json';
import type { Connection, GoogleAssets, MetaAssets } from './api';
import { AssetsDialog } from './Pickers';

/* Elegir las cuentas (0.77.0): lo que un proveedor no entrega no bloquea lo demás, y con una de las dos de Meta alcanza. */

const workspace = { id: 'ws_1', name: 'Pinturas Andinas', locale: 'es-CO', role: 'owner', abilities: ['manageWorkspace'], settings: {} } as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Ana', email: 'ana@example.com', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;
const pick = texts.connections.pick;

const google: GoogleAssets = {
    ads_customers: [{ id: '1234567890', name: 'Pinturas', manager: false, currency: 'COP', login_customer_id: null }],
    properties: [{ id: 'properties/321', name: 'Tienda', account: 'Pinturas' }],
    problems: [],
    scopes: { ads: true, data_manager: true, analytics: true },
};
const meta: MetaAssets = {
    ad_accounts: [{ id: '998877', name: 'Pinturas Ads', currency: 'COP' }],
    datasets: [{ id: '11112222', name: 'Píxel de la tienda', ad_account_id: '998877' }],
    pages: [],
};

beforeAll(() => loadAllTexts());
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

const open = (provider: 'google' | 'meta', assets: GoogleAssets | MetaAssets) => {
    vi.spyOn(api, 'get').mockImplementation((path: string) =>
        Promise.resolve(path.includes('property=') ? { streams: [{ id: 'properties/321/dataStreams/9', name: 'Sitio', measurement_id: 'G-1' }] } : path.includes('customer=') ? { conversion_actions: [] } : assets),
    );
    const post = vi.spyOn(api, 'post').mockResolvedValue({ destination: {} });
    const connection = { id: 'oac_1', provider, kind: 'workspace', status: 'active', account_name: 'Ana', scopes: [], uses: [] } as unknown as Connection;
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace, me }}>
                <AssetsDialog connection={connection} onClose={() => undefined} />
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
    return post;
};

const save = () => screen.getByRole<HTMLButtonElement>('button', { name: pick.save });

describe('Google: una lista que falla no bloquea la otra', () => {
    it('sin las cuentas de Ads dice el motivo y deja elegir y guardar Analytics', async () => {
        const post = open('google', { ...google, ads_customers: [], problems: [{ part: 'ads', message: 'Esta cuenta de Google no tiene ninguna cuenta de Google Ads.' }] });
        expect(await screen.findByText(pick.google.adsProblem)).toBeTruthy();
        expect(screen.getByText(/no tiene ninguna cuenta de Google Ads/)).toBeTruthy();
        expect(screen.queryByLabelText(pick.google.customer)).toBeNull();

        fireEvent.change(screen.getByLabelText(pick.google.property), { target: { value: 'properties/321' } });
        const stream = await screen.findByRole('option', { name: 'Sitio (G-1)' });
        fireEvent.change(stream.closest('select') as HTMLSelectElement, { target: { value: 'properties/321/dataStreams/9' } });
        fireEvent.click(save());
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/connections/oac_1/measurement', expect.objectContaining({ ads_customer_id: null, ga4_stream: 'properties/321/dataStreams/9' })));
    });

    it('y al revés: sin Analytics se guarda Google Ads', async () => {
        const post = open('google', { ...google, properties: [], problems: [{ part: 'analytics', message: 'Google Analytics no entregó la lista (403).' }] });
        expect(await screen.findByText(pick.google.analyticsProblem)).toBeTruthy();
        fireEvent.change(screen.getByLabelText(pick.google.customer), { target: { value: '1234567890' } });
        fireEvent.click(save());
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/connections/oac_1/measurement', expect.objectContaining({ ads_customer_id: '1234567890', ga4_stream: null })));
    });
});

describe('Meta: el píxel, la cuenta publicitaria o los dos', () => {
    it('guarda solo la cuenta y dice qué queda sin enviar', async () => {
        const post = open('meta', meta);
        const account = await screen.findByLabelText(pick.meta.adAccount);
        expect(save().disabled).toBe(true);
        expect(screen.getByText(pick.meta.oneIsEnough)).toBeTruthy();
        fireEvent.change(account, { target: { value: '998877' } });
        expect(screen.getByText(pick.meta.onlyAccount)).toBeTruthy();
        fireEvent.click(save());
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/connections/oac_1/measurement', { dataset_id: null, ad_account_id: '998877' }));
    });

    it('guarda solo el píxel si la persona quita la cuenta', async () => {
        const post = open('meta', meta);
        fireEvent.change(await screen.findByLabelText(pick.meta.dataset), { target: { value: '11112222' } });
        fireEvent.change(screen.getByLabelText(pick.meta.adAccount), { target: { value: '' } });
        expect(screen.getByText(pick.meta.onlyPixel)).toBeTruthy();
        fireEvent.click(save());
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/connections/oac_1/measurement', { dataset_id: '11112222', ad_account_id: null }));
    });
});
